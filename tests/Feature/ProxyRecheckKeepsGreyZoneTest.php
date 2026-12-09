<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\CloudflareClient;
use App\Services\InfrastructureProvisioner;
use App\Support\PublicDnsLookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ProxyRecheckKeepsGreyZoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_recheck_dns_greys_live_zone_instead_of_oranging_origin_when_offer_is_on_proxy(): void
    {
        $user = User::factory()->create();
        UserSetting::query()->create([
            'user_id' => $user->id,
            'cloudflare_api_token' => 'live-token',
            'cloudflare_account_id' => 'acct-live',
        ]);
        $offer = Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'pnif.live',
            'brand' => 'Pnif',
            'domain' => 'pnif.live',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'navora',
            'status' => 'deployed',
            'deploy_panel_name' => '51.146.240.11',
            'cloudflare_api_token' => 'spare-token',
            'cloudflare_account_id' => 'acct-spare',
            'from_search_team' => false,
            'provision_infrastructure' => true,
            'infra_status' => 'ready',
            'infra_meta' => [
                'edge' => 'proxy',
                'edge_ip' => '95.170.13.113',
                'deploy_host' => '51.146.240.11',
                'cloudflare_zone_id' => 'zone-pending',
                'nameservers' => ['amber.ns.cloudflare.com', 'art.ns.cloudflare.com'],
                'dns' => 'pending',
                'dynadot_ns' => 'pending',
            ],
        ]);

        $dns = Mockery::mock(PublicDnsLookup::class);
        $dns->shouldReceive('nameservers')
            ->with('pnif.live')
            ->andReturn(['alex.ns.cloudflare.com', 'nola.ns.cloudflare.com']);
        $this->app->instance(PublicDnsLookup::class, $dns);

        $written = [];
        $cf = Mockery::mock(CloudflareClient::class);
        $cf->shouldReceive('findZone')->andReturnUsing(function (UserSetting $settings) {
            $token = CloudflareClient::normalizeApiToken($settings->cloudflare_api_token);
            if ($token === 'live-token') {
                return [
                    'zone_id' => 'zone-live',
                    'nameservers' => ['alex.ns.cloudflare.com', 'nola.ns.cloudflare.com'],
                    'status' => 'active',
                ];
            }

            return [
                'zone_id' => 'zone-pending',
                'nameservers' => ['amber.ns.cloudflare.com', 'art.ns.cloudflare.com'],
                'status' => 'pending',
            ];
        });
        $cf->shouldReceive('setRootARecords')->andReturnUsing(
            function (UserSetting $settings, string $zoneId, string $domain, string $ip, bool $proxied) use (&$written): void {
                $written[] = [
                    'zone' => $zoneId,
                    'ip' => $ip,
                    'proxied' => $proxied,
                ];
            },
        );
        $cf->shouldNotReceive('ensureRootARecord');
        $this->app->instance(CloudflareClient::class, $cf);

        app(InfrastructureProvisioner::class)->recheckDns($offer->fresh() ?? $offer);

        $this->assertSame([
            ['zone' => 'zone-live', 'ip' => '95.170.13.113', 'proxied' => false],
        ], $written);

        $offer->refresh();
        $this->assertSame('proxy', $offer->infra_meta['edge'] ?? null);
        $this->assertSame('zone-live', $offer->infra_meta['cloudflare_zone_id'] ?? null);
        $this->assertSame('done', $offer->infra_meta['dns'] ?? null);
        $this->assertSame('done', $offer->infra_meta['dynadot_ns'] ?? null);
        $this->assertSame(
            ['alex.ns.cloudflare.com', 'nola.ns.cloudflare.com'],
            $offer->infra_meta['nameservers'] ?? null,
        );
    }
}
