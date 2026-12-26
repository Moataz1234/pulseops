<?php

namespace PulseOps\LaravelSdk\Transport;

use Closure;
use GuzzleHttp\Utils as GuzzleUtils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use PulseOps\LaravelSdk\Contracts\TransportInterface;
use SensitiveParameter;
use Throwable;

class HttpTransport implements TransportInterface
{
    public const INGEST_PATH = '/api/v1/ingest';
    public const MAX_COOLDOWN_SECONDS = 300;
    public const DEFAULT_COOLDOWN_SECONDS = 60;
    public const MAX_RESPONSE_BYTES = 16384;
    private const READ_CHUNK_BYTES = 4096;

    private ?string $normalizedEndpoint;
    private ?string $apiKey;
    private float $connectionTimeout;
    private float $requestTimeout;
    private int $cooldownUntilTimestamp = 0;

    /**
     * @var Closure(): int
     */
    private Closure $clock;

    /**
     * @param  (Closure(): int)|null  $clock
     */
    public function __construct(
        private readonly HttpFactory $http,
        ?string $endpoint,
        #[SensitiveParameter] ?string $apiKey,
        float $connectionTimeout = 1.0,
        float $requestTimeout = 2.0,
        bool $allowInsecureLocalHttp = false,
        ?Closure $clock = null,
    ) {
        $this->normalizedEndpoint = self::normalizeEndpoint($endpoint, $allowInsecureLocalHttp);
        $this->apiKey = is_string($apiKey) && trim($apiKey) !== '' ? trim($apiKey) : null;
        $this->connectionTimeout = max(0.1, min(5.0, $connectionTimeout));
        $this->requestTimeout = max(0.1, min(10.0, $requestTimeout));
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Prevent leaking API keys through var_dump(), dd(), or debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'normalizedEndpoint' => $this->normalizedEndpoint,
            'apiKey' => $this->apiKey !== null ? '[REDACTED]' : null,
            'connectionTimeout' => $this->connectionTimeout,
            'requestTimeout' => $this->requestTimeout,
            'cooldownUntilTimestamp' => $this->cooldownUntilTimestamp,
        ];
    }

    public function isConfigured(): bool
    {
        return $this->normalizedEndpoint !== null && $this->apiKey !== null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload): TransportResult
    {
        if (! $this->isConfigured()) {
            return TransportResult::rejected(null, 'SDK transport is not configured.');
        }

        $now = ($this->clock)();
        if ($this->cooldownUntilTimestamp > $now) {
            return TransportResult::rejected(429, 'In-memory rate limit cooldown active.');
        }

        try {
            $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (Throwable) {
            return TransportResult::rejected(null, 'Failed to encode payload as JSON.');
        }

        $sink = new BoundedResponseSink(self::MAX_RESPONSE_BYTES);
        $observedStatus = null;
        $observedRetryAfter = '';
        $headerSizeExceeded = false;
        $deadline = microtime(true) + $this->requestTimeout;

        // Attach BoundedResponseSink on the underlying Guzzle transport handler so real
        // CurlHandler / StreamHandler transfers abort during network reception via
        // CURLOPT_WRITEFUNCTION / StreamHandler sink while preserving native libcurl
        // connection and total request timeouts, and keeping Laravel Http::fake() compatible.
        $baseHandler = GuzzleUtils::chooseHandler();
        $boundedHandler = static function (RequestInterface $request, array $options) use ($baseHandler, $sink) {
            $options['sink'] = $sink;

            return $baseHandler($request, $options);
        };

        try {
            $response = $this->http
                ->setHandler($boundedHandler)
                ->connectTimeout($this->connectionTimeout)
                ->timeout($this->requestTimeout)
                ->withOptions([
                    'verify' => true,
                    'allow_redirects' => false,
                    'decode_content' => true,
                    'on_headers' => static function (ResponseInterface $psrResponse) use (
                        &$observedStatus,
                        &$observedRetryAfter,
                        &$headerSizeExceeded
                    ): void {
                        $observedStatus = $psrResponse->getStatusCode();
                        $observedRetryAfter = $psrResponse->getHeaderLine('Retry-After');

                        $contentLength = trim($psrResponse->getHeaderLine('Content-Length'));
                        if ($contentLength !== '' && ctype_digit($contentLength) && (int) $contentLength > self::MAX_RESPONSE_BYTES) {
                            $headerSizeExceeded = true;
                            throw new ResponseSizeExceededException('HTTP response Content-Length exceeded bounded reception limit.');
                        }
                    },
                ])
                ->withHeaders([
                    'X-PulseOps-Key' => (string) $this->apiKey,
                    'Accept' => 'application/json',
                    'User-Agent' => 'pulseops-laravel-sdk/0.1.0',
                ])
                ->withBody($jsonBody, 'application/json')
                ->post((string) $this->normalizedEndpoint);
        } catch (ResponseSizeExceededException) {
            $sink->close();

            return $this->handleOversizedResponse($observedStatus, $observedRetryAfter, $now);
        } catch (ConnectionException) {
            $sink->close();

            if ($headerSizeExceeded || $sink->hasExceededLimit()) {
                return $this->handleOversizedResponse($observedStatus, $observedRetryAfter, $now);
            }

            return TransportResult::rejected(null, 'Connection error or timeout.');
        } catch (Throwable) {
            $sink->close();

            if ($headerSizeExceeded || $sink->hasExceededLimit()) {
                return $this->handleOversizedResponse($observedStatus, $observedRetryAfter, $now);
            }

            return TransportResult::rejected(null, 'Unexpected transport failure.');
        }

        $psrResponse = $response->toPsrResponse();
        $bodyStream = $psrResponse->getBody();

        try {
            $status = $response->status();

            if ($status === 429) {
                $retryAfter = $this->parseRetryAfter($response->header('Retry-After'));
                $this->cooldownUntilTimestamp = $now + $retryAfter;

                return TransportResult::rejected(429, 'Rate limited by PulseOps server.', $retryAfter);
            }

            if ($status >= 300 && $status < 400) {
                return TransportResult::rejected($status, 'Redirect response rejected.');
            }

            if ($status !== 202) {
                return $this->mapNonAcceptedStatus($status);
            }

            $contentLengthHeader = trim($response->header('Content-Length'));
            if (
                $contentLengthHeader !== ''
                && ctype_digit($contentLengthHeader)
                && (int) $contentLengthHeader > self::MAX_RESPONSE_BYTES
            ) {
                return TransportResult::rejected(202, 'Response body exceeded size limit.');
            }

            try {
                $rawBody = $this->readBoundedStream($bodyStream, $deadline);
            } catch (ResponseSizeExceededException) {
                return TransportResult::rejected(202, 'Response body exceeded size limit.');
            } catch (Throwable) {
                return TransportResult::rejected(202, 'Failed to read response body safely.');
            }

            $decoded = json_decode($rawBody, true);
            if (! is_array($decoded)) {
                return TransportResult::rejected(202, 'Invalid JSON response body.');
            }

            $eventId = $decoded['event_id'] ?? null;
            $acceptedStatus = $decoded['status'] ?? null;

            if ($acceptedStatus !== 'accepted' || ! is_string($eventId) || trim($eventId) === '') {
                return TransportResult::rejected(202, 'Unexpected acceptance response schema.');
            }

            return TransportResult::accepted($eventId);
        } finally {
            try {
                $bodyStream->close();
            } catch (Throwable) {
                // Ignore stream close failures
            }
            $sink->close();
        }
    }

    /**
     * Read at most MAX_RESPONSE_BYTES from a PSR-7 stream in bounded chunks,
     * preserving total request deadline and stopping immediately upon overflow.
     */
    private function readBoundedStream(StreamInterface $stream, float $deadline): string
    {
        if ($stream->isSeekable()) {
            try {
                $stream->rewind();
            } catch (Throwable) {
                // Continue reading from current position if rewind is unsupported
            }
        }

        $buffer = '';
        $totalRead = 0;
        $maxIterations = (int) ceil((self::MAX_RESPONSE_BYTES + self::READ_CHUNK_BYTES) / self::READ_CHUNK_BYTES) + 8;

        for ($iteration = 0; $iteration < $maxIterations && ! $stream->eof(); $iteration++) {
            if (microtime(true) > $deadline) {
                throw new ConnectionException('Response stream read exceeded request timeout.');
            }

            $remainingAllowed = (self::MAX_RESPONSE_BYTES + 1) - $totalRead;
            if ($remainingAllowed <= 0) {
                throw new ResponseSizeExceededException('HTTP response body exceeded bounded reception limit.');
            }

            $chunkSize = min(self::READ_CHUNK_BYTES, $remainingAllowed);
            $chunk = $stream->read($chunkSize);

            if ($chunk === '') {
                break;
            }

            $chunkLen = strlen($chunk);
            $totalRead += $chunkLen;

            if ($totalRead > self::MAX_RESPONSE_BYTES) {
                throw new ResponseSizeExceededException('HTTP response body exceeded bounded reception limit.');
            }

            $buffer .= $chunk;
        }

        if (! $stream->eof() && $totalRead >= self::MAX_RESPONSE_BYTES) {
            $probe = $stream->read(1);
            if ($probe !== '') {
                throw new ResponseSizeExceededException('HTTP response body exceeded bounded reception limit.');
            }
        }

        return $buffer;
    }

    private function handleOversizedResponse(?int $observedStatus, string $observedRetryAfter, int $now): TransportResult
    {
        if ($observedStatus === 429) {
            $retryAfter = $this->parseRetryAfter($observedRetryAfter);
            $this->cooldownUntilTimestamp = $now + $retryAfter;

            return TransportResult::rejected(429, 'Rate limited by PulseOps server.', $retryAfter);
        }

        if ($observedStatus !== null && $observedStatus >= 300 && $observedStatus < 400) {
            return TransportResult::rejected($observedStatus, 'Redirect response rejected.');
        }

        if ($observedStatus !== null && $observedStatus !== 202) {
            return $this->mapNonAcceptedStatus($observedStatus);
        }

        return TransportResult::rejected($observedStatus ?? 202, 'Response body exceeded size limit.');
    }

    private function mapNonAcceptedStatus(int $status): TransportResult
    {
        return TransportResult::rejected($status, match ($status) {
            400 => 'Malformed JSON rejected.',
            401 => 'Authentication failed.',
            413 => 'Payload too large.',
            415 => 'Unsupported media type.',
            422 => 'Validation failed.',
            default => $status >= 500 ? 'PulseOps server error.' : 'Unexpected HTTP status.',
        });
    }

    /**
     * Validate and normalize a PulseOps base URL or full /api/v1/ingest endpoint.
     */
    public static function normalizeEndpoint(?string $rawEndpoint, bool $allowInsecureLocalHttp = false): ?string
    {
        if (! is_string($rawEndpoint)) {
            return null;
        }

        $trimmed = trim($rawEndpoint);
        if ($trimmed === '') {
            return null;
        }

        $parts = parse_url($trimmed);
        if ($parts === false || ! is_array($parts)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || isset($parts['query'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if ($host === '') {
            return null;
        }

        if ($scheme === 'http') {
            if (! $allowInsecureLocalHttp || ! self::isLoopbackHost($host)) {
                return null;
            }
        } elseif ($scheme !== 'https') {
            return null;
        }

        $portPart = '';
        if (isset($parts['port'])) {
            $port = (int) $parts['port'];
            if ($port < 1 || $port > 65535) {
                return null;
            }
            if (! (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
                $portPart = ':' . $port;
            }
        }

        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        if ($path === '' || $path === '/') {
            $normalizedPath = self::INGEST_PATH;
        } elseif ($path === self::INGEST_PATH) {
            $normalizedPath = self::INGEST_PATH;
        } elseif (str_ends_with($path, self::INGEST_PATH)) {
            $normalizedPath = $path;
        } elseif (! str_contains($path, '/api/')) {
            $normalizedPath = $path . self::INGEST_PATH;
        } else {
            // Reject ambiguous /api/... paths that are not /api/v1/ingest
            return null;
        }

        return "{$scheme}://{$host}{$portPart}{$normalizedPath}";
    }

    private static function isLoopbackHost(string $host): bool
    {
        $clean = trim($host, '[]');

        return in_array($clean, ['localhost', '127.0.0.1', '::1'], true);
    }

    private function parseRetryAfter(string $header): int
    {
        $trimmed = trim($header);
        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return self::DEFAULT_COOLDOWN_SECONDS;
        }

        return max(1, min(self::MAX_COOLDOWN_SECONDS, (int) $trimmed));
    }
}
