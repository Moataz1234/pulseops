<?php

namespace Tests\Unit\Monitoring;

use App\Services\Monitoring\SsrfException;
use App\Services\Monitoring\SsrfProtectionService;
use PHPUnit\Framework\TestCase;

class SsrfProtectionServiceTest extends TestCase
{
    protected SsrfProtectionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new SsrfProtectionService();
    }

    public function test_blocks_private_ipv4_ranges(): void
    {
        $blocked = [
            '10.0.0.1',
            '10.255.255.254',
            '172.16.0.1',
            '172.31.255.254',
            '192.168.0.1',
            '192.168.1.1',
            '192.168.254.254',
        ];

        foreach ($blocked as $ip) {
            $this->assertFalse($this->service->isPublicIp($ip), "Failed asserting that [{$ip}] is blocked.");
            $this->expectException(SsrfException::class);
            $this->service->assertSafeIp($ip);
        }
    }

    public function test_blocks_loopback_and_link_local_and_cgnat(): void
    {
        $blocked = [
            '127.0.0.1',
            '127.0.0.2',
            '127.255.255.254',
            '169.254.169.254',
            '169.254.1.1',
            '100.64.0.1',
            '100.127.255.254',
            '0.0.0.0',
            '255.255.255.255',
        ];

        foreach ($blocked as $ip) {
            $this->assertFalse($this->service->isPublicIp($ip), "Failed asserting that [{$ip}] is blocked.");
        }
    }

    public function test_blocks_private_and_loopback_ipv6(): void
    {
        $blocked = [
            '::1',
            '::',
            'fc00::1',
            'fd12:3456:789a:1::1',
            'fe80::1',
            'fe80::200:5aee:feaa:20a2',
            'ff02::1',
            '::ffff:127.0.0.1',
            '::ffff:10.0.0.1',
            '::ffff:169.254.169.254',
        ];

        foreach ($blocked as $ip) {
            $this->assertFalse($this->service->isPublicIp($ip), "Failed asserting that IPv6 [{$ip}] is blocked.");
        }
    }

    public function test_allows_public_ips(): void
    {
        $allowed = [
            '8.8.8.8',
            '1.1.1.1',
            '93.184.216.34',
            '140.82.121.3',
            '2606:4700:4700::1111',
            '2001:4860:4860::8888',
        ];

        foreach ($allowed as $ip) {
            $this->assertTrue($this->service->isPublicIp($ip), "Failed asserting that [{$ip}] is allowed.");
            $this->service->assertSafeIp($ip); // should not throw
        }
    }
}
