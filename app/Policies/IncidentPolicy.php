<?php

namespace App\Policies;

use App\Models\Incident;
use App\Models\Project;
use App\Models\User;

class IncidentPolicy
{
    /**
     * Determine whether the user can view any incidents in the project.
     */
    public function viewAny(User $user, Project $project): bool
    {
        return (int) $user->id === (int) $project->user_id;
    }

    /**
     * Determine whether the user can view the incident.
     */
    public function view(User $user, Incident $incident): bool
    {
        return (int) $user->id === (int) $incident->project->user_id;
    }

    /**
     * Determine whether the user can acknowledge the incident.
     */
    public function acknowledge(User $user, Incident $incident): bool
    {
        return (int) $user->id === (int) $incident->project->user_id;
    }

    /**
     * Determine whether the user can manually resolve the incident.
     */
    public function resolve(User $user, Incident $incident): bool
    {
        return (int) $user->id === (int) $incident->project->user_id;
    }

    /**
     * Determine whether the user can add manual timeline notes to the incident.
     */
    public function addNote(User $user, Incident $incident): bool
    {
        return (int) $user->id === (int) $incident->project->user_id;
    }
}
