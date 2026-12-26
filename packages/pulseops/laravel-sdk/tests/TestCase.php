<?php

namespace PulseOps\LaravelSdk\Tests;

use Orchestra\Testbench\TestCase as OrchestraTestCase;
use PulseOps\LaravelSdk\Facades\PulseOps;
use PulseOps\LaravelSdk\PulseOpsServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            PulseOpsServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return [
            'PulseOps' => PulseOps::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('pulseops.enabled', false);
        $app['config']->set('pulseops.endpoint', 'https://pulseops.example.com');
        $app['config']->set('pulseops.api_key', 'plx_live_' . str_repeat('a', 40));
        $app['config']->set('pulseops.environment', 'testing');
    }
}
