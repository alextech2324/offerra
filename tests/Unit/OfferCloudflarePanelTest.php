<?php

namespace Tests\Unit;

use App\Models\CloudflareAccount;
use App\Models\Offer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfferCloudflarePanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_shows_pool_account_name_instead_of_owner_plus_spare(): void
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'cloudflare_account_name' => 'Fuegodorn',
            'cloudflare_account_id' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
        ]);
        $spare = CloudflareAccount::query()->create([
            'name' => 'joanna 1CL',
            'api_token' => 'pool-token',
            'account_id' => 'cccccccccccccccccccccccccccccccc',
            'is_active' => true,
        ]);
        $offer = $this->makeOffer($user, [
            'cloudflare_account_name' => 'Fuegodorn',
            'cloudflare_account_id' => 'cccccccccccccccccccccccccccccccc',
            'infra_meta' => [
                'cloudflare_slot' => 'spare',
                'cloudflare_pool_id' => $spare->id,
            ],
        ]);

        $panel = $offer->toPanelArray();

        $this->assertSame('joanna 1CL', $panel['cloudflare_account']);
        $this->assertSame('spare', $panel['cloudflare_slot']);
        $this->assertSame($spare->id, $panel['cloudflare_pool_id']);
        $this->assertSame('cccccccccccccccccccccccccccccccc', $panel['cloudflare_account_id']);
    }

    public function test_panel_lists_previously_tried_cloudflare_accounts(): void
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'cloudflare_account_name' => 'Fuegodorn',
        ]);
        $current = CloudflareAccount::query()->create([
            'name' => 'joanna 1CL',
            'api_token' => 'pool-token',
            'account_id' => 'cccccccccccccccccccccccccccccccc',
            'is_active' => true,
        ]);
        $previous = CloudflareAccount::query()->create([
            'name' => 'elliot 5CL',
            'api_token' => 'pool-token-2',
            'account_id' => 'dddddddddddddddddddddddddddddddd',
            'is_active' => true,
        ]);

        $meta = Offer::rememberCloudflareTried([], 'Fuegodorn', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', null, 'primary');
        $meta = Offer::rememberCloudflareTried($meta, 'elliot 5CL', $previous->account_id, $previous->id, 'spare');
        $meta['cloudflare_slot'] = 'spare';
        $meta['cloudflare_pool_id'] = $current->id;

        $offer = $this->makeOffer($user, [
            'cloudflare_account_name' => 'joanna 1CL',
            'cloudflare_account_id' => $current->account_id,
            'infra_meta' => $meta,
        ]);

        $tried = collect($offer->toPanelArray()['cloudflare_tried'])->pluck('name')->all();

        $this->assertSame('joanna 1CL', $offer->toPanelArray()['cloudflare_account']);
        $this->assertContains('Fuegodorn', $tried);
        $this->assertContains('elliot 5CL', $tried);
        $this->assertNotContains('joanna 1CL', $tried);
    }

    public function test_remember_cloudflare_tried_dedupes_by_account_id(): void
    {
        $meta = Offer::rememberCloudflareTried([], 'Fuegodorn', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', null, 'primary');
        $meta = Offer::rememberCloudflareTried($meta, 'Fuegodorn old', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', null, 'primary');

        $this->assertCount(1, $meta['cloudflare_tried']);
        $this->assertSame('Fuegodorn old', $meta['cloudflare_tried'][0]['name']);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function makeOffer(User $user, array $extra = []): Offer
    {
        $offer = Offer::query()->create(array_merge([
            'user_id' => $user->id,
            'folder' => 'cf-panel.live',
            'brand' => 'CfPanel',
            'domain' => 'cf-panel.live',
            'geo' => 'IT',
            'lang' => 'it',
            'template' => 'vespera',
            'status' => 'deployed',
            'from_search_team' => false,
        ], $extra));
        $offer->setRelation('user', $user->load('settings'));

        return $offer;
    }
}
