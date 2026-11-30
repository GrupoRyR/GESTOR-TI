<?php

namespace Tests\Feature\Mail;

use App\Mail\Digest\DigestEmail;
use App\Mail\Digest\DigestWindow;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAuditFixtures;
use Tests\TestCase;

class DigestEmailContentTest extends TestCase
{
    use BuildsAuditFixtures;
    use RefreshDatabase;

    private const EVIL = '<script>alert(1)</script>"><img src=x onerror=alert(2)>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tracker.example.test']);
        $this->travelTo(CarbonImmutable::parse('2026-11-06 06:00:00', 'America/Bogota'));
    }

    private function email(): DigestEmail
    {
        $window = DigestWindow::resolve(0);
        $this->assertNotNull($window, 'The test needs at least one audit entry.');

        return DigestEmail::build($window, now());
    }

    private function html(): string
    {
        return $this->email()->html;
    }

    private function person(string $name): User
    {
        return User::factory()->create(['name' => $name]);
    }

    /**
     * @param  array<string, string>  $counts
     */
    private function metric(string $html, string $metric): string
    {
        $this->assertSame(1, preg_match('/data-metric="'.$metric.'"[^>]*>\s*(\d+)\s*</', $html, $match), $metric);

        return $match[1];
    }

    // --- subject, headers, preheader ------------------------------------------

    public function test_the_subject_is_singular_for_one_change_and_plural_otherwise(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2]);
        $this->assertSame('Resumen diario · 6 nov 2026 · 1 cambio', $this->email()->subject);

        $this->audit($app->id, 'updated', ['progress' => 2], ['progress' => 3]);
        $this->assertSame('Resumen diario · 6 nov 2026 · 2 cambios', $this->email()->subject);
    }

    public function test_the_date_in_the_subject_is_the_bogota_date_even_late_at_night_utc(): void
    {
        // 03:30 UTC on 7 Nov is still 22:30 on 6 Nov in Bogota.
        $this->travelTo(CarbonImmutable::parse('2026-11-07 03:30:00', 'UTC'));
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2]);

        $this->assertStringContainsString('6 nov 2026', $this->email()->subject);
    }

    public function test_every_month_has_a_spanish_abbreviation(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2]);
        $months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

        foreach ($months as $index => $month) {
            $this->travelTo(CarbonImmutable::create(2027, $index + 1, 9, 12, 0, 0, 'America/Bogota'));
            $this->assertStringContainsString(' 9 '.$month.' 2027 ', $this->email()->subject);
        }
    }

    public function test_the_header_is_the_digest_kind(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2]);

        $this->assertSame(['X-Tracker-Kind' => 'daily_digest'], $this->email()->headers);
    }

    // --- counts -----------------------------------------------------------------

    public function test_the_header_counts_describe_the_whole_window(): void
    {
        $a = $this->quietApp('APP-01');
        $b = $this->quietApp('APP-02');
        $c = $this->quietApp('APP-03');
        $this->audit($a->id, 'created', [], ['code' => 'APP-01', 'name' => 'Una app']);
        $this->audit($b->id, 'created', [], ['code' => 'APP-02', 'name' => 'Una app']);
        $this->audit($a->id, 'updated', ['progress' => 1], ['progress' => 2]);
        $this->audit($c->id, 'updated', ['priority_rank' => 3, 'priority_tier' => 'corto'], ['priority_rank' => 2, 'priority_tier' => 'inmediato']);
        $this->audit($c->id, 'updated', ['priority_rank' => 2], ['priority_rank' => 1]);
        $this->audit($c->id, 'updated', ['status' => 'pendiente'], ['status' => 'en_pruebas']);
        $this->auditComment($b->id, 'Un comentario');
        $this->auditComment($b->id, 'Otro comentario');

        $email = $this->email();

        $this->assertSame(['entries' => 8, 'new_apps' => 2, 'apps_changed' => 3, 'comments' => 2, 'priority_changes' => 2], $email->counts);
        $this->assertSame('2', $this->metric($email->html, 'new_apps'));
        $this->assertSame('3', $this->metric($email->html, 'apps_changed'));
        $this->assertSame('2', $this->metric($email->html, 'comments'));
        $this->assertSame('2', $this->metric($email->html, 'priority_changes'));
        $this->assertStringContainsString('8 cambios', $email->subject);
    }

    public function test_the_preheader_carries_the_counts(): void
    {
        $a = $this->quietApp('APP-01');
        $this->audit($a->id, 'created', [], ['code' => 'APP-01', 'name' => 'Una app']);
        $this->audit($a->id, 'updated', ['progress' => 1], ['progress' => 2]);

        $html = $this->html();

        $this->assertMatchesRegularExpression('/<div[^>]*display:\s*none[^>]*>[^<]*2 cambios[^<]*<\/div>/u', $html);
    }

    // --- sections ----------------------------------------------------------------

    public function test_new_apps_are_listed_with_code_name_and_a_generic_creator(): void
    {
        $a = $this->quietApp('APP-01', 'Primera');
        $b = $this->quietApp('APP-02', 'Segunda');
        $this->audit($a->id, 'created', [], ['code' => 'APP-01', 'name' => 'Primera'], $this->person('Ana Pérez'));
        $this->audit($b->id, 'created', [], ['code' => 'APP-02', 'name' => 'Segunda'], $this->person('ana.secreta@segurex.com'));

        $html = $this->html();

        $this->assertStringContainsString('Aplicaciones nuevas', $html);
        $this->assertStringContainsString('APP-01', $html);
        $this->assertStringContainsString('Primera', $html);
        $this->assertStringContainsString('Ana Pérez', $html);
        $this->assertStringContainsString('Una persona del equipo', $html);
        $this->assertStringNotContainsString('ana.secreta', $html);
        $this->assertStringContainsString('href="https://tracker.example.test/apps/APP-01"', $html);
    }

    public function test_app_blocks_are_ordered_by_code_and_changes_are_chronological(): void
    {
        $b = $this->quietApp('APP-10', 'Diez');
        $a = $this->quietApp('APP-02', 'Dos');
        $this->audit($b->id, 'updated', ['progress' => 1], ['progress' => 2]);
        $this->audit($a->id, 'updated', ['progress' => 5], ['progress' => 6], null, '2026-11-05 10:00:00');
        $this->audit($a->id, 'updated', ['status' => 'pendiente'], ['status' => 'en_pruebas'], null, '2026-11-05 11:30:00');

        $html = $this->html();

        $this->assertLessThan(strpos($html, 'APP-10'), strpos($html, 'APP-02'));
        $this->assertLessThan(strpos($html, '11:30'), strpos($html, '10:00'));
    }

    public function test_changes_read_as_time_actor_and_spanish_description(): void
    {
        $app = $this->quietApp('APP-05', 'Gestor Cartera');
        $this->audit(
            $app->id,
            'updated',
            ['status' => 'en_desarrollo', 'progress' => 45],
            ['status' => 'en_pruebas', 'progress' => 60],
            $this->person('Ana Pérez'),
            '2026-11-05 14:07:00',
        );
        $this->auditComment($app->id, 'Falta revisar el cierre.', $this->person('Luis Gómez'), '2026-11-05 15:30:00');

        $html = $this->html();

        $this->assertStringContainsString('05/11 14:07 · Ana Pérez · Estado: En desarrollo → En pruebas; Avance: 45% → 60%', $html);
        $this->assertStringContainsString('05/11 15:30 · Luis Gómez comentó: «Falta revisar el cierre.»', $html);
        $this->assertStringContainsString('href="https://tracker.example.test/apps/APP-05"', $html);
    }

    public function test_the_times_are_shown_in_bogota(): void
    {
        $app = $this->quietApp('APP-05');
        // The database holds app-timezone (Bogota) times; the line must show the same wall clock.
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2], null, '2026-11-05 23:59:00');

        $this->assertStringContainsString('05/11 23:59', $this->html());
    }

    public function test_an_actor_whose_name_is_an_email_is_generic_and_no_address_appears_anywhere(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2], $this->person('ana.secreta@segurex.com'));
        $this->auditComment($app->id, 'Hola', $this->person('luis.secreto@segurex.com'));

        $html = $this->html();

        $this->assertStringContainsString('Una persona del equipo', $html);
        $this->assertStringContainsString('Una persona del equipo comentó', $html);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._-]+@[A-Za-z0-9.-]+\.[a-z]{2,}/', strip_tags($html));
    }

    public function test_a_deleted_app_shows_as_deleted_from_the_audit_values_with_no_link(): void
    {
        $app = $this->quietApp('APP-07', 'Se fue');
        $id = $app->id;
        DB::table('apps')->where('id', $id)->delete();
        $this->audit($id, 'deleted', ['code' => 'APP-07', 'name' => 'Se fue', 'progress' => 10], []);

        $html = $this->html();

        $this->assertStringContainsString('Aplicación eliminada', $html);
        $this->assertStringContainsString('APP-07', $html);
        $this->assertStringContainsString('Se fue', $html);
        $this->assertStringNotContainsString('/apps/APP-07', $html);
    }

    public function test_a_deleted_app_without_usable_values_is_still_listed(): void
    {
        $this->audit(999, 'updated', ['progress' => 1], ['progress' => 2]);

        $html = $this->html();

        $this->assertStringContainsString('Aplicación eliminada', $html);
        $this->assertStringContainsString('Avance: 1% → 2%', $html);
    }

    // --- caps ----------------------------------------------------------------------

    public function test_one_app_shows_its_last_15_changes_in_order_and_says_how_many_earlier_ones_are_left_out(): void
    {
        $app = $this->quietApp('APP-05');
        foreach (range(1, 18) as $i) {
            $this->audit($app->id, 'updated', ['progress' => $i], ['progress' => $i + 1], null, '2026-11-05 10:'.str_pad((string) $i, 2, '0', STR_PAD_LEFT).':00');
        }

        $email = $this->email();
        $html = $email->html;

        $this->assertSame(15, substr_count($html, 'Avance: '));
        $this->assertStringContainsString('y 3 cambios anteriores; consulta la aplicación', $html);
        // The newest 15 (4% -> 5% ... 18% -> 19%) stay, the oldest three go, and the order is still chronological.
        $this->assertStringContainsString('Avance: 4% → 5%', $html);
        $this->assertStringContainsString('Avance: 18% → 19%', $html);
        $this->assertStringNotContainsString('Avance: 3% → 4%', $html);
        $this->assertLessThan(strpos($html, 'Avance: 4% → 5%'), strpos($html, 'cambios anteriores'));
        $this->assertLessThan(strpos($html, 'Avance: 18% → 19%'), strpos($html, 'Avance: 4% → 5%'));
        $this->assertSame('1', $this->metric($html, 'apps_changed'));
        $this->assertStringContainsString('18 cambios', $email->subject);
    }

    public function test_a_single_left_out_change_is_singular(): void
    {
        $app = $this->quietApp('APP-05');
        foreach (range(1, 16) as $i) {
            $this->audit($app->id, 'updated', ['progress' => $i], ['progress' => $i + 1]);
        }

        $this->assertStringContainsString('y 1 cambio anterior; consulta la aplicación', $this->html());
    }

    public function test_a_comment_without_a_person_is_by_somebody_and_other_entries_by_the_system(): void
    {
        $app = $this->quietApp('APP-05');
        $this->auditComment($app->id, 'Respuesta por correo');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2]);

        $html = $this->html();

        $this->assertStringContainsString(' · Alguien comentó: «Respuesta por correo»', $html);
        $this->assertStringNotContainsString('Sistema comentó', $html);
        $this->assertStringContainsString(' · Sistema · Avance: 1% → 2%', $html);
    }

    public function test_the_whole_email_shows_at_most_150_changes_and_the_counts_stay_complete(): void
    {
        // 12 apps x 15 changes = 180 changes; the first 10 apps (by code) fill the 150.
        foreach (range(1, 12) as $n) {
            $app = $this->quietApp(sprintf('APP-%02d', $n));
            foreach (range(1, 15) as $i) {
                $this->audit($app->id, 'updated', ['progress' => $i], ['progress' => $i + 1]);
            }
        }

        $email = $this->email();

        $this->assertSame(150, substr_count($email->html, 'Avance: '));
        $this->assertStringContainsString('y 30 cambios más en 2 aplicaciones; consulta cada aplicación', $email->html);
        $this->assertSame('12', $this->metric($email->html, 'apps_changed'));
        $this->assertSame(180, $email->counts['entries']);
        $this->assertStringContainsString('180 cambios', $email->subject);
    }

    // --- escaping and tolerance -------------------------------------------------------

    public function test_hostile_text_is_escaped_everywhere(): void
    {
        $app = $this->quietApp('APP-05', self::EVIL);
        $actor = $this->person(self::EVIL);
        $this->audit($app->id, 'created', [], ['code' => 'APP-05', 'name' => self::EVIL], $actor);
        $this->audit($app->id, 'updated', ['name' => self::EVIL, 'description' => self::EVIL], ['name' => self::EVIL.'2', 'description' => self::EVIL.'3'], $actor);
        $this->auditComment($app->id, self::EVIL, $actor);
        $deleted = 4242;
        $this->audit($deleted, 'deleted', ['code' => self::EVIL, 'name' => self::EVIL], [], $actor);

        $html = $this->html();

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('onerror=alert(2)>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_legacy_enum_values_and_unknown_audit_keys_render_as_text(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit(
            $app->id,
            'updated',
            ['status' => '<b>archivada</b>', 'priority_tier' => 'raro', 'campo_nuevo' => 'antes'],
            ['status' => 'otra', 'priority_tier' => 'tambien raro', 'campo_nuevo' => 'después'],
        );

        $html = $this->html();

        $this->assertStringContainsString('&lt;b&gt;archivada&lt;/b&gt; → otra', $html);
        $this->assertStringContainsString('Plazo: raro → tambien raro', $html);
        $this->assertStringContainsString('campo_nuevo: antes → después', $html);
    }

    public function test_a_comment_excerpt_is_cut_near_200_characters_without_breaking_a_multibyte_character(): void
    {
        $app = $this->quietApp('APP-05');
        $this->auditComment($app->id, str_repeat('ñandú ', 100));

        $html = $this->html();

        $this->assertTrue(mb_check_encoding($html, 'UTF-8'));
        $this->assertSame(1, preg_match('/comentó: «([^»]*)»/u', html_entity_decode($html, ENT_QUOTES, 'UTF-8'), $match));
        $this->assertLessThanOrEqual(201, mb_strlen($match[1]));
        $this->assertGreaterThanOrEqual(190, mb_strlen($match[1]));
        $this->assertStringEndsWith('…', $match[1]);
    }

    public function test_a_comment_with_line_breaks_stays_on_one_line(): void
    {
        $app = $this->quietApp('APP-05');
        $this->auditComment($app->id, "Primera línea\r\n\r\nSegunda\tlínea");

        $this->assertStringContainsString('«Primera línea Segunda línea»', $this->html());
    }

    // --- structure -------------------------------------------------------------------------

    public function test_the_links_and_the_logo_are_absolute_from_app_url_and_the_button_opens_the_tracker(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2]);

        $html = $this->html();

        $this->assertStringContainsString('src="https://tracker.example.test/images/brand/logo-segurex-blanco-email.png"', $html);
        $this->assertStringContainsString('Abrir el tracker', $html);
        $this->assertMatchesRegularExpression('/<td bgcolor="#C6531C"[^>]*padding:\s*12px 24px[^>]*>\s*<a [^>]*href="https:\/\/tracker\.example\.test\/"[^>]*>\s*Abrir el tracker/u', $html);
        $this->assertMatchesRegularExpression('/<!--\[if mso\]>.*?<v:roundrect[^>]*href="https:\/\/tracker\.example\.test\/".*?Abrir el tracker.*?<\/v:roundrect>.*?<!\[endif\]-->/su', $html);
        preg_match_all('#https?://[^\s"\'<>)]+#', $html, $urls);
        foreach ($urls[0] as $url) {
            $this->assertStringStartsWith('https://tracker.example.test', $url);
        }
        foreach (['<script', '<link', '@import', 'stylesheet', 'javascript:'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html, $forbidden);
        }
        $this->assertDoesNotMatchRegularExpression('/<table[^>]*margin/i', $html);
        $this->assertStringContainsString('<html lang="es"', $html);
        $this->assertStringContainsString('Recibes este correo porque estás en la lista de notificaciones', $html);
    }

    public function test_the_header_uses_the_baked_photo_with_a_solid_fallback(): void
    {
        $app = $this->quietApp('APP-05');
        $this->audit($app->id, 'updated', ['progress' => 1], ['progress' => 2]);

        $html = $this->html();

        $url = 'https://tracker.example.test/images/brand/email-header-segurex.jpg';
        $this->assertStringContainsString('background="'.$url.'"', $html);
        $this->assertMatchesRegularExpression('/<td class="em-head[^"]*"[^>]*bgcolor="#58595B"/', $html);
    }

    public function test_the_digest_view_is_covered_by_the_no_unescaped_output_rule(): void
    {
        $files = array_map('basename', glob(resource_path('views/emails/*.blade.php')));

        $this->assertContains('digest.blade.php', $files);
        foreach (glob(resource_path('views/emails/*.blade.php')) as $file) {
            $this->assertStringNotContainsString('{!!', file_get_contents($file), basename($file));
        }
    }
}
