<?php

namespace PulseOps\LaravelSdk\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PulseOps\LaravelSdk\Contracts\TransportInterface;
use PulseOps\LaravelSdk\Facades\PulseOps;
use PulseOps\LaravelSdk\PulseOpsClient;
use PulseOps\LaravelSdk\PulseOpsServiceProvider;
use PulseOps\LaravelSdk\Tests\TestCase;
use PulseOps\LaravelSdk\Transport\TransportResult;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class AutomaticExceptionCaptureTest extends TestCase
{
    public function test_automatic_capture_reports_exception_and_preserves_http_response_and_logging(): void
    {
        $captured = [];
        $loggedMessages = [];
        \Illuminate\Support\Facades\Log::listen(function (\Illuminate\Log\Events\MessageLogged $event) use (&$loggedMessages) {
            $loggedMessages[] = $event->message;
        });

        $mockTransport = $this->createFakeTransport($captured, TransportResult::accepted('evt_auto_1'));
        $this->enableWithTransport($mockTransport);

        Route::get('/boom', function () {
            throw new RuntimeException('Unhandled boom');
        });

        $response = $this->get('/boom');
        $response->assertStatus(500);

        $this->assertCount(1, $captured);
        $this->assertSame(RuntimeException::class, $captured[0]['exception']['class']);
        $this->assertSame('Unhandled boom', $captured[0]['exception']['message']);
        $this->assertNotEmpty($loggedMessages);
        $this->assertStringContainsString('Unhandled boom', implode("\n", $loggedMessages));
    }

    public function test_container_resolution_or_callback_failure_does_not_alter_application_response(): void
    {
        $this->app->bind(PulseOpsClient::class, function () {
            throw new RuntimeException('Container binding broken');
        });
        PulseOps::clearResolvedInstances();

        Route::get('/still-renders-500', function () {
            throw new RuntimeException('App route exception');
        });

        $response = $this->get('/still-renders-500');
        $response->assertStatus(500);
    }

    public function test_respects_laravel_dont_report_exceptions(): void
    {
        $captured = [];
        $mockTransport = $this->createFakeTransport($captured, TransportResult::accepted('evt_1'));
        $this->enableWithTransport($mockTransport);

        $handler = $this->app->make(ExceptionHandler::class);
        $handler->report(new NotFoundHttpException('Not found'));
        $handler->report(ValidationException::withMessages(['email' => 'Invalid']));

        $this->assertCount(0, $captured);
    }

    public function test_respects_custom_excluded_exceptions(): void
    {
        $captured = [];
        $mockTransport = $this->createFakeTransport($captured, TransportResult::accepted('evt_1'));
        $this->enableWithTransport($mockTransport, [CustomIgnoredException::class]);

        $handler = $this->app->make(ExceptionHandler::class);
        $handler->report(new CustomIgnoredException('Ignore me'));
        $handler->report(new CustomChildIgnoredException('Ignore child too'));

        $this->assertCount(0, $captured);
    }

    public function test_manual_capture_then_automatic_report_does_not_duplicate(): void
    {
        $captured = [];
        $mockTransport = $this->createFakeTransport($captured, TransportResult::accepted('evt_once'));
        $this->enableWithTransport($mockTransport);

        $exception = new RuntimeException('Shared instance');
        $eventId = PulseOps::captureException($exception);
        $this->assertSame('evt_once', $eventId);

        $this->app->make(ExceptionHandler::class)->report($exception);

        $this->assertCount(1, $captured);
    }

    public function test_duplicate_callback_registration_is_prevented(): void
    {
        $captured = [];
        $mockTransport = $this->createFakeTransport($captured, TransportResult::accepted('evt_single'));
        $this->enableWithTransport($mockTransport);

        // Boot a second provider instance against the same resolved ExceptionHandler
        $secondProvider = new PulseOpsServiceProvider($this->app);
        $secondProvider->boot();

        $this->app->make(ExceptionHandler::class)->report(new RuntimeException('Only once'));

        $this->assertCount(1, $captured);
    }

    public function test_recursive_reporting_is_prevented(): void
    {
        $calls = 0;
        $handler = $this->app->make(ExceptionHandler::class);

        $recursiveTransport = new class($calls, $handler) implements TransportInterface {
            public function __construct(private int &$calls, private ExceptionHandler $handler)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(array $payload): TransportResult
            {
                $this->calls++;
                // Attempt to trigger nested reporting while capturing
                $this->handler->report(new RuntimeException('Recursive error'));

                throw new RuntimeException('Transport exploded');
            }
        };

        $this->enableWithTransport($recursiveTransport);

        $handler->report(new RuntimeException('Original error'));

        $this->assertSame(1, $calls);
    }

    /**
     * @param  list<array<string, mixed>>  $captured
     * @param  list<class-string>  $excluded
     */
    private function enableWithTransport(TransportInterface $transport, array $excluded = []): void
    {
        $this->app['config']->set('pulseops.enabled', true);
        $this->app['config']->set('pulseops.excluded_exceptions', $excluded);
        $this->app->instance(TransportInterface::class, $transport);
        $this->app->forgetInstance(PulseOpsClient::class);
        $this->app->forgetInstance('pulseops');
        PulseOps::clearResolvedInstances();
    }

    /**
     * @param  list<array<string, mixed>>  $captured
     */
    private function createFakeTransport(array &$captured, TransportResult $result): TransportInterface
    {
        return new class($captured, $result) implements TransportInterface {
            public function __construct(private array &$captured, private TransportResult $result)
            {
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function send(array $payload): TransportResult
            {
                $this->captured[] = $payload;

                return $this->result;
            }
        };
    }
}

class CustomIgnoredException extends RuntimeException
{
}

class CustomChildIgnoredException extends CustomIgnoredException
{
}
