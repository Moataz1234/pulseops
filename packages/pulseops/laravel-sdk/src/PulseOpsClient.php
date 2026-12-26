<?php

namespace PulseOps\LaravelSdk;

use Illuminate\Http\Request;
use PulseOps\LaravelSdk\Contracts\TransportInterface;
use PulseOps\LaravelSdk\Payload\PayloadBuilder;
use Throwable;
use WeakMap;

class PulseOpsClient
{
    /**
     * @var WeakMap<Throwable, bool>
     */
    private WeakMap $capturedExceptions;

    private bool $isCapturing = false;

    /**
     * @param  list<class-string>  $excludedExceptions
     */
    public function __construct(
        private readonly bool $enabled,
        private readonly PayloadBuilder $payloadBuilder,
        private readonly TransportInterface $transport,
        private readonly array $excludedExceptions = [],
    ) {
        $this->capturedExceptions = new WeakMap();
    }

    /**
     * Prevent leaking internal transport details in debug dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'enabled' => $this->enabled,
            'configured' => $this->transport->isConfigured(),
            'excludedExceptions' => $this->excludedExceptions,
        ];
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->transport->isConfigured();
    }

    /**
     * Capture and report an exception to PulseOps (best-effort, synchronous, non-throwing).
     *
     * Returns the server-assigned event_id when accepted (HTTP 202), or null when
     * disabled, excluded, deduplicated, rate-limited, or unsuccessful.
     *
     * Once an outbound attempt is made for a Throwable instance, that instance is
     * recorded in the WeakMap regardless of outcome so manual capture followed by
     * automatic reporting (e.g. rethrowing during an outage) never produces
     * duplicate outbound attempts or compounded timeout latency. Failed attempts on
     * the same Throwable instance are therefore not eligible for another capture.
     *
     * @param  array<mixed>  $context
     */
    public function captureException(Throwable $exception, array $context = []): ?string
    {
        if ($this->isCapturing) {
            return null;
        }

        $this->isCapturing = true;

        try {
            if (! $this->isEnabled()) {
                return null;
            }

            if (isset($this->capturedExceptions[$exception])) {
                return null;
            }

            if ($this->isExcluded($exception)) {
                return null;
            }

            $request = $this->resolveCurrentRequest();
            $payload = $this->payloadBuilder->build($exception, $context, $request);

            if ($payload === null) {
                return null;
            }

            $this->capturedExceptions[$exception] = true;
            $result = $this->transport->send($payload);

            if ($result->accepted && $result->eventId !== null) {
                return $result->eventId;
            }

            return null;
        } catch (Throwable) {
            // Never allow SDK errors to escape into the monitored application
            return null;
        } finally {
            $this->isCapturing = false;
        }
    }

    private function isExcluded(Throwable $exception): bool
    {
        foreach ($this->excludedExceptions as $excludedClass) {
            if (is_string($excludedClass) && $excludedClass !== '' && is_a($exception, $excludedClass)) {
                return true;
            }
        }

        return false;
    }

    private function resolveCurrentRequest(): ?Request
    {
        try {
            if (! function_exists('app')) {
                return null;
            }

            $app = app();
            if ($app->runningInConsole() || ! $app->bound('request')) {
                return null;
            }

            $request = $app->make('request');

            return $request instanceof Request ? $request : null;
        } catch (Throwable) {
            return null;
        }
    }
}
