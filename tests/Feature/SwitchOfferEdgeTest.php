<?php

namespace Tests\Feature;

use App\Jobs\SwitchOfferEdgeJob;
use App\Models\Offer;
use App\Models\ProxyServer;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\CloudflareClient;
use App\Services\DynadotClient;
use App\Services\EdgeProxyService;
use App\Services\OriginHostService;
use App\Support\OriginSsh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class SwitchOfferEdgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_bulk_switch_queues_proxy_edge_job(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $owner->settings()->create([
            'cloudflare_api_token' => 'owner-token',
            'cloudflare_account_id' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
        ]);
        $offer = Offer::query()->create([
            'user_id' => $owner->id,
            'folder' => 'edge-me.live',
            'brand' => 'Edge',
            'domain' => 'edge-me.live',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => 'deployed',
            'from_search_team' => false,
            'provision_infrastructure' => true,
            'infra_status' => 'ready',
            'infra_meta' => [
                'cloudflare_zone_id' => 'zone-1',
                'deploy_host' => '10.0.0.8',
            ],
        ]);
        $proxy = ProxyServer::query()->create([
            'host' => '172.86.71.141',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge proxy',
            'is_active' => true,
        ]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('offers.index'))
            ->post(route('offers.bulk-action'), [
                'ids' => [$offer->id],
                'action' => 'switch_edge',
                'edge_target' => 'proxy:'.$proxy->id,
            ])
            ->assertRedirect();

        Queue::assertPushedOn('edge', SwitchOfferEdgeJob::class);
        Queue::assertPushed(SwitchOfferEdgeJob::class, function (SwitchOfferEdgeJob $job) use ($offer, $proxy) {
            return $job->offerId === $offer->id && $job->target === 'proxy:'.$proxy->id;
        });
    }

    public function test_non_admin_cannot_switch_edge(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $user->settings()->create([]);
        $offer = Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'nope.live',
            'brand' => 'Nope',
            'domain' => 'nope.live',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => 'deployed',
            'from_search_team' => false,
        ]);
        $proxy = ProxyServer::query()->create([
            'host' => '172.86.71.141',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->from(route('offers.index'))
            ->post(route('offers.bulk-action'), [
                'ids' => [$offer->id],
                'action' => 'switch_edge',
                'edge_target' => 'proxy:'.$proxy->id,
            ])
            ->assertRedirect();

        Queue::assertNothingPushed();
    }

    public function test_attach_creates_cloudflare_zone_when_offer_has_none(): void
    {
        $owner = User::factory()->create();
        $owner->settings()->create([
            'cloudflare_api_token' => 'owner-token',
            'cloudflare_account_id' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'dynadot_api_key' => 'dyn-key',
        ]);
        $offer = Offer::query()->create([
            'user_id' => $owner->id,
            'folder' => 'vertexinviolex.com',
            'brand' => 'Vertex Inviolex',
            'domain' => 'vertexinviolex.com',
            'geo' => 'AU',
            'lang' => 'en',
            'template' => 'lumen',
            'status' => 'deployed',
            'from_search_team' => false,
            'cloudflare_api_token' => 'offer-token',
            'cloudflare_account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'cloudflare_account_name' => 'Fuegodorn',
            'infra_meta' => [
                'deploy_host' => '81.180.92.59',
            ],
        ]);
        $proxy = ProxyServer::query()->create([
            'host' => '172.86.71.141',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge proxy',
            'is_active' => true,
        ]);

        $origin = Mockery::mock(OriginHostService::class);
        $origin->shouldReceive('originIpForOffer')->once()->andReturn('81.180.92.59');

        $ssh = Mockery::mock(OriginSsh::class);
        $helperHash = hash('sha256', EdgeProxyService::helperScript());
        $ssh->shouldReceive('upload')->once();
        $ssh->shouldReceive('exec')->andReturnUsing(function () use ($helperHash) {
            $cmd = func_get_arg(4);
            if (is_string($cmd) && str_contains($cmd, 'sha256sum')) {
                return $helperHash;
            }

            return 'BOUND vertexinviolex.com';
        });

        $cloudflare = Mockery::mock(CloudflareClient::class);
        $cloudflare->shouldReceive('findZone')->andReturn(null);
        $cloudflare->shouldReceive('ensureZone')
            ->once()
            ->andReturnUsing(function (UserSetting $settings) {
                $this->assertSame('offer-token', $settings->cloudflare_api_token);
                $this->assertSame('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $settings->cloudflare_account_id);

                return [
                    'zone_id' => 'zone-vertex',
                    'nameservers' => ['pam.ns.cloudflare.com', 'randy.ns.cloudflare.com'],
                    'status' => 'pending',
                ];
            });
        $cloudflare->shouldReceive('setRootARecords')
            ->once()
            ->withArgs(function (UserSetting $settings, string $zoneId, string $domain, string $ip, bool $proxied) {
                return $zoneId === 'zone-vertex'
                    && $domain === 'vertexinviolex.com'
                    && $ip === '172.86.71.141'
                    && $proxied === false;
            });

        $dynadot = Mockery::mock(DynadotClient::class);
        $dynadot->shouldReceive('setNameservers')
            ->once()
            ->withArgs(function (UserSetting $settings, string $domain, array $ns) {
                return $domain === 'vertexinviolex.com'
                    && $ns === ['pam.ns.cloudflare.com', 'randy.ns.cloudflare.com'];
            });

        $this->app->instance(OriginHostService::class, $origin);
        $this->app->instance(OriginSsh::class, $ssh);
        $this->app->instance(CloudflareClient::class, $cloudflare);
        $this->app->instance(DynadotClient::class, $dynadot);
        $this->app->forgetInstance(EdgeProxyService::class);

        app(EdgeProxyService::class)->attach($offer->fresh(), $proxy);

        $offer->refresh();
        $this->assertSame('proxy', $offer->infra_meta['edge'] ?? null);
        $this->assertSame('zone-vertex', $offer->infra_meta['cloudflare_zone_id'] ?? null);
        $this->assertSame($proxy->id, $offer->infra_meta['edge_proxy_id'] ?? null);
        $this->assertNull($offer->infra_error);
    }

    public function test_attach_falls_back_to_dynadot_dns_when_cloudflare_blocks_the_domain(): void
    {
        $owner = User::factory()->create();
        $owner->settings()->create([
            'cloudflare_api_token' => 'owner-token',
            'cloudflare_account_id' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'dynadot_api_key' => 'dyn-key',
        ]);
        $offer = Offer::query()->create([
            'user_id' => $owner->id,
            'folder' => 'fidata-capitovia.site',
            'brand' => 'Fidata',
            'domain' => 'fidata-capitovia.site',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'lumen',
            'status' => 'deployed',
            'from_search_team' => false,
            'infra_status' => 'failed',
            'infra_error' => 'Cloudflare заблокував цей домен на всіх акаунтах. Зміна Cloudflare не створить зону — потрібен інший домен.',
            'infra_meta' => [
                'deploy_host' => '10.0.0.8',
                'edge' => 'cloudflare',
            ],
        ]);
        $proxy = ProxyServer::query()->create([
            'host' => '172.86.71.141',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge proxy',
            'is_active' => true,
        ]);

        $origin = Mockery::mock(OriginHostService::class);
        $origin->shouldReceive('originIpForOffer')->once()->andReturn('10.0.0.8');

        $ssh = Mockery::mock(OriginSsh::class);
        $helperHash = hash('sha256', EdgeProxyService::helperScript());
        $ssh->shouldReceive('upload')->never();
        $ssh->shouldReceive('exec')->andReturnUsing(function () use ($helperHash) {
            $cmd = func_get_arg(4);
            if (is_string($cmd) && str_contains($cmd, 'sha256sum')) {
                return $helperHash;
            }

            return 'BOUND fidata-capitovia.site -> 10.0.0.8 cert=0';
        });

        $cloudflare = Mockery::mock(CloudflareClient::class);
        $cloudflare->shouldReceive('ensureZone')
            ->once()
            ->andThrow(new \RuntimeException(
                'Cloudflare заблокував цей домен на всіх акаунтах. Зміна Cloudflare не створить зону — потрібен інший домен.',
            ));
        $cloudflare->shouldReceive('setRootARecords')->never();

        $dynadot = Mockery::mock(DynadotClient::class);
        $dynadot->shouldReceive('setNameservers')
            ->once()
            ->withArgs(function (UserSetting $settings, string $domain, array $ns) {
                return $domain === 'fidata-capitovia.site'
                    && $ns === DynadotClient::PARKING_NAMESERVERS;
            });
        $dynadot->shouldReceive('setHostedARecords')
            ->once()
            ->withArgs(function (UserSetting $settings, string $domain, string $ip) {
                return $domain === 'fidata-capitovia.site' && $ip === '172.86.71.141';
            });

        $this->app->instance(OriginHostService::class, $origin);
        $this->app->instance(OriginSsh::class, $ssh);
        $this->app->instance(CloudflareClient::class, $cloudflare);
        $this->app->instance(DynadotClient::class, $dynadot);
        $this->app->forgetInstance(EdgeProxyService::class);

        app(EdgeProxyService::class)->attach($offer->fresh(), $proxy);

        $offer->refresh();
        $this->assertSame('proxy', $offer->infra_meta['edge'] ?? null);
        $this->assertSame('dynadot', $offer->infra_meta['dns_provider'] ?? null);
        $this->assertSame('blocked', $offer->infra_meta['cloudflare'] ?? null);
        $this->assertArrayNotHasKey('cloudflare_zone_id', $offer->infra_meta ?? []);
        $this->assertSame($proxy->id, $offer->infra_meta['edge_proxy_id'] ?? null);
        $this->assertNull($offer->infra_error);
        $this->assertSame('ready', $offer->infra_status);
    }

    public function test_attach_skips_dynadot_set_ns_for_online_tld(): void
    {
        $owner = User::factory()->create();
        $owner->settings()->create([
            'cloudflare_api_token' => 'owner-token',
            'cloudflare_account_id' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            'dynadot_api_key' => 'dyn-key',
        ]);
        $offer = Offer::query()->create([
            'user_id' => $owner->id,
            'folder' => 'fidata-capitovia.online',
            'brand' => 'Fidata',
            'domain' => 'fidata-capitovia.online',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'lumen',
            'status' => 'deployed',
            'from_search_team' => false,
            'infra_meta' => [
                'deploy_host' => '10.0.0.8',
                'dns_provider' => 'dynadot',
                'cloudflare' => 'blocked',
            ],
        ]);
        $proxy = ProxyServer::query()->create([
            'host' => '172.86.71.141',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'is_active' => true,
        ]);

        $origin = Mockery::mock(OriginHostService::class);
        $origin->shouldReceive('originIpForOffer')->once()->andReturn('10.0.0.8');

        $ssh = Mockery::mock(OriginSsh::class);
        $helperHash = hash('sha256', EdgeProxyService::helperScript());
        $ssh->shouldReceive('upload')->never();
        $ssh->shouldReceive('exec')->andReturnUsing(function () use ($helperHash) {
            $cmd = func_get_arg(4);
            if (is_string($cmd) && str_contains($cmd, 'sha256sum')) {
                return $helperHash;
            }

            return 'BOUND fidata-capitovia.online cert=0';
        });

        $cloudflare = Mockery::mock(CloudflareClient::class);
        $cloudflare->shouldReceive('ensureZone')->never();

        $dynadot = Mockery::mock(DynadotClient::class);
        $dynadot->shouldReceive('setNameservers')->never();
        $dynadot->shouldReceive('setHostedARecords')
            ->once()
            ->withArgs(function (UserSetting $settings, string $domain, string $ip) {
                return $domain === 'fidata-capitovia.online' && $ip === '172.86.71.141';
            });

        $this->app->instance(OriginHostService::class, $origin);
        $this->app->instance(OriginSsh::class, $ssh);
        $this->app->instance(CloudflareClient::class, $cloudflare);
        $this->app->instance(DynadotClient::class, $dynadot);
        $this->app->forgetInstance(EdgeProxyService::class);

        app(EdgeProxyService::class)->attach($offer->fresh(), $proxy);

        $offer->refresh();
        $this->assertSame('skipped_parking_tld', $offer->infra_meta['dynadot_ns'] ?? null);
        $this->assertSame('proxy', $offer->infra_meta['edge'] ?? null);
    }

    public function test_busy_proxy_does_not_mark_offer_failed(): void
    {
        $owner = User::factory()->create();
        $owner->settings()->create([]);
        $offer = Offer::query()->create([
            'user_id' => $owner->id,
            'folder' => 'busy-edge.live',
            'brand' => 'Busy',
            'domain' => 'busy-edge.live',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => 'deployed',
            'from_search_team' => false,
            'provision_infrastructure' => true,
            'infra_status' => 'ready',
            'infra_meta' => ['deploy_host' => '10.0.0.8'],
        ]);
        $proxy = ProxyServer::query()->create([
            'host' => '172.86.71.141',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'is_active' => true,
        ]);

        $edge = Mockery::mock(EdgeProxyService::class);
        $edge->shouldReceive('attach')
            ->once()
            ->andThrow(new \RuntimeException('Проксі зараз зайнятий іншим доменом — повторіть.'));

        (new SwitchOfferEdgeJob($offer->id, 'proxy:'.$proxy->id))->handle($edge);

        $offer->refresh();
        $this->assertNull($offer->infra_error);
        $this->assertArrayNotHasKey('edge_error', is_array($offer->infra_meta) ? $offer->infra_meta : []);
    }

    public function test_cloudflare_resolve_timeout_does_not_mark_offer_failed(): void
    {
        $owner = User::factory()->create();
        $owner->settings()->create([]);
        $offer = Offer::query()->create([
            'user_id' => $owner->id,
            'folder' => 'cf-timeout.live',
            'brand' => 'Timeout',
            'domain' => 'cf-timeout.live',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => 'deployed',
            'from_search_team' => false,
            'provision_infrastructure' => true,
            'infra_status' => 'ready',
            'infra_meta' => ['deploy_host' => '10.0.0.8', 'edge' => 'proxy', 'edge_proxy_id' => 1],
        ]);
        $proxy = ProxyServer::query()->create([
            'host' => '192.142.46.149',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'is_active' => true,
        ]);

        $edge = Mockery::mock(EdgeProxyService::class);
        $edge->shouldReceive('attach')
            ->once()
            ->andThrow(new \RuntimeException('cURL error 28: Resolving timed out after 10000 milliseconds for https://api.cloudflare.com/client/v4/zones/x/dns_records?type=A&name=cf-timeout.live'));

        (new SwitchOfferEdgeJob($offer->id, 'proxy:'.$proxy->id))->handle($edge);

        $offer->refresh();
        $this->assertNull($offer->infra_error);
        $this->assertArrayNotHasKey('edge_error', is_array($offer->infra_meta) ? $offer->infra_meta : []);
    }
}
