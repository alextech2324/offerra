<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrarWhoisBannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_shows_whois_banner_and_per_offer_alert(): void
    {
        $user = User::factory()->create();
        Offer::query()->create([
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
            'provision_infrastructure' => true,
            'infra_status' => 'ready',
            'availability_status' => 'down',
            'availability_error' => 'NXDOMAIN / no public DNS',
            'registrar_hold' => true,
            'registrar_unverified' => true,
            'infra_meta' => ['dns' => 'done'],
        ]);

        $this->actingAs($user)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Index')
                ->where('whoisBanner.holdCount', 1)
                ->where('whoisBanner.accounts.0', 'sidney228')
                ->where('offers.data.0.registrar_alert', 'whois')
                ->where('offers.data.0.dns_status', 'hold'));
    }

    public function test_whois_filter_lists_held_unverified_offers(): void
    {
        $user = User::factory()->create();
        Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'held-whois.org',
            'brand' => 'Held',
            'domain' => 'held-whois.org',
            'geo' => 'RO',
            'lang' => 'ro',
            'template' => 'audax',
            'status' => 'deployed',
            'from_search_team' => false,
            'registrar_hold' => true,
            'registrar_unverified' => true,
        ]);
        Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'other.org',
            'brand' => 'Other',
            'domain' => 'other.org',
            'geo' => 'RO',
            'lang' => 'ro',
            'template' => 'audax',
            'status' => 'deployed',
            'from_search_team' => false,
        ]);

        $this->actingAs($user)
            ->get(route('offers.index', ['availability' => 'whois']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Index')
                ->has('offers.data', 1)
                ->where('offers.data.0.domain', 'held-whois.org'));
    }

    public function test_whois_banner_and_filter_ignore_archived_offers(): void
    {
        $user = User::factory()->create();
        Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'archived-whois.org',
            'brand' => 'Old',
            'domain' => 'archived-whois.org',
            'geo' => 'RO',
            'lang' => 'ro',
            'template' => 'audax',
            'status' => 'archived',
            'archived_at' => now(),
            'from_search_team' => false,
            'dynadot_account_name' => 'sidney228',
            'registrar_hold' => true,
            'registrar_unverified' => true,
        ]);

        $this->actingAs($user)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Index')
                ->where('whoisBanner.holdCount', 0)
                ->where('whoisBanner.accounts', []));

        $this->actingAs($user)
            ->get(route('offers.index', ['availability' => 'whois']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Index')
                ->has('offers.data', 0));
    }
}
