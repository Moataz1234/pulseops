<?php

namespace Tests\Concurrency;

use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Incident;
use App\Models\IncidentSource;
use App\Models\IncidentTimelineEvent;
use App\Models\Monitor;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Concurrency\Support\FileBarrier;
use Tests\Support\MariaDbTestSafetyGuard;
use Tests\TestCase;

/**
 * Real multi-process MariaDB concurrency & data-integrity verification suite.
 *
 * Intentionally does NOT use RefreshDatabase so committed fixtures are visible
 * across independent OS PHP worker processes with distinct MariaDB TCP connections.
 */
class MariaDbConcurrencyTest extends TestCase
{
    private const ITERATIONS = 10;
    private const STRESS_ITERATIONS = 30;

    protected function setUp(): void
    {
        parent::setUp();

        // Fail-closed guard in parent orchestrator process
        MariaDbTestSafetyGuard::assertCliSafe($this->app);
    }

    /**
     * Scenario A — Concurrent Monitor-Down Incident Creation (10 iterations x 3 workers).
     */
    public function test_scenario_a_concurrent_monitor_down_incident_creation(): void
    {
        $overlapCount = 0;

        for ($iter = 1; $iter <= self::ITERATIONS; $iter++) {
            $runId = (string) Str::ulid();
            $barrier = $this->createBarrier("sc_a_{$runId}");
            $user = null;

            try {
                [$user, $project] = $this->createCommittedUserAndProject($runId);
                $monitor = Monitor::create([
                    'project_id' => $project->id,
                    'name' => "API Gateway {$iter}",
                    'url' => 'https://api.example.com/health',
                    'method' => 'GET',
                    'interval_minutes' => 5,
                    'timeout_seconds' => 10,
                    'status' => 'degraded',
                    'is_active' => true,
                    'consecutive_failures' => 1,
                    'consecutive_successes' => 0,
                    'last_checked_at' => now()->subMinute(),
                ]);

                // 3 independent workers concurrently execute CheckMonitorJob failing with HTTP 503
                $workers = [
                    ['scenario' => 'monitor_check_down', 'payload' => ['monitor_id' => (string) $monitor->id]],
                    ['scenario' => 'monitor_check_down', 'payload' => ['monitor_id' => (string) $monitor->id]],
                    ['scenario' => 'monitor_check_down', 'payload' => ['monitor_id' => (string) $monitor->id]],
                ];

                $results = $this->runConcurrentWorkers($barrier, $workers);
                $this->assertDistinctProcessesAndConnections($results, 3);
                if ($this->hasExecutionOverlap($results)) {
                    $overlapCount++;
                }

                $incidents = Incident::where('project_id', $project->id)->get();
                $this->assertCount(1, $incidents, "Iteration {$iter}: expected exactly 1 active monitor incident.");

                $incident = $incidents->first();
                $this->assertSame(Incident::STATUS_OPEN, $incident->status);
                $this->assertSame("monitor:{$monitor->id}", $incident->dedup_key);

                $sources = IncidentSource::where('incident_id', $incident->id)->get();
                $this->assertCount(1, $sources, "Iteration {$iter}: expected exactly 1 monitor source.");
                $this->assertSame(IncidentSource::STATUS_ACTIVE, $sources->first()->status);

                $createdTimelineCount = IncidentTimelineEvent::where('incident_id', $incident->id)
                    ->where('type', IncidentTimelineEvent::TYPE_INCIDENT_CREATED)
                    ->count();
                $this->assertSame(1, $createdTimelineCount, "Iteration {$iter}: duplicate incident_created timeline entry.");

                $outboxCount = NotificationDelivery::where('incident_id', $incident->id)
                    ->where('event_type', NotificationDelivery::EVENT_OPENED)
                    ->count();
                $this->assertSame(1, $outboxCount, "Iteration {$iter}: duplicate opened notification outbox row.");
            } finally {
                $barrier->cleanup();
                $this->cleanupUser($user);
            }
        }

        $this->assertGreaterThan(0, $overlapCount, 'Expected observable worker execution overlap in Scenario A.');
    }

