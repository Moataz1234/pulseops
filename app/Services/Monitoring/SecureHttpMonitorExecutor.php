<?php

namespace App\Services\Monitoring;

use InvalidArgumentException;
use Throwable;

class SecureHttpMonitorExecutor
{
    /**
     * Prohibited host suffixes.
     *
     * @var list<string>
     */
    protected const UNSAFE_HOST_SUFFIXES = [
        'localhost',
        '.localhost',
        '.local',
        '.internal',
        '.lan',
        '.home.arpa',
        '.test',
        '.invalid',
        '.example',
    ];

    protected HttpCheckTransportInterface $transport;

    public function __construct(
        protected SsrfProtectionService $ssrf,
        ?HttpCheckTransportInterface $transport = null
    ) {
        $this->transport = $transport ?? new CurlHttpCheckTransport();
    }

    /**
     * Execute a secure, pinned HTTP/HTTPS uptime check.
     */
    public function execute(string $url, string $method = 'GET', int $timeoutSeconds = 10): MonitorExecutionResult
    {
        try {
            $parsed = parse_url(trim($url));
            if ($parsed === false || ! is_array($parsed)) {
                return MonitorExecutionResult::failure(null, null, 'Malformed URL.');
            }

            // 1. Validate Scheme
            $scheme = strtolower($parsed['scheme'] ?? '');
            if (! in_array($scheme, ['http', 'https'], true)) {
                return MonitorExecutionResult::failure(null, null, "Unsupported protocol [{$scheme}]. Only HTTP and HTTPS are permitted.");
            }

            // 2. Reject credentials
            if (isset($parsed['user']) || isset($parsed['pass'])) {
                return MonitorExecutionResult::failure(null, null, 'Embedded credentials in URL are prohibited.');
            }

            // 3. Validate Port (Only standard public 80 and 443 permitted)
            $defaultPort = $scheme === 'https' ? 443 : 80;
            $port = isset($parsed['port']) ? (int) $parsed['port'] : $defaultPort;

            if (! in_array($port, [80, 443], true)) {
                return MonitorExecutionResult::failure(null, null, "Non-standard port [{$port}] is prohibited. Only ports 80 and 443 are supported.");
            }

            // 4. Validate Method
            $normalizedMethod = strtoupper($method);
            if (! in_array($normalizedMethod, ['GET', 'HEAD'], true)) {
                return MonitorExecutionResult::failure(null, null, "Unsupported HTTP method [{$normalizedMethod}]. Only GET and HEAD are permitted.");
            }

            // 5. Host Validation & DNS Resolution with Strict Pinning
            $host = strtolower($parsed['host'] ?? '');
            if (empty($host)) {
                return MonitorExecutionResult::failure(null, null, 'URL must contain a valid host.');
            }

            // Check for unsafe host suffixes
            if ($host === 'localhost') {
                return MonitorExecutionResult::failure(null, null, 'SSRF Protection: Localhost destinations are prohibited.');
            }

            foreach (self::UNSAFE_HOST_SUFFIXES as $suffix) {
                if (str_ends_with($host, $suffix)) {
                    return MonitorExecutionResult::failure(null, null, "SSRF Protection: Destination host [{$host}] is unsafe.");
                }
            }

            $cleanHost = trim($host, '[]');
            $pinnedIp = null;

            if (filter_var($cleanHost, FILTER_VALIDATE_IP)) {
                // Host is already an IP address
                if (! $this->ssrf->isPublicIp($cleanHost)) {
                    return MonitorExecutionResult::failure(null, null, "SSRF Protection: Destination IP [{$cleanHost}] is prohibited.");
                }
                $pinnedIp = $cleanHost;
            } else {
                // Host is a domain name — resolve DNS and validate all candidate records
                $candidateIps = $this->transport->resolveDns($host);

                if (empty($candidateIps)) {
                    return MonitorExecutionResult::failure(null, null, "DNS resolution failed: no A or AAAA records found for [{$host}].");
                }

                // Protect against multi-record DNS rebinding: ALL candidate IPs must be public
                foreach ($candidateIps as $ip) {
                    if (! $this->ssrf->isPublicIp($ip)) {
                        return MonitorExecutionResult::failure(
                            null,
                            null,
                            "SSRF Protection: Host [{$host}] resolved to prohibited IP [{$ip}]."
                        );
                    }
                }

                $pinnedIp = $candidateIps[0];
            }

            // Enforce bounded timeout (1 to 60 seconds)
            $boundedTimeout = max(1, min(60, $timeoutSeconds));

            // Execute request pinned to the validated IP (prevents DNS rebinding and internal redirects)
            return $this->transport->execute(
                $url,
                $normalizedMethod,
                $port,
                $pinnedIp,
                $boundedTimeout
            );
        } catch (Throwable $e) {
            return MonitorExecutionResult::failure(null, null, "Execution error: {$e->getMessage()}");
        }
    }
}
