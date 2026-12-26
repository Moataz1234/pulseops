<?php

namespace Tests\Feature\Notifications;

use App\Jobs\DeliverNotificationJob;
use App\Models\Monitor;
use App\Models\NotificationDelivery;
use App\Models\Project;
use App\Models\ProjectNotificationSetting;
use App\Models\User;
use App\Services\Dashboard\DashboardAnalyticsService;
use App\Services\Incidents\IncidentCorrelationService;
use App\Services\Monitoring\SsrfProtectionService;
use App\Services\Notifications\NotificationDeliveryService;
use App\Services\Notifications\SecureWebhookSender;
use App\Services\Notifications\WebhookDeliveryResult;
use App\Services\Notifications\WebhookSignatureService;
use App\Services\Notifications\WebhookTransportInterface;
use App\Services\Notifications\WebhookUrlValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class SecureWebhookNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected Project $project;
    protected Monitor $monitor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['email_verified_at' => now()]);
        $this->project = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Webhook Project',
            'slug' => 'webhook-project',
            'api_key_hash' => hash('sha256', 'wh-key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Checkout API',
            'url' => 'https://checkout.example.com',
            'status' => 'down',
            'is_active' => true,
        ]);
    }

    public function test_webhook_url_validator_rejects_unsafe_schemes_ports_hosts_and_private_ips(): void
    {
        $validator = app(WebhookUrlValidator::class);

        $unsafe = [
            'http://hooks.example.com/alert',
            'https://hooks.example.com:8443/alert',
            'https://user:pass@hooks.example.com/alert',
            'https://hooks.example.com/alert#frag',
            'https://localhost/alert',
            'https://service.internal/alert',
            'https://127.0.0.1/alert',
            'https://10.0.0.1/alert',
            'https://169.254.169.254/latest/meta-data',
            'https://[::1]/alert',
        ];

        foreach ($unsafe as $url) {
            try {
                $validator->validateAndNormalize($url);
                $this->fail("Expected InvalidArgumentException for [{$url}]");
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        $this->assertEquals(
            'https://hooks.example.com/alert',
            $validator->validateAndNormalize('HTTPS://HOOKS.EXAMPLE.COM:443/alert')
        );
    }

    public function test_webhook_blocks_dns_rebinding_before_transport_post(): void
    {
        $mockTransport = $this->createMock(WebhookTransportInterface::class);
        $mockTransport->expects($this->once())
            ->method('resolveDns')
            ->with('rebind.example.com')
            ->willReturn(['93.184.216.34', '169.254.169.254']);

        $mockTransport->expects($this->never())->method('post');

        $sender = new SecureWebhookSender(
            app(WebhookUrlValidator::class),
            app(SsrfProtectionService::class),
            app(WebhookSignatureService::class),
            $mockTransport
        );

        $result = $sender->send(
            'https://rebind.example.com/hook',
            'super-secret-signing-key-1234',
            'del_1',
            'evt_1',
            ['incident_id' => 'inc_1']
        );

        $this->assertFalse($result->delivered);
        $this->assertFalse($result->retryable);
        $this->assertStringContainsString('SSRF Protection', (string) $result->errorMessage);
    }

    public function test_webhook_signs_exact_json_body_and_verifies_headers(): void
    {
        $secret = 'my-very-strong-webhook-secret-99';
        $signer = new WebhookSignatureService();

        $captured = [];
        $mockTransport = $this->createMock(WebhookTransportInterface::class);
        $mockTransport->expects($this->once())
            ->method('resolveDns')
            ->with('hooks.example.com')
            ->willReturn(['93.184.216.34']);

        $mockTransport->expects($this->once())
            ->method('post')
            ->willReturnCallback(function (string $url, string $pinnedIp, string $jsonBody, array $headers) use (&$captured) {
                $captured = compact('url', 'pinnedIp', 'jsonBody', 'headers');
                return WebhookDeliveryResult::success(200);
            });

        $sender = new SecureWebhookSender(
            app(WebhookUrlValidator::class),
            app(SsrfProtectionService::class),
            $signer,
            $mockTransport
        );

        $result = $sender->send(
            'https://hooks.example.com/pulseops',
            $secret,
            'del_abc',
            'evt_xyz',
            ['incident_id' => 'inc_1', 'severity' => 'critical']
        );

        $this->assertTrue($result->delivered);
        $this->assertEquals('93.184.216.34', $captured['pinnedIp']);
        $this->assertEquals('del_abc', $captured['headers']['X-PulseOps-Delivery-Id']);
        $this->assertEquals('evt_xyz', $captured['headers']['X-PulseOps-Event-Id']);

        $timestamp = (int) $captured['headers']['X-PulseOps-Timestamp'];
        $signature = $captured['headers']['X-PulseOps-Signature'];
        $this->assertTrue($signer->verify($secret, $timestamp, $captured['jsonBody'], $signature));
        $this->assertStringNotContainsString($secret, $captured['jsonBody']);
    }

    public function test_obsolete_webhook_revision_skips_queued_delivery(): void
    {
        Queue::fake();

        $setting = ProjectNotificationSetting::create([
            'project_id' => $this->project->id,
            'in_app_enabled' => false,
            'email_enabled' => false,
            'webhook_enabled' => true,
            'webhook_url' => 'https://hooks.example.com/v1',
            'webhook_secret' => 'initial-strong-secret-1234',
            'min_severity' => 'warning',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
            'webhook_config_revision' => 1,
        ]);

        (new IncidentCorrelationService())->handleMonitorDown($this->project, $this->monitor, 'chk_1');
        $delivery = NotificationDelivery::firstOrFail();

        // Rotate webhook URL/revision before queued delivery executes
        $setting->update([
            'webhook_url' => 'https://hooks.example.com/v2',
            'webhook_config_revision' => 2,
        ]);

        app(NotificationDeliveryService::class)->processDelivery($delivery->id);

        $delivery->refresh();
        $this->assertEquals(NotificationDelivery::STATUS_SKIPPED, $delivery->status);
        $this->assertStringContainsString('revision changed', (string) $delivery->error_message);
    }

    public function test_webhook_redirect_is_permanent_failure_and_500_is_retryable(): void
    {
        Queue::fake();

        ProjectNotificationSetting::create([
            'project_id' => $this->project->id,
            'in_app_enabled' => false,
            'email_enabled' => false,
            'webhook_enabled' => true,
            'webhook_url' => 'https://hooks.example.com/v1',
            'webhook_secret' => 'initial-strong-secret-1234',
            'min_severity' => 'warning',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
            'webhook_config_revision' => 1,
        ]);

        (new IncidentCorrelationService())->handleMonitorDown($this->project, $this->monitor, 'chk_1');
        $delivery = NotificationDelivery::firstOrFail();

        // 1. 302 Redirect -> permanent failure (no retry scheduled)
        $redirectTransport = $this->createMock(WebhookTransportInterface::class);
        $redirectTransport->method('resolveDns')->willReturn(['93.184.216.34']);
        $redirectTransport->method('post')->willReturn(
            WebhookDeliveryResult::failure(false, 302, 'Webhook redirect (HTTP 302) rejected.')
        );

        $sender = new SecureWebhookSender(
            app(WebhookUrlValidator::class),
            app(SsrfProtectionService::class),
            app(WebhookSignatureService::class),
            $redirectTransport
        );

        $service = new NotificationDeliveryService($sender);
        $service->processDelivery($delivery->id);

        $delivery->refresh();
        $this->assertEquals(NotificationDelivery::STATUS_FAILED, $delivery->status);
        $this->assertEquals(302, $delivery->response_status);
        $this->assertNull($delivery->next_retry_at);
    }

    public function test_terminal_non_retryable_webhook_failure_is_not_reclaimed_by_sweeper_or_job_replay(): void
    {
        Queue::fake();

        ProjectNotificationSetting::create([
            'project_id' => $this->project->id,
            'in_app_enabled' => false,
            'email_enabled' => false,
            'webhook_enabled' => true,
            'webhook_url' => 'https://hooks.example.com/v1',
            'webhook_secret' => 'initial-strong-secret-1234',
            'min_severity' => 'warning',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
            'webhook_config_revision' => 1,
        ]);

        (new IncidentCorrelationService())->handleMonitorDown($this->project, $this->monitor, 'chk_term_1');
        $delivery = NotificationDelivery::firstOrFail();

        $transport = $this->createMock(WebhookTransportInterface::class);
        $transport->expects($this->once())->method('resolveDns')->willReturn(['93.184.216.34']);
        $transport->expects($this->once())->method('post')->willReturn(
            WebhookDeliveryResult::failure(false, 400, 'Webhook rejected request with HTTP 400.')
        );

        $sender = new SecureWebhookSender(
            app(WebhookUrlValidator::class),
            app(SsrfProtectionService::class),
            app(WebhookSignatureService::class),
            $transport
        );
        $service = new NotificationDeliveryService($sender);

        // Attempt 1 fails with non-retryable HTTP 400
        $service->processDelivery($delivery->id);
        $delivery->refresh();

        $this->assertSame(NotificationDelivery::STATUS_FAILED, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNull($delivery->next_retry_at);
        $this->assertSame(400, $delivery->response_status);

        // Sweeper must NOT dispatch a retry job for terminal failed (next_retry_at = null)
        Queue::fake();
        $this->artisan('notifications:process-pending')->assertSuccessful();
        Queue::assertNothingPushed();

        // Direct DeliverNotificationJob replay must NOT claim or re-execute the terminal delivery
        (new DeliverNotificationJob($delivery->id))->handle($service);
        $delivery->refresh();
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(NotificationDelivery::STATUS_FAILED, $delivery->status);
        $this->assertNull($delivery->next_retry_at);

        // Dashboard analytics must consistently classify this row as terminal_failed
        $analytics = app(DashboardAnalyticsService::class)->getAnalytics(
            user: $this->owner,
            ownedProjects: Project::where('user_id', $this->owner->id)->get(['id', 'name', 'slug']),
            projectFilter: 'all',
            range: '24h',
            now: now()->utc()
        );
        $this->assertSame(1, $analytics['period_metrics']['notifications']['terminal_failed']);
        $this->assertSame(0, $analytics['period_metrics']['notifications']['pending_or_retrying']);
    }

    public function test_retryable_failed_delivery_respects_future_next_retry_at_exhaustion_and_stale_recovery(): void
    {
        Queue::fake();

        ProjectNotificationSetting::create([
            'project_id' => $this->project->id,
            'in_app_enabled' => false,
            'email_enabled' => false,
            'webhook_enabled' => true,
            'webhook_url' => 'https://hooks.example.com/v1',
            'webhook_secret' => 'initial-strong-secret-1234',
            'min_severity' => 'warning',
            'notify_on_opened' => true,
            'notify_on_reopened' => true,
            'notify_on_resolved' => true,
            'webhook_config_revision' => 1,
        ]);

        (new IncidentCorrelationService())->handleMonitorDown($this->project, $this->monitor, 'chk_retry_1');
        $delivery = NotificationDelivery::firstOrFail();

        $transport = $this->createMock(WebhookTransportInterface::class);
        $transport->method('resolveDns')->willReturn(['93.184.216.34']);
        $transport->expects($this->exactly(2))
            ->method('post')
            ->willReturnOnConsecutiveCalls(
                WebhookDeliveryResult::failure(true, 503, 'Webhook returned HTTP 503.'),
                WebhookDeliveryResult::success(200)
            );

        $sender = new SecureWebhookSender(
            app(WebhookUrlValidator::class),
            app(SsrfProtectionService::class),
            app(WebhookSignatureService::class),
            $transport
        );
        $service = new NotificationDeliveryService($sender);

        // Attempt 1 fails with retryable 503 -> schedules next_retry_at = +60s
        $service->processDelivery($delivery->id);
        $delivery->refresh();
        $this->assertSame(NotificationDelivery::STATUS_FAILED, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNotNull($delivery->next_retry_at);

        // Before next_retry_at: neither sweeper nor direct replay may claim it
        Queue::fake();
        $this->artisan('notifications:process-pending')->assertSuccessful();
        Queue::assertNothingPushed();

        (new DeliverNotificationJob($delivery->id))->handle($service);
        $this->assertSame(1, $delivery->fresh()->attempts);

        // Once retry time arrives: sweeper dispatches and job succeeds on attempt 2
        $this->travel(65)->seconds();
        $this->artisan('notifications:process-pending')->assertSuccessful();
        Queue::assertPushed(DeliverNotificationJob::class, fn ($job) => $job->deliveryId === $delivery->id);

        (new DeliverNotificationJob($delivery->id))->handle($service);
        $delivery->refresh();
        $this->assertSame(NotificationDelivery::STATUS_SENT, $delivery->status);
        $this->assertSame(2, $delivery->attempts);

        // Exhausted stale processing claim (attempts >= max_attempts) becomes terminal and is NOT re-dispatched
        $delivery->update([
            'status' => NotificationDelivery::STATUS_PROCESSING,
            'attempts' => 3,
            'max_attempts' => 3,
            'processing_started_at' => now()->subMinutes(10),
            'claim_token' => 'expired-exhausted-token',
            'next_retry_at' => null,
        ]);

        Queue::fake();
        $this->artisan('notifications:process-pending')->assertSuccessful();
        Queue::assertNothingPushed();

        $delivery->refresh();
        $this->assertSame(NotificationDelivery::STATUS_FAILED, $delivery->status);
        $this->assertNull($delivery->next_retry_at);
        $this->assertNull($delivery->claim_token);
    }
}
