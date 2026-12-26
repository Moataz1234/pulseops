<?php

namespace PulseOps\LaravelSdk\Tests\Unit;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use PulseOps\LaravelSdk\Transport\BoundedResponseSink;
use PulseOps\LaravelSdk\Transport\HttpTransport;
use PulseOps\LaravelSdk\Transport\ResponseSizeExceededException;
use RuntimeException;

class HttpTransportTest extends TestCase
{
    public function test_normalizes_endpoints_and_enforces_https_or_loopback_opt_in(): void
    {
        $this->assertSame(
            'https://ops.example.com/api/v1/ingest',
            HttpTransport::normalizeEndpoint('https://ops.example.com')
        );
        $this->assertSame(
            'https://ops.example.com/api/v1/ingest',
            HttpTransport::normalizeEndpoint('https://ops.example.com/api/v1/ingest')
        );
        $this->assertNull(HttpTransport::normalizeEndpoint('http://ops.example.com'));
        $this->assertNull(HttpTransport::normalizeEndpoint('http://ops.example.com', true));
        $this->assertNull(HttpTransport::normalizeEndpoint('http://127.0.0.1:8000', false));
        $this->assertSame(
            'http://127.0.0.1:8000/api/v1/ingest',
            HttpTransport::normalizeEndpoint('http://127.0.0.1:8000', true)
        );
        $this->assertSame(
            'http://localhost:8000/api/v1/ingest',
            HttpTransport::normalizeEndpoint('http://localhost:8000', true)
        );
        $this->assertNull(HttpTransport::normalizeEndpoint('https://user:pass@ops.example.com'));
        $this->assertNull(HttpTransport::normalizeEndpoint('https://ops.example.com#frag'));
        $this->assertNull(HttpTransport::normalizeEndpoint('https://ops.example.com?a=1'));
        $this->assertNull(HttpTransport::normalizeEndpoint('https://ops.example.com/api/v2/other'));
    }

    public function test_sends_valid_202_request_with_auth_header_tls_and_no_redirects(): void
    {
        $capturedOptions = [];
        $http = new HttpFactory();
        $http->fake(function (ClientRequest $request, array $options) use ($http, &$capturedOptions) {
            $capturedOptions = $options;

            return $http->response([
                'status' => 'accepted',
                'event_id' => '01JEVT123',
            ], 202);
        });

        $transport = new HttpTransport($http, 'https://ops.example.com', 'plx_live_secret_key_1234');
        $result = $transport->send(['exception' => ['class' => 'RuntimeException', 'message' => 'Boom']]);

        $this->assertTrue($result->accepted);
        $this->assertSame('01JEVT123', $result->eventId);
        $this->assertSame(202, $result->statusCode);
        $this->assertTrue($capturedOptions['verify'] ?? false);
        $this->assertFalse($capturedOptions['allow_redirects'] ?? true);

        $http->assertSent(function (ClientRequest $request) {
            return $request->url() === 'https://ops.example.com/api/v1/ingest'
                && $request->hasHeader('X-PulseOps-Key', 'plx_live_secret_key_1234')
                && $request->hasHeader('Accept', 'application/json');
        });
    }

    public function test_rejects_invalid_event_id_oversized_response_and_handles_all_error_statuses(): void
    {
        $http = new HttpFactory();
        $http->fakeSequence()
            ->push(['status' => 'accepted', 'event_id' => ''], 202)
            ->push(['message' => 'Malformed JSON'], 400)
            ->push(['message' => 'Unauthorized'], 401)
            ->push(['message' => 'Payload too large'], 413)
            ->push(['message' => 'Unsupported media type'], 415)
            ->push(['message' => 'Validation error'], 422)
            ->push(['message' => 'Server error'], 500)
            ->push('', 302)
            ->push('not-json', 202)
            ->push(str_repeat('A', 20000), 202);

        $transport = new HttpTransport($http, 'https://ops.example.com', 'plx_live_key');

        $this->assertFalse($transport->send(['a' => 1])->accepted);
        $this->assertSame(400, $transport->send(['a' => 1])->statusCode);
        $this->assertSame(401, $transport->send(['a' => 1])->statusCode);
        $this->assertSame(413, $transport->send(['a' => 1])->statusCode);
        $this->assertSame(415, $transport->send(['a' => 1])->statusCode);
        $this->assertSame(422, $transport->send(['a' => 1])->statusCode);
        $this->assertSame(500, $transport->send(['a' => 1])->statusCode);
        $this->assertSame(302, $transport->send(['a' => 1])->statusCode);
        $this->assertFalse($transport->send(['a' => 1])->accepted);
        $this->assertFalse($transport->send(['a' => 1])->accepted);
    }

