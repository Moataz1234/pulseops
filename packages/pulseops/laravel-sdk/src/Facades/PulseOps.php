<?php

namespace PulseOps\LaravelSdk\Facades;

use Illuminate\Support\Facades\Facade;
use PulseOps\LaravelSdk\PulseOpsClient;
use Throwable;

/**
 * @method static string|null captureException(Throwable $exception, array $context = [])
 * @method static bool isEnabled()
 *
 * @see \PulseOps\LaravelSdk\PulseOpsClient
 */
class PulseOps extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PulseOpsClient::class;
    }
}
