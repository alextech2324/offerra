<?php

namespace Tests\Feature;

use App\Models\ProxyServer;
use App\Models\User;
use App\Services\EdgeProxyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ProxyServersAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_add_proxy_and_user_cannot(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('proxy-servers.index'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->from(route('proxy-servers.index'))
            ->post(route('proxy-servers.store'), [
                'host' => '95.170.13.113',
                'port' => 22,
                'username' => 'root',
                'password' => 'secret',
                'label' => 'Edge 1',
            ])
            ->assertRedirect(route('proxy-servers.index'));

        $row = ProxyServer::query()->first();
        $this->assertNotNull($row);
        $this->assertSame('95.170.13.113', $row->host);
        $this->assertSame('secret', $row->password);
        $this->assertTrue($row->is_active);
        $this->assertSame('Edge 1', $row->label);
        $this->assertSame(ProxyServer::ROLE_POOL, $row->role());
    }

    public function test_admin_can_add_spare_proxy(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('proxy-servers.index'))
            ->post(route('proxy-servers.store'), [
                'host' => '80.96.112.211',
                'port' => 22,
                'username' => 'root',
                'password' => 'secret',
                'label' => 'Edge spare',
                'role' => 'spare',
            ])
            ->assertRedirect(route('proxy-servers.index'));

        $row = ProxyServer::query()->first();
        $this->assertSame(ProxyServer::ROLE_SPARE, $row->role());
        $this->assertFalse($row->acceptsNewOffers());
        $this->assertFalse(ProxyServer::activeForSwitch()->filter(
            fn (ProxyServer $server) => $server->acceptsNewOffers(),
        )->contains(fn (ProxyServer $server) => $server->id === $row->id));
    }

    public function test_admin_health_check_stores_status(): void
    {
        $admin = User::factory()->admin()->create();
        $proxy = ProxyServer::query()->create([
            'host' => '95.170.13.113',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge 1',
            'is_active' => true,
        ]);

        $edge = Mockery::mock(EdgeProxyService::class);
        $edge->shouldReceive('checkHealth')
            ->once()
            ->andReturn(['ok' => true, 'message' => 'nginx active']);
        $this->app->instance(EdgeProxyService::class, $edge);

        $this->actingAs($admin)
            ->from(route('proxy-servers.index'))
            ->post(route('proxy-servers.check', $proxy))
            ->assertRedirect(route('proxy-servers.index'));

        $proxy->refresh();
        $this->assertSame('ok', $proxy->health['status'] ?? null);
        $this->assertSame('nginx active', $proxy->health['message'] ?? null);
        $this->assertNotEmpty($proxy->health['checked_at'] ?? null);
    }

    public function test_toggle_inactive_hides_proxy_from_switch_list(): void
    {
        $admin = User::factory()->admin()->create();
        $proxy = ProxyServer::query()->create([
            'host' => '95.170.13.113',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('proxy-servers.update', $proxy), [
                'host' => '95.170.13.113',
                'port' => 22,
                'username' => 'root',
                'is_active' => false,
            ])
            ->assertRedirect(route('proxy-servers.index'));

        $this->assertFalse($proxy->fresh()->is_active);
        $this->assertTrue(ProxyServer::activeForSwitch()->isEmpty());
    }
}
