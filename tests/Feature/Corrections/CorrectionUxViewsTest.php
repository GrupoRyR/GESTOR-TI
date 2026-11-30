<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\AppModule;
use App\Models\Company;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The detail page after the UX changes: the trash and its confirmation, the two dates, the folding cards and the
 * four-stage kanban. Markup only; the endpoints have their own tests.
 */
class CorrectionUxViewsTest extends TrackerTestCase
{
    private function makeApp(): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);
    }

    private function page(TrackedApp $app, array $query = []): string
    {
        return $this->get(route('apps.show', ['app' => $app] + $query))->assertOk()->getContent();
    }

    /** The one item (`<li class="t-correction ...">`) that holds this description. */
    private function item(string $html, string $description): string
    {
        foreach (preg_split('/(?=<li class="t-correction)/', $html) ?: [] as $chunk) {
            if (str_starts_with($chunk, '<li class="t-correction') && str_contains($chunk, $description)) {
                return (string) strstr($chunk, '</li>', true);
            }
        }
        $this->fail("Item '$description' not found.");
    }

    private function signInNamed(string $name, UserRole $role): User
    {
        $company = Company::query()->where('slug', 'segurex')->first() ?? Company::factory()->create(['slug' => 'segurex']);
        $user = User::factory()->for($company)->create(['role' => $role, 'name' => $name]);
        $this->signIn($user, $company);

        return $user;
    }

    // --- trash and the confirmation ------------------------------------------------------

    public function test_an_editor_gets_a_trash_button_that_names_the_item_and_no_more_menu(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);

        $item = $this->item($this->page($app), 'Cambiar el logo');

        $this->assertStringContainsString('<details class="t-confirm-wrap t-trash-wrap">', $item);
        $this->assertMatchesRegularExpression('/<summary class="g-btn t-trash[^"]*" title="Eliminar">\s*<svg class="t-icon"[^>]*aria-hidden="true"[^>]*>.*?<\/svg>\s*<span class="sr-only">Eliminar: Cambiar el logo<\/span>/s', $item);
        $this->assertStringNotContainsString('t-more', $item, 'the "Más" menu only exists for the picture actions');
        // The form is what the dialog (or the disclosure without JavaScript) submits: its attributes feed the dialog.
        $this->assertStringContainsString('action="'.route('apps.corrections.destroy', [$app, $correction->id]).'" class="t-confirm" data-keep-scroll', $item);
        $this->assertStringContainsString('data-confirm-title="¿Eliminar esta corrección?"', $item);
        $this->assertStringContainsString('data-confirm-quote="Cambiar el logo"', $item);
        $this->assertStringContainsString('data-confirm-label="Eliminar corrección"', $item);
        // The no-JavaScript fallback is the same two-step form.
        $this->assertStringContainsString('¿Eliminar «Cambiar el logo»? No se puede deshacer.', $item);
        $this->assertStringContainsString('data-cancel hidden>Conservar</button>', $item);
    }

    public function test_the_page_has_one_confirmation_dialog_for_an_editor_and_none_for_a_reader(): void
    {
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);

        $this->signInAs(UserRole::Admin);
        $html = $this->page($app);
        $this->assertSame(1, substr_count($html, 'data-confirm-dialog'));
        $this->assertSame(1, preg_match('/<dialog id="confirmar" class="t-dialog" aria-labelledby="confirmar-titulo" data-confirm-dialog>(.*?)<\/dialog>/s', $html, $dialog));
        $this->assertStringContainsString('<form method="dialog" class="t-dialog__body">', $dialog[1]);
        $this->assertStringContainsString('<button type="submit" value="cancel" class="g-btn" autofocus>Cancelar</button>', $dialog[1]);
        $this->assertStringContainsString('value="confirm" class="g-btn t-danger" data-confirm-button', $dialog[1]);
        $this->assertStringContainsString('<main id="contenido" data-detail', $html, 'detail.js loads where this attribute is');

        $this->signInAs(UserRole::Reader);
        $reader = $this->page($app);
        $this->assertStringNotContainsString('data-confirm-dialog', $reader);
        $this->assertStringNotContainsString('t-trash', $reader);
    }

    public function test_a_novelty_and_a_module_say_what_they_are_in_the_dialog_data(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Agregar ventas', 'kind' => Correction::KIND_NOVELTY]);
        AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $html = $this->page($app);

        $this->assertStringContainsString('data-confirm-title="¿Eliminar esta novedad?"', $this->item($html, 'Agregar ventas'));
        $this->assertStringContainsString('data-confirm-title="¿Eliminar este módulo?"', $html);
        $this->assertStringContainsString('data-confirm-text="Sus correcciones se conservan, ahora sin módulo."', $html);
        $this->assertStringContainsString('<span class="sr-only">Eliminar el módulo Ventas</span>', $html);
    }

    public function test_the_list_view_delete_form_carries_no_view_field(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);

        $this->assertStringNotContainsString('name="vista"', $this->item($this->page($app), 'Cambiar el logo'));
    }

    // --- dates ---------------------------------------------------------------------------

    public function test_the_assignee_gets_the_delivery_date_form_but_only_text_for_the_deployment_date(): void
    {
        $this->signInNamed('Luis Henao', UserRole::Reader);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->done()->create([
            'description' => 'Cambiar el logo', 'assignee_name' => 'Luis Henao', 'delivery_date' => '2026-11-28', 'deployed_date' => '2026-12-02',
        ]);

        $item = $this->item($this->page($app), 'Cambiar el logo');

        $this->assertStringContainsString('action="'.route('apps.corrections.dates', [$app, $correction->id]).'" class="t-date__form" data-keep-scroll', $item);
        $this->assertStringContainsString('<input type="date" name="delivery_date" value="2026-11-28"', $item);
        $this->assertStringNotContainsString('name="deployed_date"', $item);
        $this->assertStringContainsString('<span class="t-date__value">02/12/2026</span>', $item);
        // A reader has no other control on the item.
        $this->assertStringNotContainsString('apps.corrections.destroy', $item);
    }

    public function test_an_admin_gets_both_date_forms_on_a_deployed_item_and_only_the_delivery_on_a_pending_one(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha', 'delivery_date' => '2026-11-28', 'deployed_date' => '2026-12-02']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Pendiente']);

        $html = $this->page($app);
        $done = $this->item($html, 'Hecha');
        $pending = $this->item($html, 'Pendiente');

        $this->assertStringContainsString('<input type="date" name="delivery_date" value="2026-11-28"', $done);
        $this->assertStringContainsString('<input type="date" name="deployed_date" value="2026-12-02"', $done);
        $this->assertStringContainsString('<input type="date" name="delivery_date" value=""', $pending);
        $this->assertStringNotContainsString('name="deployed_date"', $pending);
        $this->assertStringContainsString('Aún no desplegada', $pending);
    }

    public function test_someone_who_is_not_the_assignee_sees_both_dates_as_text(): void
    {
        $this->signInNamed('Marta Díaz', UserRole::Reader);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo', 'assignee_name' => 'Luis Henao', 'delivery_date' => '2026-11-28']);

        $item = $this->item($this->page($app), 'Cambiar el logo');

        $this->assertStringNotContainsString('type="date"', $item);
        $this->assertStringContainsString('<span class="t-date__value">28/11/2026</span>', $item);
        $this->assertStringContainsString('<span class="t-date__value">Aún no desplegada</span>', $item);
    }

    public function test_the_overdue_pill_shows_for_a_past_delivery_date_that_is_not_deployed(): void
    {
        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Tarde', 'delivery_date' => '2026-11-19']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Hoy', 'delivery_date' => '2026-11-20']);
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha tarde', 'delivery_date' => '2026-11-01']);

        $html = $this->page($app);

        $this->assertStringContainsString('Entrega vencida', $this->item($html, 'Tarde'));
        $this->assertStringNotContainsString('Entrega vencida', $this->item($html, 'Hoy'));
        $this->assertStringNotContainsString('Entrega vencida', $this->item($html, 'Hecha tarde'));
    }

    public function test_a_refused_date_shows_under_that_item_only(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $first = Correction::factory()->for($app, 'app')->create(['description' => 'Primera']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Segunda']);

        $this->put(route('apps.corrections.dates', [$app, $first->id]), ['delivery_date' => 'mañana'])->assertRedirect();
        $html = $this->page($app);

        $this->assertStringContainsString('role="alert" class="t-error"', $this->item($html, 'Primera'));
        $this->assertStringContainsString('aria-invalid="true"', $this->item($html, 'Primera'));
        $this->assertStringNotContainsString('aria-invalid', $this->item($html, 'Segunda'));
    }

    public function test_each_item_has_an_anchor_and_the_ids_are_unique(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $one = Correction::factory()->for($app, 'app')->create();
        $two = Correction::factory()->for($app, 'app')->done()->create();

        $html = $this->page($app);

        $this->assertSame(1, substr_count($html, 'id="correccion-'.$one->id.'"'));
        $this->assertSame(1, substr_count($html, 'id="correccion-'.$two->id.'"'));
        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1], 'every id on the page is unique');
        $this->assertStringNotContainsString(' style=', $html);
    }

    // --- folding cards -------------------------------------------------------------------

    public function test_resumen_detalle_and_modulos_are_folded_by_default_with_a_line_of_preview(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'progress' => 62, 'priority_rank' => 3, 'description' => 'Algo']);
        AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);
        AppModule::factory()->for($app, 'app')->create(['name' => 'Compras']);

        $html = $this->page($app);

        foreach (['resumen', 'detalle', 'modulos'] as $id) {
            $this->assertSame(1, preg_match('/<details id="'.$id.'" class="g-card t-fold-card[^"]*">/', $html), "#$id is a closed details.");
        }
        $this->assertStringContainsString('<span class="t-fold-card__peek">62% · Prioridad #3</span>', $html);
        $this->assertStringContainsString('<span class="t-fold-card__peek">1 de 4 campos</span>', $html);
        $this->assertStringContainsString('<span class="t-fold-card__peek">Compras, Ventas</span>', $html);
        $this->assertStringContainsString('<h2 id="resumen-titulo" class="t-fold-card__title">', $html);
    }

    public function test_modulos_opens_by_itself_after_an_action_on_it_and_has_one_add_button(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $this->assertSame(1, substr_count($this->page($app), 'Añadir módulo</summary>'));
        $this->assertSame(1, preg_match('/<details id="modulos" class="g-card t-fold-card">/', $this->page($app)));

        $this->post(route('apps.modules.store', $app), ['name' => 'Compras'])->assertRedirect();
        $this->assertSame(1, preg_match('/<details id="modulos" class="g-card t-fold-card" open>/', $this->page($app)));
    }

    public function test_the_done_list_opens_by_itself_after_an_action_so_the_message_and_the_anchor_are_visible(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $done = Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha']);

        $this->assertStringContainsString('<details class="t-fold t-done">', $this->page($app));

        $this->put(route('apps.corrections.dates', [$app, $done->id]), ['deployed_date' => '2026-12-02'])->assertRedirect();
        $this->assertStringContainsString('<details class="t-fold t-done" open>', $this->page($app));
    }

    // --- kanban --------------------------------------------------------------------------

    public function test_the_default_view_is_the_list_and_an_unknown_view_too(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create();

        foreach ([[], ['vista' => 'otra'], ['vista' => ['tablero']]] as $query) {
            $html = $this->page($app, $query);
            $this->assertStringNotContainsString('data-view="board"', $html);
            $this->assertStringContainsString('<a href="'.route('apps.show', $app).'#correcciones" aria-current="page">Lista</a>', $html);
        }
    }

    public function test_the_board_has_four_columns_in_order_with_their_status_and_the_items_in_their_stage(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Uno', 'stage' => 'sin_empezar']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Dos', 'stage' => 'iniciada']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Tres', 'stage' => 'en_revision']);
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Cuatro']);

        $html = $this->page($app, ['vista' => 'tablero']);

        $this->assertStringContainsString('aria-current="page">Tablero</a>', $html);
        preg_match_all('/<section class="g-sheet t-col" data-column="([a-z_]+)"/', $html, $columns);
        $this->assertSame(['sin_empezar', 'iniciada', 'en_revision', 'desplegada'], $columns[1]);

        $parts = preg_split('/(?=<section class="g-sheet t-col")/', $html);
        $byStage = [];
        foreach ($parts as $part) {
            if (preg_match('/^<section class="g-sheet t-col" data-column="([a-z_]+)"/', $part, $m)) {
                $byStage[$m[1]] = $part;
            }
        }
        $this->assertStringContainsString('Uno', $byStage['sin_empezar']);
        $this->assertStringContainsString('Dos', $byStage['iniciada']);
        $this->assertStringContainsString('Tres', $byStage['en_revision']);
        $this->assertStringContainsString('Cuatro', $byStage['desplegada']);
        $this->assertStringNotContainsString('Cuatro', $byStage['en_revision']);
        // Only desplegada means "hecha"; the other three are "pendiente".
        $this->assertSame(3, substr_count($html, 'Estado: pendiente'));
        $this->assertSame(1, substr_count($html, 'Estado: hecha'));
    }

    public function test_an_editor_card_can_be_dragged_and_carries_one_move_form_per_other_stage(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Uno', 'stage' => 'iniciada']);

        $html = $this->page($app, ['vista' => 'tablero']);

        $this->assertMatchesRegularExpression('/<li class="t-kcard t-item" id="correccion-'.$correction->id.'"\s+data-move\s*>/', $html);
        $this->assertStringContainsString('data-drag-hint hidden', $html);
        $this->assertSame(3, substr_count($html, 'action="'.route('apps.corrections.stage', [$app, $correction->id]).'"'));
        foreach (['sin_empezar', 'en_revision', 'desplegada'] as $stage) {
            $this->assertStringContainsString('<input type="hidden" name="to" value="'.$stage.'">', $html);
            $this->assertStringContainsString('<input type="hidden" name="stage" value="'.$stage.'">', $html);
        }
        $this->assertStringNotContainsString('name="to" value="iniciada"', $html, 'no form to the stage it is already in');
        $this->assertSame(3, substr_count($html, '<input type="hidden" name="from" value="iniciada">'));
        $this->assertSame(4, substr_count($html, '<input type="hidden" name="vista" value="tablero">'), 'three move forms and the add form');
    }

    public function test_a_reader_sees_the_board_but_cannot_drag(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create(['description' => 'Uno']);

        $html = $this->page($app, ['vista' => 'tablero']);

        $this->assertStringContainsString('Uno', $html);
        $this->assertStringNotContainsString('data-move', $html);
        $this->assertStringNotContainsString('t-move-forms', $html);
        $this->assertStringNotContainsString('data-drag-hint', $html);
        $this->assertStringNotContainsString(route('apps.corrections.stage', [$app, 1]), $html);
    }

    public function test_the_board_keeps_the_card_facts_and_has_no_inline_styles_and_unique_ids(): void
    {
        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);
        Correction::factory()->for($app, 'app')->create([
            'description' => 'Cambiar el logo', 'assignee_name' => 'Luis Henao', 'module_id' => $module->id,
            'delivery_date' => '2026-11-19', 'kind' => Correction::KIND_NOVELTY,
        ]);

        $html = $this->page($app, ['vista' => 'tablero']);

        $this->assertStringContainsString('Novedad', $html);
        $this->assertStringContainsString('<span class="sr-only">Módulo: </span>Ventas', $html);
        $this->assertStringContainsString('<span class="sr-only">Responsable: </span>Luis Henao', $html);
        $this->assertStringContainsString('Entrega 19/11/2026', $html);
        $this->assertStringContainsString('Entrega vencida', $html);
        $this->assertStringContainsString('Ver en la lista<span class="sr-only">: Cambiar el logo</span>', $html);
        $this->assertStringNotContainsString(' style=', $html);
        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1]);
    }

    public function test_the_forms_of_the_add_form_and_the_delete_keep_the_board_view(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->for($app, 'app')->create();

        $html = $this->page($app, ['vista' => 'tablero']);

        $this->assertStringContainsString('action="'.route('apps.corrections.store', $app).'"', $html);
        $this->assertSame(1, preg_match('/<form method="POST" action="'.preg_quote(route('apps.corrections.store', $app), '/').'"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="vista" value="tablero">/', $html));
    }
}
