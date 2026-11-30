<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The corrections section of the detail page: what each role sees and the markup of its forms.
 */
class CorrectionSectionTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge(['code' => $code, 'name' => 'Gestor Cartera'], $attributes));
    }

    /** The corrections section of the page, the part the tests look at. */
    private function section(TrackedApp $app): string
    {
        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<section id="correcciones".*?<\/section>/s', $html, $match), 'Corrections section not found.');

        return $match[0];
    }

    private function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    }

    public function test_an_app_without_corrections_says_so_and_counts_zero(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $section = $this->section($app);

        $this->assertStringContainsString('No hay correcciones pendientes.', $section);
        $this->assertStringContainsString('<span class="t-col__count">0</span><span class="sr-only"> pendientes</span>', $section);
        $this->assertStringNotContainsString('Completadas', $section);
    }

    public function test_pending_corrections_are_listed_in_order_with_author_time_and_actions(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $ana = User::factory()->create(['name' => 'Ana Pérez']);
        $first = Correction::factory()->for($app, 'app')->create(['description' => 'Primera', 'created_by_user_id' => $ana->id]);
        $second = Correction::factory()->for($app, 'app')->create(['description' => 'Segunda']);
        DB::table('app_corrections')->where('id', $first->id)->update(['created_at' => '2026-11-04 08:30:00']);

        $section = $this->section($app);
        $text = $this->text($section);

        $this->assertLessThan(strpos($text, 'Segunda'), strpos($text, 'Primera'));
        $this->assertStringContainsString('<span class="t-col__count">2</span>', $section);
        $this->assertStringContainsString('Agregada por Ana Pérez', $text);
        $this->assertStringContainsString('Agregada por Sistema', $text);
        $this->assertStringContainsString('04/11/2026 08:30', $text);
        $this->assertSame(2, substr_count($section, 'Marcar completada<span class="sr-only">'));
        $this->assertStringContainsString('action="'.route('apps.corrections.complete', [$app, $first->id]).'"', $section);
        $this->assertStringContainsString('action="'.route('apps.corrections.destroy', [$app, $second->id]).'"', $section);
    }

    public function test_done_corrections_move_to_their_own_list_latest_first_with_who_and_when(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $luis = User::factory()->create(['name' => 'Luis Gómez']);
        $old = Correction::factory()->for($app, 'app')->done()->create(['description' => 'Vieja', 'completed_by_user_id' => $luis->id]);
        $new = Correction::factory()->for($app, 'app')->done()->create(['description' => 'Reciente', 'completed_by_user_id' => $luis->id]);
        Correction::factory()->for($app, 'app')->create(['description' => 'Sigue pendiente']);
        DB::table('app_corrections')->where('id', $old->id)->update(['completed_at' => '2026-11-04 09:00:00']);
        DB::table('app_corrections')->where('id', $new->id)->update(['completed_at' => '2026-11-05 21:15:00']);

        $section = $this->section($app);
        $text = $this->text($section);

        $this->assertStringContainsString('<span class="t-col__count">1</span><span class="sr-only"> pendientes</span>', $section);
        $this->assertLessThan(strpos($text, 'Completadas'), strpos($text, 'Sigue pendiente'));
        $this->assertLessThan(strpos($text, 'Vieja'), strpos($text, 'Reciente'));
        $this->assertSame(2, substr_count($section, '>Completada<'));
        $this->assertStringContainsString('por Luis Gómez', $text);
        $this->assertStringContainsString('05/11/2026 21:15', $text);
        $this->assertStringContainsString('04/11/2026 09:00', $text);
        $this->assertSame(2, substr_count($section, 'Reabrir<span class="sr-only">'));
        $this->assertSame(1, substr_count($section, 'Marcar completada<span class="sr-only">'));
    }

    public function test_a_correction_done_by_a_deleted_user_says_system(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha', 'completed_by_user_id' => null]);

        $this->assertStringContainsString('por Sistema', $this->text($this->section($app)));
    }

    public function test_who_may_edit_gets_the_add_form_and_the_buttons_with_csrf(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $pending = Correction::factory()->for($app, 'app')->create();
        $done = Correction::factory()->for($app, 'app')->done()->create();

        $section = $this->section($app);

        $this->assertStringContainsString('<details id="agregar-correccion" class="t-add">', $section);
        $this->assertStringContainsString('<form method="POST" action="'.route('apps.corrections.store', $app).'"', $section);
        $this->assertStringContainsString('<label for="correccion" class="g-label">¿Qué hay que hacer?</label>', $section);
        $this->assertMatchesRegularExpression('/<textarea id="correccion" name="description" rows="3" maxlength="1000" required/', $section);
        // One CSRF token per form: add, then the pending item's responsible form (nobody assigned, so inline), complete,
        // delete and the "+ Agregar imagen" form, then the done item's reopen and delete (a finished item has no
        // responsible form and no way to add a picture).
        $this->assertSame(7, substr_count($section, 'name="_token"'));
        $this->assertSame(2, substr_count($section, '<input type="hidden" name="_method" value="DELETE">'));
        $this->assertStringContainsString('action="'.route('apps.corrections.reopen', [$app, $done->id]).'"', $section);
        $this->assertStringContainsString('action="'.route('apps.corrections.complete', [$app, $pending->id]).'"', $section);
    }

    public function test_every_button_names_its_correction_for_screen_readers(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Agregar ventas']);

        $section = $this->section($app);

        $this->assertStringContainsString('Marcar completada<span class="sr-only">: Cambiar el logo</span>', $section);
        $this->assertStringContainsString('<span class="sr-only">Eliminar: Cambiar el logo</span>', $section);
        $this->assertStringContainsString('Reabrir<span class="sr-only">: Agregar ventas</span>', $section);
        $this->assertStringContainsString('<span class="sr-only">Eliminar: Agregar ventas</span>', $section);
    }

    public function test_a_long_correction_is_shortened_only_in_the_button_names(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $long = str_repeat('palabra ', 40);
        Correction::factory()->for($app, 'app')->create(['description' => trim($long)]);

        $section = $this->section($app);

        $this->assertStringContainsString('<p class="t-prose">'.trim($long).'</p>', $section);
        $this->assertStringNotContainsString(str_repeat('palabra ', 20), (string) preg_replace('/<p class="t-prose">.*?<\/p>/s', '', $section));
    }

    public function test_a_reader_sees_the_corrections_and_no_way_to_change_them(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Pendiente visible']);
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha visible']);

        $section = $this->section($app);

        $this->assertStringContainsString('Pendiente visible', $section);
        $this->assertStringContainsString('Hecha visible', $section);
        $this->assertStringNotContainsString('<form', $section);
        $this->assertStringNotContainsString('<button', $section);
        $this->assertStringNotContainsString('<textarea', $section);
    }

    public function test_an_owner_gets_the_controls_only_on_their_own_app(): void
    {
        $owner = $this->signInAs(UserRole::Owner);
        $mine = $this->makeApp('APP-01', ['owner_user_id' => $owner->id]);
        $other = $this->makeApp('APP-02');
        Correction::factory()->for($mine, 'app')->create();
        Correction::factory()->for($other, 'app')->create(['description' => 'Ajena visible']);

        $this->assertStringContainsString('<form', $this->section($mine));
        $other = $this->section($other);
        $this->assertStringContainsString('Ajena visible', $other);
        $this->assertStringNotContainsString('<form', $other);
    }

    public function test_the_section_uses_unique_ids_and_no_inline_styles(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->count(3)->for($app, 'app')->create();
        Correction::factory()->count(2)->for($app, 'app')->done()->create();

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1], 'Duplicate ids on the detail page.');
        $this->assertStringNotContainsString(' style=', $this->section($app));
    }

    public function test_the_old_text_is_gone_from_the_detail_block(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        DB::table('apps')->where('id', $app->id)->update(['pending_corrections' => 'Texto viejo de la columna']);

        $html = $this->get(route('apps.show', $app->fresh()))->assertOk()->getContent();

        $this->assertStringNotContainsString('Texto viejo de la columna', $html);
        $this->assertStringNotContainsString('Correcciones pendientes', $html);
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_corrections(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->get(route('apps.show', $app))->assertOk(); // warm-up: the acting user caches its company

        $fill = function (int $n) use ($app): void {
            foreach (range(1, $n) as $i) {
                Correction::factory()->for($app, 'app')->done()->create([
                    'created_by_user_id' => User::factory()->create()->id,
                    'completed_by_user_id' => User::factory()->create()->id,
                ]);
            }
        };

        $fill(2);
        $few = $this->queries($app);
        $fill(20);
        $many = $this->queries($app);

        $this->assertSame($few, $many, "Query count grew with the corrections ($few vs $many): N+1.");
    }

    private function queries(TrackedApp $app): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('apps.show', $app))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
