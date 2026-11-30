<?php

namespace App\Support;

/**
 * Official Cloudflare anycast ranges (https://www.cloudflare.com/ips/).
 * Origin nginx must only accept these on :80/:443 so the panel cookie
 * cannot be replayed against the raw VPS IP.
 */
class CloudflareCidrs
{
    /**
     * @return list<string>
     */
    public static function ipv4(): array
    {
        return [
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
        ];
    }

    /**
     * @return list<string>
     */
    public static function ipv6(): array
    {
        return [
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c1::/32',
            '2c0f:f248::/32',
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return array_merge(self::ipv4(), self::ipv6());
    }
}
