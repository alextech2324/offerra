<?php

namespace App\Support;

use App\Models\Offer;
use App\Models\UserSetting;

class InfrastructureOptions
{
    public const INPUT_KEYS = [
        'infra_cloudflare_zone',
        'infra_cloudflare_dns',
        'infra_dynadot_ns',
        'infra_cloudflare_ssl',
        'infra_cloudflare_https',
        'infra_cloudflare_www_redirect',
        'infra_cloudflare_challenge',
    ];

    public const META_KEYS = [
        'cloudflare_zone',
        'cloudflare_dns',
        'dynadot_ns',
        'cloudflare_ssl',
        'cloudflare_https',
        'cloudflare_www_redirect',
        'cloudflare_challenge',
    ];

    public const EDGE_CLOUDFLARE = 'cloudflare';

    public const EDGE_PROXY = 'proxy';

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            ...array_fill_keys(self::META_KEYS, true),
            'cloudflare_challenge' => false,
            'edge' => self::EDGE_CLOUDFLARE,
            'edge_proxy_id' => 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function fromInput(array $input): array
    {
        $map = [
            'infra_cloudflare_zone' => 'cloudflare_zone',
            'infra_cloudflare_dns' => 'cloudflare_dns',
            'infra_dynadot_ns' => 'dynadot_ns',
            'infra_cloudflare_ssl' => 'cloudflare_ssl',
            'infra_cloudflare_https' => 'cloudflare_https',
            'infra_cloudflare_www_redirect' => 'cloudflare_www_redirect',
            'infra_cloudflare_challenge' => 'cloudflare_challenge',
        ];

        $options = ['edge' => self::EDGE_CLOUDFLARE, 'edge_proxy_id' => 0];

        foreach ($map as $inputKey => $metaKey) {
            $options[$metaKey] = (bool) ($input[$inputKey] ?? false);
        }

        $edgeRaw = trim((string) ($input['infra_edge'] ?? ''));
        if (preg_match('/^proxy:(\d+)$/', $edgeRaw, $m) === 1 && (int) $m[1] > 0) {
            self::applyProxyEdge($options, (int) $m[1]);
        } elseif ($edgeRaw === self::EDGE_PROXY || $edgeRaw === 'proxy:auto') {
            self::applyProxyEdge($options, 0);
        }

        return $options;
    }

    /**
     * Create/restore: user setting wins over the wizard's leftover infra_edge=cloudflare.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function fromSettingsAndInput(?UserSetting $settings, array $input): array
    {
        $options = self::fromInput($input);
        $preferred = $settings?->preferredEdge() ?? self::EDGE_CLOUDFLARE;
        if ($preferred === self::EDGE_PROXY) {
            self::applyProxyEdge($options, (int) ($options['edge_proxy_id'] ?? 0));
        }

        return $options;
    }

    /**
     * Default infra for a user's preferred edge (create/restore).
     *
     * @return array<string, mixed>
     */
    public static function fromPreferredEdge(string $edge = self::EDGE_CLOUDFLARE): array
    {
        $options = self::defaults();
        if ($edge === self::EDGE_PROXY) {
            self::applyProxyEdge($options, 0);

            return $options;
        }

        $options['edge'] = self::EDGE_CLOUDFLARE;
        $options['edge_proxy_id'] = 0;

        return $options;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private static function applyProxyEdge(array &$options, int $proxyId): void
    {
        $options['edge'] = self::EDGE_PROXY;
        $options['edge_proxy_id'] = $proxyId;
        $options['cloudflare_zone'] = true;
        $options['cloudflare_dns'] = false;
        $options['dynadot_ns'] = true;
        $options['cloudflare_ssl'] = false;
        $options['cloudflare_https'] = false;
        $options['cloudflare_www_redirect'] = false;
        $options['cloudflare_challenge'] = false;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @return array<string, mixed>
     */
    public static function fromMeta(?array $meta): array
    {
        $stored = is_array($meta['options'] ?? null) ? $meta['options'] : [];
        $options = self::defaults();

        foreach (self::META_KEYS as $key) {
            if (array_key_exists($key, $stored)) {
                $options[$key] = (bool) $stored[$key];
            }
        }

        $edge = (string) ($stored['edge'] ?? ($meta['edge'] ?? self::EDGE_CLOUDFLARE));
        $options['edge'] = $edge === self::EDGE_PROXY ? self::EDGE_PROXY : self::EDGE_CLOUDFLARE;
        $options['edge_proxy_id'] = (int) ($stored['edge_proxy_id'] ?? ($meta['edge_proxy_id'] ?? 0));

        return $options;
    }

    public static function forOffer(Offer $offer): array
    {
        if (! $offer->provision_infrastructure) {
            return [
                ...array_fill_keys(self::META_KEYS, false),
                'edge' => self::EDGE_CLOUDFLARE,
                'edge_proxy_id' => 0,
            ];
        }

        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];

        if ($meta === [] || ! isset($meta['options'])) {
            return self::defaults();
        }

        return self::fromMeta($meta);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function anyEnabled(array $options): bool
    {
        if (self::wantsProxy($options)) {
            return true;
        }

        foreach (self::META_KEYS as $key) {
            if ($options[$key] ?? false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function wantsProxy(array $options): bool
    {
        return ($options['edge'] ?? '') === self::EDGE_PROXY;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function needsCloudflareZone(array $options): bool
    {
        return self::wantsProxy($options)
            || ($options['cloudflare_zone'] ?? false)
            || ($options['cloudflare_dns'] ?? false)
            || ($options['cloudflare_ssl'] ?? false)
            || ($options['cloudflare_https'] ?? false)
            || ($options['cloudflare_www_redirect'] ?? false)
            || ($options['cloudflare_challenge'] ?? false)
            || ($options['dynadot_ns'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function needsDnsWait(array $options): bool
    {
        return self::wantsProxy($options)
            || ($options['cloudflare_zone'] ?? false)
            || ($options['dynadot_ns'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function needsCloudflareEdge(array $options): bool
    {
        return ($options['cloudflare_ssl'] ?? false)
            || ($options['cloudflare_https'] ?? false)
            || ($options['cloudflare_www_redirect'] ?? false)
            || ($options['cloudflare_challenge'] ?? false);
    }
}
