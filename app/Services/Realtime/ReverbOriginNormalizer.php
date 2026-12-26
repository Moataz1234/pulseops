<?php

namespace App\Services\Realtime;

class ReverbOriginNormalizer
{
    /**
     * Normalize REVERB_ALLOWED_ORIGINS into Reverb-compatible host patterns.
     *
     * When $rawOrigins is unset or empty, falls back to the hostname from $fallbackAppUrl
     * (or 'localhost'). When $rawOrigins is explicitly configured but every entry is
     * malformed, fails closed by returning an empty array (never unrestricted '*').
     *
     * @return list<string>
     */
    public static function normalizeList(?string $rawOrigins, ?string $fallbackAppUrl = 'http://localhost'): array
    {
        if ($rawOrigins === null || trim($rawOrigins) === '') {
            $fallbackHost = $fallbackAppUrl !== null ? self::normalizeEntry($fallbackAppUrl) : null;

            return [$fallbackHost ?? 'localhost'];
        }

        $normalized = [];

        foreach (explode(',', $rawOrigins) as $segment) {
            $host = self::normalizeEntry($segment);

            if ($host !== null) {
                $normalized[] = $host;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Normalize a single origin/host entry into the exact host format matched by
     * Reverb's `parse_url($connection->origin(), PHP_URL_HOST)` check.
     */
    public static function normalizeEntry(string $entry): ?string
    {
        $trimmed = trim($entry);

        if ($trimmed === '' || preg_match('/[\s\x00-\x1F\x7F]/', $trimmed) === 1) {
            return null;
        }

        // 1. Explicitly configured scoped wildcard host patterns (e.g. *.example.com).
        // Reject bare '*', '*.*', and single-label wildcards like '*.com'.
        if (str_contains($trimmed, '*')) {
            if (preg_match('/^\*\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/i', $trimmed) === 1) {
                return strtolower($trimmed);
            }

            return null;
        }

        // 2. HTTP/HTTPS Origin URLs (e.g. https://app.example.com:8443, http://[::1]:8000)
        if (str_contains($trimmed, '://')) {
            $parts = parse_url($trimmed);

            if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                return null;
            }

            $scheme = strtolower((string) $parts['scheme']);
            if (! in_array($scheme, ['http', 'https'], true)) {
                return null;
            }

            if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                return null;
            }

            if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
                return null;
            }

            if (isset($parts['port']) && ! self::isValidPort((int) $parts['port'])) {
                return null;
            }

            return self::normalizeHostOnly((string) $parts['host']);
        }

        // Reject non-URL entries containing path, query, fragment, or userinfo characters
        if (preg_match('#[/@?\#]#', $trimmed) === 1) {
            return null;
        }

        // 3. Bare unbracketed IPv6 address (e.g. ::1, 2001:db8::1)
        if (filter_var($trimmed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return '['.strtolower($trimmed).']';
        }

        // 4. Bracketed IPv6 with optional :port (e.g. [::1], [::1]:8000)
        if (preg_match('/^\[([^\]]+)\](?::(\d{1,5}))?$/', $trimmed, $matches) === 1) {
            $ipv6 = $matches[1];
            if (filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }

            if (isset($matches[2]) && ! self::isValidPort((int) $matches[2])) {
                return null;
            }

            return '['.strtolower($ipv6).']';
        }

        // 5. Bare IPv4 or hostname with optional single :port
        if (preg_match('/^([^:]+)(?::(\d{1,5}))?$/', $trimmed, $matches) === 1) {
            if (isset($matches[2]) && ! self::isValidPort((int) $matches[2])) {
                return null;
            }

            return self::normalizeHostOnly($matches[1]);
        }

        return null;
    }

    /**
     * Validate and normalize a host component (IPv4, bracketed IPv6, or RFC-1123 hostname).
     */
    protected static function normalizeHostOnly(string $host): ?string
    {
        $host = trim($host);

        if ($host === '') {
            return null;
        }

        // Bracketed IPv6 returned by parse_url($url, PHP_URL_HOST)
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ipv6 = substr($host, 1, -1);

            return filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
                ? '['.strtolower($ipv6).']'
                : null;
        }

        // IPv4 address
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }

        // Reject malformed all-numeric dotted strings like 999.999.999.999
        if (preg_match('/^\d+(?:\.\d+)*$/', $host) === 1) {
            return null;
        }

        // RFC-1123 hostname (e.g. localhost, pulseops.example.com)
        if (strlen($host) > 253) {
            return null;
        }

        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/i', $host) === 1) {
            return strtolower($host);
        }

        return null;
    }

    protected static function isValidPort(int $port): bool
    {
        return $port >= 1 && $port <= 65535;
    }
}
