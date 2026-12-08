<?php

namespace Tests\Feature;

use App\Models\ProxyServer;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\EdgeProxyService;
use App\Services\ProxyHealthMonitor;
use App\Services\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

class ProxyHealthMonitorTest extends TestCase
{
    use RefreshDatabase;

    public function test_down_alert_waits_three_minutes_then_fires_once(): void
    {
        $now = Carbon::parse('2026-12-08 14:00:00', 'Europe/Kyiv');
        Carbon::setTestNow($now);

        $monitor = app(ProxyHealthMonitor::class);

        $this->assertNull($monitor->decideAlert('ok', 'down', 1, [], $now, $now->copy()->subMinutes(2)));
        $this->assertSame('down', $monitor->decideAlert('ok', 'down', 1, [], $now, $now->copy()->subMinutes(3)));
        $this->assertNull($monitor->decideAlert('down', 'down', 4, ['last_alert_kind' => 'down'], $now, $now->copy()->subMinutes(20)));
        $this->assertSame('recovery', $monitor->decideAlert('down', 'ok', 0, ['last_alert_kind' => 'down'], $now));
        $this->assertNull($monitor->decideAlert('down', 'ok', 0, [], $now));
    }

    public function test_sends_telegram_to_admin_after_proxy_stays_down(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 14:10:00', 'Europe/Kyiv'));

        $admin = User::factory()->admin()->create();
        UserSetting::query()->create([
            'user_id' => $admin->id,
            'tg_bot_token' => 'bot-token',
            'tg_chat_id' => '123',
        ]);

        $proxy = ProxyServer::query()->create([
            'host' => '95.170.13.113',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge 1',
            'is_active' => true,
            'health' => [
                'status' => 'down',
                'checked_at' => '2026-12-08 14:00',
                'fail_streak' => 1,
                'down_since' => Carbon::parse('2026-12-08 14:00:00', 'Europe/Kyiv')->toIso8601String(),
                'message' => 'No route to host',
            ],
        ]);

        $this->mock(EdgeProxyService::class, function ($mock): void {
            $mock->shouldReceive('checkHealth')
                ->once()
                ->andReturn(['ok' => false, 'message' => 'ssh: No route to host']);
        });

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(function ($settings, string $text) {
                    return str_contains($text, 'Проксі недоступний')
                        && str_contains($text, '95.170.13.113')
                        && str_contains($text, 'Edge 1')
                        && str_contains($text, 'ssh: No route to host');
                })
                ->andReturn(true);
        });

        $result = app(ProxyHealthMonitor::class)->check($proxy);

        $this->assertSame('down', $result['status']);
        $this->assertSame('down', $result['alert']);
        $this->assertSame('down', $proxy->fresh()->health['last_alert_kind'] ?? null);

        $this->mock(EdgeProxyService::class, function ($mock): void {
            $mock->shouldReceive('checkHealth')
                ->once()
                ->andReturn(['ok' => false, 'message' => 'ssh: No route to host']);
        });
        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $again = app(ProxyHealthMonitor::class)->check($proxy->fresh());
        $this->assertNull($again['alert']);
    }

    public function test_recovery_telegram_after_down_alert(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 14:20:00', 'Europe/Kyiv'));

        $admin = User::factory()->admin()->create();
        UserSetting::query()->create([
            'user_id' => $admin->id,
            'tg_bot_token' => 'bot-token',
            'tg_chat_id' => '123',
        ]);

        $proxy = ProxyServer::query()->create([
            'host' => '95.170.13.113',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge 1',
            'is_active' => true,
            'health' => [
                'status' => 'down',
                'last_alert_kind' => 'down',
                'message' => 'down',
            ],
        ]);

        $this->mock(EdgeProxyService::class, function ($mock): void {
            $mock->shouldReceive('checkHealth')
                ->once()
                ->andReturn(['ok' => true, 'message' => 'nginx active']);
        });
        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($settings, string $text) => str_contains($text, 'Проксі знову доступний'))
                ->andReturn(true);
        });

        $result = app(ProxyHealthMonitor::class)->check($proxy);

        $this->assertSame('ok', $result['status']);
        $this->assertSame('recovery', $result['alert']);
    }

    public function test_down_health_keeps_auto_evac_counters(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 14:30:00', 'Europe/Kyiv'));

        $proxy = ProxyServer::query()->create([
            'host' => '95.170.13.113',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'is_active' => true,
            'health' => [
                'status' => 'down',
                'down_since' => Carbon::parse('2026-12-08 14:00:00', 'Europe/Kyiv')->toIso8601String(),
                'auto_evac_confirm_fails' => 2,
                'auto_evac_last_confirm_at' => '2026-12-08T14:20:00+02:00',
                'last_alert_kind' => 'down',
            ],
        ]);

        $this->mock(EdgeProxyService::class, function ($mock): void {
            $mock->shouldReceive('checkHealth')
                ->once()
                ->andReturn(['ok' => false, 'message' => 'still down']);
        });
        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        app(ProxyHealthMonitor::class)->check($proxy);

        $health = $proxy->fresh()->health;
        $this->assertSame(2, (int) ($health['auto_evac_confirm_fails'] ?? 0));
        $this->assertSame('2026-12-08T14:20:00+02:00', $health['auto_evac_last_confirm_at'] ?? null);
    }

    public function test_artisan_checks_active_proxy(): void
    {
        $proxy = ProxyServer::query()->create([
            'host' => '95.170.13.113',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge 1',
            'is_active' => true,
        ]);

        $this->mock(EdgeProxyService::class, function ($mock): void {
            $mock->shouldReceive('checkHealth')
                ->once()
                ->andReturn(['ok' => true, 'message' => 'nginx active']);
        });
        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $this->artisan('proxy:check-health')
            ->assertSuccessful();

        $this->assertSame('ok', $proxy->fresh()->health['status'] ?? null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        parent::tearDown();
    }
}
