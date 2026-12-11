<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\DomainRegistrarGateway;
use App\Services\DynadotClient;
use App\Services\NameSiloClient;
use App\Support\DomainRegistrar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DomainRegistrarGatewayTest extends TestCase
{
    use RefreshDatabase;

    public function test_set_ns_falls_back_to_namesilo_when_dynadot_does_not_own_domain(): void
    {
        $offer = $this->makeOffer('dynadot');
        $settings = $this->makeSettings();
        $dynadot = Mockery::mock(DynadotClient::class);
        $namesilo = Mockery::mock(NameSiloClient::class);

        $dynadot->shouldReceive('setNameservers')
            ->once()
            ->andThrow(new RuntimeException('could not find clairpartavoir.com in your account'));
        $namesilo->shouldReceive('setNameservers')
            ->once()
            ->with($settings, 'clairpartavoir.com', ['carol.ns.cloudflare.com', 'ryan.ns.cloudflare.com']);

        $gateway = new DomainRegistrarGateway($dynadot, $namesilo);
        $gateway->setNameservers(
            $settings,
            'clairpartavoir.com',
            ['carol.ns.cloudflare.com', 'ryan.ns.cloudflare.com'],
            $offer,
        );

        $this->assertSame(DomainRegistrar::NAMESILO, $offer->fresh()->registrar);
    }

    public function test_set_ns_does_not_fallback_on_unrelated_dynadot_errors(): void
    {
        $offer = $this->makeOffer('dynadot');
        $settings = $this->makeSettings();
        $dynadot = Mockery::mock(DynadotClient::class);
        $namesilo = Mockery::mock(NameSiloClient::class);

        $dynadot->shouldReceive('setNameservers')
            ->once()
            ->andThrow(new RuntimeException('Dynadot зайнятий — спробуйте ще раз'));
        $namesilo->shouldReceive('setNameservers')->never();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Dynadot зайнятий');

        (new DomainRegistrarGateway($dynadot, $namesilo))->setNameservers(
            $settings,
            'clairpartavoir.com',
            ['carol.ns.cloudflare.com'],
            $offer,
        );
    }

    private function makeOffer(string $registrar): Offer
    {
        $user = User::factory()->create();

        return Offer::query()->create([
            'user_id' => $user->id,
            'folder' => 'clairpartavoir.com',
            'brand' => 'Clairé Partavoir',
            'domain' => 'clairpartavoir.com',
            'geo' => 'BE',
            'lang' => 'fr',
            'template' => 'audax',
            'status' => 'generated',
            'from_search_team' => false,
            'registrar' => $registrar,
        ]);
    }

    private function makeSettings(): UserSetting
    {
        $settings = new UserSetting;
        $settings->dynadot_api_key = 'dyn-key';
        $settings->namesilo_api_key = 'ns-key';

        return $settings;
    }
}
