<?php

namespace Tests\Feature\Monitoring;

use App\Models\Monitor;
use App\Models\Project;
use App\Models\User;
use App\Services\Monitoring\MonitorUrlValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class MonitorUrlValidationTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;
    protected Project $project;
    protected MonitorUrlValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->owner = User::factory()->create();
        $this->project = Project::create([
            'user_id' => $this->owner->id,
            'name' => 'Validation Test Project',
            'slug' => 'val-test-project',
            'api_key_hash' => hash('sha256', 'val-key'),
            'api_key_prefix' => 'plx_live_',
        ]);

        $this->validator = new MonitorUrlValidator();
    }

    public function test_valid_http_and_https_urls_are_accepted_and_normalized(): void
    {
        $cases = [
            'https://example.com' => 'https://example.com/',
            'http://example.com' => 'http://example.com/',
            'HTTPS://EXAMPLE.COM/HEALTH' => 'https://example.com/HEALTH',
            'https://example.com:443/api' => 'https://example.com/api',
            'http://example.com:80/api' => 'http://example.com/api',
            'https://api.github.com/status?format=json' => 'https://api.github.com/status?format=json',
            'https://93.184.216.34/test' => 'https://93.184.216.34/test',
        ];

        foreach ($cases as $input => $expected) {
            $normalized = $this->validator->validateAndNormalize($input);
            $this->assertEquals($expected, $normalized, "Failed asserting that [{$input}] normalizes to [{$expected}].");
        }
    }

    public function test_rejects_non_http_and_https_schemes(): void
    {
        $unsupported = [
            'ftp://files.example.com',
            'file:///etc/passwd',
            'javascript:alert(1)',
            'gopher://gopher.floodgap.com',
            'ssh://git@github.com',
            'mailto:admin@example.com',
            'data:text/plain;base64,SGVsbG8sIFdvcmxkIQ==',
        ];

        foreach ($unsupported as $url) {
            $this->expectException(InvalidArgumentException::class);
            $this->validator->validateAndNormalize($url);
        }
    }

    public function test_rejects_embedded_credentials(): void
    {
        $credentialUrls = [
            'https://user:pass@example.com',
            'http://admin@example.com/dashboard',
            'https://token:@example.com/api',
        ];

        foreach ($credentialUrls as $url) {
            try {
                $this->validator->validateAndNormalize($url);
                $this->fail("Expected InvalidArgumentException for credentials in [{$url}]");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Embedded URL credentials are not permitted', $e->getMessage());
            }
        }
    }

    public function test_rejects_url_fragments(): void
    {
        $fragmentUrls = [
            'https://example.com/#section',
            'https://example.com/docs#overview',
            'http://api.example.com/v1?query=1#hash',
        ];

        foreach ($fragmentUrls as $url) {
            try {
                $this->validator->validateAndNormalize($url);
                $this->fail("Expected InvalidArgumentException for fragment in [{$url}]");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('URL fragments are not permitted', $e->getMessage());
            }
        }
    }

    public function test_rejects_localhost_and_unsafe_domains(): void
    {
        $unsafeHosts = [
            'http://localhost',
            'https://localhost/api',
            'http://app.localhost',
            'https://internal-service.local',
            'http://backend.internal',
            'http://nas.lan',
            'http://router.home.arpa',
            'http://app.test',
            'http://server.invalid',
            'http://domain.example',
        ];

        foreach ($unsafeHosts as $url) {
            try {
                $this->validator->validateAndNormalize($url);
                $this->fail("Expected InvalidArgumentException for unsafe host in [{$url}]");
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/(cannot be monitored|not permitted)/', $e->getMessage());
            }
        }
    }

    public function test_rejects_private_and_loopback_ip_addresses(): void
    {
        $privateIps = [
            'http://127.0.0.1',
            'http://127.0.0.2/health',
            'http://10.0.0.1',
            'https://10.254.0.1/test',
            'http://172.16.0.1',
            'http://172.31.255.255',
            'http://192.168.1.1',
            'http://192.168.0.254',
            'http://169.254.169.254/latest/meta-data',
            'http://0.0.0.0',
            'http://[::1]',
            'http://[::]',
            'http://[fc00::1]',
            'http://[fe80::1]',
        ];

        foreach ($privateIps as $url) {
            try {
                $this->validator->validateAndNormalize($url);
                $this->fail("Expected InvalidArgumentException for private IP in [{$url}]");
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/(cannot be monitored|not permitted)/', $e->getMessage());
            }
        }
    }

    public function test_rejects_non_standard_ports(): void
    {
        $badPorts = [
            'http://example.com:8080',
            'https://example.com:8443',
            'http://example.com:3000',
            'http://example.com:22',
            'http://example.com:3306',
        ];

        foreach ($badPorts as $url) {
            try {
                $this->validator->validateAndNormalize($url);
                $this->fail("Expected InvalidArgumentException for non-standard port in [{$url}]");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Non-standard destination port', $e->getMessage());
            }
        }
    }

    public function test_http_endpoint_rejects_invalid_url_with_validation_errors(): void
    {
        $response = $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Bad Monitor',
                'url' => 'http://127.0.0.1:8080/internal',
            ]);

        $response->assertSessionHasErrors(['url']);
        $this->assertDatabaseCount('monitors', 0);
    }

    public function test_http_endpoint_rejects_invalid_intervals_and_timeouts(): void
    {
        // Interval too low (0)
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Invalid Interval',
                'url' => 'https://example.com',
                'interval_minutes' => 0,
            ])->assertSessionHasErrors(['interval_minutes']);

        // Interval too high (>1440)
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Invalid Interval',
                'url' => 'https://example.com',
                'interval_minutes' => 1441,
            ])->assertSessionHasErrors(['interval_minutes']);

        // Timeout too low (0)
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Invalid Timeout',
                'url' => 'https://example.com',
                'timeout_seconds' => 0,
            ])->assertSessionHasErrors(['timeout_seconds']);

        // Timeout too high (>60)
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Invalid Timeout',
                'url' => 'https://example.com',
                'timeout_seconds' => 61,
            ])->assertSessionHasErrors(['timeout_seconds']);

        // Invalid HTTP method
        $this->actingAs($this->owner)
            ->post("/projects/{$this->project->id}/monitors", [
                'name' => 'Invalid Method',
                'url' => 'https://example.com',
                'method' => 'POST',
            ])->assertSessionHasErrors(['method']);
    }

    public function test_http_update_endpoint_validates_and_normalizes_url(): void
    {
        $monitor = Monitor::create([
            'project_id' => $this->project->id,
            'name' => 'Initial',
            'url' => 'https://example.com',
        ]);

        // Unsafe update rejected
        $this->actingAs($this->owner)
            ->put("/projects/{$this->project->id}/monitors/{$monitor->id}", [
                'url' => 'http://192.168.1.1',
            ])->assertSessionHasErrors(['url']);

        $monitor->refresh();
        $this->assertEquals('https://example.com', $monitor->url);

        // Safe update normalized and accepted
        $this->actingAs($this->owner)
            ->put("/projects/{$this->project->id}/monitors/{$monitor->id}", [
                'url' => 'https://example.com:443/new-endpoint',
            ])->assertSessionHasNoErrors();

        $monitor->refresh();
        $this->assertEquals('https://example.com/new-endpoint', $monitor->url);
    }
}
