<?php

use App\Http\Controllers\ErrorIssueController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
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

Route::get('/dashboard', function () {
    return Inertia::render('Dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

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
});

require __DIR__.'/auth.php';
