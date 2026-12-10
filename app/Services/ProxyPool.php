<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\ProxyServer;
use App\Support\InfrastructureOptions;
use App\Support\OriginRebalancePlanner;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Edge-proxy pool. New proxy attachments pick the box with the fewest offers
 * of the same brand, then the least total load — same idea as OriginPool.
 * Spares stay warm and idle until a box dies — then evacuation dumps onto the spare
 * and promotes it into the pool. No spare: spread across remaining pool boxes.
 * An offer stays on its edge_proxy_id until an admin, rebalance, or auto-evac moves it.
 */
class ProxyPool
{
    /**
     * @return list<array{server: ProxyServer, offers: int}>
     */
    public function candidates(?int $excludeId = null): array
    {
        $rows = [];

        foreach (ProxyServer::activeForSwitch() as $server) {
            if ($excludeId !== null && (int) $server->id === $excludeId) {
                continue;
            }
            if (! $server->acceptsNewOffers()) {
                continue;
            }
            $rows[] = ['server' => $server, 'offers' => $server->offerCount()];
        }

        return $rows;
    }

    public function allocate(?Offer $offer = null, ?int $excludeId = null): ProxyServer
    {
        $candidates = $this->candidates($excludeId);
        if ($candidates === []) {
            throw new RuntimeException('Немає доступних проксі в пулі.');
        }

        $brandOnProxy = [];
        if ($offer !== null) {
            $brandOnProxy = $this->brandCountsByProxy((string) ($offer->brand ?? ''));
        }

        return $this->pickCandidate($candidates, $brandOnProxy);
    }

    public function hasCapacity(): bool
    {
        return $this->candidates() !== [];
    }

    /**
     * Warm spare that can absorb a dead pool box. Least loaded, then lowest id.
     */
    public function pickSpare(?int $excludeId = null): ?ProxyServer
    {
        $best = null;
        $bestLoad = null;

        foreach (ProxyServer::activeForSwitch() as $server) {
            if ($excludeId !== null && (int) $server->id === $excludeId) {
                continue;
            }
            if ($server->role() !== ProxyServer::ROLE_SPARE) {
                continue;
            }
            if ($server->healthStatus() === 'down') {
                continue;
            }

            $load = $server->offerCount();
            if (
                $best === null
                || $load < $bestLoad
                || ($load === $bestLoad && (int) $server->id < (int) $best->id)
            ) {
                $best = $server;
                $bestLoad = $load;
            }
        }

        return $best;
    }

    public function promoteToPool(ProxyServer $server): void
    {
        if ($server->role() === ProxyServer::ROLE_POOL) {
            return;
        }

        $server->forceFill(['role' => ProxyServer::ROLE_POOL])->save();
    }

    /**
     * Live pool or a healthy spare — enough to evacuate off $excludeId.
     */
    public function hasEvacTarget(?int $excludeId = null): bool
    {
        return $this->pickSpare($excludeId) !== null
            || $this->candidates($excludeId) !== [];
    }

    public function boundProxyId(Offer $offer): int
    {
        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        $fromMeta = (int) ($meta['edge_proxy_id'] ?? 0);
        if ($fromMeta > 0) {
            return $fromMeta;
        }

        $options = is_array($meta['options'] ?? null) ? $meta['options'] : [];

        return (int) ($options['edge_proxy_id'] ?? 0);
    }

    public function assign(Offer $offer): ProxyServer
    {
        return Cache::lock('proxy-pool-allocate', 20)->block(25, function () use ($offer) {
            $offer->refresh();

            $bound = $this->usableBound($offer);
            if ($bound !== null) {
                return $bound;
            }

            $server = $this->allocate($offer);
            $this->bind($offer, $server);

            return $server;
        });
    }

    public function bind(Offer $offer, ProxyServer $server): void
    {
        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        $options = is_array($meta['options'] ?? null) ? $meta['options'] : [];
        $options['edge'] = InfrastructureOptions::EDGE_PROXY;
        $options['edge_proxy_id'] = (int) $server->id;
        $options['cloudflare_zone'] = true;
        $options['cloudflare_dns'] = false;
        $options['dynadot_ns'] = true;
        $options['cloudflare_ssl'] = false;
        $options['cloudflare_https'] = false;
        $options['cloudflare_www_redirect'] = false;
        $options['cloudflare_challenge'] = false;
        $meta['options'] = $options;

        $offer->forceFill(['infra_meta' => $meta])->save();
    }

    private function usableBound(Offer $offer): ?ProxyServer
    {
        $id = $this->boundProxyId($offer);
        if ($id < 1) {
            return null;
        }

        $server = ProxyServer::query()->find($id);
        if ($server && $server->is_active && $server->hasSshCredentials() && $server->healthStatus() !== 'down') {
            return $server;
        }

        return null;
    }