    public function test_429_triggers_bounded_in_memory_cooldown_with_deterministic_clock(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $http = new HttpFactory();
        $http->fakeSequence()
            ->push(['message' => 'Rate limited'], 429, ['Retry-After' => '999'])
            ->push(['status' => 'accepted', 'event_id' => 'evt_after_cooldown'], 202);

        $transport = new HttpTransport($http, 'https://ops.example.com', 'plx_live_key', 1.0, 2.0, false, $clock);

        $first = $transport->send(['a' => 1]);
        $this->assertFalse($first->accepted);
        $this->assertSame(429, $first->statusCode);
        // Capped at 300 seconds
        $this->assertSame(300, $first->retryAfterSeconds);

        // During cooldown -> skipped without hitting HTTP
        $now = 1200;
        $during = $transport->send(['a' => 1]);
        $this->assertFalse($during->accepted);
        $this->assertSame('In-memory rate limit cooldown active.', $during->reason);

        // After 300s cooldown expires -> succeeds
        $now = 1301;
        $after = $transport->send(['a' => 1]);
        $this->assertTrue($after->accepted);
        $this->assertSame('evt_after_cooldown', $after->eventId);
    }

    public function test_handles_connection_timeout_without_throwing_and_redacts_api_key(): void
    {
        $http = new HttpFactory();
        $http->fake(function () {
            throw new ConnectionException('cURL timeout');
        });

        $secretKey = 'plx_live_super_secret_should_never_leak';
        $transport = new HttpTransport($http, 'https://ops.example.com', $secretKey);

        $result = $transport->send(['a' => 1]);
        $this->assertFalse($result->accepted);
        $this->assertNull($result->statusCode);

        $debugOutput = print_r($transport, true);
        $this->assertStringNotContainsString($secretKey, $debugOutput);
        $this->assertStringContainsString('[REDACTED]', $debugOutput);
    }

    public function test_accepts_valid_202_response_exactly_at_16_kib_boundary(): void
    {
        $prefix = '{"status":"accepted","event_id":"01JEXACT","pad":"';
        $suffix = '"}';
        $padLength = HttpTransport::MAX_RESPONSE_BYTES - strlen($prefix) - strlen($suffix);
        $exactBody = $prefix . str_repeat('x', $padLength) . $suffix;

        $this->assertSame(HttpTransport::MAX_RESPONSE_BYTES, strlen($exactBody));

        $stream = new CountingTestStream($exactBody);
        $http = new HttpFactory();
        $http->fake(static fn () => Create::promiseFor(new Psr7Response(202, ['Content-Type' => 'application/json'], $stream)));

        $transport = new HttpTransport($http, 'https://ops.example.com', 'plx_live_key');
        $result = $transport->send(['a' => 1]);

        $this->assertTrue($result->accepted);
        $this->assertSame('01JEXACT', $result->eventId);
        $this->assertSame(HttpTransport::MAX_RESPONSE_BYTES, $stream->bytesRead);
        $this->assertTrue($stream->closed);
    }

    public function test_bounded_stream_reception_stops_reading_oversized_response_without_content_length(): void
    {
        // 1 MiB body without Content-Length header
        $stream = new CountingTestStream(str_repeat('A', 1024 * 1024));
        $http = new HttpFactory();
        $http->fake(static fn () => Create::promiseFor(new Psr7Response(202, ['Content-Type' => 'application/json'], $stream)));

        $transport = new HttpTransport($http, 'https://ops.example.com', 'plx_live_key');
        $result = $transport->send(['a' => 1]);

        $this->assertFalse($result->accepted);
        $this->assertSame(202, $result->statusCode);
        $this->assertSame('Response body exceeded size limit.', $result->reason);
        $this->assertSame(HttpTransport::MAX_RESPONSE_BYTES + 1, $stream->bytesRead);
        $this->assertTrue($stream->closed);
    }

    public function test_rejects_oversized_content_length_without_reading_body_and_handles_misleading_small_content_length(): void
    {
        // Case 1: Explicit oversized Content-Length -> rejected before reading any body bytes
        $largeStream = new CountingTestStream(str_repeat('B', 65536));
        $http1 = new HttpFactory();
        $http1->fake(static fn () => Create::promiseFor(new Psr7Response(202, ['Content-Length' => '65536'], $largeStream)));

        $transport1 = new HttpTransport($http1, 'https://ops.example.com', 'plx_live_key');
        $res1 = $transport1->send(['a' => 1]);

        $this->assertFalse($res1->accepted);
        $this->assertSame('Response body exceeded size limit.', $res1->reason);
        $this->assertSame(0, $largeStream->bytesRead);
        $this->assertTrue($largeStream->closed);

        // Case 2: Misleading small Content-Length (100 bytes declared, 100 KiB streamed)
        $misleadingStream = new CountingTestStream(str_repeat('C', 100 * 1024));
        $http2 = new HttpFactory();
        $http2->fake(static fn () => Create::promiseFor(new Psr7Response(202, ['Content-Length' => '100'], $misleadingStream)));

        $transport2 = new HttpTransport($http2, 'https://ops.example.com', 'plx_live_key');
        $res2 = $transport2->send(['a' => 1]);

        $this->assertFalse($res2->accepted);
        $this->assertSame('Response body exceeded size limit.', $res2->reason);
        $this->assertSame(HttpTransport::MAX_RESPONSE_BYTES + 1, $misleadingStream->bytesRead);
        $this->assertTrue($misleadingStream->closed);
    }

