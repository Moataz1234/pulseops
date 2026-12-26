<?php

namespace App\Services\Notifications;

class WebhookDeliveryResult
{
    public function __construct(
        public readonly bool $delivered,
        public readonly bool $retryable,
        public readonly ?int $statusCode = null,
        public readonly ?string $errorMessage = null,
    ) {
    }

    public static function success(int $statusCode): self
    {
        return new self(
            delivered: true,
            retryable: false,
            statusCode: $statusCode,
            errorMessage: null,
        );
    }

    public static function failure(bool $retryable, ?int $statusCode, string $errorMessage): self
    {
        return new self(
            delivered: false,
            retryable: $retryable,
            statusCode: $statusCode,
            errorMessage: $errorMessage,
        );
    }
}
