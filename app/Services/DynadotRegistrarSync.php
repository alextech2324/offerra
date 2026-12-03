<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\UserSetting;
use App\Support\DomainName;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class DynadotRegistrarSync
{
    /** @var list<string> */
    private const INACTIVE = ['archived', 'archiving', 'purging', 'teardown_failed'];

    public function __construct(private readonly DynadotClient $dynadot) {}

    /**
     * @return array{accounts: int, updated: int, skipped: int}
     */
    public function syncAllAccounts(): array
    {
        $accounts = UserSetting::query()
            ->whereNotNull('dynadot_api_key')
            ->where('dynadot_api_key', '!=', '')
            ->orderBy('id')
            ->get();

        $updated = 0;
        $skipped = 0;

        foreach ($accounts as $settings) {
            try {
                $updated += $this->syncAccount($settings);
            } catch (Throwable $e) {
                $skipped++;
                Log::warning('Dynadot registrar sync skipped account', [
                    'user_id' => $settings->user_id,
                    'account' => $settings->dynadot_account_name,
                    'error' => DynadotClient::redactSecrets($e->getMessage()),
                ]);
            }
        }

        return [
            'accounts' => $accounts->count(),
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    public function syncAccount(UserSetting $settings): int
    {
        $rows = $this->dynadot->listDomains($settings);
        $byDomain = [];
        foreach ($rows as $row) {
            if ($row['domain'] !== '') {
                $byDomain[$row['domain']] = $row;
            }
        }

        if ($byDomain === []) {
            return 0;
        }

        $offers = Offer::query()
            ->whereNotIn('status', self::INACTIVE)
            ->whereIn('domain', array_keys($byDomain))
            ->get();

        $updated = 0;
        foreach ($offers as $offer) {
            $host = DomainName::normalize((string) $offer->domain);
            $row = $byDomain[$host] ?? null;
            if ($row === null) {
                continue;
            }
            if ($this->applyRow($offer, $row)) {
                $updated++;
            }
        }

        return $updated;
    }

    public function syncOffer(Offer $offer): bool
    {
        $settings = $this->settingsForOffer($offer);
        if ($settings === null) {
            return false;
        }

        try {
            $row = $this->dynadot->domainInfo($settings, (string) $offer->domain);
        } catch (RuntimeException $e) {
            if (DynadotClient::isUnauthorizedIpError($e->getMessage())
                || DynadotClient::isUnmanageableDomainError($e->getMessage())
                || str_contains(strtolower($e->getMessage()), 'could not find domain')
                || str_contains(strtolower($e->getMessage()), 'not in your account')
            ) {
                Log::info('Dynadot registrar lookup skipped', [
                    'offer_id' => $offer->id,
                    'domain' => $offer->domain,
                    'error' => DynadotClient::redactSecrets($e->getMessage()),
                ]);

                return false;
            }

            throw $e;
        }

        return $this->applyRow($offer, $row);
    }

    /**
     * @param  array{domain: string, hold: bool, unverified: bool, disabled: bool, status: string}  $row
     */
    private function applyRow(Offer $offer, array $row): bool
    {
        $next = [
            'registrar_hold' => $row['hold'],
            'registrar_unverified' => $row['unverified'],
            'registrar_disabled' => $row['disabled'],
            'registrar_checked_at' => now(),
        ];

        $changed = (bool) $offer->registrar_hold !== $row['hold']
            || (bool) $offer->registrar_unverified !== $row['unverified']
            || (bool) $offer->registrar_disabled !== $row['disabled']
            || $offer->registrar_checked_at === null;

        if (! $changed) {
            return false;
        }

        $offer->forceFill($next)->save();

        return true;
    }

    private function settingsForOffer(Offer $offer): ?UserSetting
    {
        $settings = $offer->user?->settings;
        $offerKey = trim((string) $offer->dynadot_api_key);
        $userKey = trim((string) ($settings?->dynadot_api_key ?? ''));

        if ($offerKey !== '' && $settings) {
            $slot = $settings->replicate();
            $slot->dynadot_api_key = $offer->dynadot_api_key;
            $slot->dynadot_sandbox = (bool) $offer->dynadot_sandbox;

            return $slot;
        }

        if ($userKey !== '' && $settings) {
            return $settings;
        }

        return null;
    }
}
