<?php

namespace App\Console\Commands;

use App\Models\ProxyServer;
use App\Services\ProxyHealthMonitor;
use Illuminate\Console\Command;

class CheckProxyHealth extends Command
{
    protected $signature = 'proxy:check-health';

    protected $description = 'Перевірити edge-проксі і надіслати Telegram адміну при падінні';

    public function handle(ProxyHealthMonitor $monitor): int
    {
        $servers = ProxyServer::query()->orderBy('id')->get();
        $checked = 0;

        foreach ($servers as $server) {
            $offers = $server->offerCount();
            if (! $server->is_active && $offers === 0) {
                continue;
            }

            $result = $monitor->check($server, true);
            $this->line(
                $server->host."\t".($result['status'] ?? 'unchecked')
                ."\toffers={$offers}\t".($result['message'] ?? ''),
            );
            $checked++;
        }

        $this->info("checked={$checked}");

        return self::SUCCESS;
    }
}
