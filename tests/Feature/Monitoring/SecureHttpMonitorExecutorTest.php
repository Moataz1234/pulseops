<?php

namespace Tests\Feature\Monitoring;

use App\Services\Monitoring\HttpCheckTransportInterface;
use App\Services\Monitoring\MonitorExecutionResult;
use App\Services\Monitoring\SecureHttpMonitorExecutor;
use App\Services\Monitoring\SsrfProtectionService;
use PHPUnit\Framework\TestCase;

class SecureHttpMonitorExecutorTest extends TestCase
{
    protected SsrfProtectionService $ssrf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ssrf = new SsrfProtectionService();
    }

    public function test_healthy_http_response_returns_success(): void
    {
        $mockTransport = $this->createMock(HttpCheckTransportInterface::class);
        $mockTransport->expects($this->once())
            ->method('resolveDns')
            ->with('example.com')
            ->willReturn(['93.184.216.34']);

        $mockTransport->expects($this->once())
            ->method('execute')
            ->with(
                'https://example.com/health',
                'GET',
                443,
                '93.184.216.34',
                10
            )
            ->willReturn(MonitorExecutionResult::success(200, 55));

        $executor = new SecureHttpMonitorExecutor($this->ssrf, $mockTransport);
        $result = $executor->execute('https://example.com/health', 'GET', 10);

        $this->assertTrue($result->isUp);
        $this->assertEquals(200, $result->statusCode);
        $this->assertEquals(55, $result->responseTimeMs);
        $this->assertNull($result->errorMessage);
    }

    public function test_http_500_server_error_returns_failure(): void
    {
        $mockTransport = $this->createMock(HttpCheckTransportInterface::class);
        $mockTransport->expects($this->once())
            ->method('resolveDns')
            ->with('example.com')
            ->willReturn(['93.184.216.34']);

        $mockTransport->expects($this->once())
            ->method('execute')
            ->willReturn(MonitorExecutionResult::failure(500, 120, 'HTTP status code 500'));

        $executor = new SecureHttpMonitorExecutor($this->ssrf, $mockTransport);
        $result = $executor->execute('https://example.com/api', 'GET', 10);

        $this->assertFalse($result->isUp);
        $this->assertEquals(500, $result->statusCode);
        $this->assertEquals(120, $result->responseTimeMs);
        $this->assertEquals('HTTP status code 500', $result->errorMessage);
    }

    public function test_connection_timeout_returns_failure(): void
    {
        $mockTransport = $this->createMock(HttpCheckTransportInterface::class);
        $mockTransport->expects($this->once())
            ->method('resolveDns')
            ->willReturn(['93.184.216.34']);

        $mockTransport->expects($this->once())
            ->method('execute')
            ->willReturn(MonitorExecutionResult::failure(null, 5000, 'Connection timed out after 5s.'));

        $executor = new SecureHttpMonitorExecutor($this->ssrf, $mockTransport);
        $result = $executor->execute('https://example.com', 'GET', 5);

        $this->assertFalse($result->isUp);
        $this->assertNull($result->statusCode);
        $this->assertEquals(5000, $result->responseTimeMs);
        $this->assertStringContainsString('Connection timed out', $result->errorMessage);
    }

    public function test_dns_resolution_failure_is_handled_safely(): void
    {
        $mockTransport = $this->createMock(HttpCheckTransportInterface::class);
        $mockTransport->expects($this->once())
            ->method('resolveDns')
            ->with('nonexistent-domain-xyz.com')
            ->willReturn([]); // No records

        $mockTransport->expects($this->never())->method('execute');

        $executor = new SecureHttpMonitorExecutor($this->ssrf, $mockTransport);
        $result = $executor->execute('https://nonexistent-domain-xyz.com', 'GET', 10);

        $this->assertFalse($result->isUp);
        $this->assertNull($result->statusCode);
        $this->assertStringContainsString('DNS resolution failed', $result->errorMessage);
    }

    public function test_rejects_private_ipv4_and_ipv6_destinations(): void
    {
        $unsafeUrls = [
            'http://127.0.0.1:80/secret',
            'http://10.0.0.1/admin',
            'https://172.16.0.1/',
            'http://192.168.1.1/router',
            'http://169.254.169.254/latest/meta-data',
            'http://100.64.0.1/',
            'http://[::1]/',
            'http://[fe80::1]/',
            'http://[::ffff:127.0.0.1]/',
            'http://localhost/status',
            'http://app.internal/status',
        ];

        foreach ($unsafeUrls as $url) {
            $mockTransport = $this->createMock(HttpCheckTransportInterface::class);
            $mockTransport->expects($this->never())->method('execute');

            $executor = new SecureHttpMonitorExecutor($this->ssrf, $mockTransport);
            $result = $executor->execute($url, 'GET', 10);

            $this->assertFalse($result->isUp, "Expected [{$url}] to fail SSRF check.");
            $this->assertStringContainsString('SSRF Protection', $result->errorMessage);
        }
    }

    public function test_dns_rebinding_attempt_with_prohibited_candidate_ip_is_blocked(): void
    {
        $mockTransport = $this->createMock(HttpCheckTransportInterface::class);
        // DNS returns a public IP AND a cloud metadata internal IP
        $mockTransport->expects($this->once())
            ->method('resolveDns')
            ->with('rebind-attack.com')
            ->willReturn(['93.184.216.34', '169.254.169.254']);

        // Execute MUST NEVER be called if any candidate IP is prohibited
        $mockTransport->expects($this->never())->method('execute');

        $executor = new SecureHttpMonitorExecutor($this->ssrf, $mockTransport);
        $result = $executor->execute('https://rebind-attack.com', 'GET', 10);

        $this->assertFalse($result->isUp);
        $this->assertStringContainsString('resolved to prohibited IP [169.254.169.254]', $result->errorMessage);
    }

    public function test_rejects_unsupported_ports_and_schemes(): void
    {
        $badUrls = [
            'ftp://example.com',
            'file:///etc/passwd',
            'gopher://example.com',
            'https://example.com:8443',
            'http://example.com:8080',
            'http://example.com:22',
            'http://example.com:3306',
            'https://user:pass@example.com',
        ];

        foreach ($badUrls as $url) {
            $mockTransport = $this->createMock(HttpCheckTransportInterface::class);
            $mockTransport->expects($this->never())->method('execute');

            $executor = new SecureHttpMonitorExecutor($this->ssrf, $mockTransport);
            $result = $executor->execute($url, 'GET', 10);

            $this->assertFalse($result->isUp);
            $this->assertNotNull($result->errorMessage);
        }
    }

    public function test_head_method_is_supported_and_passed_to_transport(): void
    {
        $mockTransport = $this->createMock(HttpCheckTransportInterface::class);
        $mockTransport->expects($this->once())
            ->method('resolveDns')
            ->willReturn(['93.184.216.34']);

        $mockTransport->expects($this->once())
            ->method('execute')
            ->with(
                'https://example.com',
                'HEAD',
                443,
                '93.184.216.34',
                10
            )
            ->willReturn(MonitorExecutionResult::success(204, 30));

        $executor = new SecureHttpMonitorExecutor($this->ssrf, $mockTransport);
        $result = $executor->execute('https://example.com', 'HEAD', 10);

        $this->assertTrue($result->isUp);
        $this->assertEquals(204, $result->statusCode);
    }
}