    /**
     * Scenario B — Concurrent Exception Spike Correlation (10 iterations x 4 workers).
     */
    public function test_scenario_b_concurrent_exception_spike_correlation(): void
    {
        $overlapCount = 0;

        for ($iter = 1; $iter <= self::ITERATIONS; $iter++) {
            $runId = (string) Str::ulid();
            $barrier = $this->createBarrier("sc_b_{$runId}");
            $user = null;

            try {
                [$user, $project] = $this->createCommittedUserAndProject($runId);
                $exceptionClass = 'App\\Exceptions\\SpikeRaceException';
                $file = '/app/Services/PaymentProcessor.php';
                $line = 88;
                $fingerprint = hash('sha256', $project->id . '|' . $exceptionClass . '|' . $file . '|' . $line);

                // Pre-seed 8 events inside the 60s window (threshold is 10); 4 concurrent workers add 4 distinct events -> 12
                $issue = ErrorIssue::create([
                    'project_id' => $project->id,
                    'fingerprint' => $fingerprint,
                    'exception_class' => $exceptionClass,
                    'message' => 'Gateway timeout',
                    'file' => $file,
                    'line' => $line,
                    'status' => 'unresolved',
                    'occurrences_count' => 8,
                    'first_seen_at' => now()->subSeconds(20),
                    'last_seen_at' => now()->subSeconds(5),
                ]);

                for ($e = 0; $e < 8; $e++) {
                    ErrorEvent::create([
                        'id' => (string) Str::ulid(),
                        'error_issue_id' => $issue->id,
                        'stack_trace' => [],
                        'environment' => 'production',
                        'occurred_at' => now()->subSeconds(10),
                        'ingested_at' => now()->subSeconds(10),
                    ]);
                }

                $workers = [];
                for ($w = 0; $w < 4; $w++) {
                    $workers[] = [
                        'scenario' => 'ingest_error_event',
                        'payload' => [
                            'project_id' => (string) $project->id,
                            'event_payload' => [
                                'event_id' => (string) Str::ulid(),
                                'ingested_at' => now()->toIso8601String(),
                                'occurred_at' => now()->toIso8601String(),
                                'environment' => 'production',
                                'exception' => [
                                    'class' => $exceptionClass,
                                    'message' => 'Gateway timeout',
                                    'file' => $file,
                                    'line' => $line,
                                    'stack_trace' => [],
                                ],
                            ],
                        ],
                    ];
                }

                $results = $this->runConcurrentWorkers($barrier, $workers);
                $this->assertDistinctProcessesAndConnections($results, 4);
                if ($this->hasExecutionOverlap($results)) {
                    $overlapCount++;
                }

                $issue->refresh();
                $this->assertSame(12, (int) $issue->occurrences_count, "Iteration {$iter}: lost occurrence increment.");
                $this->assertSame(12, ErrorEvent::where('error_issue_id', $issue->id)->count(), "Iteration {$iter}: missing ErrorEvent rows.");

                $incidents = Incident::where('project_id', $project->id)->get();
                $this->assertCount(1, $incidents, "Iteration {$iter}: expected exactly 1 error-spike incident.");

                $incident = $incidents->first();
                $this->assertSame(Incident::SEVERITY_WARNING, $incident->severity);
                $this->assertSame("error_issue:{$issue->id}", $incident->dedup_key);

                $this->assertSame(
                    1,
                    IncidentTimelineEvent::where('incident_id', $incident->id)
                        ->where('type', IncidentTimelineEvent::TYPE_INCIDENT_CREATED)
                        ->count()
                );

                $this->assertSame(
                    1,
                    NotificationDelivery::where('incident_id', $incident->id)
                        ->where('event_type', NotificationDelivery::EVENT_OPENED)
                        ->count()
                );
            } finally {
                $barrier->cleanup();
                $this->cleanupUser($user);
            }
        }

        $this->assertGreaterThan(0, $overlapCount, 'Expected observable worker execution overlap in Scenario B.');
    }

