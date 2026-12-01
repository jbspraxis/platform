<?php

declare(strict_types=1);

namespace DemoGate;

/**
 * Cloudflare's published address ranges (https://www.cloudflare.com/ips/). A request whose REMOTE_ADDR is in one
 * of them came through Cloudflare, so its CF-Connecting-IP header is the visitor's address. From anywhere else
 * that header is whatever the sender typed, and is ignored. config.php may replace the list.
 */
final class CloudflareRanges
{
    public const ALL = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** Whether $ip (v4 or v6) is inside $cidr */
    public static function contains(string $cidr, string $ip): bool
    {
        [$network, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton((string) $network);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $bits = $bits === null ? strlen($netBin) * 8 : (int) $bits;
        $whole = intdiv($bits, 8);
        if (substr($ipBin, 0, $whole) !== substr($netBin, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ipBin[$whole]) & $mask) === (ord($netBin[$whole]) & $mask);
    }
}
