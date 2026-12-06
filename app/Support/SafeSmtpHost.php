<?php

namespace App\Support;

/**
 * Validates tenant-controlled SMTP hostnames against private/loopback/metadata SSRF targets.
 */
final class SafeSmtpHost
{
    private const BLOCKED_SUFFIXES = [
        '.localhost',
        '.local',
        '.internal',
        '.arpa',
        '.localdomain',
        '.lan',
        '.home',
    ];

    private const BLOCKED_EXACT = [
        'localhost',
        'ip6-localhost',
        'ip6-loopback',
        'metadata.google.internal',
        'metadata',
    ];

    public static function isSafe(?string $rawHost): bool
    {
        if ($rawHost === null || trim($rawHost) === '') {
            return true;
        }
        $host = strtolower(trim($rawHost));
        if (strlen($host) > 255 || preg_match('/[\x00-\x20\x7f\/\\\\@?#:]/', $host)) {
            return false;
        }
        $host = rtrim($host, '.');
        if ($host === '' || in_array($host, self::BLOCKED_EXACT, true)) {
            return false;
        }
        foreach (self::BLOCKED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        // Literal IPv4 / IPv6 address must be globally routable (not private/loopback/link-local/reserved).
        $unwrapped = trim($host, '[]');
        if (filter_var($unwrapped, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($unwrapped);
        }

        if (! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }

        // If the hostname resolves in DNS, ensure every returned IP is public.
        $ips = @gethostbynamel($host);
        if (is_array($ips) && $ips !== []) {
            foreach ($ips as $ip) {
                if (! self::isPublicIp($ip)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        // Reject IPv4 multicast/broadcast (>= 224.0.0.0) and CGNAT (100.64.0.0/10)
        if (strlen($packed) === 4) {
            $first = ord($packed[0]);
            $second = ord($packed[1]);
            if ($first >= 224 || $first === 0 || ($first === 100 && $second >= 64 && $second <= 127)) {
                return false;
            }
        }

        return true;
    }
}
