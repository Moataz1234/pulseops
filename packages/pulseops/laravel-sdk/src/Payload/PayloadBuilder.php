<?php

namespace PulseOps\LaravelSdk\Payload;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Throwable;

class PayloadBuilder
{
    public const MAX_PAYLOAD_BYTES = 245760; // 240 KiB (server limit is 256 KiB)
    public const MAX_CLASS_LENGTH = 255;
    public const MAX_MESSAGE_LENGTH = 5000;
    public const MAX_FILE_LENGTH = 500;
    public const MAX_ENVIRONMENT_LENGTH = 50;
    public const MAX_LINE_NUMBER = 1000000;
    public const MAX_SERVER_FRAMES = 200;

    private const EMPTY_MESSAGE_FALLBACK = 'Exception thrown with empty message';

    /**
     * Strictly allowlisted safe HTTP headers (lowercased).
     *
     * @var list<string>
     */
    private const SAFE_HEADERS = [
        'accept',
        'content-type',
        'x-request-id',
        'x-correlation-id',
    ];

    private int $maxStackFrames;

    public function __construct(
        private readonly ClientScrubber $scrubber,
        private readonly string $environment = 'production',
        int $maxStackFrames = 50,
        private readonly bool $sendDefaultPii = false,
        private readonly ?string $basePath = null,
    ) {
        $this->maxStackFrames = max(1, min(self::MAX_SERVER_FRAMES, $maxStackFrames));
    }

    /**
     * Build a contract-compliant, scrubbed payload within the 240 KiB encoded UTF-8 byte limit.
     *
     * Returns null if a valid bounded payload cannot be produced.
     *
     * @param  array<mixed>  $context
     * @return array<string, mixed>|null
     */
    public function build(Throwable $exception, array $context = [], ?Request $request = null): ?array
    {
        $rawMessage = $this->scrubber->scrubMessage($exception->getMessage(), self::MAX_MESSAGE_LENGTH);
        $message = trim($rawMessage) === '' ? self::EMPTY_MESSAGE_FALLBACK : $rawMessage;

        $file = $this->normalizePath($exception->getFile());
        $line = max(0, min(self::MAX_LINE_NUMBER, (int) $exception->getLine()));
        $env = $this->scrubber->truncateUtf8(
            $this->scrubber->ensureValidUtf8(trim($this->environment) !== '' ? trim($this->environment) : 'production'),
            self::MAX_ENVIRONMENT_LENGTH
        );

        $payload = [
            'exception' => [
                'class' => $this->scrubber->truncateUtf8(
                    $this->scrubber->ensureValidUtf8($exception::class),
                    self::MAX_CLASS_LENGTH
                ),
                'message' => $message,
                'file' => $file,
                'line' => $line,
                'stack_trace' => $this->extractSafeStackTrace($exception),
            ],
            'environment' => $env,
            'occurred_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
        ];

        $requestData = $this->buildRequestContext($request, $context);
        if (! empty($requestData)) {
            $payload['request'] = $requestData;
        }

        if ($this->sendDefaultPii && $request !== null) {
            $userContext = $this->buildUserContext($request);
            if ($userContext !== null) {
                $payload['user'] = $userContext;
            }
        }

        return $this->enforceSizeLimit($payload);
    }

    /**
     * Extract stack trace frames containing ONLY safe structural fields.
     * Frame arguments and object references are never read or serialized.
     *
     * @return list<array<string, int|string|null>>
     */
    private function extractSafeStackTrace(Throwable $exception): array
    {
        $frames = [];

        try {
            $trace = $exception->getTrace();
        } catch (Throwable) {
            return [];
        }

        $count = 0;
        foreach ($trace as $frame) {
            if ($count >= $this->maxStackFrames) {
                break;
            }

            if (! is_array($frame)) {
                continue;
            }

            $entry = [];

            if (isset($frame['file']) && is_string($frame['file'])) {
                $entry['file'] = $this->normalizePath($frame['file']);
            }

            if (isset($frame['line']) && is_numeric($frame['line'])) {
                $entry['line'] = max(0, min(self::MAX_LINE_NUMBER, (int) $frame['line']));
            }

            if (isset($frame['class']) && is_string($frame['class'])) {
                $entry['class'] = $this->scrubber->truncateUtf8(
                    $this->scrubber->ensureValidUtf8($frame['class']),
                    255
                );
            }

            if (isset($frame['type']) && is_string($frame['type']) && in_array($frame['type'], ['->', '::'], true)) {
                $entry['type'] = $frame['type'];
            }

            if (isset($frame['function']) && is_string($frame['function'])) {
                $entry['function'] = $this->scrubber->truncateUtf8(
                    $this->scrubber->ensureValidUtf8($frame['function']),
                    255
                );
            }

            if (! empty($entry)) {
                $frames[] = $entry;
                $count++;
            }
        }

        return $frames;
    }

