<?php

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

Broadcast::channel('App.Models.User.{id}', function (User $user, string $id): bool {
    return $user->hasVerifiedEmail() && ctype_digit($id) && $id === (string) $user->id;
});

Broadcast::channel('user.{userId}', function (User $user, string $userId): bool {
    return $user->hasVerifiedEmail() && ctype_digit($userId) && $userId === (string) $user->id;
});

Broadcast::channel('project.{projectId}', function (User $user, string $projectId): bool {
    if (! $user->hasVerifiedEmail() || ! Str::isUlid($projectId)) {
        return false;
    }

    $project = Project::find($projectId);

    return $project !== null && Gate::forUser($user)->allows('view', $project);
});
