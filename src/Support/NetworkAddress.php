<?php

namespace Fleetbase\Support;

/**
 * One place that decides whether a hostname or IP address is safe for the
 * server to connect to on behalf of a user-supplied URL (webhooks, remote
 * file downloads). Anything that is not a plain public unicast address is
 * blocked: loopback, private, link-local (cloud metadata), CGNAT, reserved,
 * documentation, benchmarking, multicast, unspecified, IPv6 unique-local and
 * the IPv6 forms that embed one of those IPv4 addresses.
 */
class NetworkAddress
{
    /**
     * IPv4 ranges that must never be reached from a user-supplied URL.
     */
    public const BLOCKED_IPV4_RANGES = [
        '0.0.0.0/8',          // "this network" / unspecified
        '10.0.0.0/8',         // private
        '100.64.0.0/10',      // carrier-grade NAT
        '127.0.0.0/8',        // loopback
        '169.254.0.0/16',     // link-local, incl. 169.254.169.254 cloud metadata
        '172.16.0.0/12',      // private
        '192.0.0.0/24',       // IETF protocol assignments
        '192.0.2.0/24',       // documentation (TEST-NET-1)
        '192.88.99.0/24',     // deprecated 6to4 relay anycast
        '192.168.0.0/16',     // private
        '198.18.0.0/15',      // benchmarking
        '198.51.100.0/24',    // documentation (TEST-NET-2)
        '203.0.113.0/24',     // documentation (TEST-NET-3)
        '224.0.0.0/4',        // multicast
        '240.0.0.0/4',        // reserved, incl. 255.255.255.255 broadcast
    ];

    /**
     * IPv6 ranges that are blocked outright.
     */
    public const BLOCKED_IPV6_RANGES = [
        '::/128',             // unspecified
        '::1/128',            // loopback
        '64:ff9b:1::/48',     // local-use NAT64
        '100::/64',           // discard-only
        '2001::/23',          // IETF protocol assignments, incl. Teredo 2001::/32
        '2001:db8::/32',      // documentation
        '3fff::/20',          // documentation
        'fc00::/7',           // unique local, incl. fd00:ec2::254 (AWS metadata over IPv6)
        'fe80::/10',          // link-local
        'fec0::/10',          // deprecated site-local
        'ff00::/8',           // multicast
    ];

    /**
     * IPv6 ranges that carry an IPv4 address; the embedded address is checked
     * against the IPv4 list. Values are [cidr, byte offset of the IPv4 address].
     */
    public const IPV4_EMBEDDING_IPV6_RANGES = [
        ['::ffff:0:0/96', 12],   // IPv4-mapped
        ['::/96', 12],           // IPv4-compatible (deprecated)
        ['64:ff9b::/96', 12],    // NAT64 well-known prefix
        ['2002::/16', 2],        // 6to4
    ];

    /**
     * Hostnames that point at the local machine or cloud-internal services.
     */
    public static function isBlockedHostname(string $host): bool
    {
        $host = rtrim(strtolower(trim($host, '[]')), '.');

        return $host === ''
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || $host === 'metadata.google.internal'
            || $host === 'metadata'
            || str_ends_with($host, '.internal');
    }

    /**
     * True when the address is a valid IP and is not in any blocked range.
     */
    public static function isPublicIp(string $ip): bool
    {
        return !static::isBlockedIp($ip);
    }

    /**
     * True for anything that is not a valid public unicast address.
     */
    public static function isBlockedIp(string $ip): bool
    {
        $ip = trim($ip, '[]');

        // PHP's own private/reserved lists are the floor; the explicit ranges below add to them.
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return true;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            foreach (static::BLOCKED_IPV4_RANGES as $range) {
                if (static::ipv4InCidr($ip, $range)) {
                    return true;
                }
            }

            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return static::isBlockedIpv6($ip);
        }

        // Not an IP address at all.
        return true;
    }

    protected static function isBlockedIpv6(string $ip): bool
    {
        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }

        // Unspecified and loopback first: they also sit inside ::/96.
        foreach (['::/128', '::1/128'] as $range) {
            if (static::packedInCidr($packed, $range)) {
                return true;
            }
        }

        foreach (static::IPV4_EMBEDDING_IPV6_RANGES as [$range, $offset]) {
            if (static::packedInCidr($packed, $range)) {
                $ipv4 = inet_ntop(substr($packed, $offset, 4));

                return $ipv4 === false || static::isBlockedIp($ipv4);
            }
        }

        foreach (static::BLOCKED_IPV6_RANGES as $range) {
            if (static::packedInCidr($packed, $range)) {
                return true;
            }
        }

        return false;
    }

    public static function ipv4InCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, '32');

        $ipLong     = ip2long($ip);
        $subnetLong = ip2long($subnet);

        if ($ipLong === false || $subnetLong === false) {
            return false;
        }

        $bits = (int) $bits;
        $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }

    protected static function packedInCidr(string $packed, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr, 2);
        $subnetPacked    = inet_pton($subnet);

        if ($subnetPacked === false || strlen($subnetPacked) !== strlen($packed)) {
            return false;
        }

        $bits      = (int) $bits;
        $fullBytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if (substr($packed, 0, $fullBytes) !== substr($subnetPacked, 0, $fullBytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($packed[$fullBytes]) & $mask) === (ord($subnetPacked[$fullBytes]) & $mask);
    }
}
