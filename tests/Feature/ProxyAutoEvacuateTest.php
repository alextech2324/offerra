<?php

namespace Tests\Feature;

use App\Jobs\SwitchOfferEdgeJob;
use App\Models\Offer;
use App\Models\ProxyServer;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\EdgeProxyService;
use App\Services\ProxyAutoEvacuateService;
use App\Services\ProxyEvacuationService;
use App\Services\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProxyAutoEvacuateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-08 04:12:00', 'Europe/Kyiv'));
        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->andReturn(true);
        });
    }

    public function test_waits_ten_minutes_before_confirm_probes(): void
    {
        $this->mockProbe(false);
        $this->liveProxy();
        $dead = $this->deadProxy(minutesDown: 9);
        $this->offerOn($dead);

        $stats = app(ProxyAutoEvacuateService::class)->tick();

        $this->assertSame(1, $stats['waiting']);
        $this->assertSame(0, $stats['evacuated']);
        $this->assertTrue($dead->fresh()->is_active);
    }

    public function test_three_failed_confirms_one_minute_apart_evacuate(): void
    {
        Queue::fake();
        $this->mockProbe(false);
        $live = $this->liveProxy();
        $dead = $this->deadProxy(minutesDown: 11);
        $offer = $this->offerOn($dead);

        $service = app(ProxyAutoEvacuateService::class);

        $this->assertSame(1, $service->tick()['confirming']);
        $this->assertSame(1, (int) ($dead->fresh()->health['auto_evac_confirm_fails'] ?? 0));

        $this->assertSame(1, $service->tick()['waiting']);

        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(1, $service->tick()['confirming']);
        $this->assertSame(2, (int) ($dead->fresh()->health['auto_evac_confirm_fails'] ?? 0));

        Carbon::setTestNow(now()->addMinute());
        $this->assertSame(1, $service->tick()['evacuated']);

        $dead->refresh();
        $this->assertFalse($dead->is_active);
        $this->assertNotEmpty($dead->health['auto_evac_at'] ?? null);

        Queue::assertPushedOn('edge', SwitchOfferEdgeJob::class);
        Queue::assertPushed(SwitchOfferEdgeJob::class, function (SwitchOfferEdgeJob $job) use ($offer, $live) {
            return $job->offerId === $offer->id && $job->target === 'proxy:'.$live->id;
        });
    }

    public function test_confirm_recovery_does_not_evacuate(): void
    {
        Queue::fake();
        $this->mockProbe(true);
        $this->liveProxy();
        $dead = $this->deadProxy(minutesDown: 11);
        $this->offerOn($dead);

        $stats = app(ProxyAutoEvacuateService::class)->tick();

        $this->assertSame(1, $stats['recovered']);
        $this->assertTrue($dead->fresh()->is_active);
        $this->assertSame('ok', $dead->fresh()->healthStatus());
        Queue::assertNothingPushed();
    }

    public function test_skips_when_already_evacuated_or_no_offers(): void
    {
        $this->mockProbe(false);
        $this->liveProxy();
        $this->deadProxy(minutesDown: 20, host: '10.8.0.1');
        $done = $this->deadProxy(minutesDown: 20, host: '10.8.0.2');
        $health = is_array($done->health) ? $done->health : [];
        $health['auto_evac_at'] = now()->toIso8601String();
        $done->forceFill(['health' => $health])->save();
        $this->offerOn($done);

        $stats = app(ProxyAutoEvacuateService::class)->tick();

        $this->assertGreaterThanOrEqual(2, $stats['skipped']);
        $this->assertSame(0, $stats['evacuated']);
        $this->assertSame(0, $stats['confirming']);
    }

    public function test_evacuates_onto_spare_instead_of_spreading(): void
    {
        Queue::fake();
        $this->mockProbe(false);
        $live = $this->liveProxy();
        $spare = $this->liveProxy('10.9.0.3');
        $spare->forceFill([
            'label' => 'Edge spare',
            'role' => ProxyServer::ROLE_SPARE,
        ])->save();
        $dead = $this->deadProxy(minutesDown: 11);
        $offer = $this->offerOn($dead);

        $service = app(ProxyAutoEvacuateService::class);
        $service->tick();
        Carbon::setTestNow(now()->addMinute());
        $service->tick();
        Carbon::setTestNow(now()->addMinute());

        $this->assertSame(1, $service->tick()['evacuated']);
        $this->assertSame(ProxyServer::ROLE_POOL, $spare->fresh()->role());
        Queue::assertPushed(SwitchOfferEdgeJob::class, function (SwitchOfferEdgeJob $job) use ($offer, $spare, $live) {
            return $job->offerId === $offer->id
                && $job->target === 'proxy:'.$spare->id
                && $job->target !== 'proxy:'.$live->id;
        });
    }

    public function test_evacuates_onto_spare_when_no_other_pool(): void
    {
        Queue::fake();
        $this->mockProbe(false);
        $spare = $this->liveProxy('10.9.0.3');
        $spare->forceFill(['role' => ProxyServer::ROLE_SPARE])->save();
        $dead = $this->deadProxy(minutesDown: 11);
        $offer = $this->offerOn($dead);

        $service = app(ProxyAutoEvacuateService::class);
        $service->tick();
        Carbon::setTestNow(now()->addMinute());
        $service->tick();
        Carbon::setTestNow(now()->addMinute());

        $this->assertSame(1, $service->tick()['evacuated']);
        Queue::assertPushed(SwitchOfferEdgeJob::class, function (SwitchOfferEdgeJob $job) use ($offer, $spare) {
            return $job->offerId === $offer->id && $job->target === 'proxy:'.$spare->id;
        });
    }

    public function test_blocked_when_no_other_live_proxy(): void
    {
        $this->mockProbe(false);
        $dead = $this->deadProxy(minutesDown: 11);
        $this->offerOn($dead);

        $service = app(ProxyAutoEvacuateService::class);
        $service->tick();
        Carbon::setTestNow(now()->addMinute());
        $service->tick();
        Carbon::setTestNow(now()->addMinute());
        $stats = $service->tick();

        $this->assertSame(1, $stats['blocked']);
        $this->assertTrue($dead->fresh()->is_active);
        $this->assertSame('no_targets', $dead->fresh()->health['auto_evac_error'] ?? null);
    }

    public function test_artisan_command_runs_tick(): void
    {
        $this->mockProbe(false);

        $this->artisan('proxy:auto-evacuate')
            ->assertSuccessful()
            ->expectsOutputToContain('skipped=');
    }

    private function mockProbe(bool $ok): void
    {
        $this->mock(EdgeProxyService::class, function ($mock) use ($ok): void {
            $mock->shouldReceive('checkHealth')->andReturn([
                'ok' => $ok,
                'message' => $ok ? 'nginx active' : 'SSH timeout',
            ]);
        });
    }

    public function test_hopped_offer_with_stale_options_is_not_counted_on_old_proxy(): void
    {
        $dead = $this->deadProxy(minutesDown: 11);
        $live = $this->liveProxy();
        $offer = $this->offerOn($dead);
        $offer->forceFill([
            'infra_meta' => [
                'edge' => 'proxy',
                'edge_proxy_id' => $live->id,
                'edge_ip' => $live->host,
                'options' => ['edge_proxy_id' => $dead->id],
            ],
        ])->save();

        $this->assertSame(0, $dead->offerCount());
        $this->assertSame(1, $live->offerCount());
        $this->assertSame([], app(ProxyEvacuationService::class)->offerIdsOn($dead));
    }

    private function liveProxy(string $host = '10.9.0.2'): ProxyServer
    {
        return ProxyServer::query()->create([
            'host' => $host,
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge live',
            'is_active' => true,
            'health' => ['status' => 'ok'],
        ]);
    }

    private function deadProxy(int $minutesDown, string $host = '10.9.0.1'): ProxyServer
    {
        return ProxyServer::query()->create([
            'host' => $host,
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge dead',
            'is_active' => true,
            'health' => [
                'status' => 'down',
                'down_since' => now()->subMinutes($minutesDown)->toIso8601String(),
                'checked_at' => now()->subMinutes($minutesDown)->toIso8601String(),
                'fail_streak' => 4,
                'last_alert_kind' => 'down',
            ],
        ]);
    }

    private function offerOn(ProxyServer $server): Offer
    {
        $user = User::factory()->create();
        UserSetting::query()->create([
            'user_id' => $user->id,
            'tg_bot_token' => 'bot',
            'tg_chat_id' => '1',
        ]);

        return Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'dead-proxy-'.$server->id.'.live',
            'brand' => 'EvacBrand',
            'domain' => 'dead-proxy-'.$server->id.'.live',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => 'deployed',
            'from_search_team' => false,
            'provision_infrastructure' => true,
            'infra_meta' => [
                'edge' => 'proxy',
                'edge_proxy_id' => $server->id,
                'edge_ip' => $server->host,
            ],
        ]);
    }
}
