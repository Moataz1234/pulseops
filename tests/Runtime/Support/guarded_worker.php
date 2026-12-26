<?php

declare(strict_types=1);

use App\Services\Monitoring\HttpCheckTransportInterface;
use App\Services\Monitoring\MonitorExecutionResult;
use App\Services\Notifications\WebhookDeliveryResult;
use App\Services\Notifications\WebhookTransportInterface;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concurrency\Support\FileBarrier;
use Tests\Support\MariaDbTestSafetyGuard;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$commandName = $argv[1] ?? null;
if (! is_string($commandName) || $commandName === '') {
    fwrite(STDERR, "Usage: guarded_worker.php <artisan-command> [json-params]\n");
    exit(2);
}

$params = isset($argv[2]) && is_string($argv[2]) && $argv[2] !== ''
    ? json_decode($argv[2], true)
    : [];

if (! is_array($params)) {
    fwrite(STDERR, "Invalid JSON params.\n");
    exit(2);
}

$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

// Fail-closed isolation check inside every independent worker/scheduler/retention process
MariaDbTestSafetyGuard::assertCliSafe($app);

$pdo = DB::connection()->getPdo();
$actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$actualUser = (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn();
$pid = getmypid() ?: 0;

// Optional controlled external transport boundary bindings (never weakens SSRF validators)
$transportSpecPath = getenv('PULSEOPS_RUNTIME_TRANSPORT_SPEC');
if (is_string($transportSpecPath) && $transportSpecPath !== '' && is_file($transportSpecPath)) {
    $spec = json_decode((string) file_get_contents($transportSpecPath), true);
    if (is_array($spec)) {
        $counterDir = isset($spec['counter_dir']) && is_string($spec['counter_dir'])
            ? new FileBarrier($spec['counter_dir'])
            : null;

        if (isset($spec['monitor_http']) && is_array($spec['monitor_http'])) {
            $m = $spec['monitor_http'];
            $app->bind(HttpCheckTransportInterface::class, static fn () => new class($m, $counterDir) implements HttpCheckTransportInterface {
                /**
                 * @param  array<string, mixed>  $cfg
                 */
                public function __construct(
                    private readonly array $cfg,
                    private readonly ?FileBarrier $counter
                ) {
                }

                public function resolveDns(string $host): array
                {
                    return ['93.184.216.34'];
                }

                public function execute(string $url, string $method, int $port, string $pinnedIp, int $timeoutSeconds): MonitorExecutionResult
                {
                    $this->counter?->incrementCounter('monitor_http_calls');

                    if (! empty($this->cfg['is_up'])) {
                        return MonitorExecutionResult::success(
                            (int) ($this->cfg['status_code'] ?? 200),
                            (int) ($this->cfg['response_time_ms'] ?? 42)
                        );
                    }

                    return MonitorExecutionResult::failure(
                        isset($this->cfg['status_code']) ? (int) $this->cfg['status_code'] : 503,
                        (int) ($this->cfg['response_time_ms'] ?? 35),
                        (string) ($this->cfg['error_message'] ?? 'HTTP 503 Service Unavailable')
                    );
                }
            });
        }

        if (isset($spec['webhook_http']) && is_array($spec['webhook_http'])) {
            $w = $spec['webhook_http'];
            $app->bind(WebhookTransportInterface::class, static fn () => new class($w, $counterDir) implements WebhookTransportInterface {
                /**
                 * @param  array<string, mixed>  $cfg
                 */
                public function __construct(
                    private readonly array $cfg,
                    private readonly ?FileBarrier $counter
                ) {
                }

                public function resolveDns(string $host): array
                {
                    return ['93.184.216.34'];
                }

                public function post(string $url, string $pinnedIp, string $jsonBody, array $headers, int $timeoutSeconds = 10): WebhookDeliveryResult
                {
                    $this->counter?->incrementCounter('webhook_http_calls');

                    if (! empty($this->cfg['delivered'])) {
                        return WebhookDeliveryResult::success((int) ($this->cfg['status_code'] ?? 200));
                    }

                    return WebhookDeliveryResult::failure(
                        (bool) ($this->cfg['retryable'] ?? false),
                        isset($this->cfg['status_code']) ? (int) $this->cfg['status_code'] : 400,
                        (string) ($this->cfg['error_message'] ?? 'Controlled webhook failure.')
                    );
                }
            });
        }
    }
}

$exitCode = Artisan::call($commandName, $params);
$output = trim(Artisan::output());

echo json_encode([
    'pid' => $pid,
    'database' => $actualDb,
    'user' => $actualUser,
    'queue' => config('queue.default'),
    'cache' => config('cache.default'),
    'retention_enabled' => (bool) config('retention.enabled'),
    'command' => $commandName,
    'exit_code' => $exitCode,
    'output' => substr($output, 0, 2000),
], JSON_UNESCAPED_SLASHES) . PHP_EOL;

exit($exitCode);
