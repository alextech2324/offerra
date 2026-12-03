<?php

namespace Tests\Unit;

use App\Models\Offer;
use App\Models\User;
use App\Services\DynadotClient;
use App\Services\DynadotRegistrarSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DynadotRegistrarSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_domain_marks_whois_hold_on_matching_offers(): void
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'dynadot_api_key' => 'test-api-key',
            'dynadot_account_name' => 'sidney228',
        ]);

        $held = Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'held-whois.org',
            'brand' => 'Held',
            'domain' => 'held-whois.org',
            'geo' => 'RO',
            'lang' => 'ro',
            'template' => 'audax',
            'status' => 'deployed',
            'from_search_team' => false,
            'dynadot_account_name' => 'sidney228',
        ]);
        $live = Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'still-ok.org',
            'brand' => 'Ok',
            'domain' => 'still-ok.org',
            'geo' => 'RO',
            'lang' => 'ro',
            'template' => 'audax',
            'status' => 'deployed',
            'from_search_team' => false,
            'dynadot_account_name' => 'sidney228',
        ]);

        Http::fake([
            'https://api.dynadot.com/api3.json*' => Http::response([
                'ListDomainInfoResponse' => [
                    'ResponseCode' => 0,
                    'Status' => 'success',
                    'MainDomains' => [
                        [
                            'Name' => 'held-whois.org',
                            'Hold' => 'yes',
                            'RegistrantUnverified' => 'yes',
                            'Disabled' => 'no',
                            'Status' => 'active',
                        ],
                        [
                            'Name' => 'still-ok.org',
                            'Hold' => 'no',
                            'RegistrantUnverified' => 'yes',
                            'Disabled' => 'no',
                            'Status' => 'active',
                        ],
                    ],
                ],
            ]),
        ]);

        $updated = app(DynadotRegistrarSync::class)->syncAccount($user->settings()->first());

        $this->assertSame(2, $updated);
        $held->refresh();
        $live->refresh();
        $this->assertTrue($held->registrar_hold);
        $this->assertTrue($held->registrar_unverified);
        $this->assertSame('whois', $held->registrarAlert());
        $this->assertSame('hold', $held->dnsStatus());
        $this->assertFalse($live->registrar_hold);
        $this->assertTrue($live->registrar_unverified);
        $this->assertNull($live->registrarAlert());
    }

    public function test_sync_skips_archived_offers(): void
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'dynadot_api_key' => 'test-api-key',
            'dynadot_account_name' => 'sidney228',
        ]);
        $archived = Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'old-whois.org',
            'brand' => 'Old',
            'domain' => 'old-whois.org',
            'geo' => 'RO',
            'lang' => 'ro',
            'template' => 'audax',
            'status' => 'archived',
            'archived_at' => now(),
            'from_search_team' => false,
        ]);

        Http::fake([
            'https://api.dynadot.com/api3.json*' => Http::response([
                'ListDomainInfoResponse' => [
                    'ResponseCode' => 0,
                    'Status' => 'success',
                    'MainDomains' => [
                        [
                            'Name' => 'old-whois.org',
                            'Hold' => 'yes',
                            'RegistrantUnverified' => 'yes',
                            'Disabled' => 'no',
                            'Status' => 'active',
                        ],
                    ],
                ],
            ]),
        ]);

        $updated = app(DynadotRegistrarSync::class)->syncAccount($user->settings()->first());

        $this->assertSame(0, $updated);
        $this->assertFalse($archived->fresh()->registrar_hold);
        $this->assertFalse($archived->fresh()->registrar_unverified);
    }

    public function test_domain_info_disabled_is_not_whois_confirm(): void
    {
        $user = User::factory()->create();
        $user->settings()->create(['dynadot_api_key' => 'test-api-key']);
        $offer = Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'disabled.pro',
            'brand' => 'Off',
            'domain' => 'disabled.pro',
            'geo' => 'CZ',
            'lang' => 'cs',
            'template' => 'audax',
            'status' => 'deployed',
            'from_search_team' => false,
        ]);

        Http::fake([
            'https://api.dynadot.com/api3.json*' => Http::response([
                'DomainInfoResponse' => [
                    'ResponseCode' => 0,
                    'Status' => 'success',
                    'DomainInfo' => [
                        'Name' => 'disabled.pro',
                        'Hold' => 'yes',
                        'RegistrantUnverified' => 'no',
                        'Disabled' => 'yes',
                        'Status' => 'active',
                    ],
                ],
            ]),
        ]);

        $this->assertTrue(app(DynadotRegistrarSync::class)->syncOffer($offer->fresh()->load('user.settings')));
        $offer->refresh();
        $this->assertTrue($offer->registrar_disabled);
        $this->assertSame('disabled', $offer->registrarAlert());
        $this->assertSame('hold', $offer->dnsStatus());
    }

    public function test_list_domains_parser_maps_flags(): void
    {
        Http::fake([
            'https://api.dynadot.com/api3.json*' => Http::response([
                'ListDomainInfoResponse' => [
                    'ResponseCode' => 0,
                    'Status' => 'success',
                    'MainDomains' => [
                        [
                            'Name' => 'Example.ORG',
                            'Hold' => 'yes',
                            'RegistrantUnverified' => 'yes',
                            'Disabled' => 'no',
                            'Status' => 'active',
                        ],
                    ],
                ],
            ]),
        ]);

        $settings = new \App\Models\UserSetting([
            'dynadot_api_key' => 'test-api-key',
            'dynadot_sandbox' => false,
        ]);
        $rows = app(DynadotClient::class)->listDomains($settings);

        $this->assertSame('example.org', $rows[0]['domain']);
        $this->assertTrue($rows[0]['hold']);
        $this->assertTrue($rows[0]['unverified']);
        $this->assertFalse($rows[0]['disabled']);
    }
}
