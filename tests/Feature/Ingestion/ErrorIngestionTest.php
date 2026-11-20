<?php

namespace Tests\Feature\Ingestion;

use App\Jobs\ProcessIngestedErrorJob;
use App\Models\Project;
use App\Models\User;
use App\Services\Projects\RotateProjectApiKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class ErrorIngestionTest extends TestCase
{
    use RefreshDatabase;

    protected Project $project;
    protected string $plainApiKey;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->plainApiKey = 'plx_live_' . str_repeat('a', 40);

        $this->project = Project::create([
            'user_id' => $user->id,
            'name' => 'Ingest Test Project',
            'slug' => 'ingest-test-project',
            'api_key_hash' => hash('sha256', $this->plainApiKey),
            'api_key_prefix' => 'plx_live_',
        ]);
    }

    public function test_valid_ingestion_returns_202_and_dispatches_job(): void
    {
        Queue::fake();

        $payload = [
            'exception' => [
                'class' => 'RuntimeException',
                'message' => 'Something went wrong',
                'file' => '/app/Http/Controllers/HomeController.php',
                'line' => 42,
                'stack_trace' => [
                    ['file' => '/app/Services/UserService.php', 'line' => 88],
                ],
            ],
            'environment' => 'production',
            'request' => [
                'url' => 'https://example.com/api/test',
                'method' => 'GET',
            ],
        ];

        $response = $this->withHeaders([
            'X-PulseOps-Key' => $this->plainApiKey,
            'Content-Type' => 'application/json',
        ])->postJson('/api/v1/ingest', $payload);

        $response->assertStatus(202);
        $response->assertJson([
            'status' => 'accepted',
            'message' => 'Error payload accepted for processing.',
        ]);
        $response->assertJsonStructure(['status', 'message', 'event_id']);

        Queue::assertPushed(ProcessIngestedErrorJob::class, function ($job) use ($payload) {
            return $job->projectId === (string) $this->project->id
                && $job->payload['exception']['class'] === 'RuntimeException';
        });
    }

    public function test_missing_api_key_header_returns_401(): void
    {
        $response = $this->postJson('/api/v1/ingest', [
            'exception' => ['class' => 'Exception', 'message' => 'Test'],
        ]);

        $response->assertStatus(401);
        $response->assertJson(['message' => 'Unauthorized: Missing X-PulseOps-Key header.']);
    }

    public function test_invalid_api_key_returns_401(): void
    {
        $response = $this->withHeaders([
            'X-PulseOps-Key' => 'plx_live_invalidkeythatdoesnotexist12345678',
        ])->postJson('/api/v1/ingest', [
            'exception' => ['class' => 'Exception', 'message' => 'Test'],
        ]);

        $response->assertStatus(401);
        $response->assertJson(['message' => 'Unauthorized: Invalid or rotated API key.']);
    }

    public function test_rotated_old_api_key_returns_401(): void
    {
        // Rotate the API key
        $rotationService = app(RotateProjectApiKeyService::class);
        $newPlainKey = $rotationService->rotate($this->project);

        // Attempt ingestion with the old key
        $responseOld = $this->withHeaders([
            'X-PulseOps-Key' => $this->plainApiKey,
        ])->postJson('/api/v1/ingest', [
            'exception' => ['class' => 'Exception', 'message' => 'Test'],
        ]);
        $responseOld->assertStatus(401);

        // Attempt ingestion with the new key
        $responseNew = $this->withHeaders([
            'X-PulseOps-Key' => $newPlainKey,
        ])->postJson('/api/v1/ingest', [
            'exception' => ['class' => 'Exception', 'message' => 'Test'],
        ]);
        $responseNew->assertStatus(202);
    }

    public function test_non_json_payload_returns_415(): void
    {
        $response = $this->withHeaders([
            'X-PulseOps-Key' => $this->plainApiKey,
            'Content-Type' => 'text/plain',
        ])->call('POST', '/api/v1/ingest', [], [], [], [], 'Plain text content');

        $response->assertStatus(415);
    }

    public function test_malformed_json_returns_400(): void
    {
        $response = $this->call(
            'POST',
            '/api/v1/ingest',
            [],
            [],
            [],
            [
                'HTTP_X_PULSEOPS_KEY' => $this->plainApiKey,
                'CONTENT_TYPE' => 'application/json',
            ],
            '{"exception": {"class": "Exception", incomplete json'
        );

        $response->assertStatus(400);
        $this->assertStringContainsString('Malformed JSON', $response->json('message'));
    }

    public function test_oversized_payload_exceeding_256kb_returns_413(): void
    {
        // Generate payload larger than 256 KiB (262,144 bytes)
        $largeString = str_repeat('X', 270000);

        $response = $this->withHeaders([
            'X-PulseOps-Key' => $this->plainApiKey,
            'Content-Type' => 'application/json',
        ])->call('POST', '/api/v1/ingest', [], [], [], [], json_encode(['data' => $largeString]));

        $response->assertStatus(413);
        $response->assertJson([
            'message' => 'Payload Too Large: Request exceeds 256 KB limit.',
        ]);
    }

    public function test_validation_errors_return_422(): void
    {
        $response = $this->withHeaders([
            'X-PulseOps-Key' => $this->plainApiKey,
        ])->postJson('/api/v1/ingest', [
            // Missing required 'exception' object
            'environment' => 'production',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['exception']);
    }

    public function test_rate_limiter_rejects_exceeded_requests_with_429(): void
    {
        RateLimiter::clear('ingest:project:' . $this->project->id);

        // Consume up to limit
        for ($i = 0; $i < 120; $i++) {
            RateLimiter::hit('ingest:project:' . $this->project->id, 60);
        }

        $response = $this->withHeaders([
            'X-PulseOps-Key' => $this->plainApiKey,
        ])->postJson('/api/v1/ingest', [
            'exception' => ['class' => 'Exception', 'message' => 'Rate limit test'],
        ]);

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
        $response->assertJson([
            'message' => 'Too Many Requests: Ingestion rate limit exceeded.',
        ]);
    }

    public function test_sensitive_data_is_scrubbed_before_queue_dispatch(): void
    {
        Queue::fake();

        $payload = [
            'exception' => [
                'class' => 'AuthException',
                'message' => 'Failed auth for Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.secrettoken1234567890',
            ],
            'request' => [
                'headers' => [
                    'authorization' => 'Bearer supersecrettoken',
                    'cookie' => 'session_id=abcdef123456',
                    'X-Custom-Token' => 'customtokenvalue',
                ],
                'body' => [
                    'password' => 'MySecretPassword123!',
                    'password_confirmation' => 'MySecretPassword123!',
                    'credit_card' => '4111-2222-3333-4444',
                    'user_email' => 'safe@example.com',
                ],
            ],
        ];

        $response = $this->withHeaders([
            'X-PulseOps-Key' => $this->plainApiKey,
        ])->postJson('/api/v1/ingest', $payload);

        $response->assertStatus(202);

        Queue::assertPushed(ProcessIngestedErrorJob::class, function ($job) {
            $req = $job->payload['request'];
            $exc = $job->payload['exception'];

            // Scrubbed key checks
            $this->assertEquals('[SCRUBBED]', $req['headers']['authorization']);
            $this->assertEquals('[SCRUBBED]', $req['headers']['cookie']);
            $this->assertEquals('[SCRUBBED]', $req['headers']['X-Custom-Token']);
            $this->assertEquals('[SCRUBBED]', $req['body']['password']);
            $this->assertEquals('[SCRUBBED]', $req['body']['password_confirmation']);
            $this->assertEquals('[SCRUBBED]', $req['body']['credit_card']);

            // Safe fields preserved
            $this->assertEquals('safe@example.com', $req['body']['user_email']);

            // Free-text in message scrubbed
            $this->assertStringNotContainsString('eyJhbGciOiJIUzI1Ni', $exc['message']);
            $this->assertStringContainsString('Bearer [SCRUBBED]', $exc['message']);

            return true;
        });
    }
}
