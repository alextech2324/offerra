<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsSecretsHiddenTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_page_does_not_embed_stored_secrets(): void
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'crm_api_key' => 'super-secret-crm-key',
            'tg_bot_token' => '123456:secret-bot-token',
            'dynadot_api_key' => 'dynadot-secret',
            'namesilo_api_key' => 'namesilo-secret-key',
            'cloudflare_api_token' => 'cf-secret-token',
        ]);

        $this->actingAs($user)
            ->get(route('settings.index'))
            ->assertOk()
            ->assertDontSee('super-secret-crm-key', false)
            ->assertDontSee('secret-bot-token', false)
            ->assertDontSee('dynadot-secret', false)
            ->assertDontSee('namesilo-secret-key', false)
            ->assertDontSee('cf-secret-token', false)
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Settings/Index')
                ->where('settings.has_crm_api_key', true)
                ->where('settings.has_tg_bot_token', true)
                ->where('settings.has_namesilo_api_key', true)
                ->etc());
    }

    public function test_saving_settings_without_secrets_keeps_existing_keys(): void
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'affiliate_tag' => 'EGO',
            'crm_api_key' => 'super-secret-crm-key',
            'tg_bot_token' => '123456:secret-bot-token',
        ]);

        $this->actingAs($user)
            ->from(route('settings.index'))
            ->patch(route('settings.update'), [
                'affiliate_tag' => 'VOL',
                'crm_api_key' => '',
                'tg_bot_token' => '',
            ])
            ->assertRedirect(route('settings.index'));

        $settings = $user->settings()->first();
        $this->assertSame('VOL', $settings->affiliate_tag);
        $this->assertSame('super-secret-crm-key', $settings->crm_api_key);
        $this->assertSame('123456:secret-bot-token', $settings->tg_bot_token);
    }
}
