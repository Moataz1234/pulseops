<?php

namespace App\Services\Projects;

use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RotateProjectApiKeyService
{
    /**
     * Atomically rotate the API key for the given project and return the new plaintext key.
     *
     * @param  Project  $project
     * @return string Plaintext API key for one-time delivery
     */
    public function rotate(Project $project): string
    {
        // Generate cryptographically secure random API key (entropy: 40 chars)
        $keyPrefix = 'plx_live_';
        $entropy = Str::random(40);
        $plainKey = $keyPrefix . $entropy;
        $apiKeyHash = hash('sha256', $plainKey);

        DB::transaction(function () use ($project, $apiKeyHash, $keyPrefix) {
            $project->update([
                'api_key_hash' => $apiKeyHash,
                'api_key_prefix' => $keyPrefix,
            ]);
        });

        // Attach transient plaintext key (not persisted in database)
        $project->plain_api_key = $plainKey;

        return $plainKey;
    }
}
