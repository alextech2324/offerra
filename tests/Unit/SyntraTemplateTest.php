<?php

namespace Tests\Unit;

use App\Services\OfferGenerator;
use App\Services\TemplateCatalog;
use Tests\TestCase;

class SyntraTemplateTest extends TestCase
{
    public function test_syntra_is_a_dictionary_ml_template(): void
    {
        $this->assertTrue(TemplateCatalog::isDictionaryMl('syntra'));
        $this->assertTrue(TemplateCatalog::copiesWholeTree('syntra'));
        $this->assertTrue(TemplateCatalog::usesMlGeo('syntra'));
        $this->assertFalse(TemplateCatalog::isOverflowHub('syntra'));
    }

    public function test_syntra_market_pins_to_ml_en(): void
    {
        $pinned = TemplateCatalog::pinVesperaMarket([
            'template' => 'syntra',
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

    public function test_syntra_required_files_exist(): void
    {
        $generator = $this->app->make(OfferGenerator::class);
        $root = base_path('templates'.DIRECTORY_SEPARATOR.'syntra');

        foreach ($generator->requiredRelativePaths('syntra') as $relative) {
            $this->assertFileExists($root.DIRECTORY_SEPARATOR.$relative, $relative);
        }
    }

    public function test_syntra_cookie_routes_and_english_pack(): void
    {
        $routes = file_get_contents(base_path('templates/syntra/includes/routes.php'));
        $this->assertIsString($routes);
        $this->assertStringContainsString("define('LANG_COOKIE', 'syntra_lang')", $routes);
        $this->assertStringContainsString("'product' => 'products'", $routes);
        $this->assertStringContainsString("'offer' => 'portfolio'", $routes);
        $this->assertStringContainsString("'about' => 'community'", $routes);
        $this->assertStringContainsString("'sign-up' => 'signup'", $routes);
        $this->assertStringNotContainsString("'team' =>", $routes);

        $lang = require base_path('templates/syntra/lang/en.php');
        $this->assertIsArray($lang);
        foreach (['meta', 'nav', 'hero', 'howto', 'faq', 'legal', '404', 'features', 'book'] as $key) {
            $this->assertArrayHasKey($key, $lang);
        }
        $this->assertSame('Sign up', $lang['nav']['cta']);
        $this->assertSame('Where trades transform into triumphs', $lang['hero']['title']);
        $packed = json_encode($lang);
        $this->assertIsString($packed);
        $this->assertStringNotContainsString('{min_deposit}', $packed);
        $this->assertStringNotContainsString('{currency_symbol}', $packed);
        $this->assertArrayHasKey('privacy', $lang['legal']);
        $this->assertArrayHasKey('terms', $lang['legal']);
    }

    public function test_syntra_preview_uses_template_root(): void
    {
        $catalog = $this->app->make(TemplateCatalog::class);
        $root = $catalog->previewRootPath('syntra');
        $css = $catalog->resolvePreviewAsset('syntra', 'assets/css/syntra.css');

        $this->assertStringEndsWith(DIRECTORY_SEPARATOR.'syntra', $root);
        $this->assertNotNull($css);
        $this->assertFileExists($css);
        $this->assertContains('syntra', $catalog->ids());
        $this->assertContains('audax', $catalog->ids());
        $this->assertContains('navora', $catalog->ids());
        $this->assertNotContains('tradify', $catalog->ids());
    }
}
