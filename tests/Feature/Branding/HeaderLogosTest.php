<?php

namespace Tests\Feature\Branding;

use App\Enums\UserRole;
use App\Models\TrackedApp;
use App\Models\User;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The top bar carries the One logo everywhere and the company logo only on its own company's screens
 * (marca-ryr catalog: one company per screen, never the name as text instead of a logo).
 */
class HeaderLogosTest extends TrackerTestCase
{
    private function header(string $html): string
    {
        $this->assertSame(1, preg_match('#<header class="g-topbar">.*?</header>#s', $html, $match), 'no top bar found');

        return $match[0];
    }

    private function assertOneLogo(string $header): void
    {
        $this->assertMatchesRegularExpression(
            '#<picture>\s*<source srcset="[^"]*/images/brand/one-cristal\.png" media="\(prefers-color-scheme: dark\)">\s*'
            .'<img src="[^"]*/images/brand/one-color\.png" width="77" height="36" alt="One"#',
            $header,
        );
    }

    public function test_a_segurex_user_sees_one_and_the_segurex_logo_only(): void
    {
        $this->signInAs(companySlug: 'segurex');

        $header = $this->header($this->get('/')->assertOk()->getContent());

        $this->assertOneLogo($header);
        // Ventana: the white Segurex logo on the #58595B plate in light, straight on the glass in dark (ventana.md «Top bar»).
        $this->assertMatchesRegularExpression(
            '#<span class="vd-placa">\s*<img src="[^"]*/images/brand/segurex-blanco\.png" width="137" height="22" alt="Segurex"#',
            $header,
        );
        $this->assertStringNotContainsString('sdc-color.svg', $header);
        $this->assertStringNotContainsString('Soluciones y Derivados', $header);
    }

    public function test_a_derivados_user_sees_one_and_the_sdc_logo_on_the_plate_only(): void
    {
        $this->signInAs(companySlug: 'derivados');

        $header = $this->header($this->get('/?view=board')->assertOk()->getContent());

        $this->assertOneLogo($header);
        $this->assertMatchesRegularExpression('#<img src="[^"]*/images/brand/sdc-color\.svg" width="143" height="26" alt="Soluciones y Derivados"#', $header);
        // In dark the transparent SVG sits on the white brand plate (class .t-plate, theme-aware dark variant in tracker.css);
        // the page never prints a --brand-* token itself.
        $this->assertStringContainsString('<span class="t-plate">', $header);
        $this->assertStringNotContainsString('--brand-', $header);
        $this->assertMatchesRegularExpression('/\.t-plate\s*\{[^}]*@variant dark\s*\{[^}]*background:\s*var\(--brand-plate\)/s', file_get_contents(resource_path('css/tracker.css')));
        $this->assertStringNotContainsString('segurex', $header);
    }

    public function test_a_user_without_a_company_and_a_guest_get_no_company_logo(): void
    {
        $this->signIn(User::factory()->create());
        $signedIn = $this->header($this->get('/')->assertOk()->getContent());
        $this->assertOneLogo($signedIn);

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $guest = $this->header($this->get('/login')->assertOk()->getContent());
        $this->assertOneLogo($guest);

        foreach ([$signedIn, $guest] as $header) {
            $this->assertStringNotContainsString('segurex-color.svg', $header);
            $this->assertStringNotContainsString('segurex-blanco.png', $header);
            $this->assertStringNotContainsString('sdc-color.svg', $header);
        }
    }

    public function test_an_error_page_stays_neutral(): void
    {
        $header = $this->header($this->get('/esta-ruta-no-existe')->assertNotFound()->getContent());

        $this->assertOneLogo($header);
        $this->assertStringNotContainsString('segurex-color.svg', $header);
        $this->assertStringNotContainsString('sdc-color.svg', $header);
    }

    public function test_error_pages_are_neutral_even_for_a_signed_in_company_user(): void
    {
        $reader = $this->signInAs(UserRole::Reader, 'segurex');
        TrackedApp::factory()->create(['code' => 'APP-05']);

        $notFound = $this->get('/apps/NO-EXISTE-1')->assertNotFound()->getContent();
        $forbidden = $this->get('/apps/APP-05/edit')->assertForbidden()->getContent();

        foreach ([$notFound, $forbidden] as $html) {
            // No company brand: no photo, no company color, no company logo; the session still shows the account menu.
            $this->assertStringContainsString('<html lang="es" data-brand="neutral">', $html);
            $header = $this->header($html);
            $this->assertOneLogo($header);
            $this->assertStringNotContainsString('segurex-color.svg', $header);
            $this->assertStringNotContainsString('segurex-blanco.png', $header);
            $this->assertStringContainsString('Cuenta de '.$reader->name, $header);
        }
        // The way out is the ink button, never the company-colored primary one.
        $this->assertStringContainsString('g-btn--ink', $notFound);
        $this->assertStringNotContainsString('g-btn--primary', $notFound);
    }

    public function test_the_header_has_no_inline_style_and_the_app_name_is_text_hidden_below_xl(): void
    {
        $this->signInAs(companySlug: 'segurex');

        $header = $this->header($this->get('/')->assertOk()->getContent());

        // The CSP forbids inline styles.
        $this->assertDoesNotMatchRegularExpression('/\sstyle=/i', $header);
        // The name is text next to the logos, not a logo substitute: hidden until xl.
        $this->assertStringContainsString('<span class="t-topnav__app hidden xl:inline">Implementación de Apps</span>', $header);
        // Every logo image has alt text.
        preg_match_all('/<img [^>]*>/', $header, $images);
        $this->assertCount(2, $images[0]);
        foreach ($images[0] as $image) {
            $this->assertMatchesRegularExpression('/ alt="[^"]+"/', $image);
        }
    }

    public function test_the_favicon_is_the_one_mark_with_the_ico_as_fallback(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<link rel="icon" href="[^"]*/images/brand/one-favicon\.svg" type="image/svg\+xml">#', $html);
        $this->assertMatchesRegularExpression('#<link rel="icon" href="[^"]*/favicon\.ico" sizes="32x32">#', $html);
    }

    public function test_the_logo_files_exist_with_the_catalog_dimensions_and_sane_weights(): void
    {
        $public = base_path('public/images/brand');

        foreach (['one-color.png' => 30000, 'one-cristal.png' => 45000] as $file => $limit) {
            $this->assertFileExists("$public/$file");
            $this->assertLessThanOrEqual($limit, filesize("$public/$file"), $file);
            $this->assertSame([275, 128], array_slice(getimagesize("$public/$file"), 0, 2), $file);
        }
        foreach (['one-favicon.svg' => 12000, 'segurex-color.svg' => 25000, 'sdc-color.svg' => 35000, 'segurex-blanco.png' => 60000] as $file => $limit) {
            $this->assertFileExists("$public/$file");
            $this->assertLessThanOrEqual($limit, filesize("$public/$file"), $file);
        }
        // The e-mails keep their own assets.
        $this->assertFileExists("$public/logo-segurex-blanco-email.png");
        $this->assertFileExists("$public/email-header-segurex.jpg");
    }
}
