<?php

namespace PulseOps\LaravelSdk;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use PulseOps\LaravelSdk\Contracts\TransportInterface;
use PulseOps\LaravelSdk\Payload\ClientScrubber;
use PulseOps\LaravelSdk\Payload\PayloadBuilder;
use PulseOps\LaravelSdk\Transport\HttpTransport;
use Throwable;
use WeakMap;

class PulseOpsServiceProvider extends ServiceProvider
{
    /**
     * Tracks exception handler instances that already have the PulseOps callback registered.
     *
     * @var WeakMap<object, bool>|null
     */
    private static ?WeakMap $registeredHandlers = null;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/pulseops.php', 'pulseops');

        $this->app->singleton(ClientScrubber::class, function ($app): ClientScrubber {
            $sensitiveFields = $app['config']->get('pulseops.sensitive_fields', []);

            return new ClientScrubber(is_array($sensitiveFields) ? $sensitiveFields : []);
        });

        $this->app->singleton(PayloadBuilder::class, function ($app): PayloadBuilder {
            $config = $app['config'];
            $environment = (string) ($config->get('pulseops.environment') ?? $config->get('app.env', 'production'));
            $maxFrames = (int) $config->get('pulseops.stack_trace_limits.max_frames', 50);
            $sendDefaultPii = (bool) $config->get('pulseops.send_default_pii', false);

            return new PayloadBuilder(
                scrubber: $app->make(ClientScrubber::class),
                environment: $environment,
                maxStackFrames: $maxFrames,
                sendDefaultPii: $sendDefaultPii,
                basePath: $app->basePath(),
            );
        });

        $this->app->singleton(TransportInterface::class, function ($app): TransportInterface {
            $config = $app['config'];
            $httpFactory = $app->bound(HttpFactory::class)
                ? $app->make(HttpFactory::class)
                : new HttpFactory();

            return new HttpTransport(
                http: $httpFactory,
                endpoint: is_string($config->get('pulseops.endpoint')) ? $config->get('pulseops.endpoint') : null,
                apiKey: is_string($config->get('pulseops.api_key')) ? $config->get('pulseops.api_key') : null,
                connectionTimeout: (float) $config->get('pulseops.connection_timeout', 1.0),
                requestTimeout: (float) $config->get('pulseops.request_timeout', 2.0),
                allowInsecureLocalHttp: (bool) $config->get('pulseops.allow_insecure_local_http', false),
            );
        });

        $this->app->singleton(PulseOpsClient::class, function ($app): PulseOpsClient {
            $config = $app['config'];
            $enabled = (bool) $config->get('pulseops.enabled', false);
            $excluded = $config->get('pulseops.excluded_exceptions', []);

            return new PulseOpsClient(
                enabled: $enabled,
                payloadBuilder: $app->make(PayloadBuilder::class),
                transport: $app->make(TransportInterface::class),
                excludedExceptions: is_array($excluded) ? $excluded : [],
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/pulseops.php' => config_path('pulseops.php'),
            ], 'pulseops-config');
        }

        $this->registerExceptionHandlerHook();
    }

    private function registerExceptionHandlerHook(): void
    {
        try {
            if ($this->app->resolved(ExceptionHandler::class)) {
                $handler = $this->app->make(ExceptionHandler::class);
                $this->attachReportableCallback($handler);
            }

            $this->app->afterResolving(ExceptionHandler::class, function ($handler): void {
                $this->attachReportableCallback($handler);
            });
        } catch (Throwable) {
            // Never break application boot if exception handler resolution fails
        }
    }

    private function attachReportableCallback(mixed $handler): void
    {
        if (! is_object($handler) || ! method_exists($handler, 'reportable')) {
            return;
        }

        self::$registeredHandlers ??= new WeakMap();

        if (isset(self::$registeredHandlers[$handler])) {
            return;
        }

        self::$registeredHandlers[$handler] = true;

        $app = $this->app;

        $handler->reportable(static function (Throwable $exception) use ($app): void {
            try {
                $app->make(PulseOpsClient::class)->captureException($exception);
            } catch (Throwable) {
                // Swallow all SDK errors and never return false (preserves Laravel reporting pipeline)
            }
        });
    }
}
