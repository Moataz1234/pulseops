<?php

namespace PulseOps\LaravelSdk\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use PulseOps\LaravelSdk\Payload\ClientScrubber;

class ClientScrubberTest extends TestCase
{
    public function test_scrubs_sensitive_keys_case_and_separator_insensitively(): void
    {
        $scrubber = new ClientScrubber(['custom-billing-key']);

        $result = $scrubber->scrubArray([
            'PASSWORD' => 'secret123',
            'password_confirmation' => 'secret123',
            'X-Api-Key' => 'key123',
            'access.token' => 'tok123',
            'refresh_token' => 'ref123',
            'Authorization' => 'Bearer abc',
            'Set-Cookie' => 'sid=xyz',
            'custom_billing_key' => 'bill-secret',
            'safe_key' => 'safe_value',
        ]);

        foreach (['PASSWORD', 'password_confirmation', 'X-Api-Key', 'access.token', 'refresh_token', 'Authorization', 'Set-Cookie', 'custom_billing_key'] as $key) {
            $this->assertSame(ClientScrubber::REDACTED, $result[$key], "Expected [{$key}] to be scrubbed.");
        }

        $this->assertSame('safe_value', $result['safe_key']);
    }

    public function test_scrubs_free_text_secrets_and_handles_malformed_utf8(): void
    {
        $scrubber = new ClientScrubber();

        $text = "Failed with Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.abc "
            . "card 4111-2222-3333-4444 "
            . "url https://admin:superpass@db.internal/api "
            . "key plx_live_1234567890abcdef1234567890 "
            . "password=mysecret "
            . "\n-----BEGIN RSA PRIVATE KEY-----\nMIIE...\n-----END RSA PRIVATE KEY-----";

        $scrubbed = $scrubber->scrubMessage($text);

        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1Ni', $scrubbed);
        $this->assertStringNotContainsString('4111-2222-3333-4444', $scrubbed);
        $this->assertStringNotContainsString('superpass', $scrubbed);
        $this->assertStringNotContainsString('plx_live_1234567890abcdef', $scrubbed);
        $this->assertStringNotContainsString('mysecret', $scrubbed);
        $this->assertStringNotContainsString('MIIE...', $scrubbed);
        $this->assertStringContainsString('[PRIVATE_KEY_SCRUBBED]', $scrubbed);

        // Malformed UTF-8 must produce valid UTF-8 JSON
        $invalid = "Hello \xB1\x31 World";
        $sanitized = $scrubber->scrubMessage($invalid);
        $this->assertIsString(json_encode($sanitized, JSON_THROW_ON_ERROR));
    }

    public function test_handles_depth_limits_collection_limits_objects_and_resources(): void
    {
        $scrubber = new ClientScrubber();

        $nested = ['l1' => ['l2' => ['l3' => ['l4' => ['l5' => ['l6' => ['l7' => 'deep']]]]]]];
        $scrubbedNested = $scrubber->scrubArray($nested);
        $this->assertStringContainsString(ClientScrubber::TRUNCATED_DEPTH, json_encode($scrubbedNested));

        $large = range(1, 80);
        $scrubbedLarge = $scrubber->scrubArray($large);
        $this->assertSame(ClientScrubber::TRUNCATED_COLLECTION, $scrubbedLarge['_truncated']);

        $stream = fopen('php://memory', 'r');
        $objects = $scrubber->scrubArray([
            'date' => new DateTimeImmutable('2026-01-01T00:00:00Z'),
            'obj' => new \stdClass(),
            'res' => $stream,
        ]);
        fclose($stream);

        $this->assertSame('2026-01-01T00:00:00+00:00', $objects['date']);
        $this->assertSame('[Object: stdClass]', $objects['obj']);
        $this->assertSame('[Resource]', $objects['res']);
    }
}
