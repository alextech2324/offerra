<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\ProxyServer;
use RuntimeException;

/**
 * Edge-proxy pool. New proxy attachments pick the box with the fewest offers
 * of the same brand, then the least total load — same idea as OriginPool.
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
            if ($server->healthStatus() === 'down') {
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
     * Live proxy offers that should move to match a fair split.
     *
     * @return list<array{offer: Offer, from: int, to: ProxyServer}>
     */
    public function rebalanceMoves(): array
    {
        $offers = Offer::query()
            ->whereNotIn('status', ['archived', 'archiving', 'purging', 'teardown_failed'])
            ->where('infra_meta->edge', 'proxy')
            ->orderBy('id')
            ->get();

        if ($offers->isEmpty()) {
            return [];
        }

        $assignment = $this->spread($offers->pluck('id')->all());
        $moves = [];

        foreach ($offers as $offer) {
            $from = (int) ((is_array($offer->infra_meta) ? $offer->infra_meta['edge_proxy_id'] : 0) ?? 0);
            $toId = (int) ($assignment[$offer->id] ?? 0);
            if ($toId < 1 || $toId === $from) {
                continue;
            }
            $to = ProxyServer::query()->find($toId);
            if (! $to instanceof ProxyServer) {
                continue;
            }
            $moves[] = ['offer' => $offer, 'from' => $from, 'to' => $to];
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