    /**
     * Scenario C — Concurrent Error Ingestion & Duplicate Event Idempotency
     * (30 total iterations: 10x C1 unseen-dup + 10x C2 unseen-distinct + 10x C3 existing-dup).
     */
    public function test_scenario_c_concurrent_duplicate_event_ingestion(): void
    {
        $overlapCount = 0;

        for ($iter = 1; $iter <= self::STRESS_ITERATIONS; $iter++) {
            $runId = (string) Str::ulid();
            $barrier = $this->createBarrier("sc_c_{$runId}");
            $user = null;

            try {
                [$user, $project] = $this->createCommittedUserAndProject($runId);
                $subcase = $iter % 3; // 1 => C1 (unseen dup), 2 => C2 (unseen distinct), 0 => C3 (existing dup)
                $exceptionClass = 'App\\Exceptions\\DuplicateIdempotencyException';
                $file = '/app/Services/OrderService.php';
                $line = 42;
                $ingestedAt = now()->toIso8601String();

                if ($subcase === 0) {
                    // C3: Pre-existing ErrorIssue + concurrent duplicate deliveries of same new event_id
                    $fingerprint = hash('sha256', $project->id . '|' . $exceptionClass . '|' . $file . '|' . $line);
                    $existingIssue = ErrorIssue::create([
                        'project_id' => $project->id,
                        'fingerprint' => $fingerprint,
                        'exception_class' => $exceptionClass,
                        'message' => 'Idempotent boom',
                        'file' => $file,
                        'line' => $line,
                        'status' => 'unresolved',
                        'occurrences_count' => 3,
                        'first_seen_at' => now()->subMinutes(5),
                        'last_seen_at' => now()->subMinute(),
                    ]);
                    for ($e = 0; $e < 3; $e++) {
                        ErrorEvent::create([
                            'id' => (string) Str::ulid(),
                            'error_issue_id' => $existingIssue->id,
                            'stack_trace' => [],
                            'environment' => 'production',
                            'occurred_at' => now()->subMinutes(2),
                            'ingested_at' => now()->subMinutes(2),
                        ]);
                    }
                }

                if ($subcase === 2) {
                    // C2: 3 distinct event_ids arriving concurrently against the same unseen fingerprint
                    $workers = [];
                    for ($w = 0; $w < 3; $w++) {
                        $workers[] = [
                            'scenario' => 'ingest_error_event',
                            'payload' => [
                                'project_id' => (string) $project->id,
                                'event_payload' => [
                                    'event_id' => (string) Str::ulid(),
                                    'ingested_at' => $ingestedAt,
                                    'occurred_at' => $ingestedAt,
                                    'environment' => 'production',
                                    'exception' => [
                                        'class' => $exceptionClass,
                                        'message' => 'Distinct unseen race',
                                        'file' => $file,
                                        'line' => $line,
                                        'stack_trace' => [],
                                    ],
                                ],
                            ],
                        ];
                    }
                } else {
                    // C1 (unseen) or C3 (existing): 3 workers delivering the exact same event_id
                    $sharedEventId = (string) Str::ulid();
                    $sharedPayload = [
                        'project_id' => (string) $project->id,
                        'event_payload' => [
                            'event_id' => $sharedEventId,
                            'ingested_at' => $ingestedAt,
                            'occurred_at' => $ingestedAt,
                            'environment' => 'production',
                            'exception' => [
                                'class' => $exceptionClass,
                                'message' => 'Idempotent boom',
                                'file' => $file,
                                'line' => $line,
                                'stack_trace' => [],
                            ],
                        ],
                    ];
                    $workers = [
                        ['scenario' => 'ingest_error_event', 'payload' => $sharedPayload],
                        ['scenario' => 'ingest_error_event', 'payload' => $sharedPayload],
                        ['scenario' => 'ingest_error_event', 'payload' => $sharedPayload],
                    ];
                }

                $results = $this->runConcurrentWorkers($barrier, $workers);
                $this->assertDistinctProcessesAndConnections($results, 3);
                if ($this->hasExecutionOverlap($results)) {
                    $overlapCount++;
                }

                $issues = ErrorIssue::where('project_id', $project->id)->get();
                $this->assertCount(1, $issues, "Iteration {$iter} (subcase {$subcase}): expected 1 ErrorIssue.");
                $issue = $issues->first();

                if ($subcase === 2) {
                    // C2: 3 distinct events persisted and counted
                    $this->assertSame(3, (int) $issue->occurrences_count, "Iteration {$iter} (C2): lost occurrence increment.");
                    $this->assertSame(3, ErrorEvent::where('error_issue_id', $issue->id)->count(), "Iteration {$iter} (C2): missing ErrorEvent rows.");
                    $this->assertSame(3, $barrier->readCounter('realtime_ErrorTrackingUpdated'));
                    $this->assertSame(3, $barrier->readCounter('realtime_UserRealtimeSignal'));
                } elseif ($subcase === 0) {
                    // C3: existing issue (3 -> 4), 1 new ErrorEvent, 1 realtime signal
                    $this->assertSame(4, (int) $issue->occurrences_count, "Iteration {$iter} (C3): duplicate occurrence increment.");
                    $this->assertSame(4, ErrorEvent::where('error_issue_id', $issue->id)->count(), "Iteration {$iter} (C3): duplicate ErrorEvent.");
                    $this->assertSame(1, $barrier->readCounter('realtime_ErrorTrackingUpdated'));
                    $this->assertSame(1, $barrier->readCounter('realtime_UserRealtimeSignal'));
                } else {
                    // C1: brand-new issue (1), 1 ErrorEvent, 1 realtime signal
                    $this->assertSame(1, (int) $issue->occurrences_count, "Iteration {$iter} (C1): duplicate occurrence increment.");
                    $this->assertSame(1, ErrorEvent::where('error_issue_id', $issue->id)->count(), "Iteration {$iter} (C1): duplicate ErrorEvent.");
                    $this->assertSame(1, $barrier->readCounter('realtime_ErrorTrackingUpdated'));
                    $this->assertSame(1, $barrier->readCounter('realtime_UserRealtimeSignal'));
                }

                $this->assertSame(0, Incident::where('project_id', $project->id)->count());
                $this->assertSame(0, NotificationDelivery::where('project_id', $project->id)->count());
            } finally {
                $barrier->cleanup();
                $this->cleanupUser($user);
            }
        }

        $this->assertGreaterThan(0, $overlapCount, 'Expected observable worker execution overlap in Scenario C.');
    }

