<?php

namespace Tests\Feature\Mail;

use App\Enums\PriorityTier;
use App\Mail\NewApp\NewAppEmail;
use App\Models\TrackedApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NewAppEmailContentTest extends TestCase
{
    use RefreshDatabase;

    private const APP_URL = 'https://tracker.example.test';

    private const EVIL = '<script>alert(1)</script>"><img src=x onerror=alert(2)>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::APP_URL]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeApp(array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge([
            'code' => 'APP-05',
            'name' => 'Gestor Cartera',
            'company_scope' => 'sgx',
            'origin' => 'ti',
            'status' => 'en_desarrollo',
            'progress' => 45,
            'owner_name' => 'Equipo Cartera',
            'target_date' => '2027-05-01',
            'description' => 'Cobranza y cartera de clientes.',
        ], $attributes));
    }

    private function html(TrackedApp $app, ?string $actor = 'Ana Pérez'): string
    {
        return NewAppEmail::build($app->fresh(), $actor)->html;
    }

    // --- subject and headers --------------------------------------------

    public function test_the_subject_names_the_code_and_the_app(): void
    {
        $email = NewAppEmail::build($this->makeApp(), null);

        $this->assertSame('Nueva aplicación APP-05 · Gestor Cartera', $email->subject);
    }

    public function test_line_breaks_and_control_characters_cannot_reach_the_subject(): void
    {
        $app = $this->makeApp(['name' => "Gestor\r\nBcc: attacker@example.test\x00\x1B[31m\tfin\u{2028}x"]);

        $subject = NewAppEmail::build($app, null)->subject;

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $subject);
        $this->assertStringNotContainsString("\u{2028}", $subject);
        $this->assertStringStartsWith('Nueva aplicación APP-05 · Gestor', $subject);
    }

    public function test_the_subject_is_trimmed_to_200_characters_on_a_character_boundary(): void
    {
        $app = $this->makeApp(['name' => str_repeat('ñ', 250)]);

        $subject = NewAppEmail::build($app, null)->subject;

        $this->assertSame(200, mb_strlen($subject));
        $this->assertTrue(mb_check_encoding($subject, 'UTF-8'));
    }

    public function test_the_headers_are_the_two_custom_x_headers(): void
    {
        $headers = NewAppEmail::build($this->makeApp(), null)->headers;

        $this->assertSame(['X-Tracker-Kind' => 'new_app', 'X-Tracker-App' => 'APP-05'], $headers);
    }

    // --- body -------------------------------------------------------------

    public function test_the_summary_shows_the_fields_in_spanish(): void
    {
        $html = $this->html($this->makeApp());

        $this->assertStringContainsString('Nueva aplicación registrada', $html);
        foreach (['APP-05', 'Gestor Cartera', 'SGX', 'En desarrollo', '45 %', 'Equipo Cartera', '01/05/2027', 'Cobranza y cartera de clientes.', 'Creada por Ana Pérez'] as $expected) {
            $this->assertStringContainsString($expected, $html, $expected);
        }
    }

    /**
     * The e-mail states what existed when the app was created. The web form applies the priority a
     * moment later, so a priority row would be missing for most apps and misleading for the rest.
     */
    public function test_the_priority_is_never_part_of_the_email(): void
    {
        $app = $this->makeApp();
        $app->forceFill(['priority_rank' => 3, 'priority_tier' => PriorityTier::Inmediato])->save();

        $html = $this->html($app);

        $this->assertStringNotContainsString('Prioridad', $html);
        $this->assertStringNotContainsString(PriorityTier::Inmediato->label(), $html);
    }

    public function test_optional_rows_are_left_out_when_empty(): void
    {
        $app = $this->makeApp(['owner_name' => null, 'target_date' => null, 'description' => null, 'company_scope' => null]);

        $html = $this->html($app);

        foreach (['Empresa', 'Responsable', 'Fecha objetivo', 'Prioridad', 'Descripción'] as $label) {
            $this->assertStringNotContainsString($label, $html, $label);
        }
    }

    public function test_the_creator_is_the_system_when_there_is_no_actor(): void
    {
        $this->assertStringContainsString('Creada por Sistema', $this->html($this->makeApp(), null));
    }

    /**
     * The OIDC sign-in falls back to the e-mail address as the display name when the token has no name claim.
     */
    public function test_a_creator_name_that_is_an_email_address_is_never_shown(): void
    {
        $html = $this->html($this->makeApp(), 'ana.perez@segurex.com');

        $this->assertStringNotContainsString('ana.perez', $html);
        $this->assertStringContainsString('Creada por Una persona del equipo', $html);
        $this->assertStringContainsString('registrada por Una persona del equipo', $html);
    }

    public function test_hostile_text_is_escaped_everywhere(): void
    {
        $app = $this->makeApp([
            'name' => self::EVIL,
            'description' => self::EVIL,
            'owner_name' => self::EVIL,
        ]);

        $html = $this->html($app, self::EVIL);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('onerror=alert(2)>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_legacy_values_outside_the_enums_render_as_text(): void
    {
        $app = $this->makeApp();
        DB::table('apps')->where('id', $app->id)->update([
            'status' => '<b>archivada</b>',
            'origin' => 'externo',
            'company_scope' => 'otra',
            'priority_tier' => 'raro',
            'priority_rank' => 4,
            'target_date' => null,
        ]);

        $html = $this->html($app);

        $this->assertStringContainsString('&lt;b&gt;archivada&lt;/b&gt;', $html);
        $this->assertStringContainsString('externo', $html);
        $this->assertStringContainsString('otra', $html);
        $this->assertStringNotContainsString('<b>archivada', $html);
    }

    public function test_progress_is_clamped_to_0_100(): void
    {
        $app = $this->makeApp();
        DB::table('apps')->where('id', $app->id)->update(['progress' => 250]);

        $this->assertStringContainsString('100 %', $this->html($app));
    }

    public function test_a_long_description_is_cut_near_300_characters_on_a_character_boundary(): void
    {
        $app = $this->makeApp(['description' => str_repeat('ñandú ', 100)]);

        $html = $this->html($app);

        $this->assertTrue(mb_check_encoding($html, 'UTF-8'));
        preg_match('/data-excerpt="1"[^>]*>(.*?)<\/td>/s', $html, $match);
        $excerpt = html_entity_decode(trim($match[1] ?? ''), ENT_QUOTES, 'UTF-8');
        $this->assertNotSame('', $excerpt);
        $this->assertLessThanOrEqual(301, mb_strlen($excerpt));
        $this->assertGreaterThanOrEqual(290, mb_strlen($excerpt));
        $this->assertStringEndsWith('…', $excerpt);
    }

    public function test_a_short_description_is_not_cut(): void
    {
        $html = $this->html($this->makeApp(['description' => 'Corta']));

        $this->assertStringContainsString('Corta', $html);
        $this->assertStringNotContainsString('Corta…', $html);
    }

    public function test_the_link_and_the_logo_are_absolute_and_built_from_app_url(): void
    {
        config(['app.url' => self::APP_URL.'/']);

        $html = $this->html($this->makeApp());

        $this->assertStringContainsString('href="https://tracker.example.test/apps/APP-05"', $html);
        $this->assertStringContainsString('Ver la aplicación', $html);
        $this->assertStringContainsString('src="https://tracker.example.test/images/brand/logo-segurex-blanco-email.png"', $html);
        $this->assertStringContainsString('alt="Segurex"', $html);
        $this->assertStringContainsString('width="220" height="35"', $html);
        // The 2x derived asset (about 440x71) is what the e-mail points at; the full-size one is not used.
        $this->assertStringNotContainsString('logo-segurex-blanco.png', $html);
        [$width, $height] = getimagesize(public_path('images/brand/logo-segurex-blanco-email.png'));
        $this->assertSame([440, 71], [$width, $height]);
        $this->assertLessThan(20000, filesize(public_path('images/brand/logo-segurex-blanco-email.png')));
    }

    public function test_a_hostile_code_cannot_inject_into_the_link(): void
    {
        $app = $this->makeApp();
        DB::table('apps')->where('id', $app->id)->update(['code' => '"><script>x</script>']);

        $html = $this->html($app);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertDoesNotMatchRegularExpression('/href="[^"]*"[^>]*>\s*<script/', $html);
    }

    public function test_the_document_is_a_self_contained_spanish_table_layout(): void
    {
        $html = $this->html($this->makeApp());

        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($html));
        $this->assertStringContainsString('<html lang="es"', $html);
        $this->assertStringContainsString('width="600"', $html);
        $this->assertStringContainsString('role="presentation"', $html);
        $this->assertStringContainsString('Helvetica, Arial', $html);
        $this->assertStringContainsString('name="color-scheme"', $html);
        foreach (['<script', '<link', '@import', 'stylesheet', '<iframe', 'javascript:'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html, $forbidden);
        }
        // Only the app's own host may appear in a URL.
        preg_match_all('#https?://[^\s"\'<>)]+#', $html, $urls);
        foreach ($urls[0] as $url) {
            $this->assertStringStartsWith(self::APP_URL, $url);
        }
    }

    public function test_the_button_keeps_its_padding_on_the_cell_and_has_an_outlook_vml_twin(): void
    {
        $html = $this->html($this->makeApp());

        // Outlook for Windows ignores padding on <a>: the padded, colored cell wraps a plain link.
        $this->assertMatchesRegularExpression('/<td bgcolor="#C6531C"[^>]*style="[^"]*padding:\s*12px 24px[^"]*"[^>]*>\s*<a [^>]*href="[^"]+"[^>]*>\s*Ver la aplicación/u', $html);
        preg_match('/<a [^>]*>\s*Ver la aplicación/u', $html, $link);
        $this->assertStringNotContainsString('padding', $link[0]);
        // ...and Outlook gets a VML rounded rectangle with the same link, label and colors.
        $this->assertMatchesRegularExpression('/<!--\[if mso\]>.*?<v:roundrect[^>]*href="https:\/\/tracker\.example\.test\/apps\/APP-05"[^>]*fillcolor="#C6531C".*?Ver la aplicación.*?<\/v:roundrect>.*?<!\[endif\]-->/su', $html);
        $this->assertStringContainsString('color: #FFFFFF', $html);
        $this->assertStringContainsString('<!--[if !mso]><!-->', $html);
    }

    public function test_outlook_is_told_to_use_96_dpi(): void
    {
        $html = $this->html($this->makeApp());

        $this->assertStringContainsString('<!--[if mso]><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml><![endif]-->', $html);
        $this->assertStringContainsString('xmlns:v="urn:schemas-microsoft-com:vml"', $html);
        $this->assertStringContainsString('xmlns:o="urn:schemas-microsoft-com:office:office"', $html);
    }

    public function test_spacing_never_depends_on_table_margins(): void
    {
        $html = $this->html($this->makeApp());

        $this->assertDoesNotMatchRegularExpression('/<table[^>]*margin/i', $html);
    }

    public function test_the_alt_text_stays_readable_when_images_are_blocked(): void
    {
        $html = $this->html($this->makeApp());

        preg_match('/<img [^>]*>/', $html, $img);
        foreach (['color: #FFFFFF', 'font-family: Helvetica, Arial, sans-serif', 'font-size: 20px', 'font-weight: bold'] as $declaration) {
            $this->assertStringContainsString($declaration, $img[0], $declaration);
        }
        // White on the #58595B header is 7.01:1, also for the cell's own text.
        $this->assertMatchesRegularExpression('/<td class="em-head[^"]*"[^>]*style="[^"]*color: #FFFFFF/', $html);
    }

    public function test_the_header_is_the_baked_photo_with_a_solid_fallback(): void
    {
        config(['app.url' => self::APP_URL.'/']);

        $html = $this->html($this->makeApp());

        $url = 'https://tracker.example.test/images/brand/email-header-segurex.jpg';
        // The photo is the cell's background for the clients that draw it; bgcolor covers Outlook for Windows and blocked images.
        $this->assertStringContainsString('background="'.$url.'"', $html);
        $this->assertStringContainsString("background-image: url('".$url."')", $html);
        $this->assertMatchesRegularExpression('/<td class="em-head[^"]*"[^>]*bgcolor="#58595B"/', $html);
        [$width, $height] = getimagesize(public_path('images/brand/email-header-segurex.jpg'));
        $this->assertSame([1200, 240], [$width, $height]);
        $this->assertLessThan(60000, filesize(public_path('images/brand/email-header-segurex.jpg')));
    }

    public function test_there_is_a_hidden_preheader_with_the_gist(): void
    {
        $html = $this->html($this->makeApp());

        $this->assertMatchesRegularExpression('/<div[^>]*display:\s*none[^>]*>[^<]*APP-05[^<]*Gestor Cartera/u', $html);
    }

    public function test_the_footer_explains_why_and_says_nothing_about_replying_yet(): void
    {
        $html = $this->html($this->makeApp());

        $this->assertStringContainsString('Recibes este correo porque estás en la lista de notificaciones de la app Implementación de Apps.', $html);
        $this->assertStringNotContainsString('RYR', $html);
        $this->assertStringNotContainsStringIgnoringCase('responde', $html);
        $this->assertStringNotContainsStringIgnoringCase('reply', $html);
    }

    public function test_email_views_never_output_unescaped_text_or_scripts(): void
    {
        $files = glob(resource_path('views/emails/*.blade.php'));

        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $source = file_get_contents($file);
            $this->assertStringNotContainsString('{!!', $source, basename($file));
            $this->assertStringNotContainsString('<script', $source, basename($file));
            $this->assertStringNotContainsString('@php', $source, basename($file));
        }
    }
}
