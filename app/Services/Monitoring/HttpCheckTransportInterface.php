<?php

namespace App\Services\Monitoring;

interface HttpCheckTransportInterface
{
    /**
     * Resolve all IPv4 and IPv6 addresses for a given hostname.
     *
     * @param  string  $host
     * @return list<string> List of IP addresses
     */
    public function resolveDns(string $host): array;

    /**
     * Execute an HTTP or HTTPS request pinned to a specific pre-validated IP.
     *
     * @param  string  $url
     * @param  string  $method 'GET' or 'HEAD'
     * @param  int  $port Destination port (80 or 443)
     * @param  string  $pinnedIp Pre-validated public IP
     * @param  int  $timeoutSeconds Maximum execution timeout in seconds
     * @return MonitorExecutionResult
     */
    public function execute(
        string $url,
        string $method,
        int $port,
        string $pinnedIp,
        int $timeoutSeconds
    ): MonitorExecutionResult;
}
