<?php

namespace PulseOps\LaravelSdk\Tests\Feature;

use PulseOps\LaravelSdk\Contracts\TransportInterface;
use PulseOps\LaravelSdk\Facades\PulseOps;
use PulseOps\LaravelSdk\Payload\PayloadBuilder;
use PulseOps\LaravelSdk\PulseOpsClient;
use PulseOps\LaravelSdk\Tests\TestCase;
use PulseOps\LaravelSdk\Transport\TransportResult;
use RuntimeException;

class ManualCaptureTest extends TestCase
{
    public function test_manual_capture_returns_event_id_on_success_and_scrubs_context(): void
    {
        $captured = [];
        $transport = new class($captured) implements TransportInterface {
            public function __construct(private array &$captured)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(array $payload): TransportResult
            {
                $this->captured[] = $payload;

                return TransportResult::accepted('01JTESTEVENTID000000000000');
            }
        };

        $this->app['config']->set('pulseops.enabled', true);
        $this->app->instance(TransportInterface::class, $transport);
        $this->app->forgetInstance(PulseOpsClient::class);
        PulseOps::clearResolvedInstances();

        $eventId = PulseOps::captureException(
            new RuntimeException('Payment failed'),
            ['order_id' => 42, 'api_key' => 'secret-value']
        );

        $this->assertSame('01JTESTEVENTID000000000000', $eventId);
        $this->assertCount(1, $captured);
        $this->assertSame(42, $captured[0]['request']['context']['order_id']);
        $this->assertSame('[SCRUBBED]', $captured[0]['request']['context']['api_key']);
    }

    public function test_manual_capture_returns_null_when_disabled(): void
    {
        $this->app['config']->set('pulseops.enabled', false);
        $this->app->forgetInstance(PulseOpsClient::class);
        PulseOps::clearResolvedInstances();

        $this->assertFalse(PulseOps::isEnabled());
        $this->assertNull(PulseOps::captureException(new RuntimeException('Disabled')));
    }

    public function test_payload_builder_failure_is_isolated(): void
    {
        $failingBuilder = $this->createMock(PayloadBuilder::class);
        $failingBuilder->method('build')->willThrowException(new RuntimeException('Builder crashed'));

        $transport = $this->createMock(TransportInterface::class);
        $transport->method('isConfigured')->willReturn(true);
        $transport->expects($this->never())->method('send');

        $client = new PulseOpsClient(true, $failingBuilder, $transport);

        $this->assertNull($client->captureException(new RuntimeException('Original')));
    }

    public function test_failed_manual_attempt_is_not_duplicated_on_rethrow_or_repeat_capture(): void
    {
        $attempts = 0;
        $transport = new class($attempts) implements TransportInterface {
            public function __construct(private int &$attempts)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(array $payload): TransportResult
            {
                $this->attempts++;

                return TransportResult::rejected(503, 'Temporary outage');
            }
        };

        $this->app['config']->set('pulseops.enabled', true);
        $this->app->instance(TransportInterface::class, $transport);
        $this->app->forgetInstance(PulseOpsClient::class);
        PulseOps::clearResolvedInstances();

        $exception = new RuntimeException('Outage exception');

        $this->assertNull(PulseOps::captureException($exception));
        // Second explicit capture or automatic report of the same Throwable instance does not duplicate outbound attempts
        $this->assertNull(PulseOps::captureException($exception));
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->report($exception);
        $this->assertSame(1, $attempts);
    }
}