    /**
     * Scenario D — Manual Incident Resolution Racing Telemetry
     * (30 total iterations: 10x D1 monitor_still_down + 10x D2 actual CheckMonitorJob + 10x D4 error-spike).
     */
    public function test_scenario_d_manual_incident_resolution_racing_telemetry(): void
    {
        $overlapCount = 0;

        for ($iter = 1; $iter <= self::STRESS_ITERATIONS; $iter++) {
            $runId = (string) Str::ulid();
            $barrier = $this->createBarrier("sc_d_{$runId}");
            $user = null;

            try {
                [$user, $project] = $this->createCommittedUserAndProject($runId);
                $correlation = app(IncidentCorrelationService::class);
                $subcase = $iter % 3; // 1 => D1 (still_down), 2 => D2 (CheckMonitorJob), 0 => D4 (error spike)
                $monitor = null;

                if ($subcase === 1 || $subcase === 2) {
                    $monitor = Monitor::create([
                        'project_id' => $project->id,
                        'name' => "Edge Proxy {$iter}",
                        'url' => 'https://edge.example.com/health',
                        'method' => 'GET',
                        'interval_minutes' => 5,
                        'timeout_seconds' => 10,
                        'status' => 'down',
                        'is_active' => true,
                        'consecutive_failures' => 3,
                        'last_checked_at' => now()->subMinute(),
                    ]);

                    $incident = $correlation->handleMonitorDown($project, $monitor, "chk_init_{$iter}", 'HTTP 500', 500);

                    $telemetryWorker = $subcase === 1
                        ? [
                            'scenario' => 'monitor_still_down',
                            'payload' => [
                                'project_id' => (string) $project->id,
                                'monitor_id' => (string) $monitor->id,
                            ],
                        ]
                        : [
                            'scenario' => 'monitor_check_down',
                            'payload' => [
                                'monitor_id' => (string) $monitor->id,
                            ],
                        ];

                    $workers = [
                        [
                            'scenario' => 'resolve_incident_manual',
                            'payload' => [
                                'incident_id' => (string) $incident->id,
                                'actor_user_id' => (int) $user->id,
                                'note' => 'Mitigated via failover',
                            ],
                        ],
                        $telemetryWorker,
                    ];
                } else {
                    // D4: Error-spike path: manual resolve racing new ProcessIngestedErrorJob
                    $exceptionClass = 'App\\Exceptions\\RaceResolveException';
                    $file = '/app/Http/Controllers/CheckoutController.php';
                    $line = 120;
                    $fingerprint = hash('sha256', $project->id . '|' . $exceptionClass . '|' . $file . '|' . $line);

                    $issue = ErrorIssue::create([
                        'project_id' => $project->id,
                        'fingerprint' => $fingerprint,
                        'exception_class' => $exceptionClass,
                        'message' => 'Checkout failed',
                        'file' => $file,
                        'line' => $line,
                        'status' => 'unresolved',
                        'occurrences_count' => 10,
                        'first_seen_at' => now()->subSeconds(30),
                        'last_seen_at' => now()->subSeconds(5),
                    ]);

                    for ($e = 0; $e < 10; $e++) {
                        ErrorEvent::create([
                            'id' => (string) Str::ulid(),
                            'error_issue_id' => $issue->id,
                            'stack_trace' => [],
                            'environment' => 'production',
                            'occurred_at' => now()->subSeconds(10),
                            'ingested_at' => now()->subSeconds(10),
                        ]);
                    }

                    $incident = $correlation->handleExceptionSpike($project, $issue, now());
                    $this->assertNotNull($incident);

                    $workers = [
                        [
                            'scenario' => 'resolve_incident_manual',
                            'payload' => [
                                'incident_id' => (string) $incident->id,
                                'actor_user_id' => (int) $user->id,
                                'note' => 'Hotfix deployed',
                            ],
                        ],
                        [
                            'scenario' => 'ingest_error_event',
                            'payload' => [
                                'project_id' => (string) $project->id,
                                'event_payload' => [
                                    'event_id' => (string) Str::ulid(),
                                    'ingested_at' => now()->toIso8601String(),
                                    'occurred_at' => now()->toIso8601String(),
                                    'environment' => 'production',
                                    'exception' => [
                                        'class' => $exceptionClass,
                                        'message' => 'Checkout failed',
                                        'file' => $file,
                                        'line' => $line,
                                        'stack_trace' => [],
                                    ],
                                ],
                            ],
                        ],
                    ];
                }

                $results = $this->runConcurrentWorkers($barrier, $workers);
                $this->assertDistinctProcessesAndConnections($results, 2);
                if ($this->hasExecutionOverlap($results)) {
                    $overlapCount++;
                }

                $incident->refresh();
                $this->assertSame(Incident::STATUS_RESOLVED, $incident->status, "Iteration {$iter} (subcase {$subcase}): incident not resolved.");
                $this->assertSame(Incident::RESOLUTION_MANUAL, $incident->resolution_type);
                $this->assertNull($incident->dedup_key, "Iteration {$iter}: orphaned dedup_key left on resolved incident.");

                // All sources on the manually resolved incident must be dismissed, never left active
                $activeSources = IncidentSource::where('incident_id', $incident->id)
                    ->where('status', IncidentSource::STATUS_ACTIVE)
                    ->count();
                $this->assertSame(0, $activeSources, "Iteration {$iter}: active source remained after manual resolution.");

                // No unintended reopening or duplicate incident creation
                $this->assertSame(1, Incident::where('project_id', $project->id)->count(), "Iteration {$iter}: unexpected second incident created.");

                // Exactly 1 resolved timeline entry and 1 resolved outbox row
                $this->assertSame(
                    1,
                    IncidentTimelineEvent::where('incident_id', $incident->id)
                        ->where('type', IncidentTimelineEvent::TYPE_RESOLVED)
                        ->count()
                );
                $this->assertSame(
                    1,
                    NotificationDelivery::where('incident_id', $incident->id)
                        ->where('event_type', NotificationDelivery::EVENT_RESOLVED)
                        ->count()
                );

                // D2: Verify CheckMonitorJob persisted the check and executed HTTP transport exactly ONCE (never repeated by DB retry)
                if ($subcase === 2 && $monitor !== null) {
                    $this->assertSame(1, $barrier->readCounter('monitor_http_calls'), "Iteration {$iter} (D2): HTTP check repeated by DB retry.");
                    $this->assertSame(1, $monitor->checks()->count(), "Iteration {$iter} (D2): MonitorCheck not persisted.");
                }
            } finally {
                $barrier->cleanup();
                $this->cleanupUser($user);
            }
        }

        $this->assertGreaterThan(0, $overlapCount, 'Expected observable worker execution overlap in Scenario D.');
    }

