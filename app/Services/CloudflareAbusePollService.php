<?php

namespace App\Services;

use App\Jobs\ArchiveCfAbuseOfferJob;
use App\Jobs\SwitchOfferCloudflareJob;
use App\Models\CloudflareAbuseReport;
use App\Models\CloudflareAccount;
use App\Models\Offer;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class CloudflareAbusePollService
{
    /** @var list<string> */
    public const NOTIFY_TYPES = ['PHISH', 'THREAT', 'GEN'];

    public const AUTO_ARCHIVE_AFTER_MINUTES = 3;

    /** @var list<string> */
    private const INACTIVE_STATUSES = ['archived', 'archiving', 'purging', 'teardown_failed'];

    public function __construct(
        private readonly CloudflareClient $cloudflare,
        private readonly TelegramNotifier $telegram,
        private readonly OfferTeardownService $teardown,
        private readonly OriginPool $pool,
        private readonly OriginEvacuationService $evacuation,
        private readonly PhishingEscalationService $phishEscalation,
    ) {}

    /**
     * @return array{accounts: int, fetched: int, new: int, notified: int, archived: int, forbidden: int, errors: int}
     */
    public function poll(): array
    {
        $stats = [
            'accounts' => 0,
            'fetched' => 0,
            'new' => 0,
            'notified' => 0,
            'archived' => 0,
            'forbidden' => 0,
            'errors' => 0,
        ];

        foreach ($this->uniqueCredentials() as $creds) {
            $stats['accounts']++;
            $result = $this->pollAccount($creds['token'], $creds['account_id'], $creds['name']);
            $stats['fetched'] += $result['fetched'];
            $stats['new'] += $result['new'];
            $stats['notified'] += $result['notified'];
            $stats['forbidden'] += $result['forbidden'] ? 1 : 0;
            $stats['errors'] += $result['error'] ? 1 : 0;
        }

        $stats['archived'] = $this->archiveDueOffers();

        return $stats;
    }

    /**
     * @return array{fetched: int, new: int, notified: int, forbidden: bool, error: bool}
     */
    private function pollAccount(string $token, string $accountId, string $name): array
    {
        $empty = [
            'fetched' => 0,
            'new' => 0,
            'notified' => 0,
            'forbidden' => false,
            'error' => false,
        ];

        $response = $this->cloudflare->listAbuseReports($token, $accountId, [
            'page' => 1,
            'per_page' => 50,
        ]);

        if ($response['forbidden']) {
            $this->logForbiddenOnce($accountId, $name, $response['status']);

            return [...$empty, 'forbidden' => true];
        }

        if (! $response['ok']) {
            Log::warning('cf_abuse.poll_failed', [
                'account_id' => $accountId,
                'name' => $name,
                'status' => $response['status'],
                'error' => $response['error'] ?? '',
            ]);

            return [...$empty, 'error' => true];
        }

        $new = 0;
        $notified = 0;

        foreach ($response['reports'] as $report) {
            if (! is_array($report)) {
                continue;
            }

            $outcome = $this->ingest($token, $accountId, $report);
            if ($outcome['created']) {
                $new++;
            }
            if ($outcome['notified']) {
                $notified++;
            }
        }

        return [
            'fetched' => count($response['reports']),
            'new' => $new,
            'notified' => $notified,
            'forbidden' => false,
            'error' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{created: bool, notified: bool}
     */
    private function ingest(string $token, string $accountId, array $report): array
    {
        $cfReportId = trim((string) ($report['id'] ?? ''));
        if ($cfReportId === '') {
            return ['created' => false, 'notified' => false];
        }

        $existing = CloudflareAbuseReport::query()
            ->where('cloudflare_account_id', $accountId)
            ->where('cf_report_id', $cfReportId)
            ->first();

        if ($existing) {
            if ($existing->notified_at === null) {
                return ['created' => false, 'notified' => $this->notifyIfNeeded($existing)];
            }

            return ['created' => false, 'notified' => false];
        }

        $domain = $this->normalizeDomain((string) ($report['domain'] ?? ''));
        $type = strtoupper(trim((string) ($report['type'] ?? '')));
        $status = strtolower(trim((string) ($report['status'] ?? '')));
        $report = $this->hydrateSubmitter($token, $accountId, $cfReportId, $type, $report);
        $offer = $this->matchOffer($domain);
        $reporter = CloudflareAbuseReport::classifySubmitter($report['submitter'] ?? null);

        try {
            $row = CloudflareAbuseReport::query()->create([
                'cloudflare_account_id' => $accountId,
                'cf_report_id' => $cfReportId,
                'domain' => $domain !== '' ? $domain : null,
                'type' => $type !== '' ? $type : null,
                'status' => $status !== '' ? $status : null,
                'reporter_kind' => $reporter['kind'],
                'reporter_label' => $reporter['label'],
                'offer_id' => $offer?->id,
                'user_id' => $offer?->user_id,
                'payload' => $this->compactPayload($report),
            ]);
        } catch (UniqueConstraintViolationException) {
            return ['created' => false, 'notified' => false];
        }

        if ($offer && in_array($type, self::NOTIFY_TYPES, true)) {
            $this->markLiveOfferAbused($offer, $reporter);
        }

        return [
            'created' => true,
            'notified' => $this->notifyIfNeeded($row, $offer),
        ];
    }

    private function notifyIfNeeded(CloudflareAbuseReport $row, ?Offer $offer = null): bool
    {
        if ($row->notified_at !== null) {
            return false;
        }

        $type = strtoupper(trim((string) ($row->type ?? '')));
        if (! in_array($type, self::NOTIFY_TYPES, true)) {
            $row->forceFill(['notified_at' => now()])->save();

            return false;
        }

        $offer ??= $row->offer_id
            ? Offer::query()->with(['user.settings'])->find($row->offer_id)
            : $this->matchOffer((string) ($row->domain ?? ''));

        if (! $offer || in_array($offer->status, self::INACTIVE_STATUSES, true)) {
            $row->forceFill(['notified_at' => now()])->save();

            return false;
        }

        $this->markLiveOfferAbused($offer, [
            'kind' => $row->reporter_kind ?: 'anonymous',
            'label' => $row->reporter_label ?: 'анонім',
        ]);

        if ($this->offerAlreadyNotified($offer, $row)) {
            $row->forceFill([
                'offer_id' => $row->offer_id ?: $offer->id,
                'user_id' => $row->user_id ?: $offer->user_id,
                'notified_at' => now(),
            ])->save();

            return false;
        }

        $sent = $this->notifyTelegram($offer, $row);

        if (! $sent) {
            Log::warning('cf_abuse.telegram_failed', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'cf_report_id' => $row->cf_report_id,
            ]);
        }

        $row->forceFill([
            'offer_id' => $row->offer_id ?: $offer->id,
            'user_id' => $row->user_id ?: $offer->user_id,
            'notified_at' => now(),
        ])->save();

        return $sent;
    }

    /**
     * @param  array{kind: string, label: string}|null  $reporter
     */
    private function markLiveOfferAbused(Offer $offer, ?array $reporter = null): void
    {
        if (in_array($offer->status, self::INACTIVE_STATUSES, true)) {
            return;
        }

        $patch = [];
        if ($reporter !== null) {
            $next = $this->preferredReporterLabel(
                (string) ($offer->cf_abuse_reporter ?? ''),
                $reporter,
            );
            if ($next !== (string) ($offer->cf_abuse_reporter ?? '')) {
                $patch['cf_abuse_reporter'] = $next;
            }
        }

        if ($offer->cf_abuse_at === null) {
            $patch['cf_abuse_at'] = now();
            if (! isset($patch['cf_abuse_reporter'])) {
                $patch['cf_abuse_reporter'] = $reporter['label'] ?? 'анонім';
            }
        }

        if ($patch === []) {
            return;
        }

        $firstMark = $offer->cf_abuse_at === null;
        $offer->forceFill($patch)->save();

        $kind = (string) ($reporter['kind'] ?? $offer->cfAbuseReporterKind() ?? 'anonymous');
        if ($kind === 'company') {
            $this->scheduleAutoArchive($offer);

            return;
        }

        if ($firstMark) {
            $this->remapAnonymousOffer($offer);
        }
    }

    /**
     * @param  array{kind: string, label: string}  $incoming
     */
    private function preferredReporterLabel(string $current, array $incoming): string
    {
        $next = trim((string) ($incoming['label'] ?? ''));
        if ($next === '') {
            $next = 'анонім';
        }

        if ($current === '' || $current === 'анонім') {
            return $next;
        }

        if (($incoming['kind'] ?? '') === 'company') {
            return $next;
        }

        return $current;
    }

    public function archiveDueOffers(): int
    {
        $cutoff = now()->subMinutes(self::AUTO_ARCHIVE_AFTER_MINUTES);
        $offers = Offer::query()
            ->with('user')
            ->whereNotIn('status', self::INACTIVE_STATUSES)
            ->whereNotNull('cf_abuse_at')
            ->where('cf_abuse_at', '<=', $cutoff)
            ->orderBy('id')
            ->get();

        $archived = 0;
        foreach ($offers as $offer) {
            if ($offer->cfAbuseReporterKind() !== 'company') {
                continue;
            }
            if ($this->archiveOfferNow($offer)) {
                $archived++;
            }
        }

        return $archived;
    }

    public function archiveOfferNow(Offer $offer): bool
    {
        $offer->refresh();
        if (in_array($offer->status, self::INACTIVE_STATUSES, true)) {
            return false;
        }

        if ($offer->cfAbuseReporterKind() !== 'company') {
            return false;
        }

        $actor = $offer->user
            ?? User::query()->where('role', User::ROLE_ADMIN)->orderBy('id')->first();
        if (! $actor) {
            Log::warning('cf_abuse.auto_archive_no_actor', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
            ]);

            return false;
        }

        try {
            $this->teardown->enqueueArchive($offer, $actor, Offer::ARCHIVE_REASON_CF_ABUSE);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'вже архівується') || str_contains($msg, 'в архіві')) {
                return false;
            }

            Log::warning('cf_abuse.auto_archive_failed', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'error' => $msg,
            ]);

            return false;
        }

        return true;
    }

    private function scheduleAutoArchive(Offer $offer): void
    {
        ArchiveCfAbuseOfferJob::dispatch($offer->id)
            ->delay(now()->addMinutes(self::AUTO_ARCHIVE_AFTER_MINUTES));
    }

    /**
     * Competitor send-anon: hop onto another Cloudflare spare and another origin.
     * Company / regulator reports still archive — they follow the domain.
     */
    private function remapAnonymousOffer(Offer $offer): void
    {
        $offer->refresh();
        if (in_array($offer->status, self::INACTIVE_STATUSES, true)) {
            return;
        }

        $originHost = $this->queueAnonymousOriginMove($offer);
        $offer = $offer->fresh() ?? $offer;

        $cfTarget = null;
        if ($this->phishEscalation->isActive($offer)) {
            Log::info('cf_abuse.anonymous_skip_cf', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'stage' => $offer->infra_meta['phish_escalation'] ?? null,
            ]);
        } else {
            $cfTarget = $this->queueAnonymousCloudflareSwitch($offer);
            $this->phishEscalation->markCfQueued($offer, 'api_remap');
        }

        Log::info('cf_abuse.anonymous_remap', [
            'offer_id' => $offer->id,
            'domain' => $offer->domain,
            'cloudflare' => $cfTarget,
            'origin' => $originHost,
        ]);
    }

    private function queueAnonymousOriginMove(Offer $offer): ?string
    {
        $from = $this->pool->boundHost($offer);

        try {
            $target = $this->pool->allocate($offer, $from !== '' ? $from : null);
        } catch (RuntimeException $e) {
            Log::warning('cf_abuse.anonymous_no_origin', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $to = trim((string) $target->host);
        if ($to === '' || strcasecmp($to, $from) === 0) {
            return null;
        }

        try {
            $this->evacuation->moveOffersTo(collect([$offer]), $target);
        } catch (\Throwable $e) {
            Log::warning('cf_abuse.anonymous_origin_failed', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'from' => $from,
                'to' => $to,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $to;
    }

    private function queueAnonymousCloudflareSwitch(Offer $offer): ?string
    {
        $target = $this->pickSpareCloudflareTarget($offer);
        if ($target === null) {
            Log::warning('cf_abuse.anonymous_no_cloudflare', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
            ]);

            return null;
        }

        try {
            SwitchOfferCloudflareJob::dispatch($offer->id, $target);
        } catch (\Throwable $e) {
            Log::warning('cf_abuse.anonymous_cloudflare_failed', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'target' => $target,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $target;
    }

    private function pickSpareCloudflareTarget(Offer $offer): ?string
    {
        $currentAccountId = trim((string) ($offer->cloudflare_account_id ?? ''));
        $counts = CloudflareAccount::offerCountsByAccountId();

        $best = CloudflareAccount::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->filter(function (CloudflareAccount $account) use ($currentAccountId) {
                if (! $account->isUsable()) {
                    return false;
                }

                $accountId = trim((string) $account->account_id);
                if ($accountId === '') {
                    return false;
                }

                return $currentAccountId === '' || ! hash_equals($currentAccountId, $accountId);
            })
            ->sortBy(function (CloudflareAccount $account) use ($counts) {
                $accountId = trim((string) $account->account_id);

                return sprintf('%010d-%010d', (int) ($counts[$accountId] ?? 0), (int) $account->id);
            })
            ->first();

        if ($best instanceof CloudflareAccount) {
            return 'spare:'.$best->id;
        }

        $offer->loadMissing('user.settings');
        $backup = $offer->user?->settings?->cloudflareSlotCredentials('backup');
        $backupId = trim((string) ($backup['account_id'] ?? ''));
        $backupToken = trim((string) ($backup['token'] ?? ''));
        if ($backupToken !== '' && $backupId !== '' && ($currentAccountId === '' || ! hash_equals($currentAccountId, $backupId))) {
            return 'backup';
        }

        return null;
    }

    private function offerAlreadyNotified(Offer $offer, CloudflareAbuseReport $row): bool
    {
        $query = CloudflareAbuseReport::query()
            ->whereNotNull('notified_at')
            ->where('id', '!=', $row->id)
            ->where(function ($inner) use ($offer): void {
                $inner->where('offer_id', $offer->id);
                $domain = strtolower(trim((string) $offer->domain));
                if ($domain !== '') {
                    $inner->orWhereRaw('LOWER(domain) = ?', [$domain]);
                }
            });

        return $query->exists();
    }

    private function notifyTelegram(Offer $offer, CloudflareAbuseReport $row): bool
    {
        $offer->loadMissing('user.settings');
        $settings = $offer->user?->settings;
        if (! $settings instanceof UserSetting) {
            return false;
        }

        return $this->telegram->send($settings, $this->telegramText($offer, $row));
    }

    private function matchOffer(string $domain): ?Offer
    {
        if ($domain === '') {
            return null;
        }

        return Offer::query()
            ->with(['user.settings'])
            ->whereRaw('LOWER(domain) = ?', [$domain])
            ->orderByRaw("CASE WHEN status IN ('archived','archiving','purging','teardown_failed') THEN 1 ELSE 0 END")
            ->orderByDesc('id')
            ->first();
    }

    private function normalizeDomain(string $raw): string
    {
        $domain = strtolower(trim($raw));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = explode('/', $domain)[0];
        $domain = explode(':', $domain)[0];
        $domain = rtrim($domain, '.');

        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }

        return $domain;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function hydrateSubmitter(string $token, string $accountId, string $cfReportId, string $type, array $report): array
    {
        if (! in_array($type, self::NOTIFY_TYPES, true) || ! $this->submitterMissing($report['submitter'] ?? null)) {
            return $report;
        }

        $detail = $this->cloudflare->getAbuseReport($token, $accountId, $cfReportId);
        if (! ($detail['ok'] ?? false) || ! is_array($detail['report'] ?? null)) {
            return $report;
        }

        foreach (['submitter', 'justification', 'original_work', 'urls'] as $key) {
            if (! array_key_exists($key, $report) && array_key_exists($key, $detail['report'])) {
                $report[$key] = $detail['report'][$key];
            }
        }

        if (isset($detail['report']['submitter'])) {
            $report['submitter'] = $detail['report']['submitter'];
        }

        return $report;
    }

    private function submitterMissing(mixed $submitter): bool
    {
        if (! is_array($submitter)) {
            return true;
        }

        foreach (['company', 'email', 'email_domain', 'name'] as $key) {
            if (trim((string) ($submitter[$key] ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function compactPayload(array $report): array
    {
        unset($report['justification'], $report['original_work']);
        $submitter = $report['submitter'] ?? null;
        if (is_array($submitter)) {
            $email = strtolower(trim((string) ($submitter['email'] ?? '')));
            $emailDomain = '';
            if (str_contains($email, '@')) {
                $emailDomain = ltrim((string) strrchr($email, '@'), '@');
            }
            $report['submitter'] = array_filter([
                'company' => trim((string) ($submitter['company'] ?? '')),
                'email_domain' => $emailDomain,
            ], static fn ($value) => $value !== '');
        } else {
            unset($report['submitter']);
        }

        return $report;
    }

    private function telegramText(Offer $offer, CloudflareAbuseReport $row): string
    {
        $offer->loadMissing('user');
        $domain = $offer->domain;
        $url = route('offers.index', ['domain' => $domain], true);
        $user = $offer->user;
        $userLine = null;
        if ($user) {
            $name = trim((string) $user->name);
            $email = trim((string) $user->email);
            $userLine = 'Юзер: '.($name !== '' ? $name : $email);
            if ($name !== '' && $email !== '' && strcasecmp($name, $email) !== 0) {
                $userLine .= ' ('.$email.')';
            }
        }

        $templateId = trim((string) ($offer->template ?? ''));
        $templateLine = null;
        if ($templateId !== '') {
            $label = app(TemplateCatalog::class)->label($templateId);
            $templateLine = 'Шаблон: '.$label.($label !== $templateId ? ' ('.$templateId.')' : '');
        }

        $created = $offer->created_at?->timezone('Europe/Kyiv')->format('d.m.Y H:i');
        $geo = strtoupper(trim((string) ($offer->geo ?? '')));
        $lang = strtolower(trim((string) ($offer->lang ?? '')));
        $geoLine = $geo !== '' ? 'GEO: '.$geo.($lang !== '' ? ' / '.$lang : '') : null;

        return implode("\n", array_filter([
            '⚠️ Cloudflare abuse',
            '',
            'Домен: '.$domain,
            'Тип: '.strtoupper((string) $row->type),
            'Джерело: '.$row->reporterLine(),
            $userLine,
            trim((string) $offer->brand) !== '' ? 'Бренд: '.$offer->brand : null,
            $geoLine,
            $templateLine,
            $created !== null ? 'Створено: '.$created : null,
            '',
            $this->telegramActionLine($row),
            $url,
        ], static fn ($line) => $line !== null));
    }

    private function telegramActionLine(CloudflareAbuseReport $row): string
    {
        if (($row->reporter_kind ?: 'anonymous') === 'company') {
            return 'Автоматично заархівується через '.self::AUTO_ARCHIVE_AFTER_MINUTES.' хв, щоб хостер не вимкнув origin.';
        }

        return 'Анонімний abuse — змінили Cloudflare і сервер. Від вас дій не потрібно.';
    }

    private function logForbiddenOnce(string $accountId, string $name, int $status): void
    {
        $key = 'cf_abuse.forbidden.'.$accountId;
        if (! Cache::add($key, true, now()->addHours(6))) {
            return;
        }

        Log::warning('cf_abuse.forbidden', [
            'account_id' => $accountId,
            'name' => $name,
            'status' => $status,
            'hint' => 'Cloudflare API token needs Account → Trust and Safety → Read',
        ]);
    }

    /**
     * @return list<array{token: string, account_id: string, name: string}>
     */
    private function uniqueCredentials(): array
    {
        $seen = [];
        $out = [];

        foreach (UserSetting::query()->get() as $settings) {
            foreach (['primary', 'backup'] as $slot) {
                $creds = $settings->cloudflareSlotCredentials($slot);
                $this->pushCredential($out, $seen, $creds);
            }
        }

        foreach (CloudflareAccount::query()->where('is_active', true)->get() as $account) {
            if (! $account->isUsable()) {
                continue;
            }
            $this->pushCredential($out, $seen, $account->credentials());
        }

        return $out;
    }

    /**
     * @param  list<array{token: string, account_id: string, name: string}>  $out
     * @param  array<string, true>  $seen
     * @param  array{token: string, account_id: string, name: string}  $creds
     */
    private function pushCredential(array &$out, array &$seen, array $creds): void
    {
        $token = $creds['token'] ?? '';
        $accountId = $creds['account_id'] ?? '';
        if ($token === '' || $accountId === '') {
            return;
        }

        $key = $accountId.'|'.hash('sha256', $token);
        if (isset($seen[$key])) {
            return;
        }

        $seen[$key] = true;
        $out[] = [
            'token' => $token,
            'account_id' => $accountId,
            'name' => (string) ($creds['name'] ?? ''),
        ];
    }
}
