<?php

namespace Tests\Feature\Tracker;

use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TrackerBrandAndPerformanceTest extends TrackerTestCase
{
    public function test_segurex_user_gets_the_segurex_brand_only(): void
    {
        $this->signInAs(companySlug: 'segurex');

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="es" data-brand="segurex">', $html);
        $this->assertStringNotContainsString('derivados', $html);
        $this->assertStringNotContainsString('--brand-', $html, 'brand tokens come from the stylesheet, never inline');
    }

    public function test_derivados_user_gets_the_derivados_brand_only(): void
    {
        $this->signInAs(companySlug: 'derivados');

        $html = $this->get('/?view=board')->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="es" data-brand="derivados">', $html);
        $this->assertStringNotContainsString('segurex', $html);
        $this->assertStringNotContainsString('--brand-', $html);
    }

    public function test_page_uses_the_glass_canvas_and_requests_no_missing_photos(): void
    {
        $this->signInAs();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('g-canvas', $html);
        $this->assertStringNotContainsString('/images/glass/', $html);
    }

    public function test_company_pages_keep_their_photos_and_neutral_has_none(): void
    {
        $tracker = file_get_contents(resource_path('css/tracker.css'));
        $glass = file_get_contents(resource_path('css/glass.css'));
        $app = file_get_contents(resource_path('css/app.css'));

        // The old "photos do not exist yet" override must stay gone: it hid the photos on every signed-in page.
        $this->assertStringNotContainsString('--g-photo', $tracker);

        // Neutral (glass-segurex kit v1.1+): the Panel's plant photo. Each company: its own photo pair (large, and small for phones).
        $this->assertMatchesRegularExpression("/:root\s*\{[^}]*--g-photo:\s*url\('\/images\/glass\/neutral-large\.webp'\);[^}]*--g-photo-small:\s*url\('\/images\/glass\/neutral-small\.webp'\);/s", $glass);
        $this->assertMatchesRegularExpression("/:root\\[data-brand='segurex'\\]\\s*\\{[^}]*--g-photo:\\s*url\\('\\/images\\/glass\\/segurex-stand-large\\.webp'\\);[^}]*--g-photo-small:\\s*url\\('\\/images\\/glass\\/segurex-stand-small\\.webp'\\);/s", $glass);
        $this->assertMatchesRegularExpression("/:root\\[data-brand='derivados'\\]\\s*\\{[^}]*--g-photo:\\s*url\\('\\/images\\/glass\\/derivados-planta-1-large\\.webp'\\);[^}]*--g-photo-small:\\s*url\\('\\/images\\/glass\\/derivados-planta-1-small\\.webp'\\);/s", $glass);

        $this->assertGreaterThan(
            strpos($app, "@import './tokens.css'"),
            strpos($app, "@import './tracker.css'"),
            'tracker.css must come after the glass kit and the brand tokens',
        );
    }

    public function test_every_photo_the_stylesheets_point_to_exists_and_stays_light(): void
    {
        // The real files, not the faked public path other tests use for the Vite manifest.
        $public = base_path('public');
        $sources = [
            'resources/css/glass.css' => file_get_contents(resource_path('css/glass.css')),
            'resources/css/vitrina.css' => file_get_contents(resource_path('css/vitrina.css')),
        ];

        // public/build is git-ignored (build.sh compiles it at release time); check it when it has been built here.
        if (is_file($public.'/build/manifest.json')) {
            $manifest = json_decode(file_get_contents($public.'/build/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $sources['public/build (app.css)'] = file_get_contents($public.'/build/'.$manifest['resources/css/app.css']['file']);
        }

        foreach ($sources as $name => $css) {
            preg_match_all('#url\((?:[\'"])?(/images/glass/[^\'")\s]+)#', $css, $matches);
            $this->assertNotEmpty($matches[1], "$name references no photo");
            foreach (array_unique($matches[1]) as $path) {
                $this->assertFileExists($public.$path, "$name points to $path, which answers 404");
            }
        }

        // Catalog limits (marca-ryr references/catalogo.md): large photos at most 186 KB, phone ones at most 90 KB.
        $photos = glob($public.'/images/glass/*.webp');
        $this->assertCount(10, $photos);
        foreach ($photos as $file) {
            $limit = str_ends_with($file, '-small.webp') ? 90000 : 186000;
            $this->assertLessThanOrEqual($limit, filesize($file), basename($file).' is heavier than the catalog allows');
        }
    }

    public function test_query_count_does_not_grow_with_the_number_of_apps(): void
    {
        $this->signInAs();
        // Warm-up: the acting user instance caches its company after the first request.
        $this->get('/')->assertOk();

        foreach (['/', '/?view=board'] as $url) {
            $this->makeApps(3);
            $few = $this->queriesFor($url);

            $this->makeApps(12);
            $many = $this->queriesFor($url);

            $this->assertSame($few, $many, "Query count grew for $url ($few vs $many): N+1.");
        }
    }

    /**
     * Apps with an owner user and an overlap each, so a lazy load would show.
     */
    private function makeApps(int $count): void
    {
        $previous = null;
        foreach (TrackedApp::factory()->count($count)->create() as $app) {
            $app->forceFill(['owner_user_id' => User::factory()->create()->id])->save();
            if ($previous !== null) {
                $app->markOverlap($previous);
            }
            $previous = $app;
        }
    }

    private function queriesFor(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