    /**
     * Fair split of these offer ids across live proxies (brand, then load).
     * Starts from zero so a rebalance actually moves half off a saturated box.
     * Pass $seedCurrentLoad so a bulk attach fills empty boxes first.
     *
     * @param  list<int>  $offerIds
     * @return array<int, int> offer id => proxy id
     */
    public function spread(array $offerIds, ?int $excludeId = null, bool $seedCurrentLoad = false): array
    {
        $candidates = $this->candidates($excludeId);
        if ($candidates === []) {
            throw new RuntimeException('Немає доступних проксі в пулі.');
        }

        $load = [];
        foreach ($candidates as $row) {
            $load[(int) $row['server']->id] = 0;
        }
        if ($seedCurrentLoad) {
            $load = $this->currentLoadsByProxyId($load);
        }

        $offers = Offer::query()
            ->whereIn('id', $offerIds)
            ->get(['id', 'brand'])
            ->keyBy('id');

        $brandLoads = [];
        $assignment = [];

        foreach ($offerIds as $offerId) {
            $offerId = (int) $offerId;
            $brandKey = mb_strtolower(trim((string) ($offers->get($offerId)?->brand ?? '')));
            if ($brandKey !== '' && ! isset($brandLoads[$brandKey])) {
                $brandLoads[$brandKey] = [];
            }

            $eligible = [];
            foreach ($candidates as $row) {
                $id = (int) $row['server']->id;
                $eligible[] = ['server' => $row['server'], 'offers' => $load[$id]];
            }

            $loadValues = array_values($load);
            $loadSpread = $loadValues === [] ? 0 : (max($loadValues) - min($loadValues));
            $brandForPick = ($seedCurrentLoad && $loadSpread > 0)
                ? []
                : ($brandLoads[$brandKey] ?? []);
            $target = $this->pickCandidate($eligible, $brandForPick);
            $targetId = (int) $target->id;
            $assignment[$offerId] = $targetId;
            $load[$targetId] = ($load[$targetId] ?? 0) + 1;
            if ($brandKey !== '') {
                $brandLoads[$brandKey][$targetId] = (int) ($brandLoads[$brandKey][$targetId] ?? 0) + 1;
            }
        }

        return $assignment;
    }

    /**
     * Peel overflow onto emptier pool boxes. Keeps an offer on its current
     * proxy unless that box is over the fair target — unlike spread-from-zero,
     * which would reshuffle almost every domain.
     *
     * @return list<array{offer: Offer, from: int, to: ProxyServer}>
     */
    public function rebalanceMoves(): array
    {
        $candidates = $this->candidates();
        if (count($candidates) < 2) {
            return [];
        }

        $servers = [];
        $hosts = [];
        foreach ($candidates as $row) {
            $id = (int) $row['server']->id;
            $servers[$id] = $row['server'];
            $hosts[] = (string) $id;
        }

        $offers = Offer::query()
            ->whereNotIn('status', ['archived', 'archiving', 'purging', 'teardown_failed'])
            ->where('infra_meta->edge', 'proxy')
            ->orderBy('id')
            ->get();

        if ($offers->isEmpty()) {
            return [];
        }

        $rows = [];
        $byOfferId = [];
        foreach ($offers as $offer) {
            $from = (int) ((is_array($offer->infra_meta) ? $offer->infra_meta['edge_proxy_id'] : 0) ?? 0);
            if (! isset($servers[$from])) {
                continue;
            }
            $byOfferId[(int) $offer->id] = $offer;
            $rows[] = [
                'id' => (int) $offer->id,
                'brand' => (string) ($offer->brand ?? ''),
                'host' => (string) $from,
            ];
        }

        $moves = [];
        foreach (OriginRebalancePlanner::plan($hosts, $rows) as $move) {
            $offer = $byOfferId[(int) $move['id']] ?? null;
            $to = $servers[(int) $move['to']] ?? null;
            if ($offer === null || $to === null) {
                continue;
            }
            $moves[] = [
                'offer' => $offer,
                'from' => (int) $move['from'],
                'to' => $to,
            ];
        }

        return $moves;
    }

    /**
     * @param  array<int, int>  $load
     * @return array<int, int>
     */
    private function currentLoadsByProxyId(array $load): array
    {
        Offer::query()
            ->whereNotIn('status', ['archived', 'archiving', 'purging', 'teardown_failed'])
            ->where('infra_meta->edge', 'proxy')
            ->orderBy('id')
            ->select(['id', 'infra_meta'])
            ->chunkById(500, function ($chunk) use (&$load): void {
                foreach ($chunk as $offer) {
                    $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
                    $id = (int) ($meta['edge_proxy_id'] ?? 0);
                    if ($id > 0 && array_key_exists($id, $load)) {
                        $load[$id]++;
                    }
                }
            });

        return $load;
    }

    /**
     * @return array<int, int> proxy id => count
     */
    public function brandCountsByProxy(string $brand): array
    {
        $key = mb_strtolower(trim($brand));
        if ($key === '') {
            return [];
        }

        $counts = [];
        Offer::query()
            ->whereNotIn('status', ['archived', 'archiving', 'purging', 'teardown_failed'])
            ->whereRaw('LOWER(TRIM(brand)) = ?', [$key])
            ->where('infra_meta->edge', 'proxy')
            ->orderBy('id')
            ->select(['id', 'infra_meta'])
            ->chunkById(500, function ($chunk) use (&$counts): void {
                foreach ($chunk as $offer) {
                    $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
                    $id = (int) ($meta['edge_proxy_id'] ?? 0);
                    if ($id < 1) {
                        continue;
                    }
                    $counts[$id] = ($counts[$id] ?? 0) + 1;
                }
            });

        return $counts;
    }

    /**
     * @param  list<array{server: ProxyServer, offers: int}>  $candidates
     * @param  array<int, int>  $brandOnProxy
     */
    private function pickCandidate(array $candidates, array $brandOnProxy = []): ProxyServer
    {
        $best = null;
        $bestBrand = null;
        $bestLoad = null;

        foreach ($candidates as $row) {
            $id = (int) $row['server']->id;
            $brandN = (int) ($brandOnProxy[$id] ?? 0);
            $load = (int) $row['offers'];

            if (
                $best === null
                || $brandN < $bestBrand
                || ($brandN === $bestBrand && $load < $bestLoad)
                || ($brandN === $bestBrand && $load === $bestLoad && $id < (int) $best->id)
            ) {
                $best = $row['server'];
                $bestBrand = $brandN;
                $bestLoad = $load;
            }
        }

        if ($best === null) {
            throw new RuntimeException('Немає доступних проксі в пулі.');
        }

        return $best;
    }
}
