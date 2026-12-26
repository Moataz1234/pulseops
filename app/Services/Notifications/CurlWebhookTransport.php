<?php

namespace App\Services\Notifications;

class CurlWebhookTransport implements WebhookTransportInterface
{
    /**
     * Cap response body reading at 16 KB to prevent memory exhaustion.
     */
    protected const MAX_RESPONSE_BYTES = 16384;

    /**
     * Resolve all IPv4 and IPv6 addresses for a given hostname.
     *
     * @return list<string>
     */
    public function resolveDns(string $host): array
    {
        $ips = [];

        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip']) && is_string($record['ip'])) {
                    $ips[] = $record['ip'];
                }
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if (empty($ips)) {
            $hosts = @gethostbynamel($host);
            if (is_array($hosts)) {
                foreach ($hosts as $ip) {
                    if (is_string($ip)) {
                        $ips[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * Execute an HTTPS POST request pinned to a pre-validated public IP.
     *
     * @param  array<string, string>  $headers
     */
    public function post(
        string $url,
        string $pinnedIp,
        string $jsonBody,
        array $headers,
        int $timeoutSeconds = 10
    ): WebhookDeliveryResult {
        $ch = curl_init();

        $parts = parse_url($url);
        $host = $parts['host'] ?? '';

        $cleanIp = trim($pinnedIp, '[]');
        $formattedIp = filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? "[{$cleanIp}]"
            : $cleanIp;

        $resolveEntry = "{$host}:443:{$formattedIp}";

        $formattedHeaders = [];
        foreach ($headers as $name => $value) {
            $formattedHeaders[] = "{$name}: {$value}";
        }

        $receivedBytes = 0;
        $maxBytes = self::MAX_RESPONSE_BYTES;
        $bodyTruncated = false;

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_HTTPHEADER => $formattedHeaders,
            CURLOPT_RESOLVE => [$resolveEntry],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => max(1, min(15, $timeoutSeconds)),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'PulseOps-Webhook/1.0',
            CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$receivedBytes, &$bodyTruncated, $maxBytes) {
                $len = strlen($data);
                $receivedBytes += $len;
                if ($receivedBytes > $maxBytes) {
                    $bodyTruncated = true;
                    return 0;
                }
                return $len;
            },
        ]);

        curl_exec($ch);

        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $errorMsg = curl_error($ch);

        curl_close($ch);

        if ($errno !== 0) {
            if ($errno === CURLE_WRITE_ERROR && $bodyTruncated && $statusCode > 0) {
                return $this->evaluateStatusCode($statusCode);
            }

            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                return WebhookDeliveryResult::failure(true, null, 'Webhook request timed out.');
            }

            if ($errno === CURLE_COULDNT_CONNECT) {
                return WebhookDeliveryResult::failure(true, null, 'Failed to connect to webhook endpoint.');
            }

            if ($errno === CURLE_SSL_CONNECT_ERROR || $errno === CURLE_PEER_FAILED_VERIFICATION) {
                return WebhookDeliveryResult::failure(false, null, 'Webhook TLS verification failed.');
            }

            return WebhookDeliveryResult::failure(true, null, "Webhook transport error ({$errno}): {$errorMsg}");
        }

        return $this->evaluateStatusCode($statusCode);
    }

    /**
     * Evaluate HTTP status code: only 2xx is delivered; 408/429/5xx are retryable; 3xx/4xx are permanent.
     */
    protected function evaluateStatusCode(int $statusCode): WebhookDeliveryResult
    {
        if ($statusCode >= 200 && $statusCode < 300) {
            return WebhookDeliveryResult::success($statusCode);
        }

        if ($statusCode >= 300 && $statusCode < 400) {
            return WebhookDeliveryResult::failure(false, $statusCode, "Webhook redirect (HTTP {$statusCode}) rejected.");
        }

        if ($statusCode === 408 || $statusCode === 429 || $statusCode >= 500) {
            return WebhookDeliveryResult::failure(true, $statusCode, "Webhook returned HTTP {$statusCode}.");
        }

        return WebhookDeliveryResult::failure(false, $statusCode, "Webhook rejected request with HTTP {$statusCode}.");
    }
}
