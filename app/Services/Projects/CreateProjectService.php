<?php

namespace App\Services\Projects;

use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateProjectService
{
    /**
     * Create a new project for the given user.
     *
     * @param  User  $user
     * @param  array{name: string, slug?: string|null}  $data
     * @return array{0: Project, 1: string}
     */
    public function create(User $user, array $data): array
    {
        $name = trim($data['name']);

        $rawSlug = !empty($data['slug'])
            ? Str::slug($data['slug'])
            : Str::slug($name);

        if (empty($rawSlug)) {
            $rawSlug = 'project';
        }

        $slug = $this->resolveUniqueSlug($rawSlug);

        // Generate cryptographically secure random API key (entropy: 40 chars)
        $keyPrefix = 'plx_live_';
        $entropy = Str::random(40);
        $plainKey = $keyPrefix . $entropy;
        $apiKeyHash = hash('sha256', $plainKey);

        $project = DB::transaction(function () use ($user, $name, $slug, $apiKeyHash, $keyPrefix) {
            return Project::create([
                'user_id' => $user->id,
                'name' => $name,
                'slug' => $slug,
                'api_key_hash' => $apiKeyHash,
                'api_key_prefix' => $keyPrefix,
            ]);
        });

        // Attach transient plaintext key (not persisted in database)
        $project->plain_api_key = $plainKey;

        return [$project, $plainKey];
    }

    /**
     * Resolve a unique slug by appending an incremental counter if taken.
     */
    protected function resolveUniqueSlug(string $baseSlug): string
    {
        $slug = $baseSlug;
        $counter = 1;

        while (Project::where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$counter}";
            $counter++;
        }

        return $slug;
    }
}
