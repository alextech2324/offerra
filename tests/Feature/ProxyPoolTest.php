<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\ProxyServer;
use App\Models\User;
use App\Services\ProxyPool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProxyPoolTest extends TestCase
{
    use RefreshDatabase;

    public function test_allocate_prefers_fewest_of_same_brand_then_least_load(): void
    {
        $a = $this->proxy('10.1.0.1', 'Edge 1');
        $b = $this->proxy('10.1.0.2', 'Edge 2');
        $this->proxyOffer('one.live', 'Acme', $a);
        $this->proxyOffer('two.live', 'Acme', $a);
        $this->proxyOffer('three.live', 'Other', $b);

        $pool = app(ProxyPool::class);
        $fresh = $this->plainOffer('four.live', 'Acme');

        $this->assertSame($b->id, $pool->allocate($fresh)->id);
    }

    public function test_skips_down_proxy(): void
    {
        $down = $this->proxy('10.1.0.1', 'Edge 1', 'down');
        $ok = $this->proxy('10.1.0.2', 'Edge 2');
        $this->proxyOffer('one.live', 'Acme', $ok);

        $picked = app(ProxyPool::class)->allocate($this->plainOffer('two.live', 'Acme'));
        $this->assertSame($ok->id, $picked->id);
        $this->assertNotSame($down->id, $picked->id);
    }

    public function test_assign_pins_proxy_id_and_spreads_brand(): void
    {
        $a = $this->proxy('10.1.0.1', 'Edge 1');
        $b = $this->proxy('10.1.0.2', 'Edge 2');
        $this->proxyOffer('one.live', 'Acme', $a);

        $fresh = $this->plainOffer('two.live', 'Acme');
        $picked = app(ProxyPool::class)->assign($fresh);
        $fresh->refresh();

        $this->assertSame($b->id, $picked->id);
        $this->assertSame('proxy', $fresh->infra_meta['options']['edge'] ?? null);
        $this->assertSame($b->id, $fresh->infra_meta['options']['edge_proxy_id'] ?? null);
    }

    public function test_spread_splits_same_brand_across_proxies(): void
    {
        $a = $this->proxy('10.1.0.1', 'Edge 1');
        $b = $this->proxy('10.1.0.2', 'Edge 2');
        $offers = [
            $this->proxyOffer('a.live', 'Acme', $a),
            $this->proxyOffer('b.live', 'Acme', $a),
            $this->proxyOffer('c.live', 'Acme', $a),
            $this->proxyOffer('d.live', 'Acme', $a),
        ];

        $assignment = app(ProxyPool::class)->spread(array_map(fn (Offer $o) => $o->id, $offers));
        $onA = 0;
        $onB = 0;
        foreach ($assignment as $proxyId) {
            if ($proxyId === $a->id) {
                $onA++;
            }
            if ($proxyId === $b->id) {
                $onB++;
            }
        }

        $this->assertSame(2, $onA);
        $this->assertSame(2, $onB);
    }

    public function test_spread_with_current_load_fills_empty_proxy_first(): void
    {
        $a = $this->proxy('10.1.0.1', 'Edge 1');
        $b = $this->proxy('10.1.0.2', 'Edge 2');
        $this->proxyOffer('old-a.live', 'Acme', $a);
        $this->proxyOffer('old-b.live', 'Acme', $a);
        $fresh = [
            $this->plainOffer('new-1.live', 'Other'),
            $this->plainOffer('new-2.live', 'Other'),
        ];

        $assignment = app(ProxyPool::class)->spread(
            array_map(fn (Offer $o) => $o->id, $fresh),
            seedCurrentLoad: true,
        );

        foreach ($assignment as $proxyId) {
            $this->assertSame($b->id, $proxyId);
        }
    }

    public function test_rebalance_moves_only_offers_that_change_proxy(): void
    {
        $a = $this->proxy('10.1.0.1', 'Edge 1');
        $b = $this->proxy('10.1.0.2', 'Edge 2');
        $this->proxyOffer('a.live', 'Acme', $a);
        $this->proxyOffer('b.live', 'Acme', $a);
        $this->proxyOffer('c.live', 'Acme', $a);
        $this->proxyOffer('d.live', 'Acme', $a);

        $moves = app(ProxyPool::class)->rebalanceMoves();
        $this->assertCount(2, $moves);
        foreach ($moves as $row) {
            $this->assertSame($a->id, $row['from']);
            $this->assertSame($b->id, $row['to']->id);
        }
    }

    private function proxy(string $host, string $label, string $health = 'ok'): ProxyServer
    {
        return ProxyServer::query()->create([
            'host' => $host,
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => $label,
            'is_active' => true,
            'health' => ['status' => $health],
        ]);
    }

    private function proxyOffer(string $domain, string $brand, ProxyServer $proxy): Offer
    {
        $offer = $this->plainOffer($domain, $brand);
        $offer->forceFill([
            'infra_meta' => [
                'edge' => 'proxy',
                'edge_proxy_id' => $proxy->id,
                'edge_ip' => $proxy->host,
            ],
        ])->save();

        return $offer->fresh();
    }

    private function plainOffer(string $domain, string $brand): Offer
    {
        $user = User::factory()->create();
        $user->settings()->create([]);

        return Offer::query()->create([
            'user_id' => $user->id,
            'folder' => $domain,
            'brand' => $brand,
            'domain' => $domain,
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => 'deployed',
            'from_search_team' => false,
            'provision_infrastructure' => true,
        ]);
    }
}
