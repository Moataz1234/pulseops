<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ErrorIssueController;
use App\Http\Controllers\IncidentController;
use App\Http\Controllers\MonitorController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectNotificationSettingsController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::post('/projects/{project}/rotate-key', [ProjectController::class, 'rotateKey'])->name('projects.rotate-key');
    Route::post('/projects/{project}/consume-key', [ProjectController::class, 'consumeKey'])->name('projects.consume-key');

    Route::get('/projects/{project}/errors', [ErrorIssueController::class, 'index'])->name('projects.errors.index');
    Route::get('/projects/{project}/errors/{issue}', [ErrorIssueController::class, 'show'])->name('projects.errors.show');

    // Uptime Monitors
    Route::get('/projects/{project}/monitors', [MonitorController::class, 'index'])->name('projects.monitors.index');
    Route::post('/projects/{project}/monitors', [MonitorController::class, 'store'])->name('projects.monitors.store');
    Route::get('/projects/{project}/monitors/{monitor}', [MonitorController::class, 'show'])->name('projects.monitors.show');
    Route::put('/projects/{project}/monitors/{monitor}', [MonitorController::class, 'update'])->name('projects.monitors.update');
    Route::post('/projects/{project}/monitors/{monitor}/pause', [MonitorController::class, 'pause'])->name('projects.monitors.pause');
    Route::post('/projects/{project}/monitors/{monitor}/resume', [MonitorController::class, 'resume'])->name('projects.monitors.resume');

    // Incidents
    Route::get('/projects/{project}/incidents', [IncidentController::class, 'index'])->name('projects.incidents.index');
    Route::get('/projects/{project}/incidents/{incident}', [IncidentController::class, 'show'])->name('projects.incidents.show');
    Route::post('/projects/{project}/incidents/{incident}/acknowledge', [IncidentController::class, 'acknowledge'])->name('projects.incidents.acknowledge');
    Route::post('/projects/{project}/incidents/{incident}/resolve', [IncidentController::class, 'resolve'])->name('projects.incidents.resolve');
    Route::post('/projects/{project}/incidents/{incident}/notes', [IncidentController::class, 'storeNote'])->name('projects.incidents.notes.store');

    // Notifications & Project Alert Settings
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');

    Route::get('/projects/{project}/notifications/settings', [ProjectNotificationSettingsController::class, 'show'])->name('projects.notifications.settings');
    Route::put('/projects/{project}/notifications/settings', [ProjectNotificationSettingsController::class, 'update'])->name('projects.notifications.settings.update');
});

require __DIR__.'/auth.php';
