<?php

namespace Tests\Feature;

use App\Jobs\SwitchOfferEdgeJob;
use App\Models\Offer;
use App\Models\ProxyServer;
use App\Models\User;
use App\Services\ProxyEvacuationService;
use App\Services\ProxyPool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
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

    public function test_allocate_skips_spare(): void
    {
        $spare = $this->proxy('10.1.0.1', 'Spare', 'ok', ProxyServer::ROLE_SPARE);
        $pool = $this->proxy('10.1.0.2', 'Pool');

        $picked = app(ProxyPool::class)->allocate($this->plainOffer('two.live', 'Acme'));

        $this->assertSame($pool->id, $picked->id);
        $this->assertNotSame($spare->id, $picked->id);
    }

    public function test_spread_skips_spare(): void
    {
        $a = $this->proxy('10.1.0.1', 'Edge 1');
        $spare = $this->proxy('10.1.0.2', 'Spare', 'ok', ProxyServer::ROLE_SPARE);
        $offers = [
            $this->proxyOffer('a.live', 'Acme', $a),
            $this->proxyOffer('b.live', 'Acme', $a),
        ];

        $assignment = app(ProxyPool::class)->spread(array_map(fn (Offer $o) => $o->id, $offers));

        foreach ($assignment as $proxyId) {
            $this->assertSame($a->id, $proxyId);
            $this->assertNotSame($spare->id, $proxyId);
        }
    }

    public function test_evacuate_dumps_all_onto_spare_and_promotes(): void
    {
        Queue::fake();
        $dead = $this->proxy('10.1.0.1', 'Dead');
        $live = $this->proxy('10.1.0.2', 'Live');
        $spare = $this->proxy('10.1.0.3', 'Spare', 'ok', ProxyServer::ROLE_SPARE);
        $this->proxyOffer('a.live', 'Acme', $dead);
        $this->proxyOffer('b.live', 'Acme', $dead);
        $this->proxyOffer('c.live', 'Other', $live);

        $result = app(ProxyEvacuationService::class)->evacuate($dead);

        $this->assertTrue($result['via_spare']);
        $this->assertSame(2, $result['offers']);
        $this->assertSame([$spare->host => 2], $result['targets']);
        $this->assertSame(ProxyServer::ROLE_POOL, $spare->fresh()->role());
        $this->assertFalse($dead->fresh()->is_active);
        Queue::assertPushed(SwitchOfferEdgeJob::class, 2);
        Queue::assertPushed(SwitchOfferEdgeJob::class, fn (SwitchOfferEdgeJob $job) => $job->target === 'proxy:'.$spare->id);
        Queue::assertNotPushed(SwitchOfferEdgeJob::class, fn (SwitchOfferEdgeJob $job) => $job->target === 'proxy:'.$live->id);
    }

    public function test_evacuate_spreads_when_no_spare(): void
    {
        Queue::fake();
        $dead = $this->proxy('10.1.0.1', 'Dead');
        $a = $this->proxy('10.1.0.2', 'A');
        $b = $this->proxy('10.1.0.3', 'B');
        $this->proxyOffer('a.live', 'Acme', $dead);
        $this->proxyOffer('b.live', 'Acme', $dead);
        $this->proxyOffer('c.live', 'Acme', $dead);
        $this->proxyOffer('d.live', 'Acme', $dead);

        $result = app(ProxyEvacuationService::class)->evacuate($dead);

        $this->assertFalse($result['via_spare']);
        $this->assertSame(4, $result['offers']);
        $this->assertSame(2, $result['targets'][$a->host] ?? 0);
        $this->assertSame(2, $result['targets'][$b->host] ?? 0);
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

    public function test_rebalance_does_not_shuffle_already_even_proxies(): void
    {
        $a = $this->proxy('10.1.0.1', 'Edge 1');
        $b = $this->proxy('10.1.0.2', 'Edge 2');
        $this->proxyOffer('a.live', 'Acme', $a);
        $this->proxyOffer('b.live', 'Acme', $a);
        $this->proxyOffer('c.live', 'Acme', $b);
        $this->proxyOffer('d.live', 'Acme', $b);

        $this->assertSame([], app(ProxyPool::class)->rebalanceMoves());
    }

    public function test_rebalance_fills_empty_proxy_from_overflow_only(): void
    {
        $a = $this->proxy('10.1.0.1', 'Edge 1');
        $b = $this->proxy('10.1.0.2', 'Edge 2');
        $empty = $this->proxy('10.1.0.3', 'Edge 3');
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->proxyOffer($name.'-a.live', 'Acme', $a);
        }
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->proxyOffer($name.'-b.live', 'Acme', $b);
        }

        $moves = app(ProxyPool::class)->rebalanceMoves();
        $this->assertGreaterThanOrEqual(2, count($moves));
        foreach ($moves as $row) {
            $this->assertSame($empty->id, $row['to']->id);
            $this->assertContains($row['from'], [$a->id, $b->id]);
        }
    }

    private function proxy(
        string $host,
        string $label,
        string $health = 'ok',
        string $role = ProxyServer::ROLE_POOL,
    ): ProxyServer {
        return ProxyServer::query()->create([
            'host' => $host,
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => $label,
            'is_active' => true,
            'role' => $role,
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
