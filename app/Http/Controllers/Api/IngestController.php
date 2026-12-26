<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\IngestErrorRequest;
use App\Jobs\ProcessIngestedErrorJob;
use App\Models\Project;
use App\Services\Ingestion\SensitiveDataScrubber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class IngestController extends Controller
{
    /**
     * Maximum allowed raw payload size: 256 KiB.
     */
    protected const MAX_RAW_PAYLOAD_BYTES = 262144;

    /**
     * Handle incoming error ingestion requests.
     */
    public function ingest(Request $request, SensitiveDataScrubber $scrubber): JsonResponse
    {
        // 1. Raw Payload Size Guard (Reject before processing/decoding)
        $rawContent = $request->getContent();
        if (strlen($rawContent) > self::MAX_RAW_PAYLOAD_BYTES) {
            return response()->json([
                'message' => 'Payload Too Large: Request exceeds 256 KB limit.',
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        // 2. Format & JSON Integrity Validation
        $contentType = (string) ($request->header('Content-Type') ?: $request->server('CONTENT_TYPE', ''));
        if (! str_contains(strtolower($contentType), 'json') && ! $request->isJson()) {
            return response()->json([
                'message' => 'Unsupported Media Type: Payload must be application/json.',
            ], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        if (! empty($rawContent)) {
            json_decode($rawContent);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return response()->json([
                    'message' => 'Malformed JSON: ' . json_last_error_msg(),
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        // 3. API Key Authentication (X-PulseOps-Key)
        $rawApiKey = $request->header('X-PulseOps-Key');
        if (empty($rawApiKey) || ! is_string($rawApiKey)) {
            return response()->json([
                'message' => 'Unauthorized: Missing X-PulseOps-Key header.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $keyHash = hash('sha256', $rawApiKey);
        $project = Project::where('api_key_hash', $keyHash)->first();

        if (! $project) {
            return response()->json([
                'message' => 'Unauthorized: Invalid or rotated API key.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // 4. Rate Limiting per Project (120 requests/minute via database cache)
        $rateLimitKey = 'ingest:project:' . $project->id;
        if (RateLimiter::tooManyAttempts($rateLimitKey, 120)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            return response()->json([
                'message' => 'Too Many Requests: Ingestion rate limit exceeded.',
            ], Response::HTTP_TOO_MANY_REQUESTS, [
                'Retry-After' => (string) $seconds,
            ]);
        }
        RateLimiter::hit($rateLimitKey, 60);

        // 5. Schema & Structure Validation
        $validator = validator($request->all(), (new IngestErrorRequest())->rules());
        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $validated = $validator->validated();

        // 6. Assign Unique Event ULID for Idempotency
        $eventId = (string) Str::ulid();

        // 7. Recursive Sensitive Data Scrubbing BEFORE Queuing
        $scrubbedPayload = $scrubber->scrub($validated);
        $scrubbedPayload['event_id'] = $eventId;
        $scrubbedPayload['ingested_at'] = now()->toIso8601String();

        // 8. Dispatch Async Job to Database Queue
        ProcessIngestedErrorJob::dispatch($project->id, $scrubbedPayload);

        // 9. Return 202 Accepted Response
        return response()->json([
            'status' => 'accepted',
            'message' => 'Error payload accepted for processing.',
            'event_id' => $eventId,
        ], Response::HTTP_ACCEPTED);
    }
}
