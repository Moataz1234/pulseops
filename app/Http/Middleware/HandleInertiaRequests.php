<?php

namespace App\Http\Middleware;

use App\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        Inertia::encryptHistory();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
            ],
            'notifications' => [
                'unread_count' => function () use ($request) {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }

                    return $user->unreadNotifications()->count();
                },
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'newApiKey' => function () use ($request) {
                    $data = $request->session()->get('newApiKey');
                    if (! $data || ! is_array($data) || ! isset($data['project_id'], $data['key'])) {
                        return null;
                    }

                    $user = $request->user();
                    if (! $user) {
                        return null;
                    }

                    // Strict authorization: Ensure project exists and belongs to the authenticated user
                    $project = Project::find($data['project_id']);
                    if (! $project || (int) $project->user_id !== (int) $user->id) {
                        return null;
                    }

                    // Multi-tab protection: Ensure delivery is scoped strictly to the target project show view.
                    // If an unrelated route or tab executes (e.g. /projects list or /dashboard), preserve and do not consume.
                    $routeProject = $request->route('project');
                    if ($routeProject) {
                        $routeProjectId = $routeProject instanceof Project ? (string) $routeProject->id : (string) $routeProject;
                        if ($routeProjectId !== (string) $project->id && $routeProjectId !== (string) $project->slug) {
                            $request->session()->keep(['newApiKey']);
                            return null;
                        }
                    } elseif (! $request->routeIs('projects.show')) {
                        $request->session()->keep(['newApiKey']);
                        return null;
                    }

                    // Explicitly forget from session upon delivery to enforce strict one-time reveal
                    $request->session()->forget('newApiKey');

                    return [
                        'project_id' => (string) $data['project_id'],
                        'key' => (string) $data['key'],
                    ];
                },
            ],
        ];
    }
}
