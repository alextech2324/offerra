<?php

namespace App\Console\Commands;

use App\Jobs\SwitchOfferEdgeJob;
use App\Services\ProxyPool;
use Illuminate\Console\Command;

class RebalanceProxyPool extends Command
{
    protected $signature = 'proxy:rebalance {--dry : Only print moves}';

    protected $description = 'Розкидати офери з проксі по пулу (бренд, потім навантаження)';

    public function handle(ProxyPool $pool): int
    {
        $moves = $pool->rebalanceMoves();
        if ($moves === []) {
            $this->info('nothing to move');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry');
        foreach ($moves as $row) {
            $offer = $row['offer'];
            $to = $row['to'];
            $this->line("{$offer->domain}\t{$row['from']} → {$to->id} {$to->host}");
            if (! $dry) {
                SwitchOfferEdgeJob::dispatch($offer->id, 'proxy:'.$to->id);
            }
        }

        $this->info(($dry ? 'dry ' : 'queued ').count($moves));

        return self::SUCCESS;
    }
}
