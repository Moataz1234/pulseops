<?php

namespace App\Services\Notifications;

class WebhookSignatureService
{
    /**
     * Compute HMAC-SHA256 signature over "<timestamp>.<exact_json_body>".
     */
    public function sign(string $secret, int $timestamp, string $jsonBody): string
    {
        $signedPayload = "{$timestamp}.{$jsonBody}";

        return 'sha256=' . hash_hmac('sha256', $signedPayload, $secret);
    }

    /**
     * Constant-time verification helper.
     */
    public function verify(string $secret, int $timestamp, string $jsonBody, string $signatureHeader): bool
    {
        $expected = $this->sign($secret, $timestamp, $jsonBody);

        return hash_equals($expected, $signatureHeader);
    }
}
