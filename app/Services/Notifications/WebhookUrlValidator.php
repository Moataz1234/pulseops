<?php

namespace App\Services\Notifications;

use App\Services\Monitoring\SsrfProtectionService;
use InvalidArgumentException;

class WebhookUrlValidator
{
    /**
     * Unsafe hostnames / suffixes.
     *
     * @var list<string>
     */
    protected const UNSAFE_HOST_SUFFIXES = [
        '.localhost',
        '.local',
        '.internal',
        '.lan',
        '.home.arpa',
        '.test',
        '.invalid',
        '.example',
    ];

    public function __construct(
        protected SsrfProtectionService $ssrf
    ) {
    }

    /**
     * Validate and normalize a webhook URL (strictly HTTPS on port 443).
     *
     * @throws InvalidArgumentException
     */
    public function validateAndNormalize(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Webhook URL cannot be empty.');
        }

        if (strlen($trimmed) > 2048) {
            throw new InvalidArgumentException('Webhook URL exceeds maximum length of 2048 characters.');
        }

        $parts = parse_url($trimmed);
        if ($parts === false || ! is_array($parts)) {
            throw new InvalidArgumentException('Malformed webhook URL format.');
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'https') {
            throw new InvalidArgumentException('Webhook destinations must use HTTPS.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Embedded URL credentials are not permitted.');
        }

        if (isset($parts['fragment'])) {
            throw new InvalidArgumentException('URL fragments are not permitted in webhook endpoints.');
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new InvalidArgumentException('Non-standard destination port is rejected. Only port 443 (HTTPS) is supported for webhooks.');
        }

        $host = strtolower($parts['host'] ?? '');
        if ($host === '') {
            throw new InvalidArgumentException('Webhook URL must contain a valid host.');
        }

        $this->validateHost($host);

        $path = $parts['path'] ?? '/';
        if (! str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return "https://{$host}{$path}{$query}";
    }

    /**
     * Validate host against unsafe suffixes and private/reserved IPs.
     *
     * @throws InvalidArgumentException
     */
    protected function validateHost(string $host): void
    {
        if ($host === 'localhost') {
            throw new InvalidArgumentException('Localhost webhook destinations are not permitted.');
        }

        foreach (self::UNSAFE_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw new InvalidArgumentException("Webhook host [{$host}] is unsafe and cannot be used.");
            }
        }

        $cleanIp = trim($host, '[]');
        if (filter_var($cleanIp, FILTER_VALIDATE_IP) && ! $this->ssrf->isPublicIp($cleanIp)) {
            throw new InvalidArgumentException("Private or reserved IP address [{$cleanIp}] cannot be used for webhooks.");
        }
    }
}
