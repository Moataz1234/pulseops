<?php

namespace App\Services\Notifications;

interface WebhookTransportInterface
{
    /**
     * Resolve all A and AAAA IP addresses for the given hostname.
     *
     * @return list<string>
     */
    public function resolveDns(string $host): array;

    /**
     * Execute an HTTPS POST request pinned to a validated public IP.
     *
     * @param  array<string, string>  $headers
     */
    public function post(
        string $url,
        string $pinnedIp,
        string $jsonBody,
        array $headers,
        int $timeoutSeconds = 10
    ): WebhookDeliveryResult;
}
