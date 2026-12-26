<?php

namespace App\Http\Controllers;

use App\Http\Requests\Incidents\IndexIncidentsRequest;
use App\Http\Requests\Incidents\ResolveIncidentRequest;
use App\Http\Requests\Incidents\StoreIncidentNoteRequest;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\Project;
use App\Services\Incidents\IncidentLifecycleService;
use App\Services\Incidents\InvalidIncidentTransitionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class IncidentController extends Controller
{
    protected const TIMELINE_LIMIT = 100;

    /**
     * Display a paginated, filterable listing of incidents for a project.
     */
    public function index(IndexIncidentsRequest $request, Project $project): Response
    {
        Gate::authorize('viewAny', [Incident::class, $project]);

        $validated = $request->validated();
        $search = trim((string) ($validated['search'] ?? ''));
        $status = (string) ($validated['status'] ?? 'all');
        $severity = (string) ($validated['severity'] ?? 'all');
        $sourceType = (string) ($validated['source_type'] ?? 'all');

        $query = Incident::where('project_id', $project->id)
            ->with(['sources:id,incident_id,source_type,source_id,status']);

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped) {
                $q->where('title', 'like', "%{$escaped}%")
                    ->orWhere('summary', 'like', "%{$escaped}%");
            });
        }

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if ($severity !== 'all') {
            $query->where('severity', $severity);
        }

        if ($sourceType !== 'all') {
            $query->whereHas('sources', function ($q) use ($sourceType) {
                $q->where('source_type', $sourceType);
            });
        }

        $incidents = $query
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (Incident $incident) {
                $distinctTypes = $incident->sources->pluck('source_type')->unique()->values();
                $primarySourceType = match ($distinctTypes->count()) {
                    0 => null,
                    1 => $distinctTypes->first(),
                    default => 'multiple',
                };

                return [
                    'id' => (string) $incident->id,
                    'title' => $incident->title,
                    'severity' => $incident->severity,
                    'status' => $incident->status,
                    'resolution_type' => $incident->resolution_type,
                    'source_type' => $primarySourceType,
                    'source_count' => $incident->sources->count(),
                    'started_at' => $incident->started_at?->toISOString(),
                    'acknowledged_at' => $incident->acknowledged_at?->toISOString(),
                    'resolved_at' => $incident->resolved_at?->toISOString(),
                    'created_at' => $incident->created_at?->toISOString(),
                ];
            });

        // Summary counts reflect the complete project (independent of active filters)
        $rawCounts = Incident::where('project_id', $project->id)
            ->selectRaw('status, severity, COUNT(*) as aggregate')
            ->groupBy('status', 'severity')
            ->get();

        $summary = [
            'open' => 0,
            'acknowledged' => 0,
            'resolved' => 0,
            'active_critical' => 0,
            'active_warning' => 0,
        ];

        foreach ($rawCounts as $row) {
            $count = (int) $row->aggregate;
            if ($row->status === Incident::STATUS_OPEN) {
                $summary['open'] += $count;
            } elseif ($row->status === Incident::STATUS_ACKNOWLEDGED) {
                $summary['acknowledged'] += $count;
            } elseif ($row->status === Incident::STATUS_RESOLVED) {
                $summary['resolved'] += $count;
            }

            if (in_array($row->status, [Incident::STATUS_OPEN, Incident::STATUS_ACKNOWLEDGED], true)) {
                if ($row->severity === Incident::SEVERITY_CRITICAL) {
                    $summary['active_critical'] += $count;
                } elseif ($row->severity === Incident::SEVERITY_WARNING) {
                    $summary['active_warning'] += $count;
                }
            }
        }

        return Inertia::render('Incidents/Index', [
            'project' => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'incidents' => $incidents,
            'summary' => $summary,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'severity' => $severity,
                'source_type' => $sourceType,
            ],
        ]);
    }

    /**
     * Display the specified incident, its sources, and chronological timeline.
     */
    public function show(Request $request, Project $project, Incident $incident): Response
    {
        if ((string) $incident->project_id !== (string) $project->id) {
            abort(404);
        }

        Gate::authorize('view', $incident);

        $incident->load([
            'acknowledgedBy:id,name',
            'resolvedBy:id,name',
            'sources',
        ]);

        // Batch-load referenced sources without N+1 queries
        $monitorIds = $incident->sources
            ->where('source_type', IncidentSource::TYPE_MONITOR)
            ->pluck('source_id')
            ->unique()
            ->values();

        $issueIds = $incident->sources
            ->where('source_type', IncidentSource::TYPE_ERROR_ISSUE)
            ->pluck('source_id')
            ->unique()
            ->values();

        $monitorsById = $monitorIds->isNotEmpty()
            ? Monitor::where('project_id', $project->id)
                ->whereIn('id', $monitorIds)
                ->get(['id', 'name', 'status', 'url'])
                ->keyBy('id')
            : collect();

        $issuesById = $issueIds->isNotEmpty()
            ? ErrorIssue::where('project_id', $project->id)
                ->whereIn('id', $issueIds)
                ->get(['id', 'exception_class', 'status'])
                ->keyBy('id')
            : collect();

        $sources = $incident->sources->map(function (IncidentSource $source) use ($project, $monitorsById, $issuesById) {
            $displayName = 'Unknown Source';
            $isAvailable = false;
            $sourceUrl = null;

            if ($source->source_type === IncidentSource::TYPE_MONITOR) {
                $monitor = $monitorsById->get($source->source_id);
                if ($monitor) {
                    $displayName = $monitor->name;
                    $isAvailable = true;
                    $sourceUrl = route('projects.monitors.show', [$project, $monitor]);
                } else {
                    $displayName = 'Deleted Monitor';
                }
            } elseif ($source->source_type === IncidentSource::TYPE_ERROR_ISSUE) {
                $issue = $issuesById->get($source->source_id);
                if ($issue) {
                    $displayName = $issue->exception_class;
                    $isAvailable = true;
                    $sourceUrl = route('projects.errors.show', [$project, $issue]);
                } else {
                    $displayName = 'Deleted Error Issue';
                }
            }

            return [
                'id' => (string) $source->id,
                'source_type' => $source->source_type,
                'source_id' => (string) $source->source_id,
                'status' => $source->status,
                'display_name' => $displayName,
                'is_available' => $isAvailable,
                'url' => $sourceUrl,
                'triggered_at' => $source->triggered_at?->toISOString(),
                'recovered_at' => $source->recovered_at?->toISOString(),
                'last_event_at' => $source->last_event_at?->toISOString(),
            ];
        })->values();

        $timeline = IncidentTimelineEvent::where('incident_id', $incident->id)
            ->with('actor:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::TIMELINE_LIMIT)
            ->get()
            ->reverse()
            ->values()
            ->map(fn (IncidentTimelineEvent $event) => [
                'id' => (string) $event->id,
                'type' => $event->type,
                'description' => $event->description,
                'metadata' => $event->metadata,
                'actor' => $event->actor ? [
                    'id' => (string) $event->actor->id,
                    'name' => $event->actor->name,
                ] : null,
                'created_at' => $event->created_at?->toISOString(),
            ])->values();

        return Inertia::render('Incidents/Show', [
            'project' => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'incident' => [
                'id' => (string) $incident->id,
                'title' => $incident->title,
                'summary' => $incident->summary,
                'severity' => $incident->severity,
                'status' => $incident->status,
                'resolution_type' => $incident->resolution_type,
                'started_at' => $incident->started_at?->toISOString(),
                'acknowledged_at' => $incident->acknowledged_at?->toISOString(),
                'resolved_at' => $incident->resolved_at?->toISOString(),
                'created_at' => $incident->created_at?->toISOString(),
                'acknowledged_by' => $incident->acknowledgedBy ? [
                    'id' => (string) $incident->acknowledgedBy->id,
                    'name' => $incident->acknowledgedBy->name,
                ] : null,
                'resolved_by' => $incident->resolvedBy ? [
                    'id' => (string) $incident->resolvedBy->id,
                    'name' => $incident->resolvedBy->name,
                ] : null,
            ],
            'sources' => $sources,
            'timeline' => $timeline,
            'actions' => [
                'can_acknowledge' => $incident->status === Incident::STATUS_OPEN,
                'can_resolve' => $incident->isActive(),
                'can_add_note' => true,
            ],
        ]);
    }

    /**
     * Acknowledge an open incident.
     */
    public function acknowledge(
        Request $request,
        Project $project,
        Incident $incident,
        IncidentLifecycleService $lifecycle
    ): RedirectResponse {
        if ((string) $incident->project_id !== (string) $project->id) {
            abort(404);
        }

        Gate::authorize('acknowledge', $incident);

        try {
            $lifecycle->acknowledge($incident, $request->user());
        } catch (InvalidIncidentTransitionException $e) {
            return back()->withErrors(['incident' => $e->getMessage()]);
        }

        return redirect()->route('projects.incidents.show', [$project, $incident])
            ->with('success', 'Incident acknowledged.');
    }

    /**
     * Manually resolve an active incident.
     */
    public function resolve(
        ResolveIncidentRequest $request,
        Project $project,
        Incident $incident,
        IncidentLifecycleService $lifecycle
    ): RedirectResponse {
        if ((string) $incident->project_id !== (string) $project->id) {
            abort(404);
        }

        Gate::authorize('resolve', $incident);

        try {
            $lifecycle->resolve($incident, $request->user(), $request->validated('note'));
        } catch (InvalidIncidentTransitionException $e) {
            return back()->withErrors(['incident' => $e->getMessage()]);
        }

        return redirect()->route('projects.incidents.show', [$project, $incident])
            ->with('success', 'Incident resolved.');
    }

    /**
     * Append a manual note to an incident's timeline.
     */
    public function storeNote(
        StoreIncidentNoteRequest $request,
        Project $project,
        Incident $incident,
        IncidentLifecycleService $lifecycle
    ): RedirectResponse {
        if ((string) $incident->project_id !== (string) $project->id) {
            abort(404);
        }

        Gate::authorize('addNote', $incident);

        $lifecycle->addNote($incident, $request->user(), (string) $request->validated('note'));

        return redirect()->route('projects.incidents.show', [$project, $incident])
            ->with('success', 'Timeline note added.');
    }
}
