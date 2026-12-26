<?php

namespace PulseOps\LaravelSdk\Tests\Feature;

use PulseOps\LaravelSdk\Contracts\TransportInterface;
use PulseOps\LaravelSdk\Facades\PulseOps;
use PulseOps\LaravelSdk\PulseOpsClient;
use PulseOps\LaravelSdk\PulseOpsServiceProvider;
use PulseOps\LaravelSdk\Tests\TestCase;

class ServiceProviderTest extends TestCase
{
    public function test_service_provider_registers_singleton_and_facade(): void
    {
        $clientA = $this->app->make(PulseOpsClient::class);
        $clientB = $this->app->make(PulseOpsClient::class);

        $this->assertSame($clientA, $clientB);
        $this->assertSame($clientA, PulseOps::getFacadeRoot());
        $this->assertInstanceOf(TransportInterface::class, $this->app->make(TransportInterface::class));
    }

    public function test_auto_discovery_metadata_in_composer_json(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../composer.json'), true);

        $this->assertIsArray($composer);
        $this->assertContains(
            PulseOpsServiceProvider::class,
            $composer['extra']['laravel']['providers'] ?? []
        );
        $this->assertSame(
            PulseOps::class,
            $composer['extra']['laravel']['aliases']['PulseOps'] ?? null
        );
    }

    public function test_config_is_merged_with_safe_defaults_and_publishable(): void
    {
        $this->assertFalse(config('pulseops.enabled'));
        $this->assertSame(1.0, config('pulseops.connection_timeout'));
        $this->assertSame(2.0, config('pulseops.request_timeout'));
        $this->assertFalse(config('pulseops.allow_insecure_local_http'));
        $this->assertFalse(config('pulseops.send_default_pii'));
        $this->assertSame(50, config('pulseops.stack_trace_limits.max_frames'));

        $publishGroups = PulseOpsServiceProvider::pathsToPublish(PulseOpsServiceProvider::class, 'pulseops-config');
        $this->assertNotEmpty($publishGroups);
    }

    public function test_config_cache_compatibility_array_is_scalar_exportable(): void
    {
        $rawConfig = require __DIR__ . '/../../config/pulseops.php';
        $exported = 'return ' . var_export($rawConfig, true) . ';';
        $reloaded = eval($exported);

        $this->assertSame($rawConfig, $reloaded);
    }

    public function test_missing_configuration_safely_disables_reporting(): void
    {
        $this->app['config']->set('pulseops.enabled', true);
        $this->app['config']->set('pulseops.endpoint', null);
        $this->app['config']->set('pulseops.api_key', null);
        $this->app->forgetInstance(TransportInterface::class);
        $this->app->forgetInstance(PulseOpsClient::class);

        $this->assertFalse(PulseOps::isEnabled());
        $this->assertNull(PulseOps::captureException(new \RuntimeException('Missing config')));
    }
}
