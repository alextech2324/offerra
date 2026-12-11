<?php

namespace Tests\Feature;

use App\Models\OriginServer;
use App\Models\User;
use App\Services\InfrastructureProvisioner;
use App\Support\DomainRegistrar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DomainRegistrarWizardTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_wizard_lists_namesilo_when_key_is_saved(): void
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'namesilo_api_key' => 'ns-key',
            'namesilo_account_name' => 'lincoln',
        ]);

        $this->actingAs($user)
            ->get(route('offers.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Panel/Offers/Create')
                ->where('registrars.0.id', DomainRegistrar::NAMESILO)
                ->where('registrars.0.can_buy', true));
    }

    public function test_search_uses_namesilo_when_requested(): void
    {
        Http::fake([
            'https://www.namesilo.com/api/checkRegisterAvailability*' => Http::response([
                'reply' => [
                    'code' => 300,
                    'available' => ['domain' => 'nubia.com'],
                ],
            ]),
            'https://www.namesilo.com/api/getPrices*' => Http::response([
                'reply' => [
                    'code' => 300,
                    'com' => ['registration' => '12.05'],
                ],
            ]),
        ]);

        $user = User::factory()->create();
        $user->settings()->create(['namesilo_api_key' => 'ns-key']);

        $this->actingAs($user)
            ->postJson(route('domains.search'), [
                'query' => 'nubia.com',
                'registrar' => 'namesilo',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('registrar', 'namesilo')
            ->assertJsonPath('results.0.domain', 'nubia.com')
            ->assertJsonPath('results.0.available', true)
            ->assertJsonPath('results.0.registrar', 'namesilo');
    }

    public function test_search_namesilo_without_key_fails(): void
    {
        $user = User::factory()->create();
        $user->settings()->create(['dynadot_api_key' => 'dyn-key']);

        $this->actingAs($user)
            ->postJson(route('domains.search'), [
                'query' => 'nubia.com',
                'registrar' => 'namesilo',
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_settings_ready_with_namesilo_instead_of_dynadot(): void
    {
        OriginServer::query()->create([
            'host' => '10.0.0.9',
            'port' => 22,
            'username' => 'root',
            'password' => 'secret',
            'role' => OriginServer::ROLE_POOL,
            'is_active' => true,
            'health' => ['status' => 'ok'],
        ]);

        $user = User::factory()->create();
        $withNameSilo = $user->settings()->create([
            'cloudflare_api_token' => 'token',
            'cloudflare_account_id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            'namesilo_api_key' => 'ns-key',
        ]);
        $this->assertTrue(InfrastructureProvisioner::settingsReady($withNameSilo));

        $withNameSilo->namesilo_api_key = null;
        $this->assertFalse(InfrastructureProvisioner::settingsReady($withNameSilo));
    }

    public function test_saving_settings_keeps_namesilo_key_when_blank(): void
    {
        $user = User::factory()->create();
        $user->settings()->create([
            'namesilo_api_key' => 'keep-this-key',
            'namesilo_account_name' => 'lincoln',
        ]);

        $this->actingAs($user)
            ->from(route('settings.index'))
            ->patch(route('settings.update'), [
                'namesilo_account_name' => 'lincoln-2',
                'namesilo_api_key' => '',
            ])
            ->assertRedirect(route('settings.index'));

        $settings = $user->settings()->first();
        $this->assertSame('lincoln-2', $settings->namesilo_account_name);
        $this->assertSame('keep-this-key', $settings->namesilo_api_key);
    }
}
