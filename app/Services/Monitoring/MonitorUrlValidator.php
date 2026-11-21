<?php

namespace App\Services\Monitoring;

use InvalidArgumentException;

class MonitorUrlValidator
{
    /**
     * Allowed public HTTP ports for MVP.
     *
     * @var list<int>
     */
    protected const ALLOWED_PORTS = [80, 443];

    /**
     * Unsafe hostnames / suffixes.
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

    /**
     * Validate and normalize a monitor URL.
     *
     * @param  string  $rawUrl
     * @return string Normalized URL
     *
     * @throws InvalidArgumentException
     */
    public function validateAndNormalize(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);

        if (strlen($trimmed) === 0) {
            throw new InvalidArgumentException('URL cannot be empty.');
        }

        if (strlen($trimmed) > 2048) {
            throw new InvalidArgumentException('URL exceeds maximum length of 2048 characters.');
        }

        $parts = parse_url($trimmed);
        if ($parts === false || ! is_array($parts)) {
            throw new InvalidArgumentException('Malformed URL format.');
        }

        // 1. Scheme Validation
        $scheme = strtolower($parts['scheme'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only HTTP and HTTPS protocols are supported.');
        }

        // 2. Reject credentials in URL
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Embedded URL credentials are not permitted.');
        }

        // 3. Reject URL fragments
        if (isset($parts['fragment'])) {
            throw new InvalidArgumentException('URL fragments are not permitted in monitor endpoints.');
        }

        // 4. Host Validation
        $host = strtolower($parts['host'] ?? '');
        if (empty($host)) {
            throw new InvalidArgumentException('URL must contain a valid host.');
        }

        $this->validateHost($host);

        // 5. Port Validation
        if (isset($parts['port'])) {
            $port = (int) $parts['port'];
            if (! in_array($port, self::ALLOWED_PORTS, true)) {
                throw new InvalidArgumentException("Non-standard destination port [{$port}] is rejected. Only ports 80 and 443 are supported for public monitors.");
            }
        }

        // 6. Normalize and assemble URL
        $normalizedHost = $host;
        $portString = '';
        if (isset($parts['port'])) {
            $port = (int) $parts['port'];
            // Omit default ports from normalized string
            if (($scheme === 'http' && $port !== 80) || ($scheme === 'https' && $port !== 443)) {
                $portString = ':' . $port;
            }
        }

        $path = $parts['path'] ?? '/';
        if (! str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return "{$scheme}://{$normalizedHost}{$portString}{$path}{$query}";
    }

    /**
     * Validate host against private, loopback, reserved IP ranges and unsafe hostnames.
     *
     * @throws InvalidArgumentException
     */
    protected function validateHost(string $host): void
    {
        // Check for unsafe hostnames or suffixes
        if ($host === 'localhost') {
            throw new InvalidArgumentException('Localhost addresses are not permitted.');
        }

        foreach (self::UNSAFE_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new InvalidArgumentException("Host [{$host}] is unsafe and cannot be monitored.");
            }
        }

        // Check if host is an IP address
        // Handle IPv6 enclosed in brackets
        $cleanIp = trim($host, '[]');
        if (filter_var($cleanIp, FILTER_VALIDATE_IP)) {
            // Check private and reserved ranges
            if (! filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new InvalidArgumentException("Private or reserved IP address [{$cleanIp}] cannot be monitored.");
            }

            // Explicit loopback and link-local checks
            if (str_starts_with($cleanIp, '127.') || $cleanIp === '0.0.0.0' || str_starts_with($cleanIp, '169.254.') || $cleanIp === '::1' || $cleanIp === '::') {
                throw new InvalidArgumentException("Loopback or unspecified IP address [{$cleanIp}] cannot be monitored.");
            }
        }
    }
}
