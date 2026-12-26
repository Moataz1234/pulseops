<?php

namespace PulseOps\LaravelSdk\Contracts;

use PulseOps\LaravelSdk\Transport\TransportResult;

interface TransportInterface
{
    /**
     * Determine whether the transport has a valid endpoint and API key configured.
     */
    public function isConfigured(): bool;

    /**
     * Send a scrubbed exception payload to the PulseOps ingestion API.
     *
     * Implementations MUST NOT throw exceptions or block indefinitely.
     *
     * @param  array<string, mixed>  $payload
     */
    public function send(array $payload): TransportResult;
}