    /**
     * Build allowlisted HTTP request context and optional scrubbed manual context.
     *
     * @param  array<mixed>  $context
     * @return array<string, mixed>
     */
    private function buildRequestContext(?Request $request, array $context): array
    {
        $data = [];

        if ($request !== null) {
            try {
                $data['method'] = $this->scrubber->truncateUtf8(
                    strtoupper($this->scrubber->ensureValidUtf8($request->getMethod())),
                    16
                );

                $sanitizedUrl = $this->sanitizeUrl($request);
                if ($sanitizedUrl !== null) {
                    $data['url'] = $sanitizedUrl;
                }

                $safeHeaders = [];
                foreach (self::SAFE_HEADERS as $headerName) {
                    $headerValue = $request->headers->get($headerName);
                    if (is_string($headerValue) && trim($headerValue) !== '') {
                        $safeHeaders[$headerName] = $this->scrubber->scrubFreeText($headerValue, 256);
                    }
                }

                if (! empty($safeHeaders)) {
                    $data['headers'] = $safeHeaders;
                }

                if ($this->sendDefaultPii) {
                    $ip = $request->ip();
                    if (is_string($ip) && $ip !== '') {
                        $data['ip'] = $this->scrubber->truncateUtf8($ip, 64);
                    }

                    $ua = $request->userAgent();
                    if (is_string($ua) && $ua !== '') {
                        $data['user_agent'] = $this->scrubber->scrubFreeText($ua, 256);
                    }
                }
            } catch (Throwable) {
                // Ignore request extraction errors and keep remaining context
            }
        }

        if (! empty($context)) {
            $scrubbedContext = $this->scrubber->scrubArray($context);
            if (! empty($scrubbedContext)) {
                $data['context'] = $scrubbedContext;
            }
        }

        return $data;
    }

    /**
     * Build minimal user context only when send_default_pii is explicitly enabled.
     *
     * @return array<string, string>|null
     */
    private function buildUserContext(Request $request): ?array
    {
        try {
            $user = $request->user();
            if ($user === null || ! method_exists($user, 'getAuthIdentifier')) {
                return null;
            }

            $id = $user->getAuthIdentifier();
            if ($id === null || (! is_string($id) && ! is_int($id))) {
                return null;
            }

            return [
                'id' => $this->scrubber->truncateUtf8((string) $id, 128),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Construct sanitized URL containing only scheme, host, optional port, and path
     * (strips credentials, query string, and fragment).
     */
    private function sanitizeUrl(Request $request): ?string
    {
        $scheme = strtolower((string) $request->getScheme());
        $host = strtolower((string) $request->getHost());
        if ($scheme === '' || $host === '') {
            return null;
        }

        $port = (int) $request->getPort();
        $portPart = '';
        if ($port > 0 && ! (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
            $portPart = ':' . $port;
        }

        $path = '/' . ltrim($request->path(), '/');
        $cleanPath = $this->scrubber->scrubFreeText($path, 512);

        return $this->scrubber->truncateUtf8("{$scheme}://{$host}{$portPart}{$cleanPath}", 1024);
    }

    /**
     * Normalize absolute deployment file paths relative to base path when available.
     */
    private function normalizePath(string $path): string
    {
        $path = $this->scrubber->ensureValidUtf8($path);

        if ($this->basePath !== null && $this->basePath !== '') {
            $normalizedBase = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/';
            $normalizedPath = str_replace('\\', '/', $path);

            if (str_starts_with($normalizedPath, $normalizedBase)) {
                $path = substr($normalizedPath, strlen($normalizedBase));
            }
        }

        return $this->scrubber->truncateUtf8($path, self::MAX_FILE_LENGTH);
    }

    /**
     * Progressively shrink payload until UTF-8 JSON byte length <= 240 KiB.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function enforceSizeLimit(array $payload): ?array
    {
        if ($this->encodedByteLength($payload) <= self::MAX_PAYLOAD_BYTES) {
            return $payload;
        }

        // Step 1: Drop optional manual context
        if (isset($payload['request']['context'])) {
            unset($payload['request']['context']);
            if (empty($payload['request'])) {
                unset($payload['request']);
            }
            if ($this->encodedByteLength($payload) <= self::MAX_PAYLOAD_BYTES) {
                return $payload;
            }
        }

        // Step 2: Drop optional request and user metadata
        unset($payload['request'], $payload['user']);
        if ($this->encodedByteLength($payload) <= self::MAX_PAYLOAD_BYTES) {
            return $payload;
        }

        // Step 3: Progressively halve stack trace frames down to empty
        while (! empty($payload['exception']['stack_trace'])) {
            $current = count($payload['exception']['stack_trace']);
            $nextCount = $current <= 1 ? 0 : intdiv($current, 2);
            $payload['exception']['stack_trace'] = array_slice($payload['exception']['stack_trace'], 0, $nextCount);

            if ($this->encodedByteLength($payload) <= self::MAX_PAYLOAD_BYTES) {
                return $payload;
            }
        }

        // Step 4: Truncate exception message and drop optional file path
        $payload['exception']['message'] = $this->scrubber->truncateUtf8(
            (string) $payload['exception']['message'],
            1000
        );
        if ($this->encodedByteLength($payload) <= self::MAX_PAYLOAD_BYTES) {
            return $payload;
        }

        unset($payload['exception']['file']);
        $payload['exception']['message'] = $this->scrubber->truncateUtf8(
            (string) $payload['exception']['message'],
            255
        );

        $finalSize = $this->encodedByteLength($payload);

        return ($finalSize !== null && $finalSize <= self::MAX_PAYLOAD_BYTES) ? $payload : null;
    }

    /**
     * Measure actual encoded UTF-8 JSON byte length.
     *
     * @param  array<string, mixed>  $payload
     */
    private function encodedByteLength(array $payload): ?int
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (! is_string($encoded)) {
            return null;
        }

        return strlen($encoded);
    }
}
