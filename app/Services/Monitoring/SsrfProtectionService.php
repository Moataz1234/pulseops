<?php

namespace App\Services\Monitoring;

class SsrfProtectionService
{
    /**
     * Explicit IPv4 CIDR blocks that must never be monitored.
     *
     * @var list<string>
     */
    protected const BLOCKED_IPV4_CIDRS = [
        '0.0.0.0/8',          // Current network / "This" host
        '10.0.0.0/8',         // Private-use networks (RFC 1918)
        '100.64.0.0/10',      // Shared Address Space / Carrier-Grade NAT (RFC 6598)
        '127.0.0.0/8',        // Loopback (RFC 1122)
        '169.254.0.0/16',     // Link Local / Cloud metadata (RFC 3927)
        '172.16.0.0/12',      // Private-use networks (RFC 1918)
        '192.0.0.0/24',       // IETF Protocol Assignments (RFC 6890)
        '192.0.2.0/24',       // TEST-NET-1 (RFC 5737)
        '192.88.99.0/24',     // 6to4 Relay Anycast (RFC 7526)
        '192.168.0.0/16',     // Private-use networks (RFC 1918)
        '198.18.0.0/15',      // Network Interconnect Device Benchmark Testing (RFC 2544)
        '198.51.100.0/24',    // TEST-NET-2 (RFC 5737)
        '203.0.113.0/24',     // TEST-NET-3 (RFC 5737)
        '224.0.0.0/4',        // Multicast (RFC 5771)
        '240.0.0.0/4',        // Reserved for Future Use (RFC 1112)
        '255.255.255.255/32', // Limited Broadcast (RFC 919)
    ];

    /**
     * Explicit IPv6 CIDR blocks that must never be monitored.
     *
     * @var list<string>
     */
    protected const BLOCKED_IPV6_CIDRS = [
        '::/128',          // Unspecified
        '::1/128',         // Loopback
        '100::/64',        // Discard-only prefix
        '2001::/23',       // IETF Protocol Assignments
        '2001:db8::/32',   // Documentation
        'fc00::/7',        // Unique Local Address (ULA)
        'fe80::/10',       // Link-Local Unicast
        'ff00::/8',        // Multicast
    ];

    /**
     * Check whether an IP address (IPv4 or IPv6) is a safe public IP.
     */
    public function isPublicIp(string $rawIp): bool
    {
        $cleanIp = trim($rawIp, '[]');

        if (! filter_var($cleanIp, FILTER_VALIDATE_IP)) {
            return false;
        }

        // 1. Check PHP native filter flags
        if (! filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        // 2. Handle IPv4-mapped IPv6 (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:1)
        if (filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $mappedIpv4 = $this->extractIpv4FromMappedIpv6($cleanIp);
            if ($mappedIpv4 !== null) {
                return $this->isPublicIp($mappedIpv4);
            }

            return $this->isPublicIpv6($cleanIp);
        }

        return $this->isPublicIpv4($cleanIp);
    }

    /**
     * Assert that an IP is a safe public IP, throwing an SsrfException if not.
     *
     * @throws SsrfException
     */
    public function assertSafeIp(string $rawIp): void
    {
        $cleanIp = trim($rawIp, '[]');

        if (! filter_var($cleanIp, FILTER_VALIDATE_IP)) {
            throw new SsrfException("Invalid IP address format: [{$cleanIp}].");
        }

        if (! $this->isPublicIp($cleanIp)) {
            throw new SsrfException("Destination IP [{$cleanIp}] is private, reserved, or prohibited (SSRF protection).");
        }
    }

    /**
     * Check if an IPv4 address is in any blocked CIDR.
     */
    protected function isPublicIpv4(string $ip): bool
    {
        $ipLong = ip2long($ip);
        if ($ipLong === false) {
            return false;
        }

        foreach (self::BLOCKED_IPV4_CIDRS as $cidr) {
            if ($this->ipv4InCidr($ipLong, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Match IPv4 long against CIDR string.
     */
    protected function ipv4InCidr(int $ipLong, string $cidr): bool
    {
        [$subnet, $maskBits] = explode('/', $cidr, 2);
        $subnetLong = ip2long($subnet);
        $maskBits = (int) $maskBits;

        if ($maskBits === 0) {
            return true;
        }

        $mask = ~((1 << (32 - $maskBits)) - 1);

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }

    /**
     * Check if an IPv6 address is in any blocked CIDR.
     */
    protected function isPublicIpv6(string $ip): bool
    {
        $ipBinary = inet_pton($ip);
        if ($ipBinary === false || strlen($ipBinary) !== 16) {
            return false;
        }

        foreach (self::BLOCKED_IPV6_CIDRS as $cidr) {
            if ($this->ipv6InCidr($ipBinary, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Match IPv6 binary against CIDR string.
     */
    protected function ipv6InCidr(string $ipBinary, string $cidr): bool
    {
        [$subnet, $maskBits] = explode('/', $cidr, 2);
        $subnetBinary = inet_pton($subnet);
        $maskBits = (int) $maskBits;

        if ($subnetBinary === false || strlen($subnetBinary) !== 16) {
            return false;
        }

        $fullBytes = intdiv($maskBits, 8);
        $remainingBits = $maskBits % 8;

        if ($fullBytes > 0 && substr($ipBinary, 0, $fullBytes) !== substr($subnetBinary, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits > 0) {
            $mask = 0xFF << (8 - $remainingBits) & 0xFF;
            $ipByte = ord($ipBinary[$fullBytes]);
            $subnetByte = ord($subnetBinary[$fullBytes]);

            if (($ipByte & $mask) !== ($subnetByte & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Extract embedded IPv4 address if the IPv6 address is IPv4-mapped (::ffff:0:0/96).
     */
    protected function extractIpv4FromMappedIpv6(string $ipv6): ?string
    {
        $binary = inet_pton($ipv6);
        if ($binary === false || strlen($binary) !== 16) {
            return null;
        }

        // ::ffff:0:0/96 has first 10 bytes null (0x00) and next 2 bytes 0xFF
        $prefix = substr($binary, 0, 12);
        $expected = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF";

        if ($prefix === $expected) {
            $ipv4Binary = substr($binary, 12, 4);
            return inet_ntop($ipv4Binary) ?: null;
        }

        return null;
    }
}
