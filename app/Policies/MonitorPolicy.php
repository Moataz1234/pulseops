<?php

namespace App\Policies;

use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;

class MonitorPolicy
{
    /**
     * Determine whether the user can view any monitors in the project.
     */
    public function viewAny(User $user, Project $project): bool
    {
        return (int) $user->id === (int) $project->user_id;
    }

    /**
     * Determine whether the user can view the monitor.
     */
    public function view(User $user, Monitor $monitor): bool
    {
        return (int) $user->id === (int) $monitor->project->user_id;
    }

    /**
     * Determine whether the user can create monitors in the project.
     */
    public function create(User $user, Project $project): bool
    {
        return (int) $user->id === (int) $project->user_id;
    }

    /**
     * Determine whether the user can update the monitor.
     */
    public function update(User $user, Monitor $monitor): bool
    {
        return (int) $user->id === (int) $monitor->project->user_id;
    }

    /**
     * Determine whether the user can delete the monitor.
     */
    public function delete(User $user, Monitor $monitor): bool
    {
        return (int) $user->id === (int) $monitor->project->user_id;
    }

    /**
     * Determine whether the user can pause the monitor.
     */
    public function pause(User $user, Monitor $monitor): bool
    {
        return (int) $user->id === (int) $monitor->project->user_id;
    }

    /**
     * Determine whether the user can resume the monitor.
     */
    public function resume(User $user, Monitor $monitor): bool
    {
        return (int) $user->id === (int) $monitor->project->user_id;
    }
}
