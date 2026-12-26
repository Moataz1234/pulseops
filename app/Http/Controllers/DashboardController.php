<?php

namespace App\Http\Controllers;

use App\Http\Requests\Dashboard\DashboardFilterRequest;
use App\Models\Project;
use App\Services\Dashboard\DashboardAnalyticsService;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /**
     * Display the owner-scoped PulseOps Overview Dashboard and Analytics.
     */
    public function index(
        DashboardFilterRequest $request,
        DashboardAnalyticsService $analyticsService
    ): Response {
        $user = $request->user();
        $projectFilter = $request->projectFilter();
        $range = $request->rangeFilter();

        $ownedProjects = Project::where('user_id', $user->id)
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        // Authorize selected project filter before querying or accessing cache.
        // Return 404 identically for non-existent and unauthorized project IDs to avoid leaking existence.
        if ($projectFilter !== 'all') {
            $isOwned = $ownedProjects->contains(fn (Project $p) => (string) $p->id === $projectFilter);
            if (! $isOwned) {
                abort(404);
            }
        }

        $payload = $analyticsService->getAnalytics(
            user: $user,
            ownedProjects: $ownedProjects,
            projectFilter: $projectFilter,
            range: $range
        );

        return Inertia::render('Dashboard', $payload);
    }
}
