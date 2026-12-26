<?php

declare(strict_types=1);

use App\Events\Realtime\ErrorTrackingUpdated;
use App\Events\Realtime\IncidentUpdated;
use App\Events\Realtime\MonitoringUpdated;
use App\Events\Realtime\NotificationDeliveriesUpdated;
use App\Events\Realtime\UserRealtimeSignal;
use App\Jobs\CheckMonitorJob;
use App\Jobs\DeliverNotificationJob;
use App\Jobs\ProcessIngestedErrorJob;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Incidents\IncidentLifecycleService;
use App\Services\Incidents\InvalidIncidentTransitionException;
use App\Services\Monitoring\HttpCheckTransportInterface;
use App\Services\Monitoring\MonitorExecutionResult;
use App\Services\Notifications\WebhookDeliveryResult;
use App\Services\Notifications\WebhookTransportInterface;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concurrency\Support\FileBarrier;
use Tests\Support\MariaDbTestSafetyGuard;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$specPath = $argv[1] ?? null;
if (! is_string($specPath) || ! is_file($specPath)) {
    fwrite(STDERR, "Missing worker spec file.\n");
    exit(2);
}

$spec = json_decode((string) file_get_contents($specPath), true);
if (! is_array($spec)) {
    fwrite(STDERR, "Invalid worker spec JSON.\n");
    exit(2);
}

$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

// Fail-closed isolation check inside every independent child worker process
MariaDbTestSafetyGuard::assertCliSafe($app);

$barrier = new FileBarrier((string) $spec['barrier_dir']);
$workerIndex = (int) $spec['worker_index'];
$scenario = (string) $spec['scenario'];
$payload = (array) ($spec['payload'] ?? []);

$connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS cid')->cid;
$pid = getmypid() ?: 0;

// Cross-process observable realtime signal counter
$realtimeEvents = [
    ErrorTrackingUpdated::class,
    MonitoringUpdated::class,
    IncidentUpdated::class,
    NotificationDeliveriesUpdated::class,
    UserRealtimeSignal::class,
];
foreach ($realtimeEvents as $eventClass) {
    Event::listen($eventClass, static function () use ($barrier, $eventClass): void {
        $short = substr($eventClass, strrpos($eventClass, '\\') + 1);
        $barrier->incrementCounter('realtime_total');
        $barrier->incrementCounter("realtime_{$short}");
    });
}

Event::listen(TransactionRolledBack::class, static function () use ($barrier): void {
    $barrier->incrementCounter('transaction_rollbacks');
});

$result = [
    'worker_index' => $workerIndex,
    'pid' => $pid,
    'connection_id' => $connectionId,
    'scenario' => $scenario,
    'started_at_us' => 0.0,
    'finished_at_us' => 0.0,
    'status' => 'ok',
    'outcome' => null,
    'error_class' => null,
    'error_code' => null,
    'error_message' => null,
];

// Signal parent that DB connection is live and worker is at the barrier
$barrier->markReady($workerIndex);
$barrier->waitForRelease(10.0);

$result['started_at_us'] = microtime(true);

try {
    switch ($scenario) {
        case 'monitor_check_down':
            $app->bind(HttpCheckTransportInterface::class, static fn () => new class($barrier) implements HttpCheckTransportInterface {
                public function __construct(private readonly FileBarrier $barrier)
                {
                }

                public function resolveDns(string $host): array
                {
                    return ['93.184.216.34'];
                }

                public function execute(string $url, string $method, int $port, string $pinnedIp, int $timeoutSeconds): MonitorExecutionResult
                {
                    $this->barrier->incrementCounter('monitor_http_calls');

                    return MonitorExecutionResult::failure(503, 25, 'HTTP 503 Service Unavailable');
                }
            });

            $job = new CheckMonitorJob((string) $payload['monitor_id'], (string) ($payload['dispatched_at'] ?? now()->toIso8601String()));
            $app->call([$job, 'handle']);
            $result['outcome'] = 'check_completed';
            break;

        case 'monitor_down_direct':
            $project = Project::findOrFail((string) $payload['project_id']);
            $monitor = Monitor::findOrFail((string) $payload['monitor_id']);
            $incident = app(IncidentCorrelationService::class)->handleMonitorDown(
                $project,
                $monitor,
                (string) $payload['check_identifier'],
                'HTTP 503 Service Unavailable',
                503
            );
            $result['outcome'] = (string) $incident->id;
            break;

        case 'ingest_error_event':
            $job = new ProcessIngestedErrorJob(
                (string) $payload['project_id'],
                (array) $payload['event_payload']
            );
            $app->call([$job, 'handle']);
            $result['outcome'] = 'ingested';
            break;

        case 'resolve_incident_manual':
            $incident = Incident::findOrFail((string) $payload['incident_id']);
            $actor = User::findOrFail((int) $payload['actor_user_id']);
            try {
                $resolved = app(IncidentLifecycleService::class)->resolve(
                    $incident,
                    $actor,
                    (string) ($payload['note'] ?? 'Resolved concurrently')
                );
                $result['outcome'] = 'resolved:' . $resolved->status;
            } catch (InvalidIncidentTransitionException $e) {
                $result['outcome'] = 'already_resolved:' . $e->getMessage();
            }
            break;

        case 'monitor_still_down':
            $project = Project::findOrFail((string) $payload['project_id']);
            $monitor = Monitor::findOrFail((string) $payload['monitor_id']);
            $inc = app(IncidentCorrelationService::class)->handleMonitorStillDown($project, $monitor);
            $result['outcome'] = $inc ? 'touched:' . $inc->id : 'no_active_incident';
            break;

        case 'deliver_notification_webhook':
            $holdMs = (int) ($payload['hold_ms'] ?? 60);
            $app->bind(WebhookTransportInterface::class, static fn () => new class($barrier, $holdMs) implements WebhookTransportInterface {
                public function __construct(
                    private readonly FileBarrier $barrier,
                    private readonly int $holdMs
                ) {
                }

                public function resolveDns(string $host): array
                {
                    return ['93.184.216.34'];
                }

                public function post(string $url, string $pinnedIp, string $jsonBody, array $headers, int $timeoutSeconds = 10): WebhookDeliveryResult
                {
                    $this->barrier->incrementCounter('webhook_post_calls');
                    if ($this->holdMs > 0) {
                        usleep($this->holdMs * 1000);
                    }

                    return WebhookDeliveryResult::success(200);
                }
            });

            $job = new DeliverNotificationJob((string) $payload['delivery_id']);
            $app->call([$job, 'handle']);
            $result['outcome'] = 'delivery_attempt_finished';
            break;

        case 'deliver_notification_in_app':
            $job = new DeliverNotificationJob((string) $payload['delivery_id']);
            $app->call([$job, 'handle']);
            $result['outcome'] = 'in_app_attempt_finished';
            break;

        case 'process_pending_notifications':
            $exitCode = Artisan::call('notifications:process-pending', ['--limit' => 50]);
            $result['outcome'] = 'sweeper_exit_' . $exitCode;
            break;

        default:
            throw new InvalidArgumentException("Unknown concurrency worker scenario [{$scenario}].");
    }
} catch (Throwable $e) {
    $result['status'] = 'error';
    $result['error_class'] = $e::class;
    $result['error_code'] = (string) $e->getCode();
    $result['error_message'] = substr($e->getMessage(), 0, 240);
} finally {
    $result['finished_at_us'] = microtime(true);
}

echo json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($result['status'] === 'ok' ? 0 : 1);
