<?php

namespace Tests\Unit;

use App\Services\OfferGenerator;
use App\Services\TemplateCatalog;
use Tests\TestCase;

class HelionTemplateTest extends TestCase
{
    public function test_helion_is_a_regular_geo_template(): void
    {
        $this->assertFalse(TemplateCatalog::isDictionaryMl('helion'));
        $this->assertFalse(TemplateCatalog::copiesWholeTree('helion'));
        $this->assertFalse(TemplateCatalog::usesMlGeo('helion'));
        $this->assertFalse(TemplateCatalog::isOverflowHub('helion'));
    }

    public function test_helion_does_not_pin_market_to_ml(): void
    {
        $pinned = TemplateCatalog::pinVesperaMarket([
            'template' => 'helion',
            'geo' => 'IT',
            'lang' => 'it',
            'phone' => 'it',
            'phone_countries' => ['it'],
        ]);

        $this->assertSame('IT', $pinned['geo']);
        $this->assertSame('it', $pinned['lang']);
    }

    public function test_helion_pt_pack_has_required_files(): void
    {
        $generator = $this->app->make(OfferGenerator::class);
        $root = base_path('templates'.DIRECTORY_SEPARATOR.'helion'.DIRECTORY_SEPARATOR.'langs'.DIRECTORY_SEPARATOR.'pt');

        foreach ($generator->requiredRelativePaths('helion') as $relative) {
            if (str_starts_with($relative, 'static/') || str_starts_with($relative, 'integration/')) {
                $this->assertFileExists(base_path('templates'.DIRECTORY_SEPARATOR.'helion'.DIRECTORY_SEPARATOR.$relative), $relative);

                continue;
            }

            $this->assertFileExists($root.DIRECTORY_SEPARATOR.$relative, $relative);
        }
    }

    public function test_helion_languages_cover_geo_catalog(): void
    {
        $catalog = $this->app->make(TemplateCatalog::class);
        $codes = $catalog->languageCodesFor('helion');

        foreach (['pt', 'en', 'it', 'es', 'de', 'fr', 'pl'] as $code) {
            $this->assertContains($code, $codes, $code);
        }

        $this->assertSame('Helion', $catalog->label('helion'));
        $this->assertStringEndsWith(DIRECTORY_SEPARATOR.'pt', $catalog->previewRootPath('helion', 'pt'));
    }

    public function test_helion_english_copy_and_theme(): void
    {
        $index = file_get_contents(base_path('templates/helion/index.php'));
        $this->assertIsString($index);
        $this->assertStringContainsString('A quiet desk', $index);
        $this->assertStringContainsString('tools to follow', $index);
        $this->assertStringContainsString('Results are not promised', $index);
        $this->assertStringContainsString('You confirm', $index);
        $this->assertStringNotContainsString('Trade smarter.', $index);
        $this->assertStringNotContainsString('Up to 85%', $index);

        $css = file_get_contents(base_path('templates/helion/static/css/main.css'));
        $this->assertIsString($css);
        $this->assertStringContainsString('--accent: #e4b84a', $css);
        $this->assertStringContainsString('Fraunces', $css);
        $this->assertStringContainsString('Outfit', $css);
        $this->assertStringNotContainsString('--accent: #059669', $css);

        $head = file_get_contents(base_path('templates/helion/includes/head.php'));
        $this->assertIsString($head);
        $this->assertStringContainsString('family=Fraunces', $head);
        $this->assertStringContainsString('family=Outfit', $head);
        $this->assertStringContainsString('integration/default-integration.css', $head);
    }

    public function test_helion_form_posts_to_send_php(): void
    {
        $form = file_get_contents(base_path('templates/helion/includes/form.php'));
        $this->assertIsString($form);
        $this->assertStringContainsString("asset('integration/send.php')", $form);
        $this->assertStringContainsString('name="fname"', $form);
        $this->assertStringContainsString('name="lname"', $form);
        $this->assertStringContainsString('name="form_token"', $form);
        $this->assertStringNotContainsString('submit.php', $form);
    }
}
