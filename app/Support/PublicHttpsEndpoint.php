<?php

namespace App\Support;

class PublicHttpsEndpoint
{
    public static function isSafe(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = self::host($endpoint);
        if ($host === '' || self::isBlockedHost($host)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublicIp($host);
        }

        // Decimal or incomplete dotted hosts (2130706433, 127.1) can point at loopback.
        if (preg_match('/^\d+(\.\d+){0,3}$/', $host) === 1) {
            return false;
        }

        return true;
    }

    public static function host(string $endpoint): string
    {
        $host = parse_url($endpoint, PHP_URL_HOST);

        return strtolower(trim(is_string($host) ? $host : '', '[]'));
    }

    public static function isPublicIp(string $ip): bool
    {
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $ip = substr($ip, 7);
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    private static function isBlockedHost(string $host): bool
    {
        return $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || $host === 'metadata.google.internal';
    }
}
