<?php

namespace Tests\Feature;

use App\Jobs\ArchiveCfAbuseOfferJob;
use App\Jobs\ArchiveOfferJob;
use App\Jobs\DeployOfferJob;
use App\Jobs\EvaluatePhishingEscalationJob;
use App\Jobs\PurgeOfferFromOriginJob;
use App\Jobs\RebindOfferDnsJob;
use App\Jobs\SwitchOfferCloudflareJob;
use App\Models\CloudflareAbuseReport;
use App\Models\CloudflareAccount;
use App\Models\Offer;
use App\Models\OriginServer;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\CloudflareAbusePollService;
use App\Services\CloudflareClient;
use App\Services\OfferAvailabilityProbe;
use App\Services\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CloudflareAbusePollTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_abuse_reports_parses_nested_result(): void
    {
        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/acct1/abuse-reports*' => Http::response([
                'success' => true,
                'result' => [
                    'reports' => [
                        [
                            'id' => 'rep-1',
                            'domain' => 'example.com',
                            'type' => 'PHISH',
                            'status' => 'accepted',
                        ],
                    ],
                ],
            ]),
        ]);

        $result = (new CloudflareClient)->listAbuseReports('cf-token', 'acct1');

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['forbidden']);
        $this->assertSame('rep-1', $result['reports'][0]['id'] ?? null);
    }

    public function test_get_abuse_report_parses_submitter(): void
    {
        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/acct1/abuse-reports/rep-1' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'rep-1',
                    'submitter' => ['company' => 'Netcraft Ltd'],
                ],
            ]),
        ]);

        $result = (new CloudflareClient)->getAbuseReport('cf-token', 'acct1', 'rep-1');

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['forbidden']);
        $this->assertSame('Netcraft Ltd', $result['report']['submitter']['company'] ?? null);
    }

    public function test_classify_submitter_anonymous_vs_company(): void
    {
        $this->assertSame(
            ['kind' => 'anonymous', 'label' => 'анонім'],
            CloudflareAbuseReport::classifySubmitter(null),
        );
        $this->assertSame(
            ['kind' => 'anonymous', 'label' => 'анонім'],
            CloudflareAbuseReport::classifySubmitter(['name' => 'anonymous']),
        );
        $this->assertSame(
            ['kind' => 'company', 'label' => 'Netcraft'],
            CloudflareAbuseReport::classifySubmitter(['email' => 'a@netcraft.com']),
        );
        $this->assertSame(
            ['kind' => 'company', 'label' => 'acme.io'],
            CloudflareAbuseReport::classifySubmitter(['email' => 'ops@acme.io']),
        );
    }

    public function test_list_abuse_reports_marks_forbidden_on_403(): void
    {
        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/acct1/abuse-reports*' => Http::response([
                'success' => false,
                'errors' => [['message' => 'Authentication error']],
            ], 403),
        ]);

        $result = (new CloudflareClient)->listAbuseReports('cf-token', 'acct1');

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['forbidden']);
        $this->assertSame([], $result['reports']);
    }

    public function test_new_phish_report_notifies_live_offer_owner_once(): void
    {
        Queue::fake();
        [$offer] = $this->liveOfferWithTelegram('phish-me.live');

        Http::fake($this->cfReportsFake('acct1', [
            ['id' => 'rep-phish', 'domain' => 'phish-me.live', 'type' => 'PHISH', 'status' => 'accepted'],
        ]));

        $this->mock(TelegramNotifier::class, function ($mock) use ($offer): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(function ($settings, string $text) use ($offer) {
                    $user = $offer->user;
                    $created = $offer->created_at?->timezone('Europe/Kyiv')->format('d.m.Y H:i');

                    return str_contains($text, 'Cloudflare abuse')
                        && str_contains($text, $offer->domain)
                        && str_contains($text, 'PHISH')
                        && str_contains($text, 'Джерело: анонім')
                        && str_contains($text, (string) $user?->name)
                        && str_contains($text, (string) $user?->email)
                        && str_contains($text, 'GEO: IT / it')
                        && str_contains($text, 'Шаблон: default')
                        && str_contains($text, 'Анонімний abuse — змінили Cloudflare і сервер. Від вас дій не потрібно.')
                        && $created !== null
                        && str_contains($text, 'Створено: '.$created);
                })
                ->andReturn(true);
        });

        $first = app(CloudflareAbusePollService::class)->poll();
        $this->assertSame(1, $first['new']);
        $this->assertSame(1, $first['notified']);

        $second = app(CloudflareAbusePollService::class)->poll();
        $this->assertSame(0, $second['new']);
        $this->assertSame(0, $second['notified']);

        $this->assertDatabaseHas('cloudflare_abuse_reports', [
            'cf_report_id' => 'rep-phish',
            'domain' => 'phish-me.live',
            'offer_id' => $offer->id,
            'reporter_kind' => 'anonymous',
            'reporter_label' => 'анонім',
        ]);
        $this->assertNotNull(CloudflareAbuseReport::query()->where('cf_report_id', 'rep-phish')->value('notified_at'));
        $this->assertNotNull($offer->fresh()->cf_abuse_at);
        $this->assertSame('анонім', $offer->fresh()->cf_abuse_reporter);
        $this->assertSame('deployed', $offer->fresh()->status);
        Queue::assertNotPushed(ArchiveCfAbuseOfferJob::class);
        Queue::assertNotPushed(ArchiveOfferJob::class);
    }

    public function test_phish_notifies_only_the_offer_owner_not_admins(): void
    {
        Queue::fake();
        [$offer] = $this->liveOfferWithTelegram('ego-phish.live');
        $admin = User::factory()->admin()->create();
        $this->settingsWithCf($admin, telegram: true);

        Http::fake($this->cfReportsFake('acct1', [
            ['id' => 'rep-ego', 'domain' => 'ego-phish.live', 'type' => 'PHISH', 'status' => 'accepted'],
        ]));

        $this->mock(TelegramNotifier::class, function ($mock) use ($offer): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($settings) => (int) $settings->user_id === (int) $offer->user_id)
                ->andReturn(true);
        });

        $stats = app(CloudflareAbusePollService::class)->poll();
        $this->assertSame(1, $stats['notified']);
    }

    public function test_netcraft_submitter_is_shown_in_telegram_and_panel(): void
    {
        Queue::fake();
        [$offer] = $this->liveOfferWithTelegram('netcraft-phish.live');

        Http::fake($this->cfReportsFake('acct1', [
            [
                'id' => 'rep-netcraft',
                'domain' => 'netcraft-phish.live',
                'type' => 'PHISH',
                'status' => 'accepted',
                'submitter' => [
                    'company' => 'Netcraft Ltd',
                    'email' => 'reports@netcraft.com',
                    'name' => 'Abuse Desk',
                    'telephone' => '+441234567',
                ],
            ],
        ]));

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($settings, string $text) => str_contains($text, 'Джерело: компанія · Netcraft')
                    && str_contains($text, 'Автоматично заархівується через 3 хв, щоб хостер не вимкнув origin.'))
                ->andReturn(true);
        });

        $stats = app(CloudflareAbusePollService::class)->poll();
        $this->assertSame(1, $stats['notified']);
        Queue::assertPushed(
            ArchiveCfAbuseOfferJob::class,
            fn (ArchiveCfAbuseOfferJob $job) => $job->offerId === $offer->id,
        );
        Queue::assertNotPushed(SwitchOfferCloudflareJob::class);

        $row = CloudflareAbuseReport::query()->where('cf_report_id', 'rep-netcraft')->first();
        $this->assertNotNull($row);
        $this->assertSame('company', $row->reporter_kind);
        $this->assertSame('Netcraft', $row->reporter_label);
        $this->assertSame('netcraft.com', $row->payload['submitter']['email_domain'] ?? null);
        $this->assertArrayNotHasKey('email', $row->payload['submitter'] ?? []);
        $this->assertArrayNotHasKey('telephone', $row->payload['submitter'] ?? []);
        $this->assertSame('Netcraft', $offer->fresh()->cf_abuse_reporter);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('offers.data.0.cf_abuse', true)
                ->where('offers.data.0.cf_abuse_kind', 'company')
                ->where('offers.data.0.cf_abuse_reporter', 'Netcraft'));
    }

    public function test_detail_fetch_fills_submitter_missing_from_list(): void
    {
        Queue::fake();
        [$offer] = $this->liveOfferWithTelegram('detail-phish.live');

        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/acct1/abuse-reports/rep-detail' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'rep-detail',
                    'domain' => 'detail-phish.live',
                    'type' => 'PHISH',
                    'status' => 'accepted',
                    'submitter' => [
                        'company' => 'PhishTank',
                        'email' => 'reports@phishtank.com',
                    ],
                ],
            ]),
            'https://api.cloudflare.com/client/v4/accounts/acct1/abuse-reports*' => Http::response([
                'success' => true,
                'result' => [
                    'reports' => [
                        [
                            'id' => 'rep-detail',
                            'domain' => 'detail-phish.live',
                            'type' => 'PHISH',
                            'status' => 'accepted',
                        ],
                    ],
                ],
            ]),
        ]);

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($settings, string $text) => str_contains($text, 'Джерело: компанія · PhishTank'))
                ->andReturn(true);
        });

        app(CloudflareAbusePollService::class)->poll();

        $this->assertSame('PhishTank', $offer->fresh()->cf_abuse_reporter);
        $this->assertSame('company', CloudflareAbuseReport::query()->where('cf_report_id', 'rep-detail')->value('reporter_kind'));
    }

    public function test_second_phish_report_same_offer_does_not_telegram_again(): void
    {
        Queue::fake();
        [$offer] = $this->liveOfferWithTelegram('twice-phish.live');

        Http::fake($this->cfReportsFake('acct1', [
            ['id' => 'rep-a', 'domain' => 'twice-phish.live', 'type' => 'PHISH', 'status' => 'accepted'],
            ['id' => 'rep-b', 'domain' => 'twice-phish.live', 'type' => 'PHISH', 'status' => 'accepted'],
        ]));

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andReturn(true);
        });

        $stats = app(CloudflareAbusePollService::class)->poll();
        $this->assertSame(2, $stats['new']);
        $this->assertSame(1, $stats['notified']);
        $this->assertSame($offer->id, CloudflareAbuseReport::query()->where('cf_report_id', 'rep-b')->value('offer_id'));
        $this->assertNotNull(CloudflareAbuseReport::query()->where('cf_report_id', 'rep-b')->value('notified_at'));
    }

    public function test_auto_archive_job_skips_anonymous_offer(): void
    {
        Queue::fake();

        [$offer] = $this->liveOfferWithTelegram('auto-archive.live');
        $offer->forceFill([
            'cf_abuse_at' => now()->subMinutes(3),
            'cf_abuse_reporter' => 'анонім',
        ])->save();

        (new ArchiveCfAbuseOfferJob($offer->id))->handle(app(CloudflareAbusePollService::class));

        $this->assertSame('deployed', $offer->fresh()->status);
        $this->assertNull($offer->fresh()->archive_reason);
        Queue::assertNotPushed(ArchiveOfferJob::class);
    }

    public function test_auto_archive_job_archives_company_offer(): void
    {
        Queue::fake();

        [$offer] = $this->liveOfferWithTelegram('company-archive.live');
        $offer->forceFill([
            'cf_abuse_at' => now()->subMinutes(3),
            'cf_abuse_reporter' => 'Netcraft',
        ])->save();

        (new ArchiveCfAbuseOfferJob($offer->id))->handle(app(CloudflareAbusePollService::class));

        $this->assertSame('archiving', $offer->fresh()->status);
        $this->assertSame(Offer::ARCHIVE_REASON_CF_ABUSE, $offer->fresh()->archive_reason);
        Queue::assertPushed(ArchiveOfferJob::class, fn (ArchiveOfferJob $job) => $job->offerId === $offer->id);
    }

    public function test_auto_archive_job_skips_already_archived_offer(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $this->settingsWithCf($user, telegram: true);
        $offer = $this->makeOffer($user, 'already-archived.live', 'archived', Offer::ARCHIVE_REASON_CF_ABUSE);
        $offer->forceFill(['cf_abuse_at' => now()->subMinutes(5)])->save();

        (new ArchiveCfAbuseOfferJob($offer->id))->handle(app(CloudflareAbusePollService::class));

        $this->assertSame('archived', $offer->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_poll_does_not_auto_archive_anonymous_leftovers(): void
    {
        Queue::fake();

        [$offer] = $this->liveOfferWithTelegram('due-archive.live');
        $offer->forceFill([
            'cf_abuse_at' => now()->subMinutes(4),
            'cf_abuse_reporter' => 'анонім',
        ])->save();

        Http::fake($this->cfReportsFake('acct1', []));

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $stats = app(CloudflareAbusePollService::class)->poll();

        $this->assertSame(0, $stats['archived']);
        $this->assertSame('deployed', $offer->fresh()->status);
        Queue::assertNotPushed(ArchiveOfferJob::class);
        Queue::assertNotPushed(ArchiveCfAbuseOfferJob::class);
    }

    public function test_poll_auto_archives_due_company_reports(): void
    {
        Queue::fake();

        [$offer] = $this->liveOfferWithTelegram('due-company.live');
        $offer->forceFill([
            'cf_abuse_at' => now()->subMinutes(4),
            'cf_abuse_reporter' => 'Netcraft',
        ])->save();

        Http::fake($this->cfReportsFake('acct1', []));

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $stats = app(CloudflareAbusePollService::class)->poll();

        $this->assertSame(1, $stats['archived']);
        $this->assertSame('archiving', $offer->fresh()->status);
        $this->assertSame(Offer::ARCHIVE_REASON_CF_ABUSE, $offer->fresh()->archive_reason);
        Queue::assertPushed(ArchiveOfferJob::class, fn (ArchiveOfferJob $job) => $job->offerId === $offer->id);
    }

    public function test_anonymous_phish_switches_spare_cloudflare_and_moves_origin(): void
    {
        Bus::fake();

        [$offer] = $this->liveOfferWithTelegram('anon-remap.live');
        $from = $this->origin('10.20.0.1');
        $to = $this->origin('10.20.0.2');
        $offer->forceFill([
            'cloudflare_account_id' => 'acct1',
            'deploy_panel_name' => $from->host,
            'infra_meta' => ['deploy_host' => $from->host],
        ])->save();

        $spare = CloudflareAccount::query()->create([
            'name' => 'joanna',
            'api_token' => 'spare-token',
            'account_id' => 'spareacctspareacctspareacctspare',
            'is_active' => true,
        ]);

        Http::fake([
            ...$this->cfReportsFake('acct1', [
                ['id' => 'rep-anon-remap', 'domain' => 'anon-remap.live', 'type' => 'PHISH', 'status' => 'accepted'],
            ]),
            ...$this->cfReportsFake('spareacctspareacctspareacctspare', []),
        ]);

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->withArgs(fn ($settings, string $text) => str_contains($text, 'Джерело: анонім')
                    && str_contains($text, 'Анонімний abuse — змінили Cloudflare і сервер. Від вас дій не потрібно.'))
                ->andReturn(true);
        });

        $stats = app(CloudflareAbusePollService::class)->poll();
        $this->assertSame(1, $stats['notified']);

        $fresh = $offer->fresh();
        $this->assertSame('deployed', $fresh->status);
        $this->assertSame($to->host, $fresh->deploy_panel_name);
        $this->assertSame($to->host, $fresh->infra_meta['deploy_host'] ?? null);
        $this->assertSame($from->host, $fresh->infra_meta['migrated_from'] ?? null);
        $this->assertNotNull($fresh->cf_abuse_at);
        $this->assertSame('cf_queued', $fresh->infra_meta['phish_escalation'] ?? null);
        $this->assertSame('api_remap', $fresh->infra_meta['phish_escalation_source'] ?? null);

        Bus::assertChained([
            DeployOfferJob::class,
            RebindOfferDnsJob::class,
        ]);
        Bus::assertDispatched(PurgeOfferFromOriginJob::class, function (PurgeOfferFromOriginJob $job) use ($from) {
            return $job->host === $from->host;
        });
        Bus::assertDispatched(
            SwitchOfferCloudflareJob::class,
            fn (SwitchOfferCloudflareJob $job) => $job->offerId === $offer->id && $job->target === 'spare:'.$spare->id,
        );
        Bus::assertNotDispatched(ArchiveCfAbuseOfferJob::class);
        Bus::assertDispatched(EvaluatePhishingEscalationJob::class, fn (EvaluatePhishingEscalationJob $job) => $job->offerId === $offer->id);
    }

    public function test_anonymous_phish_skips_extra_cloudflare_when_probe_already_escalating(): void
    {
        Bus::fake();

        [$offer] = $this->liveOfferWithTelegram('anon-skip-cf.live');
        $from = $this->origin('10.21.0.1');
        $to = $this->origin('10.21.0.2');
        $offer->forceFill([
            'cloudflare_account_id' => 'acct1',
            'deploy_panel_name' => $from->host,
            'infra_meta' => [
                'deploy_host' => $from->host,
                'phish_escalation' => 'cf_queued',
                'phish_escalation_source' => 'probe',
                'phish_escalation_due' => now()->addMinutes(12)->timestamp,
            ],
        ])->save();

        CloudflareAccount::query()->create([
            'name' => 'joanna',
            'api_token' => 'spare-token',
            'account_id' => 'spareacctspareacctspareacctsp01',
            'is_active' => true,
        ]);

        Http::fake([
            ...$this->cfReportsFake('acct1', [
                ['id' => 'rep-anon-skip', 'domain' => 'anon-skip-cf.live', 'type' => 'PHISH', 'status' => 'accepted'],
            ]),
            ...$this->cfReportsFake('spareacctspareacctspareacctsp01', []),
        ]);

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')
                ->once()
                ->andReturn(true);
        });

        $stats = app(CloudflareAbusePollService::class)->poll();
        $this->assertSame(1, $stats['notified']);

        $fresh = $offer->fresh();
        $this->assertSame($to->host, $fresh->infra_meta['deploy_host'] ?? null);
        $this->assertSame('cf_queued', $fresh->infra_meta['phish_escalation'] ?? null);
        $this->assertSame('probe', $fresh->infra_meta['phish_escalation_source'] ?? null);

        Bus::assertNotDispatched(SwitchOfferCloudflareJob::class);
        Bus::assertNotDispatched(EvaluatePhishingEscalationJob::class);
    }

    public function test_archived_offer_is_stored_without_telegram(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $this->settingsWithCf($user);
        $this->makeOffer($user, 'already-gone.live', 'archived');

        Http::fake($this->cfReportsFake('acct1', [
            ['id' => 'rep-old', 'domain' => 'already-gone.live', 'type' => 'PHISH', 'status' => 'accepted'],
        ]));

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $stats = app(CloudflareAbusePollService::class)->poll();

        $this->assertSame(1, $stats['new']);
        $this->assertSame(0, $stats['notified']);
        $this->assertDatabaseHas('cloudflare_abuse_reports', [
            'cf_report_id' => 'rep-old',
            'domain' => 'already-gone.live',
        ]);
    }

    public function test_dmca_is_stored_without_telegram(): void
    {
        Queue::fake();
        $this->liveOfferWithTelegram('copyright.live');

        Http::fake($this->cfReportsFake('acct1', [
            ['id' => 'rep-dmca', 'domain' => 'copyright.live', 'type' => 'DMCA', 'status' => 'accepted'],
        ]));

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $stats = app(CloudflareAbusePollService::class)->poll();

        $this->assertSame(1, $stats['new']);
        $this->assertSame(0, $stats['notified']);
        Queue::assertNotPushed(ArchiveCfAbuseOfferJob::class);
    }

    public function test_duplicate_cloudflare_slots_make_one_http_request(): void
    {
        $first = User::factory()->create();
        $this->settingsWithCf($first);
        $second = User::factory()->create();
        $this->settingsWithCf($second);

        CloudflareAccount::query()->create([
            'name' => 'Spare same',
            'api_token' => 'cf-token',
            'account_id' => 'acct1',
            'is_active' => true,
        ]);

        Http::fake($this->cfReportsFake('acct1', []));

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $stats = app(CloudflareAbusePollService::class)->poll();

        $this->assertSame(1, $stats['accounts']);
        Http::assertSentCount(1);
    }

    public function test_forbidden_does_not_throw(): void
    {
        $user = User::factory()->create();
        $this->settingsWithCf($user);

        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/acct1/abuse-reports*' => Http::response([
                'success' => false,
            ], 403),
        ]);

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->never();
        });

        $first = app(CloudflareAbusePollService::class)->poll();
        $second = app(CloudflareAbusePollService::class)->poll();

        $this->assertSame(1, $first['forbidden']);
        $this->assertSame(1, $second['forbidden']);
        $this->assertSame(0, $first['errors']);
    }

    public function test_manual_archive_after_report_marks_cf_abuse(): void
    {
        Queue::fake();

        [$offer, $user] = $this->liveOfferWithTelegram('reported.live');
        $admin = User::factory()->admin()->create();

        CloudflareAbuseReport::query()->create([
            'cloudflare_account_id' => 'acct1',
            'cf_report_id' => 'rep-now',
            'domain' => 'reported.live',
            'type' => 'PHISH',
            'offer_id' => $offer->id,
            'user_id' => $user->id,
        ]);

        $this->actingAs($admin)
            ->from(route('offers.index'))
            ->post(route('offers.archive', $offer))
            ->assertRedirect();

        $this->assertSame('archiving', $offer->fresh()->status);
        $this->assertSame(Offer::ARCHIVE_REASON_CF_ABUSE, $offer->fresh()->archive_reason);
        Queue::assertPushed(ArchiveOfferJob::class);
    }

    public function test_admin_sees_abuse_banner_count_and_can_archive_all(): void
    {
        Queue::fake();

        [$offer] = $this->liveOfferWithTelegram('banner-phish.live');
        $offer->forceFill(['cf_abuse_at' => now(), 'status' => 'deployed'])->save();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Index')
                ->where('abuseCount', 1)
                ->where('offers.data.0.cf_abuse', true));

        $this->actingAs($admin)
            ->from(route('offers.index'))
            ->post(route('offers.cf-abuse.archive'))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('archiving', $offer->fresh()->status);
        $this->assertSame(Offer::ARCHIVE_REASON_CF_ABUSE, $offer->fresh()->archive_reason);
        Queue::assertPushed(ArchiveOfferJob::class, fn (ArchiveOfferJob $job) => $job->offerId === $offer->id);
    }

    public function test_regular_user_cannot_bulk_archive_cf_abuse(): void
    {
        Queue::fake();

        [$offer] = $this->liveOfferWithTelegram('no-bulk.live');
        $offer->forceFill(['cf_abuse_at' => now()])->save();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('abuseCount', 0));

        $this->actingAs($user)
            ->post(route('offers.cf-abuse.archive'))
            ->assertForbidden();

        $this->assertSame('deployed', $offer->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_owner_can_clear_cf_abuse_mark(): void
    {
        [$offer, $user] = $this->liveOfferWithTelegram('clear-abuse.live');
        $offer->forceFill([
            'cf_abuse_at' => now(),
            'cf_abuse_reporter' => 'анонім',
            'availability_status' => 'ok',
        ])->save();

        $this->actingAs($user)
            ->from(route('offers.index'))
            ->post(route('offers.cf-abuse.clear', $offer))
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $offer->fresh();
        $this->assertNull($fresh->cf_abuse_at);
        $this->assertNull($fresh->cf_abuse_reporter);
    }

    public function test_regular_user_cannot_clear_someone_elses_cf_abuse_mark(): void
    {
        [$offer] = $this->liveOfferWithTelegram('not-mine-abuse.live');
        $offer->forceFill(['cf_abuse_at' => now(), 'cf_abuse_reporter' => 'анонім'])->save();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->post(route('offers.cf-abuse.clear', $offer))
            ->assertForbidden();

        $this->assertNotNull($offer->fresh()->cf_abuse_at);
    }

    public function test_manual_availability_ok_clears_cf_abuse_mark(): void
    {
        [$offer, $user] = $this->liveOfferWithTelegram('probe-clears-abuse.live');
        $offer->forceFill([
            'cf_abuse_at' => now(),
            'cf_abuse_reporter' => 'анонім',
            'availability_status' => 'down',
        ])->save();

        $this->mock(OfferAvailabilityProbe::class, function ($mock) use ($offer): void {
            $mock->shouldReceive('checkAndUpdate')
                ->once()
                ->andReturnUsing(function () use ($offer) {
                    $offer->forceFill([
                        'availability_status' => 'ok',
                        'availability_error' => null,
                        'availability_checked_at' => now(),
                    ])->save();

                    return ['status' => 'ok', 'error' => null, 'changed' => true];
                });
        });

        $this->actingAs($user)
            ->from(route('offers.index'))
            ->post(route('offers.check-availability', $offer))
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $offer->fresh();
        $this->assertNull($fresh->cf_abuse_at);
        $this->assertNull($fresh->cf_abuse_reporter);
        $this->assertSame('ok', $fresh->availability_status);
    }

    public function test_manual_availability_down_keeps_cf_abuse_mark(): void
    {
        [$offer, $user] = $this->liveOfferWithTelegram('probe-keeps-abuse.live');
        $offer->forceFill([
            'cf_abuse_at' => now(),
            'cf_abuse_reporter' => 'анонім',
            'availability_status' => 'down',
        ])->save();

        $this->mock(OfferAvailabilityProbe::class, function ($mock) use ($offer): void {
            $mock->shouldReceive('checkAndUpdate')
                ->once()
                ->andReturnUsing(function () use ($offer) {
                    $offer->forceFill([
                        'availability_status' => 'down',
                        'availability_error' => 'Cloudflare phishing interstitial',
                        'availability_checked_at' => now(),
                    ])->save();

                    return ['status' => 'down', 'error' => 'Cloudflare phishing interstitial', 'changed' => false];
                });
        });

        $this->actingAs($user)
            ->from(route('offers.index'))
            ->post(route('offers.check-availability', $offer))
            ->assertRedirect()
            ->assertSessionHas('warning');

        $fresh = $offer->fresh();
        $this->assertNotNull($fresh->cf_abuse_at);
        $this->assertSame('анонім', $fresh->cf_abuse_reporter);
    }

    public function test_cleared_cf_abuse_is_not_reapplied_for_the_same_report(): void
    {
        Queue::fake();
        [$offer] = $this->liveOfferWithTelegram('once-phish.live');

        Http::fake($this->cfReportsFake('acct1', [
            ['id' => 'rep-once', 'domain' => 'once-phish.live', 'type' => 'PHISH', 'status' => 'accepted'],
        ]));

        $this->mock(TelegramNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andReturn(true);
        });

        app(CloudflareAbusePollService::class)->poll();
        $this->assertNotNull($offer->fresh()->cf_abuse_at);

        $offer->fresh()->clearCloudflareAbuseMark();
        $this->assertNull($offer->fresh()->cf_abuse_at);

        $second = app(CloudflareAbusePollService::class)->poll();
        $this->assertSame(0, $second['new']);
        $this->assertSame(0, $second['notified']);
        $this->assertNull($offer->fresh()->cf_abuse_at);
    }

    public function test_orange_filter_lists_only_cf_abuse_offers(): void
    {
        $user = User::factory()->admin()->create();
        $abused = $this->makeOffer($user, 'orange-dot.live', 'deployed');
        $abused->forceFill(['cf_abuse_at' => now(), 'availability_status' => 'ok'])->save();
        $this->makeOffer($user, 'still-green.live', 'deployed');

        $this->actingAs($user)
            ->get(route('offers.index', ['availability' => 'abuse']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('offers.total', 1)
                ->where('offers.data.0.domain', 'orange-dot.live')
                ->where('offers.data.0.cf_abuse', true));
    }

    public function test_archive_page_filters_by_reason(): void
    {
        $user = User::factory()->create();
        $this->makeOffer($user, 'dead-reason.live', 'archived', Offer::ARCHIVE_REASON_STALE_DEAD);
        $this->makeOffer($user, 'abuse-reason.live', 'archived', Offer::ARCHIVE_REASON_CF_ABUSE);

        $abused = Offer::query()->where('domain', 'abuse-reason.live')->first();
        $abused?->forceFill(['cf_abuse_reporter' => 'Netcraft'])->save();

        $this->actingAs($user)
            ->get(route('offers.archive.index', ['archive_reason' => 'cf_abuse']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Archive')
                ->where('offers.data.0.domain', 'abuse-reason.live')
                ->where('offers.data.0.archive_reason', 'cf_abuse')
                ->where('offers.data.0.archive_reason_label', 'CF abuse · компанія · Netcraft')
                ->where('offers.data.0.cf_abuse_kind', 'company')
                ->where('offers.total', 1));
    }

    public function test_artisan_poll_command_runs(): void
    {
        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/*/abuse-reports*' => Http::response([
                'success' => true,
                'result' => ['reports' => []],
            ]),
        ]);

        $this->artisan('cloudflare:poll-abuse')
            ->expectsOutputToContain('cf_abuse accounts=0')
            ->assertSuccessful();
    }

    /**
     * @return array{0: Offer, 1: User}
     */
    private function liveOfferWithTelegram(string $domain): array
    {
        $user = User::factory()->create();
        $this->settingsWithCf($user, telegram: true);
        $offer = $this->makeOffer($user, $domain, 'deployed');

        return [$offer, $user];
    }

    private function settingsWithCf(User $user, bool $telegram = false): UserSetting
    {
        return UserSetting::query()->create([
            'user_id' => $user->id,
            'cloudflare_api_token' => 'cf-token',
            'cloudflare_account_id' => 'acct1',
            'tg_bot_token' => $telegram ? 'bot-token' : null,
            'tg_chat_id' => $telegram ? '123' : null,
        ]);
    }

    private function makeOffer(User $user, string $domain, string $status, ?string $reason = null): Offer
    {
        return Offer::query()->create([
            'user_id' => $user->id,
            'folder' => $domain,
            'brand' => 'AbuseBrand',
            'domain' => $domain,
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'default',
            'status' => $status,
            'archived_at' => $status === 'archived' ? now() : null,
            'archive_reason' => $reason,
            'from_search_team' => false,
        ]);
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

    /**
     * @param  list<array<string, mixed>>  $reports
     * @return array<string, mixed>
     */
    private function cfReportsFake(string $accountId, array $reports): array
    {
        $base = 'https://api.cloudflare.com/client/v4/accounts/'.$accountId.'/abuse-reports';
        $map = [];

        foreach ($reports as $report) {
            $id = trim((string) ($report['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $map[$base.'/'.$id] = Http::response([
                'success' => true,
                'result' => $report,
            ]);
        }

        $map[$base.'*'] = Http::response([
            'success' => true,
            'result' => ['reports' => $reports],
        ]);

        return $map;
    }
}
