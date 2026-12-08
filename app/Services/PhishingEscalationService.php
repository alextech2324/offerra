<?php

namespace App\Services;

use App\Jobs\EvaluatePhishingEscalationJob;
use App\Jobs\SwitchOfferCloudflareJob;
use App\Jobs\SwitchOfferEdgeJob;
use App\Models\CloudflareAccount;
use App\Models\Offer;
use App\Models\UserSetting;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PhishingEscalationService
{
    public const WATCH_MINUTES = 12;

    public const STAGE_CF_QUEUED = 'cf_queued';

    public const STAGE_WATCHING = 'watching';

    public const STAGE_PROXY_QUEUED = 'proxy_queued';

    public const STAGE_DONE = 'done';

    /** @var list<string> */
    private const INACTIVE = ['archived', 'archiving', 'purging', 'teardown_failed'];

    public function __construct(
        private readonly OriginPool $pool,
        private readonly ProxyPool $proxies,
        private readonly OriginEvacuationService $evacuation,
        private readonly TelegramNotifier $telegram,
        private readonly TemplateCatalog $templates,
    ) {}

    public function onProbeResult(Offer $offer): void
    {
        if (in_array((string) $offer->status, self::INACTIVE, true)) {
            return;
        }

        if ($offer->availability_status === 'ok') {
            $this->clearIfWatching($offer);

            return;
        }

        if ($offer->availability_status !== 'down') {
            return;
        }

        if ($this->isOnProxy($offer) || $this->isCompanyAbuse($offer)) {
            return;
        }

        $error = $offer->availability_error;
        if ($this->shouldStayPut($offer, $error)) {
            return;
        }

        if ($this->isActive($offer)) {
            if ($this->duePassed($offer) && ($this->isPhishingError($error) || $this->isHttpsDead($error))) {
                $this->queueProxy($offer, (string) $error);
            }

            return;
        }

        if ($this->isPhishingError($error)) {
            $this->beginFromProbe($offer);
        }
    }

    public function markCfQueued(Offer $offer, string $source = 'api_remap'): void
    {
        $this->patchMeta($offer, [
            'phish_escalation' => self::STAGE_CF_QUEUED,
            'phish_escalation_source' => $source,
            'phish_escalation_due' => now()->addMinutes(self::WATCH_MINUTES)->timestamp,
        ]);
        EvaluatePhishingEscalationJob::dispatch($offer->id)
            ->delay(now()->addMinutes(self::WATCH_MINUTES));
    }

    public function isActive(Offer $offer): bool
    {
        $stage = $this->stage($offer);

        return in_array($stage, [self::STAGE_CF_QUEUED, self::STAGE_WATCHING, self::STAGE_PROXY_QUEUED], true);
    }

    public function watchAfterCloudflareSwitch(Offer $offer): void
    {
        $offer->refresh();
        if (in_array((string) $offer->status, self::INACTIVE, true)) {
            return;
        }
        if ($this->isOnProxy($offer) || $this->isCompanyAbuse($offer)) {
            return;
        }

        $stage = $this->stage($offer);
        $phish = $this->isPhishingError($offer->availability_error);
        $anonymousApi = $offer->cf_abuse_at !== null && $offer->cfAbuseReporterKind() === 'anonymous';

        if ($stage !== self::STAGE_CF_QUEUED && $stage !== self::STAGE_WATCHING && ! $phish && ! $anonymousApi) {
            return;
        }

        $this->patchMeta($offer, [
            'phish_escalation' => self::STAGE_WATCHING,
            'phish_escalation_due' => now()->addMinutes(self::WATCH_MINUTES)->timestamp,
            'phish_escalation_source' => $this->meta($offer)['phish_escalation_source'] ?? 'cf_switch',
        ]);
        EvaluatePhishingEscalationJob::dispatch($offer->id)
            ->delay(now()->addMinutes(self::WATCH_MINUTES));
    }

    public function evaluate(Offer $offer, OfferAvailabilityProbe $probe): void
    {
        $offer->refresh();
        if (in_array((string) $offer->status, self::INACTIVE, true)) {
            return;
        }
        if ($this->isOnProxy($offer)) {
            $this->patchMeta($offer, [
                'phish_escalation' => self::STAGE_DONE,
                'phish_escalation_due' => null,
            ]);

            return;
        }
        if ($this->isCompanyAbuse($offer)) {
            return;
        }

        $stage = $this->stage($offer);
        if (! in_array($stage, [self::STAGE_CF_QUEUED, self::STAGE_WATCHING], true)) {
            return;
        }

        if (! $this->duePassed($offer)) {
            return;
        }

        $probe->checkAndUpdate($offer, immediate: true);
        $offer = $offer->fresh() ?? $offer;

        if ($offer->availability_status === 'ok') {
            $this->clearIfWatching($offer);

            return;
        }

        $error = (string) $offer->availability_error;
        if ($this->shouldStayPut($offer, $error)) {
            Log::info('phish_escalation.skip_not_phish', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'error' => $error,
            ]);

            return;
        }

        if ($this->isPhishingError($error) || $this->isHttpsDead($error)) {
            $this->queueProxy($offer, $error);

            return;
        }
    }

    private function beginFromProbe(Offer $offer): void
    {
        if ($this->isOnProxy($offer) || $this->isCompanyAbuse($offer)) {
            return;
        }
        if ($this->isActive($offer)) {
            return;
        }

        $cfTarget = $this->pickSpareCloudflareTarget($offer);
        if ($cfTarget === null) {
            $this->queueProxy($offer, (string) $offer->availability_error, skipCf: true);

            return;
        }

        $this->moveOriginOnce($offer);
        $offer = $offer->fresh() ?? $offer;
        $this->patchMeta($offer, [
            'phish_escalation' => self::STAGE_CF_QUEUED,
            'phish_escalation_source' => 'probe',
            'phish_escalation_due' => now()->addMinutes(self::WATCH_MINUTES)->timestamp,
        ]);

        try {
            SwitchOfferCloudflareJob::dispatch($offer->id, $cfTarget);
        } catch (\Throwable $e) {
            Log::warning('phish_escalation.cf_dispatch_failed', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'error' => $e->getMessage(),
            ]);
        }

        EvaluatePhishingEscalationJob::dispatch($offer->id)
            ->delay(now()->addMinutes(self::WATCH_MINUTES));

        $this->notify(
            $offer,
            $this->telegramText(
                $offer,
                '⚠️ Фіш у пробі (в API акаунта скарги немає)',
                'Змінили Cloudflare і сервер. Чекаємо ~'.self::WATCH_MINUTES.' хв; якщо не зніме — переведемо на проксі. Від вас дій не потрібно.',
            ),
        );
    }

    private function queueProxy(Offer $offer, string $error, bool $skipCf = false): void
    {
        if ($this->isOnProxy($offer) || $this->stage($offer) === self::STAGE_PROXY_QUEUED) {
            return;
        }

        try {
            $proxy = $this->proxies->allocate($offer);
        } catch (RuntimeException $e) {
            Log::warning('phish_escalation.no_proxy', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'error' => $e->getMessage(),
            ]);
            $this->notify(
                $offer,
                $this->telegramText(
                    $offer,
                    '⚠️ Фіш у пробі (в API акаунта скарги немає)',
                    'Потрібен проксі, але активного сервера немає.',
                ),
            );

            return;
        }

        $this->patchMeta($offer, [
            'phish_escalation' => self::STAGE_PROXY_QUEUED,
            'phish_escalation_due' => null,
        ]);

        SwitchOfferEdgeJob::dispatch($offer->id, 'proxy:'.$proxy->id);

        $action = $skipCf
            ? 'Немає вільного Cloudflare — одразу на проксі. Від вас дій не потрібно.'
            : 'Клауд не зняв фіш — перевели на проксі. Від вас дій не потрібно.';
        $title = $skipCf
            ? '⚠️ Фіш у пробі (в API акаунта скарги немає)'
            : '⚠️ Фіш після Cloudflare';

        $this->notify(
            $offer,
            $this->telegramText($offer, $title, $action),
        );

        Log::info('phish_escalation.proxy', [
            'offer_id' => $offer->id,
            'domain' => $offer->domain,
            'proxy_id' => $proxy->id,
            'error' => $error,
            'skip_cf' => $skipCf,
        ]);
    }

    private function moveOriginOnce(Offer $offer): void
    {
        $from = $this->pool->boundHost($offer);

        try {
            $target = $this->pool->allocate($offer, $from !== '' ? $from : null);
        } catch (RuntimeException $e) {
            Log::warning('phish_escalation.no_origin', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $to = trim((string) $target->host);
        if ($to === '' || strcasecmp($to, $from) === 0) {
            return;
        }

        try {
            $this->evacuation->moveOffersTo(collect([$offer]), $target);
        } catch (\Throwable $e) {
            Log::warning('phish_escalation.origin_failed', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'from' => $from,
                'to' => $to,
                'error' => $e->getMessage(),
            ]);
        }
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

    public function isPhishingError(?string $error): bool
    {
        return is_string($error) && str_contains(strtolower($error), 'phishing');
    }

    public function isHttpsDead(?string $error): bool
    {
        $e = strtolower((string) $error);
        if ($e === '') {
            return false;
        }

        return str_contains($e, 'port 443')
            || str_contains($e, 'couldn\'t connect')
            || str_contains($e, 'failed to connect')
            || str_contains($e, 'curl error 7')
            || str_contains($e, 'timeout')
            || str_contains($e, 'cloudflare http 52')
            || str_contains($e, 'unrecognized name')
            || str_contains($e, 'tls/ssl error');
    }

    private function duePassed(Offer $offer): bool
    {
        $due = (int) ($this->meta($offer)['phish_escalation_due'] ?? 0);

        return $due > 0 && $due <= now()->timestamp + 5;
    }

    private function shouldStayPut(Offer $offer, ?string $error): bool
    {
        if ($offer->registrar_hold || $offer->registrar_disabled) {
            return true;
        }

        $e = (string) $error;

        return str_starts_with($e, 'NXDOMAIN')
            || str_starts_with($e, 'No A record')
            || str_contains($e, 'Parking');
    }

    private function isOnProxy(Offer $offer): bool
    {
        return ($this->meta($offer)['edge'] ?? '') === 'proxy';
    }

    private function isCompanyAbuse(Offer $offer): bool
    {
        return $offer->cfAbuseReporterKind() === 'company';
    }

    private function stage(Offer $offer): string
    {
        return trim((string) ($this->meta($offer)['phish_escalation'] ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(Offer $offer): array
    {
        return is_array($offer->infra_meta) ? $offer->infra_meta : [];
    }

    /**
     * @param  array<string, mixed>  $patch
     */
    private function patchMeta(Offer $offer, array $patch): void
    {
        $meta = $this->meta($offer);
        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($meta[$key]);
            } else {
                $meta[$key] = $value;
            }
        }
        $offer->forceFill(['infra_meta' => $meta])->save();
    }

    private function clearIfWatching(Offer $offer): void
    {
        if (! $this->isActive($offer) && $this->stage($offer) !== self::STAGE_DONE) {
            return;
        }

        $this->patchMeta($offer, [
            'phish_escalation' => null,
            'phish_escalation_due' => null,
            'phish_escalation_source' => null,
        ]);
    }

    private function notify(Offer $offer, string $text): void
    {
        $offer->loadMissing('user.settings');
        $settings = $offer->user?->settings;
        if (! $settings instanceof UserSetting) {
            return;
        }

        try {
            $this->telegram->send($settings, $text);
        } catch (\Throwable $e) {
            Log::warning('phish_escalation.telegram_failed', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function telegramText(Offer $offer, string $title, string $action): string
    {
        $offer->loadMissing('user');
        $domain = (string) $offer->domain;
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
            $label = $this->templates->label($templateId);
            $templateLine = 'Шаблон: '.$label.($label !== $templateId ? ' ('.$templateId.')' : '');
        }

        $created = $offer->created_at?->timezone('Europe/Kyiv')->format('d.m.Y H:i');
        $geo = strtoupper(trim((string) ($offer->geo ?? '')));
        $lang = strtolower(trim((string) ($offer->lang ?? '')));
        $geoLine = $geo !== '' ? 'GEO: '.$geo.($lang !== '' ? ' / '.$lang : '') : null;

        return implode("\n", array_filter([
            $title,
            '',
            'Домен: '.$domain,
            $userLine,
            trim((string) $offer->brand) !== '' ? 'Бренд: '.$offer->brand : null,
            $geoLine,
            $templateLine,
            $created !== null ? 'Створено: '.$created : null,
            '',
            $action,
            $url,
        ], static fn ($line) => $line !== null));
    }
}
