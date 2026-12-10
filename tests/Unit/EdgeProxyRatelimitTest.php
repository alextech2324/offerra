<?php

namespace Tests\Unit;

use App\Services\EdgeProxyService;
use Tests\TestCase;

class EdgeProxyRatelimitTest extends TestCase
{
    public function test_edge_helper_installs_per_ip_nginx_ceilings(): void
    {
        $helper = EdgeProxyService::helperScript();

        $this->assertStringContainsString('ensure_ratelimit', $helper);
        $this->assertStringContainsString('limit_req_zone $offerra_ip_key zone=offerra_ip:8m rate=250r/s', $helper);
        $this->assertStringContainsString('limit_req_zone $offerra_limit_key zone=offerra_host:16m rate=80r/s', $helper);
        $this->assertStringContainsString('limit_req zone=offerra_ip burst=500 nodelay', $helper);
        $this->assertStringContainsString('offerra-trusted-ips.inc', $helper);
        $this->assertStringContainsString('ratelimit)', $helper);
        $this->assertStringContainsString('ensure_ratelimit || true', $helper);
    }
}
