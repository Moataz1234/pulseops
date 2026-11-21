<?php

namespace App\Services\Monitoring;

use DateTimeInterface;

class MonitorExecutionResult
{
    public function __construct(
        public readonly bool $isUp,
        public readonly ?int $statusCode = null,
        public readonly ?int $responseTimeMs = null,
        public readonly ?string $errorMessage = null,
        public readonly ?DateTimeInterface $sslExpiresAt = null,
    ) {
    }

    public static function success(int $statusCode, int $responseTimeMs, ?DateTimeInterface $sslExpiresAt = null): self
    {
        return new self(
            isUp: true,
            statusCode: $statusCode,
            responseTimeMs: $responseTimeMs,
            errorMessage: null,
            sslExpiresAt: $sslExpiresAt,
        );
    }

    public static function failure(?int $statusCode, ?int $responseTimeMs, string $errorMessage): self
    {
        return new self(
            isUp: false,
            statusCode: $statusCode,
            responseTimeMs: $responseTimeMs,
            errorMessage: $errorMessage,
            sslExpiresAt: null,
        );
    }
}
