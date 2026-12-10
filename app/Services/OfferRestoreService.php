<?php

namespace App\Services;

use App\Models\GeoMinDeposit;
use App\Models\Offer;
use App\Models\User;
use App\Models\UserSetting;
use App\Support\InfrastructureOptions;
use App\Support\MarketOptions;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class OfferRestoreService
{
    public function __construct(
        private readonly OfferGenerator $generator,
        private readonly InfrastructureProvisioner $provisioner,
    ) {}

    /**
     * @param  array{template?: string, geo?: string, cloudflare_slot?: string, avoid_host?: string}  $overrides
     */
    public function restore(Offer $offer, User $initiatedBy, array $overrides = []): Offer
    {
        $offer->refresh();
        $offer->loadMissing('user.settings');

        if ($offer->status !== 'archived') {
            throw new RuntimeException('Повернути з архіву можна лише повністю заархівований оффер.');
        }

        $domain = strtolower(trim((string) $offer->domain));

        $conflict = Offer::query()
            ->whereRaw('LOWER(domain) = ?', [$domain])
            ->where('id', '!=', $offer->id)
            ->whereNotIn('status', ['archived', 'archiving', 'purging', 'teardown_failed'])
            ->exists();

        if ($conflict) {
            throw new RuntimeException(
                "Активний оффер з доменом {$domain} вже існує. Спочатку заархівуйте його або змініть домен.",
            );
        }

        $settings = $offer->user?->settings;

        if (! $settings) {
            throw new RuntimeException('У власника оффера немає налаштувань Server.');
        }

        if (! InfrastructureProvisioner::settingsReady($settings)) {
            throw new RuntimeException(
                'Заповніть SSH, Cloudflare і Dynadot у налаштуваннях власника, щоб поновити оффер.',
            );
        }

        $pool = app(OriginPool::class);
        $avoidHost = trim((string) ($overrides['avoid_host'] ?? ''));
        if ($avoidHost === '') {
            $avoidHost = $pool->boundHost($offer);
        }

        $this->applyRestoreChoices($offer, $overrides);

        // Drop the old origin pin before rebuild so restore cannot SSH a deleted IP.
        $pool->unbind($offer);

        // Rebuild while still archived so a failure keeps the offer in the archive list.
        $this->generator->rebuildLocalFolder($offer->fresh());

        $preferred = $offer->user?->settings?->preferredEdge()
            ?? InfrastructureOptions::EDGE_PROXY;
        if ($preferred === InfrastructureOptions::EDGE_PROXY && ! app(ProxyPool::class)->hasCapacity()) {
            $preferred = InfrastructureOptions::EDGE_CLOUDFLARE;
        }
        $options = InfrastructureOptions::fromPreferredEdge($preferred);

        // Fresh infra progress — archive deleted origin/CF zone; do not trust old "done" flags.
        $meta = ['options' => $options];
        $this->applyCloudflareSlot($offer, $settings, $overrides, $meta);

        $offer->update([
            'status' => 'generated',
            'archived_at' => null,
            'archived_by' => null,
            'archive_reason' => null,
            'teardown_meta' => null,
            'deploy_error' => null,
            'remote_path' => null,
            'deployed_at' => null,
            // Fresh pool allocation on restore — the old server may be gone or full.
            'deploy_panel_name' => null,
            'provision_infrastructure' => true,
            'infra_status' => 'pending',
            'infra_error' => null,
            'infra_meta' => $meta,
            'availability_status' => 'unchecked',
            'availability_error' => null,
            'availability_checked_at' => null,
            'availability_fail_streak' => 0,
            'cf_abuse_at' => null,
            'cf_abuse_reporter' => null,
            'registrar_hold' => false,
            'registrar_unverified' => false,
            'registrar_disabled' => false,
            'registrar_checked_at' => null,
            'submitted_for_indexing' => false,
            // Start a new 14-day brand shield immediately, same as adding a domain.
            // Inspect still waits: it requires submitted_for_indexing.
            'indexed_at' => now(),
            'google_index_status' => null,
            'google_indexed_at' => null,
            'google_index_checked_at' => null,
            'google_index_coverage' => null,
            'google_index_canonical' => null,
        ]);

        $fresh = $offer->fresh();
        $this->bindRestoredOrigin($pool, $fresh, $avoidHost);
        $this->provisioner->enqueue($fresh->fresh());

        Log::info('Offer restored from archive', [
            'offer_id' => $offer->id,
            'domain' => $domain,
            'by' => $initiatedBy->id,
        ]);

        return $offer->fresh();
    }

    /**
     * @param  array{template?: string, geo?: string, cloudflare_slot?: string, avoid_host?: string}  $overrides
     * @param  array<string, mixed>  $meta
     */
    private function applyCloudflareSlot(Offer $offer, UserSetting $settings, array $overrides, array &$meta): void
    {
        $slot = trim((string) ($overrides['cloudflare_slot'] ?? ''));
        if ($slot !== 'backup') {
            return;
        }

        $resolved = $this->provisioner->resolveCloudflareSwitchTarget($settings, 'backup');
        $meta['cloudflare_slot'] = $resolved['slot'];
        if ($resolved['pool_id'] !== null) {
            $meta['cloudflare_pool_id'] = $resolved['pool_id'];
        } else {
            unset($meta['cloudflare_pool_id']);
        }

        $offer->forceFill([
            'cloudflare_api_token' => $resolved['creds']['token'],
            'cloudflare_account_id' => $resolved['creds']['account_id'] !== '' ? $resolved['creds']['account_id'] : null,
            'cloudflare_account_name' => $resolved['creds']['name'] !== '' ? $resolved['creds']['name'] : null,
        ])->save();
    }

    private function bindRestoredOrigin(OriginPool $pool, Offer $offer, string $avoidHost): void
    {
        $exclude = $avoidHost !== '' ? $pool->serverForHost($avoidHost) : null;

        try {
            $server = $pool->allocate($offer, $exclude);
        } catch (RuntimeException $e) {
            if ($exclude === null) {
                throw $e;
            }

            Log::warning('Offer restore fell back to previous origin pool host', [
                'offer_id' => $offer->id,
                'domain' => $offer->domain,
                'avoid_host' => $avoidHost,
                'error' => $e->getMessage(),
            ]);
            $server = $pool->allocate($offer);
        }

        $pool->bind($offer, $server);
    }

    /**
     * Apply optional template / GEO before rebuildLocalFolder, while still archived.
     *
     * @param  array{template?: string, geo?: string, cloudflare_slot?: string, avoid_host?: string}  $overrides
     */
    private function applyRestoreChoices(Offer $offer, array $overrides): void
    {
        $hasTemplate = filled($overrides['template'] ?? null);
        $hasGeo = filled($overrides['geo'] ?? null);

        if (! $hasTemplate && ! $hasGeo) {
            return;
        }

        $catalog = app(TemplateCatalog::class);
        $template = $hasTemplate
            ? trim((string) $overrides['template'])
            : (string) $offer->template;
        $allowed = $catalog->selectableIds((string) $offer->template);

        if (! in_array($template, $allowed, true)) {
            throw new RuntimeException('Цей шаблон вимкнено');
        }

        $geo = $hasGeo
            ? MarketOptions::normalizeGeo((string) $overrides['geo'])
            : MarketOptions::normalizeGeo((string) $offer->geo);

        $pinned = TemplateCatalog::pinVesperaMarket([
            'template' => $template,
            'geo' => $geo,
            'lang' => (string) $offer->lang,
            'phone' => (string) $offer->phone,
            'phone_countries' => $offer->phoneCountriesList(),
        ]);

        $template = (string) $pinned['template'];
        $geo = (string) $pinned['geo'];
        $lang = strtolower((string) $pinned['lang']);
        $phone = strtolower((string) $pinned['phone']);
        $phoneCountries = is_array($pinned['phone_countries'] ?? null)
            ? $pinned['phone_countries']
            : $offer->phoneCountriesList();
        $minDeposit = (string) ($offer->min_deposit ?: '250');
        $currency = strtoupper((string) ($offer->currency ?: 'EUR'));

        if (! TemplateCatalog::usesMlGeo($template) && $hasGeo) {
            $lang = MarketOptions::defaultLangForGeo($geo);
            $codes = $catalog->languageCodesFor($template);
            if ($codes !== [] && ! in_array($lang, $codes, true)) {
                $lang = in_array('en', $codes, true) ? 'en' : $codes[0];
            }

            $geoPhone = MarketOptions::phoneForGeo($geo);
            $phoneCountries = MarketOptions::sanitizePhoneCodes($phoneCountries);
            if (! in_array($geoPhone, $phoneCountries, true)) {
                $phoneCountries[] = $geoPhone;
            }
            $phone = $geoPhone;

            $deposit = GeoMinDeposit::catalog()[$geo] ?? null;
            if (is_array($deposit)) {
                if (filled($deposit['min_deposit'] ?? null)) {
                    $minDeposit = (string) $deposit['min_deposit'];
                }
                if (filled($deposit['currency'] ?? null)) {
                    $currency = strtoupper((string) $deposit['currency']);
                }
            } else {
                $preset = MarketOptions::geoPresetsByCode()[$geo] ?? null;
                if (! empty($preset['currency'])) {
                    $currency = strtoupper((string) $preset['currency']);
                }
            }
        }

        $normalized = MarketOptions::normalizePhoneFields($phone, $phoneCountries, $geo);

        $offer->forceFill([
            'template' => $template,
            'geo' => $geo,
            'lang' => $lang,
            'phone' => $normalized['phone'],
            'phone_countries' => implode(',', $normalized['phone_countries']),
            'min_deposit' => $minDeposit,
            'currency' => $currency,
        ])->save();
    }
}
