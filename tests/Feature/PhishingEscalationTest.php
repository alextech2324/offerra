<?php

namespace Tests\Feature;

use App\Jobs\EvaluatePhishingEscalationJob;
use App\Jobs\SwitchOfferCloudflareJob;
use App\Jobs\SwitchOfferEdgeJob;
use App\Models\CloudflareAccount;
use App\Models\Offer;
use App\Models\OriginServer;
use App\Models\ProxyServer;
use App\Models\User;
use App\Services\InfrastructureProvisioner;
use App\Services\OfferAvailabilityProbe;
use App\Services\PhishingEscalationService;
use App\Services\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class PhishingEscalationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'Europe/Kyiv'));
    }

    public function test_first_phishing_probe_switches_spare_cloudflare_and_does_not_mark_abuse(): void
    {
        Bus::fake();
        $offer = $this->liveOffer('phish-probe.live');
        $from = $this->origin('10.30.0.1');
        $to = $this->origin('10.30.0.2');
        $offer->forceFill([
            'cloudflare_account_id' => 'acct1',
            'deploy_panel_name' => $from->host,
            'infra_meta' => ['deploy_host' => $from->host],
        ])->save();
        $spare = $this->spareCf();
        $this->proxy();
        $this->fakePhishingHttp();

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($settings, string $text) => str_contains($text, 'Фіш у пробі')
                    && str_contains($text, 'в API акаунта скарги немає')
                    && str_contains($text, 'Чекаємо ~12 хв'))
                ->andReturn(true);
        });

        $result = app(OfferAvailabilityProbe::class)->checkAndUpdate($offer, immediate: true);

        $this->assertSame('down', $result['status']);
        $fresh = $offer->fresh();
        $this->assertSame('down', $fresh->availability_status);
        $this->assertSame('Cloudflare phishing interstitial', $fresh->availability_error);
        $this->assertNull($fresh->cf_abuse_at);
        $this->assertSame('cf_queued', $fresh->infra_meta['phish_escalation'] ?? null);
        $this->assertSame('probe', $fresh->infra_meta['phish_escalation_source'] ?? null);
        $this->assertSame(now()->addMinutes(12)->timestamp, $fresh->infra_meta['phish_escalation_due'] ?? null);
        $this->assertSame($to->host, $fresh->infra_meta['deploy_host'] ?? null);

        Bus::assertDispatched(
            SwitchOfferCloudflareJob::class,
            fn (SwitchOfferCloudflareJob $job) => $job->offerId === $offer->id && $job->target === 'spare:'.$spare->id,
        );
        Bus::assertDispatched(
            EvaluatePhishingEscalationJob::class,
            fn (EvaluatePhishingEscalationJob $job) => $job->offerId === $offer->id,
        );
        Bus::assertNotDispatched(SwitchOfferEdgeJob::class);
    }

    public function test_second_phishing_probe_while_waiting_does_not_hop_cloudflare_again(): void
    {
        Bus::fake();
        $offer = $this->liveOffer('phish-wait.live');
        $this->origin('10.31.0.1');
        $this->origin('10.31.0.2');
        $spare = $this->spareCf();
        $this->proxy();
        $this->fakePhishingHttp();
        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andReturn(true);
        });

        $probe = app(OfferAvailabilityProbe::class);
        $probe->checkAndUpdate($offer, immediate: true);
        $probe->checkAndUpdate($offer->fresh(), immediate: true);

        Bus::assertDispatched(SwitchOfferCloudflareJob::class, 1);
        Bus::assertDispatched(
            SwitchOfferCloudflareJob::class,
            fn (SwitchOfferCloudflareJob $job) => $job->target === 'spare:'.$spare->id,
        );
        Bus::assertNotDispatched(SwitchOfferEdgeJob::class);
        $this->assertSame('cf_queued', $offer->fresh()->infra_meta['phish_escalation'] ?? null);
    }

    public function test_company_abuse_and_proxy_and_archived_do_not_start_escalation(): void
    {
        Bus::fake();
        $this->spareCf();
        $this->proxy();
        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $company = $this->liveOffer('company-phish.live');
        $company->forceFill([
            'availability_status' => 'down',
            'availability_error' => 'Cloudflare phishing interstitial',
            'cf_abuse_at' => now(),
            'cf_abuse_reporter' => 'Netcraft',
        ])->save();
        app(PhishingEscalationService::class)->onProbeResult($company);
        $this->assertArrayNotHasKey('phish_escalation', $company->fresh()->infra_meta ?? []);

        $proxied = $this->liveOffer('already-proxy.live');
        $proxied->forceFill([
            'availability_status' => 'down',
            'availability_error' => 'Cloudflare phishing interstitial',
            'infra_meta' => ['edge' => 'proxy', 'edge_ip' => '95.170.13.113'],
        ])->save();
        app(PhishingEscalationService::class)->onProbeResult($proxied);
        $this->assertSame('proxy', $proxied->fresh()->infra_meta['edge'] ?? null);
        $this->assertArrayNotHasKey('phish_escalation', $proxied->fresh()->infra_meta ?? []);

        $archived = $this->liveOffer('archived-phish.live');
        $archived->forceFill([
            'status' => 'archived',
            'archived_at' => now(),
            'availability_status' => 'down',
            'availability_error' => 'Cloudflare phishing interstitial',
        ])->save();
        app(PhishingEscalationService::class)->onProbeResult($archived);

        Bus::assertNotDispatched(SwitchOfferCloudflareJob::class);
        Bus::assertNotDispatched(SwitchOfferEdgeJob::class);
    }

    public function test_recovered_probe_clears_escalation_meta(): void
    {
        Bus::fake();
        $offer = $this->liveOffer('recovered.live');
        $offer->forceFill([
            'availability_status' => 'ok',
            'availability_error' => null,
            'infra_meta' => [
                'phish_escalation' => 'watching',
                'phish_escalation_due' => now()->addMinutes(5)->timestamp,
                'phish_escalation_source' => 'probe',
            ],
        ])->save();

        app(PhishingEscalationService::class)->onProbeResult($offer);

        $meta = $offer->fresh()->infra_meta ?? [];
        $this->assertArrayNotHasKey('phish_escalation', $meta);
        $this->assertArrayNotHasKey('phish_escalation_due', $meta);
        Bus::assertNothingDispatched();
    }

    public function test_manual_cloudflare_switch_while_red_only_arms_watch(): void
    {
        Bus::fake();
        $offer = $this->liveOffer('manual-cf.live');
        $offer->forceFill([
            'availability_status' => 'down',
            'availability_error' => 'Cloudflare phishing interstitial',
        ])->save();

        app(PhishingEscalationService::class)->watchAfterCloudflareSwitch($offer);

        $fresh = $offer->fresh();
        $this->assertSame('watching', $fresh->infra_meta['phish_escalation'] ?? null);
        Bus::assertDispatched(EvaluatePhishingEscalationJob::class);
        Bus::assertNotDispatched(SwitchOfferCloudflareJob::class);
        Bus::assertNotDispatched(SwitchOfferEdgeJob::class);
    }

    public function test_green_cloudflare_switch_does_not_arm_watch(): void
    {
        Bus::fake();
        $offer = $this->liveOffer('green-cf.live');
        $offer->forceFill([
            'availability_status' => 'ok',
            'availability_error' => null,
        ])->save();

        app(PhishingEscalationService::class)->watchAfterCloudflareSwitch($offer);

        $this->assertArrayNotHasKey('phish_escalation', $offer->fresh()->infra_meta ?? []);
        Bus::assertNothingDispatched();
    }

    public function test_evaluate_still_phishing_queues_proxy(): void
    {
        Bus::fake();
        $offer = $this->watchingOffer('eval-phish.live', due: now()->subMinute());
        $proxy = $this->proxy();
        $this->mockTelegramOnce('Клауд не зняв фіш');
        $this->fakeProbe($offer, ok: false, error: 'Cloudflare phishing interstitial');

        app(PhishingEscalationService::class)->evaluate($offer, app(OfferAvailabilityProbe::class));

        $this->assertSame('proxy_queued', $offer->fresh()->infra_meta['phish_escalation'] ?? null);
        Bus::assertDispatched(
            SwitchOfferEdgeJob::class,
            fn (SwitchOfferEdgeJob $job) => $job->offerId === $offer->id && $job->target === 'proxy:'.$proxy->id,
        );
    }

    public function test_evaluate_https_dead_queues_proxy(): void
    {
        Bus::fake();
        $offer = $this->watchingOffer('eval-443.live', due: now()->subMinute());
        $this->proxy();
        $this->mockTelegramOnce('Клауд не зняв фіш');
        $this->fakeProbe($offer, ok: false, error: "Failed to connect to eval-443.live port 443 after 5000 ms: Couldn't connect to server");

        app(PhishingEscalationService::class)->evaluate($offer, app(OfferAvailabilityProbe::class));

        Bus::assertDispatched(SwitchOfferEdgeJob::class);
        $this->assertSame('proxy_queued', $offer->fresh()->infra_meta['phish_escalation'] ?? null);
    }

    public function test_evaluate_nxdomain_does_not_queue_proxy(): void
    {
        Bus::fake();
        $offer = $this->watchingOffer('eval-nx.live', due: now()->subMinute());
        $this->proxy();
        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });
        $this->fakeProbe($offer, ok: false, error: 'NXDOMAIN / no public DNS');

        app(PhishingEscalationService::class)->evaluate($offer, app(OfferAvailabilityProbe::class));

        Bus::assertNotDispatched(SwitchOfferEdgeJob::class);
        $this->assertSame('watching', $offer->fresh()->infra_meta['phish_escalation'] ?? null);
    }

    public function test_evaluate_ok_clears_watch(): void
    {
        Bus::fake();
        $offer = $this->watchingOffer('eval-ok.live', due: now()->subMinute());
        $this->proxy();
        $this->fakeProbe($offer, ok: true, error: null);

        app(PhishingEscalationService::class)->evaluate($offer, app(OfferAvailabilityProbe::class));

        $this->assertArrayNotHasKey('phish_escalation', $offer->fresh()->infra_meta ?? []);
        Bus::assertNotDispatched(SwitchOfferEdgeJob::class);
    }

    public function test_evaluate_before_due_does_not_proxy(): void
    {
        Bus::fake();
        $offer = $this->watchingOffer('eval-early.live', due: now()->addMinutes(8));
        $this->proxy();

        app(PhishingEscalationService::class)->evaluate($offer, app(OfferAvailabilityProbe::class));

        Bus::assertNothingDispatched();
        $this->assertSame('watching', $offer->fresh()->infra_meta['phish_escalation'] ?? null);
    }

    public function test_no_spare_cloudflare_goes_straight_to_proxy(): void
    {
        Bus::fake();
        $offer = $this->liveOffer('no-spare.live');
        $offer->forceFill([
            'availability_status' => 'down',
            'availability_error' => 'Cloudflare phishing interstitial',
        ])->save();
        $proxy = $this->proxy();
        $this->mockTelegramOnce('Немає вільного Cloudflare');

        app(PhishingEscalationService::class)->onProbeResult($offer);

        $this->assertSame('proxy_queued', $offer->fresh()->infra_meta['phish_escalation'] ?? null);
        Bus::assertNotDispatched(SwitchOfferCloudflareJob::class);
        Bus::assertDispatched(
            SwitchOfferEdgeJob::class,
            fn (SwitchOfferEdgeJob $job) => $job->target === 'proxy:'.$proxy->id,
        );
    }

    public function test_cloudflare_switch_job_arms_watch_after_success(): void
    {
        Bus::fake();
        $offer = $this->liveOffer('cf-job-watch.live');
        $offer->forceFill([
            'availability_status' => 'down',
            'availability_error' => 'Cloudflare phishing interstitial',
            'infra_meta' => [
                'phish_escalation' => 'cf_queued',
                'phish_escalation_source' => 'probe',
                'phish_escalation_due' => now()->addMinutes(10)->timestamp,
            ],
        ])->save();

        $this->mock(InfrastructureProvisioner::class, function ($mock) use ($offer): void {
            $mock->shouldReceive('switchCloudflareAccount')
                ->once()
                ->andReturnUsing(function () use ($offer): void {
                    $offer->refresh();
                });
        });

        (new SwitchOfferCloudflareJob($offer->id, 'spare:4'))
            ->handle(app(InfrastructureProvisioner::class));

        $this->assertSame('watching', $offer->fresh()->infra_meta['phish_escalation'] ?? null);
        Bus::assertDispatched(EvaluatePhishingEscalationJob::class);
    }

    public function test_evaluate_job_stays_on_dns_queue(): void
    {
        $this->assertSame('dns', (new EvaluatePhishingEscalationJob(9))->queue);
    }

    private function liveOffer(string $domain): Offer
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'cloudflare_api_token' => 'cf-token',
            'cloudflare_account_id' => 'acct1',
            'tg_bot_token' => 'bot-token',
            'tg_chat_id' => '123',
        ]);

        return Offer::query()->create([
            'user_id' => $user->id,
            'folder' => $domain,
            'brand' => 'PhishBrand',
            'domain' => $domain,
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => 'deployed',
            'from_search_team' => false,
            'provision_infrastructure' => true,
            'cloudflare_account_id' => 'acct1',
        ]);
    }

    private function watchingOffer(string $domain, Carbon $due): Offer
    {
        $offer = $this->liveOffer($domain);
        $offer->forceFill([
            'availability_status' => 'down',
            'availability_error' => 'Cloudflare phishing interstitial',
            'infra_meta' => [
                'phish_escalation' => 'watching',
                'phish_escalation_source' => 'probe',
                'phish_escalation_due' => $due->timestamp,
            ],
        ])->save();

        return $offer;
    }

    private function origin(string $host): OriginServer
    {
        return OriginServer::query()->create([
            'host' => $host,
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'role' => OriginServer::ROLE_POOL,
            'is_active' => true,
            'health' => ['status' => 'ok'],
        ]);
    }

    private function spareCf(): CloudflareAccount
    {
        return CloudflareAccount::query()->create([
            'name' => 'joanna',
            'api_token' => 'spare-token',
            'account_id' => 'spareacctspareacctspareacctspare',
            'is_active' => true,
        ]);
    }

    private function proxy(): ProxyServer
    {
        return ProxyServer::query()->create([
            'host' => '95.170.13.113',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'label' => 'Edge proxy',
            'is_active' => true,
        ]);
    }

    private function fakePhishingHttp(): void
    {
        $html = '<title>Suspected Phishing | Cloudflare</title>'
            .'<h1>Warning</h1><h2>Suspected Phishing</h2>'
            .'<p>This website has been reported for potential phishing.</p>';

        Http::fake(function ($request) use ($html) {
            if (str_contains($request->url(), 'dns-query') || str_contains($request->url(), 'dns.google')) {
                return Http::response([
                    'Status' => 0,
                    'Answer' => [['data' => '104.21.50.179']],
                ]);
            }

            if ($request->method() === 'HEAD') {
                return Http::response('', 403, [
                    'Server' => 'cloudflare',
                    'Cf-Ray' => 'a60324efce2a815d-LHR',
                ]);
            }

            return Http::response($html, 403, [
                'Server' => 'cloudflare',
                'Cf-Ray' => 'a60324f08a746647-AMS',
            ]);
        });
    }

    private function fakeProbe(Offer $offer, bool $ok, ?string $error): void
    {
        $probe = Mockery::mock(OfferAvailabilityProbe::class);
        $probe->shouldReceive('checkAndUpdate')
            ->once()
            ->andReturnUsing(function (Offer $passed) use ($offer, $ok, $error): array {
                $this->assertSame($offer->id, $passed->id);
                $passed->forceFill([
                    'availability_status' => $ok ? 'ok' : 'down',
                    'availability_error' => $ok ? null : $error,
                    'availability_checked_at' => now(),
                ])->save();

                return [
                    'status' => $ok ? 'ok' : 'down',
                    'error' => $ok ? null : $error,
                    'changed' => false,
                ];
            });
        $this->app->instance(OfferAvailabilityProbe::class, $probe);
    }

    private function mockTelegramOnce(string $needle): void
    {
        $this->mock(TelegramNotifier::class, function ($mock) use ($needle): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($settings, string $text) => str_contains($text, $needle))
                ->andReturn(true);
        });
    }
}
