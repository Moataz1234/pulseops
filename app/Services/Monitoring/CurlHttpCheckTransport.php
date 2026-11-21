<?php

namespace App\Services\Monitoring;

use Carbon\Carbon;
use DateTimeInterface;
use Throwable;

class CurlHttpCheckTransport implements HttpCheckTransportInterface
{
    /**
     * Maximum response body bytes before aborting stream to prevent memory exhaustion.
     */
    protected const MAX_RESPONSE_BYTES = 16384; // 16 KB

    /**
     * Resolve all IPv4 and IPv6 addresses for a given hostname.
     *
     * @return list<string>
     */
    public function resolveDns(string $host): array
    {
        $ips = [];

        // 1. Try dns_get_record for A and AAAA records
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

        // 2. Fallback to gethostbynamel if no records retrieved (especially on local/Windows DNS)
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
     * Execute an HTTP or HTTPS request pinned to a specific pre-validated IP.
     */
    public function execute(
        string $url,
        string $method,
        int $port,
        string $pinnedIp,
        int $timeoutSeconds
    ): MonitorExecutionResult {
        $ch = curl_init();

        $parts = parse_url($url);
        $host = $parts['host'] ?? '';

        // Format resolve string: host:port:ip (IPv6 enclosed in square brackets for cURL)
        $cleanIp = trim($pinnedIp, '[]');
        $formattedIp = filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? "[{$cleanIp}]"
            : $cleanIp;

        $resolveEntry = "{$host}:{$port}:{$formattedIp}";

        $receivedBytes = 0;
        $maxBytes = self::MAX_RESPONSE_BYTES;
        $bodyTruncated = false;

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RESOLVE => [$resolveEntry],
            CURLOPT_FOLLOWLOCATION => false, // STRICT: Never follow redirects automatically
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
            CURLOPT_PROXY => '', // Disable any environment proxies
            CURLOPT_NOPROXY => '*',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CERTINFO => true,
            CURLOPT_USERAGENT => 'PulseOps-Uptime-Monitor/1.0',
            CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$receivedBytes, &$bodyTruncated, $maxBytes) {
                $len = strlen($data);
                $receivedBytes += $len;
                if ($receivedBytes > $maxBytes) {
                    $bodyTruncated = true;
                    return 0; // Abort download once max size reached
                }
                return $len;
            },
        ];

        if (strtoupper($method) === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } else {
            $options[CURLOPT_HTTPGET] = true;
        }

        curl_setopt_array($ch, $options);

        $startTime = hrtime(true);
        $output = curl_exec($ch);
        $elapsedMs = (int) round((hrtime(true) - $startTime) / 1_000_000);

        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $errorMsg = curl_error($ch);

        $sslExpiresAt = null;
        if (str_starts_with(strtolower($url), 'https://')) {
            $sslExpiresAt = $this->extractSslExpiry($ch);
        }

        curl_close($ch);

        // Handle cURL errors
        if ($errno !== 0) {
            // If aborted deliberately due to body size limit, but we got an HTTP status
            if ($errno === CURLE_WRITE_ERROR && $bodyTruncated && $statusCode > 0) {
                // Body exceeded limit, but we have status code
                return $this->evaluateStatusCode($statusCode, $elapsedMs, $sslExpiresAt);
            }

            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                return MonitorExecutionResult::failure(
                    null,
                    $elapsedMs,
                    "Connection timed out after {$timeoutSeconds}s."
                );
            }

            if ($errno === CURLE_COULDNT_CONNECT) {
                return MonitorExecutionResult::failure(
                    null,
                    $elapsedMs,
                    "Failed to connect to host (connection refused or unreachable)."
                );
            }

            if ($errno === CURLE_SSL_CONNECT_ERROR || $errno === CURLE_PEER_FAILED_VERIFICATION) {
                return MonitorExecutionResult::failure(
                    null,
                    $elapsedMs,
                    "SSL certificate verification failed: {$errorMsg}"
                );
            }

            return MonitorExecutionResult::failure(
                null,
                $elapsedMs,
                "cURL check failed ({$errno}): {$errorMsg}"
            );
        }

        return $this->evaluateStatusCode($statusCode, $elapsedMs, $sslExpiresAt);
    }

    /**
     * Evaluate HTTP status code for health.
     */
    protected function evaluateStatusCode(
        int $statusCode,
        int $elapsedMs,
        ?DateTimeInterface $sslExpiresAt
    ): MonitorExecutionResult {
        // Status codes 200..399 are considered healthy/up
        if ($statusCode >= 200 && $statusCode < 400) {
            return MonitorExecutionResult::success($statusCode, $elapsedMs, $sslExpiresAt);
        }

        return MonitorExecutionResult::failure(
            $statusCode,
            $elapsedMs,
            "HTTP status code {$statusCode}"
        );
    }

    /**
     * Extract SSL certificate expiration date from cURL handle.
     */
    protected function extractSslExpiry($ch): ?DateTimeInterface
    {
        try {
            $certInfo = curl_getinfo($ch, CURLINFO_CERTINFO);
            if (is_array($certInfo) && ! empty($certInfo)) {
                $primaryCert = $certInfo[0];
                if (isset($primaryCert['Expire date'])) {
                    return Carbon::parse($primaryCert['Expire date']);
                }
            }
        } catch (Throwable) {
            // Ignore SSL extraction errors
        }

        return null;
    }
}
