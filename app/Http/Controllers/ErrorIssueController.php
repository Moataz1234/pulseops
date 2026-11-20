<?php

namespace App\Http\Controllers;

use App\Models\ErrorIssue;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ErrorIssueController extends Controller
{
    /**
     * Display a listing of error issues for the project.
     */
    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);

        $issues = ErrorIssue::where('project_id', $project->id)
            ->orderByDesc('last_seen_at')
            ->limit(50)
            ->get()
            ->map(fn (ErrorIssue $issue) => [
                'id' => (string) $issue->id,
                'exception_class' => $issue->exception_class,
                'message' => $issue->message,
                'status' => $issue->status,
                'occurrences_count' => (int) $issue->occurrences_count,
                'first_seen_at' => $issue->first_seen_at?->toISOString() ?? $issue->created_at->toISOString(),
                'last_seen_at' => $issue->last_seen_at?->toISOString() ?? $issue->updated_at->toISOString(),
            ]);

        return Inertia::render('Errors/Index', [
            'project' => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'issues' => $issues,
        ]);
    }

    /**
     * Display the specified error issue and its recent occurrences.
     */
    public function show(Request $request, Project $project, ErrorIssue $issue): Response
    {
        Gate::authorize('view', $project);

        // Ensure issue strictly belongs to the requested project
        if ($issue->project_id !== $project->id) {
            abort(404);
        }

        $events = $issue->events()
            ->orderByDesc('occurred_at')
            ->limit(20)
            ->get()
            ->map(fn ($event) => [
                'id' => (string) $event->id,
                'environment' => $event->environment,
                'occurred_at' => $event->occurred_at?->toISOString() ?? $event->created_at->toISOString(),
                'stack_trace' => (array) $event->stack_trace,
                'request_data' => $event->request_data ? (object) $event->request_data : null,
            ]);

        return Inertia::render('Errors/Show', [
            'project' => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'issue' => [
                'id' => (string) $issue->id,
                'exception_class' => $issue->exception_class,
                'message' => $issue->message,
                'status' => $issue->status,
                'occurrences_count' => (int) $issue->occurrences_count,
                'file' => $issue->file,
                'line' => $issue->line !== null ? (int) $issue->line : null,
                'first_seen_at' => $issue->first_seen_at?->toISOString() ?? $issue->created_at->toISOString(),
                'last_seen_at' => $issue->last_seen_at?->toISOString() ?? $issue->updated_at->toISOString(),
            ],
            'events' => $events,
        ]);
    }
}
