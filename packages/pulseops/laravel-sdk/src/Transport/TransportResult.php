<?php

namespace PulseOps\LaravelSdk\Transport;

final class TransportResult
{
    public function __construct(
        public readonly bool $accepted,
        public readonly ?string $eventId = null,
        public readonly ?int $statusCode = null,
        public readonly ?int $retryAfterSeconds = null,
        public readonly ?string $reason = null,
    ) {
    }

    public static function accepted(string $eventId): self
    {
        return new self(
            accepted: true,
            eventId: $eventId,
            statusCode: 202,
            retryAfterSeconds: null,
            reason: null,
        );
    }

    public static function rejected(?int $statusCode, string $reason, ?int $retryAfterSeconds = null): self
    {
        return new self(
            accepted: false,
            eventId: null,
            statusCode: $statusCode,
            retryAfterSeconds: $retryAfterSeconds,
            reason: $reason,
        );
    }
}
