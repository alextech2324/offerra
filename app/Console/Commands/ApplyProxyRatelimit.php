<?php

namespace App\Console\Commands;

use App\Models\ProxyServer;
use App\Services\EdgeProxyService;
use Illuminate\Console\Command;

class ApplyProxyRatelimit extends Command
{
    protected $signature = 'proxy:apply-ratelimit';

    protected $description = 'Put per-IP nginx request/connection ceilings on edge proxies';

    public function handle(EdgeProxyService $edge): int
    {
        $servers = ProxyServer::query()->orderBy('id')->get();
        $ok = 0;
        $failed = 0;

        foreach ($servers as $server) {
            $offers = $server->offerCount();
            if (! $server->is_active && $offers === 0) {
                continue;
            }

            $result = $edge->applyRatelimit($server);
            $line = ($result['ok'] ?? false) ? 'ok' : 'FAIL';
            $this->line(
                $server->host."\t{$line}\toffers={$offers}\t".($result['message'] ?? ''),
            );
            if ($result['ok'] ?? false) {
                $ok++;
            } else {
                $failed++;
            }
        }

        $this->info("ok={$ok} failed={$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
