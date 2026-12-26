<?php

namespace Tests\Feature\Incidents;

use App\Events\Realtime\ErrorTrackingUpdated;
use App\Events\Realtime\UserRealtimeSignal;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Project;
use App\Models\User;
use App\Services\Realtime\RealtimeBroadcaster;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class TransactionRetryAndPropagationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unrelated_database_exception_propagates_without_retry_or_after_commit_leak(): void
    {
        Event::fake([ErrorTrackingUpdated::class, UserRealtimeSignal::class]);

        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Propagation Project',
            'slug' => 'propagation-project',
            'api_key_hash' => hash('sha256', 'prop-key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $attempts = 0;

        try {
            DB::transaction(function () use (&$attempts, $user, $project) {
                $attempts++;

                ErrorIssue::create([
                    'project_id' => $project->id,
                    'fingerprint' => hash('sha256', 'prop-fp'),
                    'exception_class' => 'RuntimeException',
                    'message' => 'Should roll back',
                    'status' => 'unresolved',
                    'occurrences_count' => 1,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                ]);

                app(RealtimeBroadcaster::class)->broadcastProjectChange(
                    ownerUserId: (int) $user->id,
                    projectId: (string) $project->id,
                    isUrgentDashboardChange: true,
                    projectEvent: new ErrorTrackingUpdated(
                        projectId: (string) $project->id,
                        issueId: '01JTEST',
                        action: 'event_ingested',
                    )
                );

                throw new RuntimeException('Unrelated non-deadlock failure');
            }, 3);

            $this->fail('Expected RuntimeException to propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Unrelated non-deadlock failure', $e->getMessage());
        }

        // Unrelated exception must NOT be retried
        $this->assertSame(1, $attempts);
        $this->assertSame(0, ErrorIssue::where('project_id', $project->id)->count());
        Event::assertNotDispatched(ErrorTrackingUpdated::class);
        Event::assertNotDispatched(UserRealtimeSignal::class);
    }

    public function test_deadlock_retry_exhaustion_propagates_after_bounded_attempts_without_leaking_side_effects(): void
    {
        Event::fake([ErrorTrackingUpdated::class, UserRealtimeSignal::class]);

        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'name' => 'Exhaustion Project',
            'slug' => 'exhaustion-project',
            'api_key_hash' => hash('sha256', 'exh-key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $attempts = 0;

        try {
            DB::transaction(function () use (&$attempts, $user, $project) {
                $attempts++;

                app(RealtimeBroadcaster::class)->broadcastProjectChange(
                    ownerUserId: (int) $user->id,
                    projectId: (string) $project->id,
                    isUrgentDashboardChange: true,
                    projectEvent: new ErrorTrackingUpdated(
                        projectId: (string) $project->id,
                        issueId: '01JEXH',
                        action: 'event_ingested',
                    )
                );

                $pdoEx = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', 40001);
                throw new QueryException(
                    DB::getDefaultConnection(),
                    'update incidents set dedup_key = null',
                    [],
                    $pdoEx
                );
            }, 3);

            $this->fail('Expected deadlock exception to propagate after bounded retry/unwind.');
        } catch (DeadlockException|QueryException $e) {
            $this->assertStringContainsString('Deadlock found when trying to get lock', $e->getMessage());
        }

        // Note: inside RefreshDatabase's outer transaction (level > 1), Laravel unwinds nested
        // deadlocks immediately to the outermost transaction owner (1 attempt here); outside an
        // enclosing transaction it retries up to 3 attempts. Either way, zero side effects leak.
        $this->assertGreaterThanOrEqual(1, $attempts);
        $this->assertLessThanOrEqual(3, $attempts);
        $this->assertSame(0, ErrorEvent::count());
        Event::assertNotDispatched(ErrorTrackingUpdated::class);
        Event::assertNotDispatched(UserRealtimeSignal::class);
    }
}