    public function test_handles_stream_read_failure_gracefully_and_closes_resource(): void
    {
        $failingStream = new CountingTestStream('partial', throwOnRead: true);
        $http = new HttpFactory();
        $http->fake(static fn () => Create::promiseFor(new Psr7Response(202, ['Content-Type' => 'application/json'], $failingStream)));

        $transport = new HttpTransport($http, 'https://ops.example.com', 'plx_live_key');
        $result = $transport->send(['a' => 1]);

        $this->assertFalse($result->accepted);
        $this->assertSame(202, $result->statusCode);
        $this->assertTrue($failingStream->closed);
    }

    public function test_bounded_response_sink_aborts_during_chunked_writes_and_preserves_429_cooldown_via_on_headers(): void
    {
        // Direct BoundedResponseSink enforcement (mirrors Guzzle CurlFactory CURLOPT_WRITEFUNCTION)
        $sink = new BoundedResponseSink(HttpTransport::MAX_RESPONSE_BYTES);
        $sink->write(str_repeat('a', 8192));
        $sink->write(str_repeat('b', 8192));
        $this->assertSame(HttpTransport::MAX_RESPONSE_BYTES, $sink->getBytesWritten());
        $this->assertFalse($sink->hasExceededLimit());

        try {
            $sink->write('c');
            $this->fail('Expected ResponseSizeExceededException on byte 16385');
        } catch (ResponseSizeExceededException) {
            $this->assertTrue($sink->hasExceededLimit());
            $this->assertTrue($sink->isClosed());
            $this->assertSame(HttpTransport::MAX_RESPONSE_BYTES, $sink->getBytesWritten());
        }

        // Verify HttpTransport wires decode_content + on_headers and preserves 429 cooldown on oversized 429
        $now = 5000;
        $clock = static function () use (&$now): int {
            return $now;
        };

        $capturedOptions = [];
        $http = new HttpFactory();
        $http->fake(function (ClientRequest $request, array $options) use (&$capturedOptions) {
            $capturedOptions = $options;

            // Simulate Guzzle firing on_headers with oversized Content-Length on a 429 response
            ($options['on_headers'])(new Psr7Response(429, [
                'Retry-After' => '45',
                'Content-Length' => (string) (HttpTransport::MAX_RESPONSE_BYTES + 1024),
            ]));

            return Create::promiseFor(new Psr7Response(429, ['Retry-After' => '45']));
        });

        $transport = new HttpTransport($http, 'https://ops.example.com', 'plx_live_key', 1.0, 2.0, false, $clock);
        $first = $transport->send(['a' => 1]);

        $this->assertTrue($capturedOptions['decode_content'] ?? false);
        $this->assertIsCallable($capturedOptions['on_headers'] ?? null);

        $this->assertFalse($first->accepted);
        $this->assertSame(429, $first->statusCode);
        $this->assertSame(45, $first->retryAfterSeconds);

        // Cooldown is active immediately afterwards
        $second = $transport->send(['a' => 1]);
        $this->assertFalse($second->accepted);
        $this->assertSame('In-memory rate limit cooldown active.', $second->reason);
    }
}

/**
 * Controlled PSR-7 stream test double tracking exact bytes read and close state.
 */
final class CountingTestStream implements StreamInterface
{
    public int $bytesRead = 0;
    public bool $closed = false;
    private int $position = 0;

    public function __construct(
        private readonly string $data,
        private readonly bool $throwOnRead = false
    ) {
    }

    public function __toString(): string
    {
        $remaining = $this->getContents();

        return $remaining;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        $this->closed = true;

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->closed || $this->position >= strlen($this->data);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('Not seekable.');
    }

    public function rewind(): void
    {
        throw new RuntimeException('Not seekable.');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Not writable.');
    }

    public function isReadable(): bool
    {
        return ! $this->closed;
    }

    public function read(int $length): string
    {
        if ($this->throwOnRead) {
            throw new RuntimeException('Simulated stream read failure.');
        }

        if ($this->closed || $this->eof()) {
            return '';
        }

        $chunk = substr($this->data, $this->position, $length);
        $len = strlen($chunk);
        $this->position += $len;
        $this->bytesRead += $len;

        return $chunk;
    }

    public function getContents(): string
    {
        return $this->read(strlen($this->data) - $this->position);
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
