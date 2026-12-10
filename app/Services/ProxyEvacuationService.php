<?php

namespace App\Services;

use App\Jobs\SwitchOfferEdgeJob;
use App\Models\Offer;
use App\Models\ProxyServer;
use Illuminate\Support\Facades\Log;

/**
 * Move every live proxy offer off one edge box.
 * A healthy spare takes the whole load (and is promoted into the pool).
 * With no spare, spread across the remaining working boxes as usual.
 */
class ProxyEvacuationService
{
    public function __construct(
        private readonly ProxyPool $pool,
    ) {}

    /**
     * @return list<int>
     */
    public function offerIdsOn(ProxyServer $server): array
    {
        $id = (int) $server->id;
        $host = trim((string) $server->host);
        $ids = [];

        Offer::query()
            ->whereNotIn('status', ['archived', 'archiving', 'purging', 'teardown_failed'])
            ->orderBy('id')
            ->select(['id', 'infra_meta'])
            ->chunkById(500, function ($chunk) use (&$ids, $id, $host): void {
                foreach ($chunk as $offer) {
                    if ($this->offerIsOn($offer, $id, $host)) {
                        $ids[] = (int) $offer->id;
                    }
                }
            });

        return $ids;
    }

    /**
     * @return array{offers: int, targets: array<string, int>, queued: int, via_spare: bool}
     */
    public function evacuate(ProxyServer $server, bool $deactivate = true): array
    {
        $offerIds = $this->offerIdsOn($server);

        if ($deactivate) {
            $server->forceFill(['is_active' => false])->save();
        }

        if ($offerIds === []) {
            return ['offers' => 0, 'targets' => [], 'queued' => 0, 'via_spare' => false];
        }

        $spare = $this->pool->pickSpare((int) $server->id);
        $viaSpare = $spare !== null;
        if ($viaSpare) {
            $this->pool->promoteToPool($spare);
            $assignment = [];
            foreach ($offerIds as $offerId) {
                $assignment[(int) $offerId] = (int) $spare->id;
            }
        } else {
            $assignment = $this->pool->spread($offerIds, (int) $server->id);
        }

        $targets = [];
        $queued = 0;

        foreach ($assignment as $offerId => $proxyId) {
            $proxyId = (int) $proxyId;
            if ($proxyId < 1 || $proxyId === (int) $server->id) {
                continue;
            }
            $to = ProxyServer::query()->find($proxyId);
            $host = $to?->host ?? (string) $proxyId;
            SwitchOfferEdgeJob::dispatch((int) $offerId, 'proxy:'.$proxyId);
            $targets[$host] = ($targets[$host] ?? 0) + 1;
            $queued++;
        }

        Log::info('Proxy evacuation queued', [
            'from' => $server->host,
            'offers' => count($offerIds),
            'targets' => $targets,
            'via_spare' => $viaSpare,
        ]);

        return [
            'offers' => count($offerIds),
            'targets' => $targets,
            'queued' => $queued,
            'via_spare' => $viaSpare,
        ];
    }

    private function offerIsOn(Offer $offer, int $proxyId, string $host): bool
    {
        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        $bound = (int) ($meta['edge_proxy_id'] ?? 0);
        if ($bound > 0) {
            return $bound === $proxyId;
        }

        $fromOptions = (int) (($meta['options']['edge_proxy_id'] ?? 0));
        if ($fromOptions > 0) {
            return $fromOptions === $proxyId;
        }

        return ($meta['edge'] ?? '') === 'proxy'
            && $host !== ''
            && trim((string) ($meta['edge_ip'] ?? '')) === $host;
    }
}
