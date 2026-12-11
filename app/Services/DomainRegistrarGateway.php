<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\UserSetting;
use App\Support\DomainRegistrar;

class DomainRegistrarGateway
{
    public function __construct(
        private readonly DynadotClient $dynadot,
        private readonly NameSiloClient $namesilo,
    ) {}

    public function provider(?Offer $offer, ?string $registrar = null): string
    {
        if ($offer !== null) {
            return DomainRegistrar::normalize($offer->registrar ?? null);
        }

        return DomainRegistrar::normalize($registrar);
    }

    /**
     * @return list<array{domain: string, available: bool, price: ?string, status: string, message: ?string}>
     */
    public function search(UserSetting $settings, string $query, string $registrar): array
    {
        return $this->client($registrar)->search($settings, $query);
    }

    /**
     * @return array{
     *     ok: bool,
     *     domain: string,
     *     status: string,
     *     expiration: ?int,
     *     message: ?string,
     *     price: ?string,
     *     auto_renew_disabled: bool
     * }
     */
    public function register(UserSetting $settings, string $domain, string $registrar, ?int $years = null): array
    {
        DomainRegistrar::assertReadyToBuy($settings, $registrar);

        return $this->client($registrar)->register($settings, $domain, $years);
    }

    /**
     * @return array{
     *     balances: list<array{currency: string, amount: string}>,
     *     usd: ?float,
     *     payment_currency: string,
     *     payment_amount: ?float,
     *     low_balance: bool
     * }
     */
    public function getAccountBalance(UserSetting $settings, string $registrar): array
    {
        return $this->client($registrar)->getAccountBalance($settings);
    }

    /**
     * @param  list<string>  $nameservers
     */
    public function setNameservers(UserSetting $settings, string $domain, array $nameservers, Offer $offer): void
    {
        $this->client($this->provider($offer))->setNameservers($settings, $domain, $nameservers);
    }

    public function parkNameservers(UserSetting $settings, string $domain, Offer $offer): void
    {
        $this->client($this->provider($offer))->parkNameservers($settings, $domain);
    }

    public function settingsForOffer(Offer $offer, ?UserSetting $fallback = null): ?UserSetting
    {
        $base = $fallback ?? $offer->user?->settings;

        if ($base === null) {
            return null;
        }

        $needsClone = filled($offer->dynadot_api_key) || filled($offer->namesilo_api_key);

        if (! $needsClone) {
            return $base;
        }

        $merged = $base->replicate();

        if (filled($offer->dynadot_api_key)) {
            $merged->dynadot_api_key = $offer->dynadot_api_key;
            if (filled($offer->dynadot_contact_id)) {
                $merged->dynadot_contact_id = $offer->dynadot_contact_id;
            }
        }

        if (filled($offer->namesilo_api_key)) {
            $merged->namesilo_api_key = $offer->namesilo_api_key;
        }

        return $merged;
    }

    public function hasKeyForOffer(Offer $offer, ?UserSetting $settings = null): bool
    {
        $merged = $this->settingsForOffer($offer, $settings);

        return DomainRegistrar::settingsHaveKey($merged, $this->provider($offer));
    }

    private function client(string $registrar): DynadotClient|NameSiloClient
    {
        return DomainRegistrar::normalize($registrar) === DomainRegistrar::NAMESILO
            ? $this->namesilo
            : $this->dynadot;
    }
}