    /**
     * Scenario E — Concurrent Notification Claim Contention (10 iterations: 5 webhook + 5 in-app).
     */
    public function test_scenario_e_concurrent_notification_claim_contention(): void
    {
        $overlapCount = 0;

        for ($iter = 1; $iter <= self::ITERATIONS; $iter++) {
            $runId = (string) Str::ulid();
            $barrier = $this->createBarrier("sc_e_{$runId}");
            $user = null;

            try {
                [$user, $project] = $this->createCommittedUserAndProject($runId);
                $isWebhook = ($iter % 2 === 1);

                ProjectNotificationSetting::create([
                    'project_id' => $project->id,
                    'in_app_enabled' => ! $isWebhook,
                    'email_enabled' => false,
                    'webhook_enabled' => $isWebhook,
                    'webhook_url' => $isWebhook ? 'https://hooks.example.com/pulseops' : null,
                    'webhook_secret' => $isWebhook ? 'concurrency-test-signing-secret-123456' : null,
                    'min_severity' => 'warning',
                    'notify_on_opened' => true,
                    'notify_on_reopened' => true,
                    'notify_on_resolved' => true,
                    'webhook_config_revision' => 1,
                ]);

                $monitor = Monitor::create([
                    'project_id' => $project->id,
                    'name' => "Billing API {$iter}",
                    'url' => 'https://billing.example.com/health',
                    'method' => 'GET',
                    'interval_minutes' => 5,
                    'timeout_seconds' => 10,
                    'status' => 'down',
                    'is_active' => true,
                ]);

                $incident = Incident::create([
                    'project_id' => $project->id,
                    'dedup_key' => "monitor:{$monitor->id}",
                    'title' => "Monitor Down: Billing API {$iter}",
                    'severity' => Incident::SEVERITY_CRITICAL,
                    'status' => Incident::STATUS_OPEN,
                    'started_at' => now(),
                ]);

                $timeline = $incident->timelineEvents()->create([
                    'type' => IncidentTimelineEvent::TYPE_INCIDENT_CREATED,
                    'description' => 'Critical incident opened.',
                    'idempotency_key' => "incident_created:{$incident->id}",
                    'created_at' => now(),
                ]);

                $delivery = NotificationDelivery::create([
                    'project_id' => $project->id,
                    'incident_id' => $incident->id,
                    'timeline_event_id' => $timeline->id,
                    'event_type' => NotificationDelivery::EVENT_OPENED,
                    'channel' => $isWebhook ? NotificationDelivery::CHANNEL_WEBHOOK : NotificationDelivery::CHANNEL_IN_APP,
                    'status' => NotificationDelivery::STATUS_PENDING,
                    'attempts' => 0,
                    'max_attempts' => 3,
                    'payload_snapshot' => [
                        'event_id' => (string) $timeline->id,
                        'event_type' => NotificationDelivery::EVENT_OPENED,
                        'project_id' => (string) $project->id,
                        'project_name' => $project->name,
                        'incident_id' => (string) $incident->id,
                        'incident_title' => $incident->title,
                        'severity' => $incident->severity,
                        'status' => $incident->status,
                        'occurred_at' => now()->toISOString(),
                    ],
                    'recipient_snapshot' => $isWebhook ? 'hooks.example.com' : "user:{$user->id}",
                    'webhook_config_revision' => $isWebhook ? 1 : null,
                ]);

                if ($isWebhook) {
                    // 3 competing workers: 2 DeliverNotificationJob workers + 1 notifications:process-pending sweeper
                    $workers = [
                        ['scenario' => 'deliver_notification_webhook', 'payload' => ['delivery_id' => (string) $delivery->id, 'hold_ms' => 50]],
                        ['scenario' => 'deliver_notification_webhook', 'payload' => ['delivery_id' => (string) $delivery->id, 'hold_ms' => 50]],
                        ['scenario' => 'process_pending_notifications', 'payload' => []],
                    ];
                } else {
                    // 3 competing DeliverNotificationJob workers for in-app notification
                    $workers = [
                        ['scenario' => 'deliver_notification_in_app', 'payload' => ['delivery_id' => (string) $delivery->id]],
                        ['scenario' => 'deliver_notification_in_app', 'payload' => ['delivery_id' => (string) $delivery->id]],
                        ['scenario' => 'deliver_notification_in_app', 'payload' => ['delivery_id' => (string) $delivery->id]],
                    ];
                }

                $results = $this->runConcurrentWorkers($barrier, $workers);
                $this->assertDistinctProcessesAndConnections($results, 3);
                if ($this->hasExecutionOverlap($results)) {
                    $overlapCount++;
                }

                $delivery->refresh();
                $this->assertSame(NotificationDelivery::STATUS_SENT, $delivery->status, "Iteration {$iter}: delivery not marked sent.");
                $this->assertSame(1, (int) $delivery->attempts, "Iteration {$iter}: expected exactly 1 attempt.");
                $this->assertNull($delivery->claim_token, "Iteration {$iter}: claim_token not cleaned up.");

                if ($isWebhook) {
                    $this->assertSame(
                        1,
                        $barrier->readCounter('webhook_post_calls'),
                        "Iteration {$iter}: duplicate webhook POST invocation under contention."
                    );
                } else {
                    $this->assertSame(
                        1,
                        DatabaseNotification::where('notifiable_id', $user->id)->count(),
                        "Iteration {$iter}: duplicate DatabaseNotification persisted."
                    );
                }
            } finally {
                $barrier->cleanup();
                $this->cleanupUser($user);
            }
        }

        $this->assertGreaterThan(0, $overlapCount, 'Expected observable worker execution overlap in Scenario E.');
    }

