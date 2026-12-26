<?php

namespace App\Http\Controllers;

use App\Http\Requests\Notifications\IndexNotificationsRequest;
use App\Services\Realtime\RealtimeBroadcaster;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    /**
     * Display the authenticated user's In-App Notification Center.
     */
    public function index(IndexNotificationsRequest $request): Response
    {
        $user = $request->user();
        $validated = $request->validated();
        $status = (string) ($validated['status'] ?? 'all');

        $query = $user->notifications()->orderByDesc('created_at');

        if ($status === 'unread') {
            $query->whereNull('read_at');
        } elseif ($status === 'read') {
            $query->whereNotNull('read_at');
        }

        $notifications = $query
            ->paginate(15)
            ->withQueryString()
            ->through(function (DatabaseNotification $notification) {
                $data = (array) $notification->data;

                return [
                    'id' => (string) $notification->id,
                    'is_read' => $notification->read_at !== null,
                    'read_at' => $notification->read_at?->toISOString(),
                    'event_type' => $data['event_type'] ?? null,
                    'severity' => $data['severity'] ?? null,
                    'status' => $data['status'] ?? null,
                    'project_id' => isset($data['project_id']) ? (string) $data['project_id'] : null,
                    'project_name' => $data['project_name'] ?? null,
                    'incident_id' => isset($data['incident_id']) ? (string) $data['incident_id'] : null,
                    'incident_title' => $data['incident_title'] ?? 'Incident Alert',
                    'url' => $data['url'] ?? null,
                    'occurred_at' => $data['occurred_at'] ?? null,
                    'created_at' => $notification->created_at?->toISOString(),
                ];
            });

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
            'unread_count' => $user->unreadNotifications()->count(),
            'filters' => [
                'status' => $status,
            ],
        ]);
    }

    /**
     * Mark a single notification belonging to the authenticated user as read.
     */
    public function markAsRead(Request $request, string $notification): RedirectResponse
    {
        $record = $request->user()
            ->notifications()
            ->where('id', $notification)
            ->firstOrFail();

        $wasUnread = $record->read_at === null;
        $record->markAsRead();

        if ($wasUnread) {
            app(RealtimeBroadcaster::class)->notifyUserNotificationsChanged((int) $request->user()->id);
        }

        return back()->with('success', 'Notification marked as read.');
    }

    /**
     * Mark all unread notifications belonging to the authenticated user as read.
     */
    public function markAllAsRead(Request $request): RedirectResponse
    {
        $updated = $request->user()
            ->unreadNotifications()
            ->update(['read_at' => now()]);

        if ($updated > 0) {
            app(RealtimeBroadcaster::class)->notifyUserNotificationsChanged((int) $request->user()->id);
        }

        return back()->with('success', 'All notifications marked as read.');
    }
}
