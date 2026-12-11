<?php

namespace Tests\Unit;

use App\Models\UserSetting;
use App\Services\NameSiloClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NameSiloClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_search_marks_available_domains_with_cached_prices(): void
    {
        Http::fake([
            'https://www.namesilo.com/api/checkRegisterAvailability*' => Http::response([
                'reply' => [
                    'code' => 300,
                    'detail' => 'success',
                    'available' => ['domain' => ['pestotracer.com', 'pestotracer.net']],
                    'unavailable' => ['domain' => 'pestotracer.org'],
                ],
            ]),
            'https://www.namesilo.com/api/getPrices*' => Http::response([
                'reply' => [
                    'code' => 300,
                    'com' => ['registration' => '12.05', 'renew' => '13.00'],
                    'net' => ['registration' => '14.50', 'renew' => '15.00'],
                    'org' => ['registration' => '11.00', 'renew' => '12.00'],
                ],
            ]),
        ]);

        $results = app(NameSiloClient::class)->search($this->makeSettings(), 'pestotracer.com');

        $this->assertSame('pestotracer.com', $results[0]['domain']);
        $this->assertTrue($results[0]['available']);
        $this->assertSame('12.05 in USD', $results[0]['price']);
        $this->assertSame('available', $results[0]['status']);
    }

    public function test_register_sends_private_and_no_autorenew(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, 'checkRegisterAvailability')) {
                return Http::response([
                    'reply' => [
                        'code' => 300,
                        'available' => ['domain' => 'nubia.com'],
                    ],
                ]);
            }

            if (str_contains($url, 'getPrices')) {
                return Http::response([
                    'reply' => [
                        'code' => 300,
                        'com' => ['registration' => '8.99'],
                    ],
                ]);
            }

            if (str_contains($url, 'registerDomain')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $this->assertSame('nubia.com', $query['domain'] ?? null);
                $this->assertSame('1', (string) ($query['years'] ?? ''));
                $this->assertSame('1', (string) ($query['private'] ?? ''));
                $this->assertSame('0', (string) ($query['auto_renew'] ?? ''));

                return Http::response([
                    'reply' => [
                        'code' => 300,
                        'detail' => 'success',
                        'domain' => 'nubia.com',
                        'order_amount' => '8.99',
                    ],
                ]);
            }

            return Http::response(['reply' => ['code' => 400, 'detail' => 'unexpected '.$url]], 500);
        });

        $result = app(NameSiloClient::class)->register($this->makeSettings(), 'nubia.com');

        $this->assertTrue($result['ok']);
        $this->assertSame('nubia.com', $result['domain']);
        $this->assertTrue($result['auto_renew_disabled']);
        $this->assertSame('8.99 in USD', $result['price']);
    }

    public function test_set_nameservers_sends_ns_params(): void
    {
        Http::fake([
            'https://www.namesilo.com/api/changeNameServers*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $this->assertSame('nubia.com', $query['domain'] ?? null);
                $this->assertSame('ada.ns.cloudflare.com', $query['ns1'] ?? null);
                $this->assertSame('bob.ns.cloudflare.com', $query['ns2'] ?? null);

                return Http::response([
                    'reply' => ['code' => 300, 'detail' => 'success'],
                ]);
            },
        ]);

        app(NameSiloClient::class)->setNameservers(
            $this->makeSettings(),
            'nubia.com',
            ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'],
        );

        Http::assertSentCount(1);
    }

    public function test_get_account_balance_parses_usd(): void
    {
        Http::fake([
            'https://www.namesilo.com/api/getAccountBalance*' => Http::response([
                'reply' => [
                    'code' => 300,
                    'detail' => 'success',
                    'balance' => '50.00',
                ],
            ]),
        ]);

        $balance = app(NameSiloClient::class)->getAccountBalance($this->makeSettings());

        $this->assertSame('50.00', $balance['balances'][0]['amount']);
        $this->assertSame('USD', $balance['balances'][0]['currency']);
        $this->assertSame(50.0, $balance['usd']);
        $this->assertFalse($balance['low_balance']);
    }

    public function test_invalid_api_key_is_humanized(): void
    {
        Http::fake([
            'https://www.namesilo.com/api/getAccountBalance*' => Http::response([
                'reply' => [
                    'code' => 110,
                    'detail' => 'Invalid API Key',
                ],
            ]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Невірний NameSilo API key.');

        app(NameSiloClient::class)->getAccountBalance($this->makeSettings());
    }

    private function makeSettings(): UserSetting
    {
        $settings = new UserSetting;
        $settings->namesilo_api_key = 'test-namesilo-key';

        return $settings;
    }
}
