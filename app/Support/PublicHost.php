<?php

namespace App\Support;

use Closure;

/**
 * The one check every outside request goes through (source fetching, AI
 * providers): a host is called only when each address it has is on the public
 * internet, and the request is then pinned to the address that was checked
 * (CURLOPT_RESOLVE), so a second lookup cannot swap in a private one.
 *
 * Refused: private, loopback, link-local (cloud metadata), shared carrier
 * space (100.64.0.0/10), reserved and multicast ranges, in IPv4 and IPv6.
 */
final class PublicHost
{
    /** Replaces the address lookup in tests: fn (string $host): list of addresses. */
    public static ?Closure $resolver = null;

    /** Every address of $host; an address given as the host is its own. @return list<string> */
    public static function addresses(string $host): array
    {
        $host = trim($host, '[]');
        if (self::$resolver) {
            return array_values((self::$resolver)($host));
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        return gethostbynamel($host) ?: [];
    }

    public static function isPublic(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // Multicast passes FILTER_FLAG_GLOBAL_RANGE: 224.0.0.0/4 and ff00::/8.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return (int) explode('.', $ip)[0] < 224;
        }

        return ! str_starts_with(strtolower($ip), 'ff');
    }

    /**
     * The address to connect to, or why $host may not be called:
     * ['ip' => '93.184.216.34'] or ['refused' => 'none'|'private'].
     *
     * @return array{ip?: string, refused?: 'none'|'private'}
     */
    public static function check(string $host): array
    {
        $ips = self::addresses($host);
        if ($ips === []) {
            return ['refused' => 'none'];
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return ['refused' => 'private'];
            }
        }

        return ['ip' => $ips[0]];
    }

    /** The CURLOPT_RESOLVE entry that pins $host:$port to $ip. */
    public static function pin(string $host, int $port, string $ip): string
    {
        $host = trim($host, '[]');

        return "{$host}:{$port}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip);
    }
}
