<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\Correction;
use App\Models\Person;
use App\Models\TrackedApp;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The corrections card of the detail page after the UX refresh (T22): a compact responsible, the add control first,
 * one primary button per item, a two-step delete and the result of an action shown inside the card.
 */
class CorrectionCardRedesignTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code, 'name' => 'Gestor Cartera']);
    }

    private function section(TrackedApp $app, bool $followRedirects = false): string
    {
        $request = $followRedirects ? $this->followingRedirects() : $this;
        $html = $request->get(route('apps.show', $app))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<section id="correcciones".*?<\/section>/s', $html, $match), 'Corrections section not found.');

        return $match[0];
    }

    /** The markup of one pending or done item (an `<li class="t-correction ...">`), found by its description. */
    private function item(string $section, string $description): string
    {
        $this->assertSame(1, preg_match('/<li class="t-correction[^"]*"[^>]*>(?:(?!<\/li>\s*(?:<li|<\/ol>)).)*'.preg_quote($description, '/').'.*?(?=<li class="t-correction|<\/ol>)/s', $section, $match), "Item '$description' not found.");

        return $match[0];
    }

    public function test_an_assigned_item_shows_a_chip_and_a_change_button_and_no_select_until_it_is_opened(): void
    {
        $this->signInAs(UserRole::Admin);
        Person::query()->create(['name' => 'Ana Ruiz']);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Con responsable', 'assignee_name' => 'Ana Ruiz']);

        $item = $this->item($this->section($app), 'Con responsable');

        // ONE disclosure: its summary is the chip (initials + name) plus the word "Cambiar".
        $this->assertSame(1, preg_match('/<details class="t-who-edit">\s*<summary class="t-who-sum[^"]*">(.*?)<\/summary>(.*?)<\/details>/s', $item, $match));
        $this->assertStringContainsString('<span class="t-av" aria-hidden="true">AR</span>', $match[1]);
        $this->assertStringContainsString('<span class="sr-only">Responsable: </span>Ana Ruiz', $match[1]);
        $this->assertStringContainsString('Cambiar<span class="sr-only"> responsable de «Con responsable»</span>', $match[1]);
        // The picker lives inside the disclosure only.
        $this->assertStringContainsString('<form method="POST" action="'.route('apps.corrections.assign', [$app, Correction::query()->firstOrFail()->id]).'"', $match[2]);
        $this->assertStringContainsString('<select', $match[2]);
        $this->assertSame(1, substr_count($item, '<select'));
        $this->assertStringContainsString('>Guardar<', $match[2]);
    }

    public function test_an_unassigned_item_gets_the_compact_picker_inline_without_a_chip(): void
    {
        $this->signInAs(UserRole::Admin);
        Person::query()->create(['name' => 'Ana Ruiz']);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Sin dueño', 'assignee_name' => null]);

        $item = $this->item($this->section($app), 'Sin dueño');

        $this->assertStringNotContainsString('t-who-edit', $item);
        $this->assertStringNotContainsString('t-av', $item);
        $this->assertStringContainsString('<option value="" selected>Asignar a…</option>', $item);
        $this->assertStringContainsString('>Asignar<span class="sr-only">: Sin dueño</span>', $item);
        $this->assertStringContainsString('<option value="Ana Ruiz"', $item);
        $this->assertSame(1, substr_count($item, '<select'));
    }

    public function test_a_done_item_shows_the_chip_only_and_a_reader_never_gets_a_picker(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha', 'assignee_name' => 'Luis Gómez']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Abierta', 'assignee_name' => null]);

        $section = $this->section($app);
        $done = $this->item($section, 'Hecha');

        $this->assertStringContainsString('Luis Gómez', $done);
        $this->assertStringContainsString('<span class="t-av" aria-hidden="true">LG</span>', $done);
        $this->assertStringNotContainsString('<select', $done);
        $this->assertStringNotContainsString('apps.corrections.assign', $done);
        $this->assertStringContainsString('>Reabrir<', $done);

        $this->signInAs(UserRole::Reader);
        $reader = $this->section($app);
        $this->assertStringContainsString('Luis Gómez', $reader);
        $this->assertStringContainsString('Sin asignar', $reader);
        $this->assertStringNotContainsString('<select', $reader);
        $this->assertStringNotContainsString('<form', $reader);
        $this->assertStringNotContainsString('<button', $reader);
    }

    public function test_the_add_control_comes_first_and_is_folded_unless_it_has_errors(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Pendiente uno']);

        $section = $this->section($app);

        $this->assertMatchesRegularExpression('/<details id="agregar-correccion" class="t-add">\s*<summary class="g-btn g-btn--primary[^"]*">/', $section);
        $this->assertLessThan(strpos($section, 'Pendientes'), strpos($section, 'id="agregar-correccion"'));
        $this->assertLessThan(strpos($section, 'Pendiente uno'), strpos($section, 'id="agregar-correccion"'));
        $this->assertStringContainsString('Agregar corrección o novedad', $section);
        // Tipo as two radio pills, the correction chosen by default.
        $this->assertMatchesRegularExpression('/<input type="radio" name="kind" value="correccion" id="correccion-tipo-correccion" checked>/', $section);
        $this->assertMatchesRegularExpression('/<input type="radio" name="kind" value="novedad" id="correccion-tipo-novedad"\s*>/', $section);
        $this->assertStringContainsString('for="correccion-responsable"', $section);

        // A refused add opens it again, with the error inside.
        // No assertSessionHasErrors() here: it consumes the flashed errors the page must show.
        $this->post(route('apps.corrections.store', $app), ['description' => '', 'kind' => 'correccion'])->assertRedirect();
        $again = $this->section($app);
        $this->assertMatchesRegularExpression('/<details id="agregar-correccion" class="t-add" open>/', $again);
        $this->assertStringContainsString('role="alert"', $again);
    }

    public function test_completed_items_are_folded_with_their_count(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->count(2)->for($app, 'app')->done()->create();

        $section = $this->section($app);

        $this->assertMatchesRegularExpression('/<details class="t-fold t-done">\s*<summary class="g-btn[^"]*">Completadas <span class="t-col__count">2<\/span><\/summary>/', $section);
        $this->assertStringNotContainsString('<details class="t-fold t-done" open>', $section);
    }

    public function test_an_item_has_one_primary_button_and_the_delete_needs_a_second_step(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Quitar el logo', 'kind' => Correction::KIND_CORRECTION]);
        $novelty = Correction::factory()->for($app, 'app')->create(['description' => 'Agregar ventas', 'kind' => Correction::KIND_NOVELTY]);

        $section = $this->section($app);
        $item = $this->item($section, 'Quitar el logo');

        // The one visible primary button is "Marcar completada"; the "Subir imagen" of the folded "+ Agregar imagen" control
        // is a primary button too, but it only shows when that disclosure is opened.
        $this->assertSame(1, substr_count((string) preg_replace('/<details class="t-img-add">.*?<\/details>/s', '', $item), 'g-btn g-btn--primary'));
        $this->assertStringContainsString('Marcar completada<span class="sr-only">: Quitar el logo</span>', $item);
        // An item without a picture has no "Más" menu: the trash is a button of its own, with the item's name for screen readers.
        $this->assertStringNotContainsString('t-more', $item);
        $this->assertStringContainsString('<span class="sr-only">Eliminar: Quitar el logo</span>', $item);
        $this->assertStringContainsString('data-confirm-title="¿Eliminar esta corrección?"', $item);
        // The delete form is only inside the confirmation, after the question that names the item.
        $this->assertSame(1, substr_count($item, 'action="'.route('apps.corrections.destroy', [$app, $correction->id]).'"'));
        $this->assertLessThan(
            strpos($item, 'action="'.route('apps.corrections.destroy', [$app, $correction->id]).'"'),
            strpos($item, 'Eliminar: Quitar el logo'),
        );
        $this->assertStringContainsString('¿Eliminar «Quitar el logo»? No se puede deshacer.', $item);
        $this->assertStringContainsString('>Eliminar corrección<', $item);
        $this->assertStringContainsString('data-cancel hidden>Conservar<', $item);
        // A novelty says so in its own button.
        $this->assertStringContainsString('>Eliminar novedad<', $this->item($section, 'Agregar ventas'));
        $this->assertNotNull($novelty->id);
    }

    public function test_the_kind_pills_differ_for_a_novelty(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Arreglo', 'kind' => Correction::KIND_CORRECTION]);
        Correction::factory()->for($app, 'app')->create(['description' => 'Cosa nueva', 'kind' => Correction::KIND_NOVELTY]);

        $section = $this->section($app);

        $this->assertStringContainsString('<span class="g-pill t-kind-tag"><span class="sr-only">Tipo: </span>Corrección</span>', $this->item($section, 'Arreglo'));
        $this->assertStringContainsString('<span class="g-pill t-kind-tag t-kind-tag--new"><span class="sr-only">Tipo: </span>Novedad</span>', $this->item($section, 'Cosa nueva'));
    }

    public function test_the_result_of_an_action_shows_inside_the_card_and_not_at_the_top(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cerrar']);

        $this->from(route('apps.show', $app))->post(route('apps.corrections.complete', [$app, $correction->id]));
        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'Corrección marcada como completada.'));
        preg_match('/<section id="correcciones".*?<\/section>/s', $html, $card);
        $this->assertStringContainsString('<div class="t-flash" role="status">', $card[0]);
        $this->assertStringContainsString('Corrección marcada como completada.', $card[0]);
        // Completing is reversible: the flash carries a "Deshacer" that reopens it.
        $this->assertStringContainsString('action="'.route('apps.corrections.reopen', [$app, $correction->id]).'"', $card[0]);
        $this->assertStringContainsString('>Deshacer<', $card[0]);
        $this->assertStringNotContainsString('<p role="status" class="g-banner', $html);
    }

    public function test_deleting_says_so_inside_the_card_and_offers_no_undo(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create();

        $this->delete(route('apps.corrections.destroy', [$app, $correction->id]));
        $section = $this->section($app);

        $this->assertStringContainsString('Corrección eliminada.', $section);
        $this->assertStringNotContainsString('Deshacer', $section);
    }

    public function test_changing_the_responsible_offers_an_undo_that_puts_the_previous_one_back(): void
    {
        $this->signInAs(UserRole::Admin);
        Person::query()->create(['name' => 'Ana Ruiz']);
        Person::query()->create(['name' => 'Beto Díaz']);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['assignee_name' => 'Ana Ruiz']);

        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Beto Díaz']);
        $section = $this->section($app);

        $this->assertStringContainsString('Responsable actualizado.', $section);
        $this->assertMatchesRegularExpression('/<div class="t-flash" role="status">.*?<form method="POST" action="'.preg_quote(route('apps.corrections.assign', [$app, $correction->id]), '/').'"[^>]*>.*?name="_method" value="PUT".*?name="assignee_name" value="Ana Ruiz".*?>Deshacer<\/button>/s', $section);

        // The undo is the same endpoint with the previous name: it works.
        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Ana Ruiz'])->assertRedirect();
        $this->assertSame('Ana Ruiz', $correction->fresh()->assignee_name);
    }

    public function test_an_undo_is_not_offered_when_nothing_changed_or_the_previous_name_is_outside_the_catalog(): void
    {
        $this->signInAs(UserRole::Admin);
        Person::query()->create(['name' => 'Ana Ruiz']);
        $app = $this->makeApp();
        $same = Correction::factory()->for($app, 'app')->create(['assignee_name' => 'Ana Ruiz']);
        $legacy = Correction::factory()->for($app, 'app')->create(['assignee_name' => 'Nombre Antiguo']);

        $this->put(route('apps.corrections.assign', [$app, $same->id]), ['assignee_name' => 'Ana Ruiz']);
        $section = $this->section($app);
        $this->assertStringContainsString('Esa corrección ya tenía ese responsable.', $section);
        $this->assertStringNotContainsString('Deshacer', $section);

        $this->put(route('apps.corrections.assign', [$app, $legacy->id]), ['assignee_name' => 'Ana Ruiz']);
        $section = $this->section($app);
        $this->assertStringContainsString('Responsable actualizado.', $section);
        $this->assertStringNotContainsString('Deshacer', $section);
    }

    public function test_the_undo_flash_cannot_be_forged_from_the_request(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create();

        $html = $this->get(route('apps.show', $app).'?status_undo[action]=reopen&status_in=correcciones&status=Hola')->assertOk()->getContent();

        $this->assertStringNotContainsString('Deshacer', $html);
        $this->assertStringNotContainsString('Hola', $html);
    }

    public function test_the_undo_is_not_rendered_for_a_reader(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create();
        $this->post(route('apps.corrections.complete', [$app, $correction->id]));

        $this->signInAs(UserRole::Reader);
        $this->withSession(['status' => 'Corrección marcada como completada.', 'status_in' => 'correcciones', 'status_undo' => ['action' => 'reopen', 'id' => $correction->id]]);
        $section = $this->section($app);

        $this->assertStringContainsString('Corrección marcada como completada.', $section);
        $this->assertStringNotContainsString('Deshacer', $section);
    }

    public function test_a_message_with_no_card_stays_at_the_top_of_the_page(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => 'Un comentario']);
        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<p role="status" class="g-banner[^"]*">/', $html);
    }

    public function test_the_secondary_controls_have_their_own_touch_and_mouse_sizes(): void
    {
        $css = file_get_contents(resource_path('css/tracker.css'));

        $this->assertStringContainsString('@media (pointer: fine)', $css);
        $this->assertStringContainsString('@media (pointer: coarse)', $css);
        $this->assertMatchesRegularExpression('/\.t-pick \.g-select[^{]*\{[^}]*width: auto/s', $css);
    }
}
