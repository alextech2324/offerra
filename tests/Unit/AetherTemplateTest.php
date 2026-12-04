<?php

namespace Tests\Unit;

use App\Services\OfferGenerator;
use App\Services\TemplateCatalog;
use Tests\TestCase;

class AetherTemplateTest extends TestCase
{
    public function test_aether_is_a_dictionary_ml_template(): void
    {
        $this->assertTrue(TemplateCatalog::isDictionaryMl('aether'));
        $this->assertTrue(TemplateCatalog::copiesWholeTree('aether'));
        $this->assertTrue(TemplateCatalog::usesMlGeo('aether'));
        $this->assertFalse(TemplateCatalog::isOverflowHub('aether'));
        $this->assertSame('Aether', $this->app->make(TemplateCatalog::class)->label('aether'));
    }

    public function test_aether_market_pins_to_ml_en(): void
    {
        $pinned = TemplateCatalog::pinVesperaMarket([
            'template' => 'aether',
            'geo' => 'DE',
            'lang' => 'de',
            'phone' => 'de',
            'phone_countries' => ['de'],
        ]);

        $this->assertSame('ML', $pinned['geo']);
        $this->assertSame('en', $pinned['lang']);
        $this->assertSame('ip', $pinned['phone']);
        $this->assertNotEmpty($pinned['phone_countries']);
    }

    public function test_aether_required_files_exist(): void
    {
        $generator = $this->app->make(OfferGenerator::class);
        $root = base_path('templates'.DIRECTORY_SEPARATOR.'aether');

        foreach ($generator->requiredRelativePaths('aether') as $relative) {
            $this->assertFileExists($root.DIRECTORY_SEPARATOR.$relative, $relative);
        }

        $this->assertFileExists($root.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'css'.DIRECTORY_SEPARATOR.'aether-fx.css');
    }

    public function test_aether_cookie_routes_and_english_pack(): void
    {
        $routes = file_get_contents(base_path('templates/aether/includes/routes.php'));
        $this->assertIsString($routes);
        $this->assertStringContainsString("define('LANG_COOKIE', 'aether_lang')", $routes);
        $this->assertStringContainsString("'product' => 'product'", $routes);
        $this->assertStringContainsString("'offer' => 'offer'", $routes);
        $this->assertStringContainsString("'sign-up' => 'sign-up'", $routes);

        $lang = require base_path('templates/aether/lang/en.php');
        $this->assertIsArray($lang);
        foreach (['meta', 'nav', 'hero', 'howto', 'faq', 'legal', 'features', 'form'] as $key) {
            $this->assertArrayHasKey($key, $lang);
        }
        $this->assertSame('Open access', $lang['nav']['cta']);
        $this->assertSame('stocks and crypto', $lang['hero']['title_accent']);
        $this->assertSame('Create account', $lang['hero']['submit']);
        $this->assertStringContainsString('{brand}', $lang['hero']['lead']);
        $this->assertArrayHasKey('privacy', $lang['legal']);
        $this->assertArrayHasKey('terms', $lang['legal']);
    }

    public function test_aether_preview_uses_template_root(): void
    {
        $catalog = $this->app->make(TemplateCatalog::class);
        $root = $catalog->previewRootPath('aether');
        $css = $catalog->resolvePreviewAsset('aether', 'assets/css/global.css');
        $fx = $catalog->resolvePreviewAsset('aether', 'assets/css/aether-fx.css');

        $this->assertStringEndsWith(DIRECTORY_SEPARATOR.'aether', $root);
        $this->assertNotNull($css);
        $this->assertFileExists($css);
        $this->assertNotNull($fx);
        $this->assertFileExists($fx);
        $this->assertContains('aether', $catalog->ids());
        $this->assertContains('vespera', $catalog->ids());
    }

    public function test_aether_language_packs_exist(): void
    {
        $codes = [
            'cs', 'da', 'de', 'el', 'en', 'es', 'fi', 'fr', 'hr', 'hu', 'id', 'it',
            'ja', 'ka', 'lt', 'lv', 'ms', 'nl', 'no', 'pl', 'pt', 'ro', 'sk', 'sl',
            'sr', 'sv', 'tr',
        ];
        $root = base_path('templates/aether');
        foreach ($codes as $code) {
            $this->assertFileExists($root.'/lang/'.$code.'.php');
            $this->assertFileExists($root.'/langs/'.$code.'/index.php');
        }
    }
}