    /**
     * @return array{0: User, 1: Project}
     */
    private function createCommittedUserAndProject(string $runId): array
    {
        $suffix = strtolower(substr($runId, -10));
        $user = User::create([
            'name' => "Concurrency Owner {$suffix}",
            'email' => "concurrency-{$suffix}@pulseops.test",
            'password' => Hash::make('test-only-password'),
            'email_verified_at' => now(),
        ]);

        $project = Project::create([
            'user_id' => $user->id,
            'name' => "Concurrency Project {$suffix}",
            'slug' => "concurrency-{$suffix}",
            'api_key_hash' => hash('sha256', "test-key-{$runId}"),
            'api_key_prefix' => 'plx_live_',
        ]);

        return [$user, $project];
    }

    private function cleanupUser(?User $user): void
    {
        if (! $user) {
            return;
        }

        // Remove any notifications & queued jobs created during the test run, then cascade-delete user
        DatabaseNotification::where('notifiable_id', $user->id)->delete();
        DB::table('jobs')->delete();
        User::where('id', $user->id)->delete();
    }

    private function createBarrier(string $name): FileBarrier
    {
        return new FileBarrier(storage_path("framework/testing/concurrency/{$name}"));
    }

    /**
     * Spawn N real PHP CLI child processes, synchronize at barrier, and collect structured results.
     *
     * @param  list<array{scenario: string, payload: array<string, mixed>}>  $workerConfigs
     * @return list<array<string, mixed>>
     */
    private function runConcurrentWorkers(FileBarrier $barrier, array $workerConfigs): array
    {
        $workerScript = base_path('tests/Concurrency/Support/concurrency_worker.php');
        $processes = [];
        $specFiles = [];

        try {
            foreach ($workerConfigs as $index => $cfg) {
                $specFile = $barrier->directory() . DIRECTORY_SEPARATOR . "spec.{$index}.json";
                file_put_contents($specFile, json_encode([
                    'barrier_dir' => $barrier->directory(),
                    'worker_index' => $index,
                    'scenario' => $cfg['scenario'],
                    'payload' => $cfg['payload'],
                ], JSON_UNESCAPED_SLASHES));
                $specFiles[] = $specFile;

                $env = array_merge($_ENV, [
                    'APP_ENV' => 'testing',
                    'PULSEOPS_MARIADB_TESTING' => '1',
                    'DB_CONNECTION' => 'mysql',
                    'DB_HOST' => '127.0.0.1',
                    'DB_PORT' => '3306',
                    'DB_DATABASE' => 'pulseops_testing',
                    'DB_SOCKET' => '',
                    'DB_URL' => '',
                    'BROADCAST_CONNECTION' => 'null',
                    'QUEUE_CONNECTION' => 'database',
                    'CACHE_STORE' => 'array',
                ]);

                $process = new Process([PHP_BINARY, $workerScript, $specFile], base_path(), $env, null, 20.0);
                $process->start();
                $processes[$index] = $process;
            }

            // Wait until every worker has booted, passed MariaDbTestSafetyGuard, and opened its own DB connection
            $barrier->waitForAllReadyAndRelease(count($processes), 15.0);

            $results = [];
            foreach ($processes as $index => $process) {
                $process->wait();
                $stdout = trim($process->getOutput());
                $stderr = trim($process->getErrorOutput());
                $decoded = json_decode($stdout, true);

                $this->assertSame(
                    0,
                    $process->getExitCode(),
                    "Worker {$index} failed (exit {$process->getExitCode()}): stdout=[{$stdout}] stderr=[{$stderr}]"
                );
                $this->assertIsArray($decoded, "Worker {$index} returned non-JSON output: [{$stdout}]");
                $this->assertSame('ok', $decoded['status'] ?? null, "Worker {$index} reported error: " . json_encode($decoded));

                $results[] = $decoded;
            }

            return $results;
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(3);
                }
            }
            foreach ($specFiles as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function assertDistinctProcessesAndConnections(array $results, int $expectedCount): void
    {
        $this->assertCount($expectedCount, $results);

        $pids = array_unique(array_column($results, 'pid'));
        $cids = array_unique(array_column($results, 'connection_id'));

        $this->assertCount($expectedCount, $pids, 'Workers did not execute in distinct OS processes.');
        $this->assertCount($expectedCount, $cids, 'Workers did not use distinct MariaDB CONNECTION_IDs.');
    }

    /**
     * Verify that worker critical sections actually overlapped in wall-clock time.
     *
     * @param  list<array<string, mixed>>  $results
     */
    private function hasExecutionOverlap(array $results): bool
    {
        $maxStart = max(array_column($results, 'started_at_us'));
        $minFinish = min(array_column($results, 'finished_at_us'));

        return $maxStart < $minFinish;
    }
}
