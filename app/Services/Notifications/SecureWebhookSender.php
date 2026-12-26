<?php

namespace App\Services\Notifications;

use App\Services\Monitoring\SsrfProtectionService;
use InvalidArgumentException;
use Throwable;

class SecureWebhookSender
{
    protected WebhookTransportInterface $transport;

    public function __construct(
        protected WebhookUrlValidator $urlValidator,
        protected SsrfProtectionService $ssrf,
        protected WebhookSignatureService $signer,
        ?WebhookTransportInterface $transport = null
    ) {
        $this->transport = $transport ?? new CurlWebhookTransport();
    }

    /**
     * Validate destination, resolve and pin IP, sign payload, and deliver webhook.
     *
     * @param  array<string, mixed>  $payload
     */
    public function send(
        string $webhookUrl,
        string $secret,
        string $deliveryId,
        string $eventId,
        array $payload,
        int $timeoutSeconds = 10
    ): WebhookDeliveryResult {
        try {
            $normalizedUrl = $this->urlValidator->validateAndNormalize($webhookUrl);
        } catch (InvalidArgumentException $e) {
            return WebhookDeliveryResult::failure(false, null, $e->getMessage());
        }

        $parts = parse_url($normalizedUrl);
        $host = strtolower($parts['host'] ?? '');
        $cleanHost = trim($host, '[]');

        if (filter_var($cleanHost, FILTER_VALIDATE_IP)) {
            if (! $this->ssrf->isPublicIp($cleanHost)) {
                return WebhookDeliveryResult::failure(false, null, 'SSRF Protection: Destination IP is prohibited.');
            }
            $pinnedIp = $cleanHost;
        } else {
            $candidateIps = $this->transport->resolveDns($host);
            if (empty($candidateIps)) {
                return WebhookDeliveryResult::failure(true, null, "DNS resolution failed for webhook host [{$host}].");
            }

            foreach ($candidateIps as $ip) {
                if (! $this->ssrf->isPublicIp($ip)) {
                    return WebhookDeliveryResult::failure(false, null, 'SSRF Protection: Webhook host resolved to a prohibited IP.');
                }
            }

            $pinnedIp = $candidateIps[0];
        }

        try {
            $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (Throwable) {
            return WebhookDeliveryResult::failure(false, null, 'Failed to encode webhook payload.');
        }

        $timestamp = now()->timestamp;
        $signature = $this->signer->sign($secret, $timestamp, $jsonBody);

        $headers = [
            'Content-Type' => 'application/json',
            'X-PulseOps-Delivery-Id' => $deliveryId,
            'X-PulseOps-Event-Id' => $eventId,
            'X-PulseOps-Timestamp' => (string) $timestamp,
            'X-PulseOps-Signature' => $signature,
        ];

        return $this->transport->post($normalizedUrl, $pinnedIp, $jsonBody, $headers, $timeoutSeconds);
    }
}
