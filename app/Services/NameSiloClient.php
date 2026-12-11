<?php

namespace App\Services;

use App\Models\UserSetting;
use App\Support\DomainName;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class NameSiloClient
{
    private const API_BASE = 'https://www.namesilo.com/api';

    private const LOW_BALANCE_THRESHOLD = 15.0;

    /** NameSilo default / parking NS (dnsowl). Used when an offer is archived. */
    public const PARKING_NAMESERVERS = [
        'ns1.dnsowl.com',
        'ns2.dnsowl.com',
        'ns3.dnsowl.com',
    ];

    public function __construct(
        private readonly DynadotClient $dynadot,
    ) {}

    /**
     * @return list<array{domain: string, available: bool, price: ?string, status: string, message: ?string}>
     */
    public function search(UserSetting $settings, string $query): array
    {
        $apiKey = $this->requireApiKey($settings);
        $domains = $this->dynadot->expandQuery($query);

        if ($domains === []) {
            return [];
        }

        $payload = $this->apiGet($apiKey, 'checkRegisterAvailability', [
            'domains' => implode(',', $domains),
        ]);
        $reply = $this->requireReply($payload);
        $available = array_fill_keys($this->domainList($reply['available'] ?? null), true);
        $unavailable = array_fill_keys($this->domainList($reply['unavailable'] ?? null), true);
        $invalid = array_fill_keys($this->domainList($reply['invalid'] ?? null), true);
        $prices = $this->pricesByTld($apiKey);

        $rows = [];
        foreach ($domains as $domain) {
            $domain = DomainName::normalize($domain);
            if ($domain === '') {
                continue;
            }

            if (isset($invalid[$domain])) {
                $rows[] = [
                    'domain' => $domain,
                    'available' => false,
                    'price' => null,
                    'status' => 'error',
                    'message' => 'Невалідний домен для NameSilo.',
                ];
                continue;
            }

            $isAvailable = isset($available[$domain]);
            $price = $isAvailable ? $this->formatRegistrationPrice($prices, $domain) : null;

            $rows[] = [
                'domain' => $domain,
                'available' => $isAvailable,
                'price' => $price,
                'status' => $isAvailable ? 'available' : 'taken',
                'message' => $isAvailable ? null : (isset($unavailable[$domain]) ? null : 'Немає в відповіді NameSilo.'),
            ];
        }

        return $this->dynadot->sortSearchResultsByPriceDesc($rows);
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
    public function register(UserSetting $settings, string $domain, ?int $years = null): array
    {
        $apiKey = $this->requireApiKey($settings);
        $domain = DomainName::normalize($domain);

        if ($domain === '') {
            throw new RuntimeException('Невірний домен.');
        }

        $availability = $this->search($settings, $domain);
        $row = $availability[0] ?? null;

        if ($row === null || ! ($row['available'] ?? false)) {
            return [
                'ok' => false,
                'domain' => $domain,
                'status' => $row['status'] ?? 'taken',
                'expiration' => null,
                'message' => $row['message'] ?? 'Домен уже зайнятий.',
                'price' => $row['price'] ?? null,
                'auto_renew_disabled' => false,
            ];
        }

        $payload = $this->apiGet($apiKey, 'registerDomain', [
            'domain' => $domain,
            'years' => 1,
            'private' => 1,
            'auto_renew' => 0,
        ]);
        $reply = $payload['reply'] ?? null;

        if (! is_array($reply)) {
            throw new RuntimeException('Неочікувана відповідь NameSilo (register)');
        }

        $code = (int) ($reply['code'] ?? 0);

        if ($code !== 300) {
            return [
                'ok' => false,
                'domain' => $domain,
                'status' => 'error',
                'expiration' => null,
                'message' => $this->humanizeError($code, (string) ($reply['detail'] ?? 'NameSilo register error')),
                'price' => $row['price'] ?? null,
                'auto_renew_disabled' => false,
            ];
        }

        $orderAmount = trim((string) ($reply['order_amount'] ?? ''));
        $price = $orderAmount !== ''
            ? $orderAmount.' in USD'
            : ($row['price'] ?? null);

        return [
            'ok' => true,
            'domain' => $domain,
            'status' => 'registered',
            'expiration' => null,
            'message' => null,
            'price' => $price,
            'auto_renew_disabled' => true,
        ];
    }

    /**
     * @param  list<string>  $nameservers
     */
    public function setNameservers(UserSetting $settings, string $domain, array $nameservers): void
    {
        $apiKey = $this->requireApiKey($settings);
        $domain = DomainName::normalize($domain);
        $nameservers = array_values(array_filter(array_map(
            static fn (string $ns) => strtolower(trim($ns)),
            $nameservers,
        )));

        if ($domain === '' || $nameservers === []) {
            throw new RuntimeException('Немає nameservers для оновлення NameSilo.');
        }

        $lock = Cache::lock('namesilo-account-'.md5($apiKey), 90);

        try {
            $lock->block(25);
        } catch (LockTimeoutException) {
            throw new RuntimeException('NameSilo зайнятий — спробуйте ще раз');
        }

        try {
            $params = ['domain' => $domain];
            foreach (array_slice($nameservers, 0, 13) as $index => $ns) {
                $params['ns'.($index + 1)] = $ns;
            }

            $payload = $this->apiGet($apiKey, 'changeNameServers', $params);
            $this->requireReply($payload);
        } finally {
            $lock->release();
        }
    }

    public function parkNameservers(UserSetting $settings, string $domain): void
    {
        $this->setNameservers($settings, $domain, self::PARKING_NAMESERVERS);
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
    public function getAccountBalance(UserSetting $settings): array
    {
        $apiKey = $this->requireApiKey($settings);
        $reply = $this->requireReply($this->apiGet($apiKey, 'getAccountBalance'));
        $amount = trim((string) ($reply['balance'] ?? '0'));
        $usd = is_numeric($amount) ? (float) $amount : 0.0;

        return [
            'balances' => [
                ['currency' => 'USD', 'amount' => $amount !== '' ? $amount : '0'],
            ],
            'usd' => $usd,
            'payment_currency' => 'USD',
            'payment_amount' => $usd,
            'low_balance' => $usd < self::LOW_BALANCE_THRESHOLD,
        ];
    }

    private function requireApiKey(UserSetting $settings): string
    {
        $apiKey = trim((string) ($settings->namesilo_api_key ?? ''));

        if ($apiKey === '') {
            throw new RuntimeException('Збережіть NameSilo API key у налаштуваннях.');
        }

        return $apiKey;
    }

    /**
     * @param  array<string, scalar>  $params
     * @return array<string, mixed>
     */
    private function apiGet(string $apiKey, string $operation, array $params = []): array
    {
        try {
            $response = Http::timeout(30)
                ->acceptJson()
                ->get(self::API_BASE.'/'.$operation, array_merge([
                    'version' => 1,
                    'type' => 'json',
                    'key' => $apiKey,
                ], $params));
        } catch (ConnectionException $e) {
            throw new RuntimeException('NameSilo не відповідає: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new RuntimeException('NameSilo HTTP '.$response->status());
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new RuntimeException('Неочікувана відповідь NameSilo');
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function requireReply(array $payload): array
    {
        $reply = $payload['reply'] ?? null;

        if (! is_array($reply)) {
            throw new RuntimeException('Неочікувана відповідь NameSilo');
        }

        $code = (int) ($reply['code'] ?? 0);

        if ($code !== 300) {
            throw new RuntimeException($this->humanizeError(
                $code,
                (string) ($reply['detail'] ?? 'NameSilo error'),
            ));
        }

        return $reply;
    }

    /**
     * @return array<string, float>
     */
    private function pricesByTld(string $apiKey): array
    {
        $cacheKey = 'namesilo-prices-'.md5($apiKey);

        /** @var array<string, float> $cached */
        $cached = Cache::remember($cacheKey, 6 * 3600, function () use ($apiKey): array {
            $reply = $this->requireReply($this->apiGet($apiKey, 'getPrices'));
            $out = [];

            foreach ($reply as $tld => $row) {
                if (! is_string($tld) || ! is_array($row)) {
                    continue;
                }

                if (in_array($tld, ['code', 'detail', 'message'], true)) {
                    continue;
                }

                $registration = $row['registration'] ?? null;
                if (! is_numeric($registration)) {
                    continue;
                }

                $out[strtolower(ltrim($tld, '.'))] = (float) $registration;
            }

            return $out;
        });

        return $cached;
    }

    /**
     * @param  array<string, float>  $prices
     */
    private function formatRegistrationPrice(array $prices, string $domain): ?string
    {
        $tld = $this->tldOf($domain);
        if ($tld === '' || ! isset($prices[$tld])) {
            return null;
        }

        $amount = $prices[$tld];
        $formatted = fmod($amount, 1.0) === 0.0
            ? number_format($amount, 0, '.', '')
            : rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');

        return $formatted.' in USD';
    }

    private function tldOf(string $domain): string
    {
        $pos = strrpos($domain, '.');

        return $pos === false ? '' : strtolower(substr($domain, $pos + 1));
    }

    /**
     * @return list<string>
     */
    private function domainList(mixed $node): array
    {
        if ($node === null || $node === '') {
            return [];
        }

        if (is_string($node) || is_numeric($node)) {
            $domain = DomainName::normalize((string) $node);

            return $domain !== '' ? [$domain] : [];
        }

        if (! is_array($node)) {
            return [];
        }

        if (array_is_list($node)) {
            $out = [];
            foreach ($node as $item) {
                $out = array_merge($out, $this->domainList($item));
            }

            return $out;
        }

        if (array_key_exists('domain', $node)) {
            return $this->domainList($node['domain']);
        }

        return [];
    }

    private function humanizeError(int $code, string $detail): string
    {
        $normalized = strtolower($detail);

        return match (true) {
            $code === 110, $code === 112 => 'Невірний NameSilo API key.',
            $code === 261 => 'Недостатньо коштів на балансі NameSilo. Discount Program потребує ≥ $50 Account Funds.',
            $code === 200 => 'Домен не в цьому акаунті NameSilo.',
            $code === 280 => 'Домен уже зайнятий.',
            str_contains($normalized, 'invalid ip') => 'IP панелі не в whitelist NameSilo API (додайте 38.180.121.50).',
            $detail !== '' => $detail,
            default => 'Помилка NameSilo (код '.$code.').',
        };
    }
}
