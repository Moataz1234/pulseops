<?php

namespace App\Http\Controllers;

use App\Events\Realtime\MonitoringUpdated;
use App\Http\Requests\Monitors\StoreMonitorRequest;
use App\Http\Requests\Monitors\UpdateMonitorRequest;
use App\Models\Monitor;
use App\Models\Project;
use App\Services\Realtime\RealtimeBroadcaster;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class MonitorController extends Controller
{
    /**
     * Display a listing of monitors for the given project.
     */
    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('viewAny', [Monitor::class, $project]);

        $monitors = $project->monitors()
            ->latest()
            ->get()
            ->map(fn (Monitor $monitor) => [
                'id' => (string) $monitor->id,
                'name' => $monitor->name,
                'url' => $monitor->url,
                'method' => $monitor->method,
                'interval_minutes' => (int) $monitor->interval_minutes,
                'timeout_seconds' => (int) $monitor->timeout_seconds,
                'status' => $monitor->status,
                'is_active' => (bool) $monitor->is_active,
                'last_checked_at' => $monitor->last_checked_at?->toISOString(),
                'last_response_time_ms' => $monitor->last_response_time_ms !== null ? (int) $monitor->last_response_time_ms : null,
                'next_check_at' => $monitor->next_check_at?->toISOString(),
                'created_at' => $monitor->created_at->toISOString(),
            ]);

        return Inertia::render('Monitors/Index', [
            'project' => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'monitors' => $monitors,
        ]);
    }

    /**
     * Store a newly created monitor.
     */
    public function store(StoreMonitorRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('create', [Monitor::class, $project]);

        $validated = $request->validated();

        $monitor = $project->monitors()->create([
            'name' => $validated['name'],
            'url' => $validated['url'],
            'method' => $validated['method'] ?? 'GET',
            'interval_minutes' => (int) ($validated['interval_minutes'] ?? 5),
            'timeout_seconds' => (int) ($validated['timeout_seconds'] ?? 10),
            'status' => 'pending', // Starts as pending, never healthy until checked
            'is_active' => true,
            'next_check_at' => now(),
        ]);

        app(RealtimeBroadcaster::class)->broadcastProjectChange(
            ownerUserId: (int) $project->user_id,
            projectId: (string) $project->id,
            isUrgentDashboardChange: true,
            projectEvent: new MonitoringUpdated(
                projectId: (string) $project->id,
                monitorId: (string) $monitor->id,
                action: 'created',
                status: 'pending',
                statusChanged: true,
            )
        );

        return redirect()->route('projects.monitors.show', [$project, $monitor]);
    }

    /**
     * Display the specified monitor.
     */
    public function show(Request $request, Project $project, Monitor $monitor): Response
    {
        if ($monitor->project_id !== $project->id) {
            abort(404);
        }

        Gate::authorize('view', $monitor);

        $checks = $monitor->checks()
            ->latest('checked_at')
            ->limit(50)
            ->get()
            ->map(fn (\App\Models\MonitorCheck $check) => [
                'id' => (string) $check->id,
                'status' => $check->is_up ? 'healthy' : 'down',
                'is_up' => (bool) $check->is_up,
                'status_code' => $check->status_code !== null ? (int) $check->status_code : null,
                'response_time_ms' => $check->response_time_ms !== null ? (int) $check->response_time_ms : null,
                'error_message' => $check->error_message,
                'checked_at' => $check->checked_at?->toISOString(),
            ]);

        return Inertia::render('Monitors/Show', [
            'project' => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
            ],
            'monitor' => [
                'id' => (string) $monitor->id,
                'name' => $monitor->name,
                'url' => $monitor->url,
                'method' => $monitor->method,
                'interval_minutes' => (int) $monitor->interval_minutes,
                'timeout_seconds' => (int) $monitor->timeout_seconds,
                'status' => $monitor->status,
                'is_active' => (bool) $monitor->is_active,
                'last_checked_at' => $monitor->last_checked_at?->toISOString(),
                'last_response_time_ms' => $monitor->last_response_time_ms !== null ? (int) $monitor->last_response_time_ms : null,
                'next_check_at' => $monitor->next_check_at?->toISOString(),
                'created_at' => $monitor->created_at->toISOString(),
                'last_status_code' => $monitor->last_status_code !== null ? (int) $monitor->last_status_code : null,
                'consecutive_failures' => (int) $monitor->consecutive_failures,
                'consecutive_successes' => (int) $monitor->consecutive_successes,
                'ssl_expires_at' => $monitor->ssl_expires_at?->toISOString(),
            ],
            'checks' => $checks,
        ]);
    }

    /**
     * Update the specified monitor's configuration.
     */
    public function update(UpdateMonitorRequest $request, Project $project, Monitor $monitor): RedirectResponse
    {
        if ($monitor->project_id !== $project->id) {
            abort(404);
        }

        Gate::authorize('update', $monitor);

        $validated = $request->validated();

        $updateData = [];
        if (isset($validated['name'])) {
            $updateData['name'] = $validated['name'];
        }
        if (isset($validated['url'])) {
            $updateData['url'] = $validated['url'];
        }
        if (isset($validated['method'])) {
            $updateData['method'] = $validated['method'];
        }
        if (isset($validated['interval_minutes'])) {
            $updateData['interval_minutes'] = (int) $validated['interval_minutes'];
        }
        if (isset($validated['timeout_seconds'])) {
            $updateData['timeout_seconds'] = (int) $validated['timeout_seconds'];
        }

        $monitor->update($updateData);

        app(RealtimeBroadcaster::class)->broadcastProjectChange(
            ownerUserId: (int) $project->user_id,
            projectId: (string) $project->id,
            isUrgentDashboardChange: false,
            projectEvent: new MonitoringUpdated(
                projectId: (string) $project->id,
                monitorId: (string) $monitor->id,
                action: 'updated',
                status: (string) $monitor->status,
                statusChanged: false,
            )
        );

        return redirect()->route('projects.monitors.show', [$project, $monitor]);
    }

    /**
     * Pause monitoring for the given monitor.
     */
    public function pause(Request $request, Project $project, Monitor $monitor): RedirectResponse
    {
        if ($monitor->project_id !== $project->id) {
            abort(404);
        }

        Gate::authorize('pause', $monitor);

        $wasAlreadyPaused = $monitor->status === 'paused' && ! $monitor->is_active;

        $monitor->update([
            'status' => 'paused',
            'is_active' => false,
            'next_check_at' => null,
            'claimed_at' => null,
        ]);

        if (! $wasAlreadyPaused) {
            app(RealtimeBroadcaster::class)->broadcastProjectChange(
                ownerUserId: (int) $project->user_id,
                projectId: (string) $project->id,
                isUrgentDashboardChange: true,
                projectEvent: new MonitoringUpdated(
                    projectId: (string) $project->id,
                    monitorId: (string) $monitor->id,
                    action: 'paused',
                    status: 'paused',
                    statusChanged: true,
                )
            );
        }

        return redirect()->route('projects.monitors.show', [$project, $monitor]);
    }

    /**
     * Resume monitoring for the given monitor.
     */
    public function resume(Request $request, Project $project, Monitor $monitor): RedirectResponse
    {
        if ($monitor->project_id !== $project->id) {
            abort(404);
        }

        Gate::authorize('resume', $monitor);

        $wasAlreadyActive = $monitor->is_active && $monitor->status !== 'paused';

        $monitor->update([
            'status' => 'pending', // Resume sets status to pending until a real check confirms availability
            'is_active' => true,
            'next_check_at' => now(),
            'claimed_at' => null,
        ]);

        if (! $wasAlreadyActive) {
            app(RealtimeBroadcaster::class)->broadcastProjectChange(
                ownerUserId: (int) $project->user_id,
                projectId: (string) $project->id,
                isUrgentDashboardChange: true,
                projectEvent: new MonitoringUpdated(
                    projectId: (string) $project->id,
                    monitorId: (string) $monitor->id,
                    action: 'resumed',
                    status: 'pending',
                    statusChanged: true,
                )
            );
        }

        return redirect()->route('projects.monitors.show', [$project, $monitor]);
    }
}
