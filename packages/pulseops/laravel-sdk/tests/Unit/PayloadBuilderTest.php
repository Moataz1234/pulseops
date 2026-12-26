<?php

namespace PulseOps\LaravelSdk\Tests\Unit;

use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use PulseOps\LaravelSdk\Payload\ClientScrubber;
use PulseOps\LaravelSdk\Payload\PayloadBuilder;
use RuntimeException;

class PayloadBuilderTest extends TestCase
{
    public function test_builds_exact_ingestion_schema_with_empty_message_fallback_and_no_args(): void
    {
        $builder = new PayloadBuilder(
            new ClientScrubber(),
            'staging',
            10,
            false,
            dirname(__DIR__, 2)
        );

        $exception = $this->throwWithSecretArgument('super-secret-arg-value');
        $payload = $builder->build($exception, ['order_id' => 99]);

        $this->assertIsArray($payload);
        $this->assertArrayNotHasKey('ingested_at', $payload);
        $this->assertSame(RuntimeException::class, $payload['exception']['class']);
        $this->assertSame('Exception thrown with empty message', $payload['exception']['message']);
        $this->assertSame('staging', $payload['environment']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $payload['occurred_at']);
        $this->assertLessThanOrEqual(10, count($payload['exception']['stack_trace']));

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('super-secret-arg-value', $encoded);

        foreach ($payload['exception']['stack_trace'] as $frame) {
            $this->assertArrayNotHasKey('args', $frame);
            $this->assertArrayNotHasKey('object', $frame);
        }
    }

    public function test_excludes_default_pii_query_body_cookies_auth_and_referer(): void
    {
        $request = Request::create(
            'https://app.example.com/orders/42?token=secret-query',
            'POST',
            ['password' => 'body-secret'],
            ['session_id' => 'cookie-secret'],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer header-secret',
                'HTTP_REFERER' => 'https://private.example.com/reset?token=ref-secret',
                'HTTP_USER_AGENT' => 'SecretBrowser/1.0',
                'HTTP_X_REQUEST_ID' => 'req-123',
                'REMOTE_ADDR' => '203.0.113.10',
            ]
        );

        $builder = new PayloadBuilder(new ClientScrubber(), 'production', 20, false);
        $payload = $builder->build(new RuntimeException('Boom'), [], $request);

        $this->assertSame('POST', $payload['request']['method']);
        $this->assertSame('https://app.example.com/orders/42', $payload['request']['url']);
        $this->assertSame('req-123', $payload['request']['headers']['x-request-id']);
        $this->assertArrayNotHasKey('ip', $payload['request']);
        $this->assertArrayNotHasKey('user_agent', $payload['request']);
        $this->assertArrayNotHasKey('user', $payload);

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach (['secret-query', 'body-secret', 'cookie-secret', 'header-secret', 'ref-secret', '203.0.113.10'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
    }

    public function test_enforces_240_kib_maximum_encoded_payload_size(): void
    {
        $builder = new PayloadBuilder(new ClientScrubber(), 'production', 200, false);

        $hugeContext = [];
        for ($i = 0; $i < 50; $i++) {
            $hugeContext["key_{$i}"] = str_repeat('م', 1000); // multibyte UTF-8
        }

        $payload = $builder->build(new RuntimeException(str_repeat('X', 6000)), $hugeContext);

        $this->assertIsArray($payload);
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertLessThanOrEqual(PayloadBuilder::MAX_PAYLOAD_BYTES, strlen($encoded));
        $this->assertLessThanOrEqual(PayloadBuilder::MAX_MESSAGE_LENGTH, mb_strlen($payload['exception']['message'], 'UTF-8'));
    }

    private function throwWithSecretArgument(string $secret): RuntimeException
    {
        return new RuntimeException('   ');
    }
}
