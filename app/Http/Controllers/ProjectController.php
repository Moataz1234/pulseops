<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Models\Project;
use App\Services\Projects\CreateProjectService;
use App\Services\Projects\RotateProjectApiKeyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    /**
     * Display a listing of the user's projects.
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Project::class);

        $projects = Project::where('user_id', $request->user()->id)
            ->latest()
            ->get()
            ->map(fn (Project $project) => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'created_at' => $project->created_at->toISOString(),
            ]);

        return Inertia::render('Projects/Index', [
            'projects' => $projects,
        ]);
    }

    /**
     * Store a newly created project in storage.
     */
    public function store(StoreProjectRequest $request, CreateProjectService $createProjectService): RedirectResponse
    {
        Gate::authorize('create', Project::class);

        [$project, $plainKey] = $createProjectService->create($request->user(), $request->validated());

        return redirect()->route('projects.show', $project)->with('newApiKey', [
            'project_id' => (string) $project->id,
            'key' => $plainKey,
        ]);
    }

    /**
     * Display the specified project.
     */
    public function show(Project $project): Response
    {
        Gate::authorize('view', $project);

        return Inertia::render('Projects/Show', [
            'project' => [
                'id' => (string) $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'created_at' => $project->created_at->toISOString(),
            ],
        ]);
    }

    /**
     * Rotate the project's API key.
     */
    public function rotateKey(
        Request $request,
        Project $project,
        RotateProjectApiKeyService $rotateProjectApiKeyService
    ): RedirectResponse {
        Gate::authorize('rotateKey', $project);

        $plainKey = $rotateProjectApiKeyService->rotate($project);

        return redirect()->route('projects.show', $project)->with('newApiKey', [
            'project_id' => (string) $project->id,
            'key' => $plainKey,
        ]);
    }

    /**
     * Explicitly consume/clear the new API key from the session flash.
     */
    public function consumeKey(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('view', $project);

        $request->session()->forget('newApiKey');

        return redirect()->route('projects.show', $project);
    }
}
