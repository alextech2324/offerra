<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\ProxyServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfferEdgeFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_offers_index_lists_proxies_and_filters_by_specific_proxy(): void
    {
        $user = User::factory()->create();
        $edgeOne = ProxyServer::query()->create([
            'host' => '10.0.0.11',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge 1',
            'is_active' => true,
        ]);
        $edgeTwo = ProxyServer::query()->create([
            'host' => '10.0.0.12',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge 2',
            'is_active' => true,
        ]);

        $this->makeOffer($user, 'on-edge-one.live', [
            'edge' => 'proxy',
            'edge_proxy_id' => $edgeOne->id,
            'edge_ip' => $edgeOne->host,
        ]);
        $this->makeOffer($user, 'on-edge-two.live', [
            'edge' => 'proxy',
            'edge_proxy_id' => $edgeTwo->id,
            'edge_ip' => $edgeTwo->host,
        ]);
        $this->makeOffer($user, 'on-cloudflare.live', [
            'cloudflare_zone_id' => 'zone-cf',
        ]);

        $this->actingAs($user)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Index')
                ->has('filterOptions.proxies', 2)
                ->where('filterOptions.proxies.0.label', 'Edge 1')
                ->has('offers.data', 3));

        $this->actingAs($user)
            ->get(route('offers.index', ['edge' => 'proxy:'.$edgeTwo->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Index')
                ->where('filters.edge', 'proxy:'.$edgeTwo->id)
                ->has('offers.data', 1)
                ->where('offers.data.0.domain', 'on-edge-two.live'));

        $this->actingAs($user)
            ->get(route('offers.index', ['edge' => 'proxy']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('offers.data', 2));

        $this->actingAs($user)
            ->get(route('offers.index', ['edge' => 'cloudflare']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('offers.data', 1)
                ->where('offers.data.0.domain', 'on-cloudflare.live'));
    }

    public function test_offers_index_matches_proxy_id_stored_under_options(): void
    {
        $user = User::factory()->create();
        $proxy = ProxyServer::query()->create([
            'host' => '10.0.0.21',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge 3',
            'is_active' => true,
        ]);

        $this->makeOffer($user, 'options-proxy.live', [
            'edge' => 'proxy',
            'options' => ['edge_proxy_id' => $proxy->id],
        ]);
        $this->makeOffer($user, 'other.live', [
            'edge' => 'proxy',
            'edge_proxy_id' => 999,
        ]);

        $this->actingAs($user)
            ->get(route('offers.index', ['edge' => 'proxy:'.$proxy->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('offers.data', 1)
                ->where('offers.data.0.domain', 'options-proxy.live'));
    }

    public function test_archive_filters_by_specific_proxy(): void
    {
        $user = User::factory()->create();
        $proxy = ProxyServer::query()->create([
            'host' => '10.0.0.31',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge 4',
            'is_active' => false,
        ]);

        $this->makeOffer($user, 'archived-on-proxy.live', [
            'edge' => 'proxy',
            'edge_proxy_id' => $proxy->id,
            'edge_ip' => $proxy->host,
        ], [
            'status' => 'archived',
            'archived_at' => now(),
        ]);
        $this->makeOffer($user, 'archived-cf.live', [
            'cloudflare_zone_id' => 'zone-cf',
        ], [
            'status' => 'archived',
            'archived_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('offers.archive.index', ['edge' => 'proxy:'.$proxy->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Archive')
                ->has('offers.data', 1)
                ->where('offers.data.0.domain', 'archived-on-proxy.live'));
    }

    public function test_invalid_edge_filter_is_ignored(): void
    {
        $user = User::factory()->create();
        $this->makeOffer($user, 'plain.live', []);

        $this->actingAs($user)
            ->get(route('offers.index', ['edge' => 'proxy:nope']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.edge', '')
                ->has('offers.data', 1));
    }

    /**
     * @param  array<string, mixed>  $infraMeta
     * @param  array<string, mixed>  $overrides
     */
    private function makeOffer(User $user, string $domain, array $infraMeta, array $overrides = []): Offer
    {
        return Offer::query()->create(array_merge([
            'user_id' => $user->id,
            'folder' => $domain,
            'brand' => 'Filter',
            'domain' => $domain,
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => 'deployed',
            'from_search_team' => false,
            'provision_infrastructure' => true,
            'infra_status' => 'ready',
            'infra_meta' => $infraMeta,
        ], $overrides));
    }
}
