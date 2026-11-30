<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\AppModule;
use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\Person;
use App\Models\TrackedApp;
use App\Support\Audit\AuditTimeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The kind (correction or novelty) and the responsible of a correction: the columns, adding with them, changing the
 * responsible, who may do it, what the page shows and how the history words it.
 */
class CorrectionAssigneeKindTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge(['code' => $code, 'name' => 'Gestor Cartera'], $attributes));
    }

    private function correction(TrackedApp $app, array $attributes = []): Correction
    {
        return Correction::factory()->for($app, 'app')->create($attributes + ['description' => 'Cambiar el logo']);
    }

    private function back(TrackedApp $app): string
    {
        return route('apps.show', $app).'#correcciones';
    }

    private function section(TrackedApp $app): string
    {
        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<section id="correcciones".*?<\/section>/s', $html, $match), 'Corrections section not found.');

        return $match[0];
    }

    private function lastEntry(Correction $correction): AuditEntry
    {
        return AuditEntry::query()
            ->where('auditable_type', $correction->getMorphClass())
            ->where('auditable_id', $correction->id)
            ->latest('id')->firstOrFail();
    }

    // --- the columns ----------------------------------------------------------------------------

    private function migration(): object
    {
        return require database_path('migrations/2026_11_11_000002_add_assignee_and_kind_to_app_corrections_table.php');
    }

    public function test_the_table_has_the_columns_and_a_new_row_is_an_unassigned_correction(): void
    {
        $this->assertTrue(Schema::hasColumns('app_corrections', ['assignee_name', 'kind']));
        $app = $this->makeApp();

        $correction = $this->correction($app)->fresh();

        $this->assertSame('correccion', $correction->kind);
        $this->assertNull($correction->assignee_name);
        $this->assertFalse($correction->isNovelty());
    }

    public function test_rows_that_existed_before_the_migration_become_unassigned_corrections(): void
    {
        $app = $this->makeApp();
        $this->correction($app);
        Schema::table('app_corrections', fn ($table) => $table->dropColumn(['kind', 'assignee_name']));
        $this->assertFalse(Schema::hasColumn('app_corrections', 'kind'));

        $this->migration()->up();

        $row = DB::table('app_corrections')->sole();
        $this->assertSame('correccion', $row->kind);
        $this->assertNull($row->assignee_name);
        $this->assertSame('Cambiar el logo', $row->description);
    }

    public function test_running_the_migration_again_changes_nothing_and_going_back_drops_both_columns(): void
    {
        $this->correction($this->makeApp(), ['kind' => 'novedad', 'assignee_name' => 'Jorge Cano']);

        $this->migration()->up();
        $this->assertSame('novedad', DB::table('app_corrections')->value('kind'));
        $this->assertSame('Jorge Cano', DB::table('app_corrections')->value('assignee_name'));

        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('app_corrections', 'kind'));
        $this->assertFalse(Schema::hasColumn('app_corrections', 'assignee_name'));
        $this->assertSame(1, DB::table('app_corrections')->count());
    }

    public function test_the_labels_of_the_kinds(): void
    {
        $this->assertSame('Corrección', Correction::kindLabel('correccion'));
        $this->assertSame('Novedad', Correction::kindLabel('novedad'));
        $this->assertSame('Corrección', Correction::kindLabel(null));
        $this->assertSame('otra', Correction::kindLabel('otra'));
    }

    // --- adding with a kind and a responsible ---------------------------------------------------

    public function test_a_correction_is_added_with_its_kind_responsible_and_module(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $this->post(route('apps.corrections.store', $app), [
            'description' => 'Agregar el reporte nuevo', 'kind' => 'novedad', 'assignee_name' => 'luis henao', 'module_id' => (string) $module->id,
        ])->assertRedirect($this->back($app))->assertSessionHas('status', 'Corrección agregada.');

        $correction = Correction::query()->sole();
        $this->assertSame('novedad', $correction->kind);
        $this->assertTrue($correction->isNovelty());
        $this->assertSame('Luis Henao', $correction->assignee_name, 'stored with the catalog spelling');
        $this->assertSame($module->id, $correction->module_id);
        $this->assertSame('novedad', $this->lastEntry($correction)->new_values['kind']);
        $this->assertSame('Luis Henao', $this->lastEntry($correction)->new_values['assignee']);
    }

    public function test_without_a_kind_or_a_responsible_it_is_an_unassigned_correction(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => 'Uno'])->assertSessionHasNoErrors();
        $this->post(route('apps.corrections.store', $app), ['description' => 'Dos', 'kind' => '', 'assignee_name' => ''])->assertSessionHasNoErrors();

        foreach (Correction::query()->get() as $correction) {
            $this->assertSame('correccion', $correction->kind);
            $this->assertNull($correction->assignee_name);
        }
        $this->assertSame(2, Correction::query()->count());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badKinds(): array
    {
        return ['unknown' => ['bug'], 'upper case' => ['NOVEDAD'], 'an array' => [['novedad']], 'a number' => [7]];
    }

    #[DataProvider('badKinds')]
    public function test_a_bad_kind_is_refused_and_stores_nothing(mixed $kind): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->from(route('apps.show', $app))
            ->post(route('apps.corrections.store', $app), ['description' => 'Uno', 'kind' => $kind])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('kind');

        $this->assertSame(0, Correction::query()->count());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badAssignees(): array
    {
        return [
            'not in the catalog' => ['Nadie Aqui'],
            'an array' => [['Jorge Cano']],
            'too long' => [str_repeat('a', Person::MAX_NAME + 1)],
            'a number' => [5],
        ];
    }

    #[DataProvider('badAssignees')]
    public function test_a_responsible_that_is_not_a_person_of_the_catalog_is_refused(mixed $assignee): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => 'Uno', 'assignee_name' => $assignee])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('assignee_name');

        $this->assertSame(0, Correction::query()->count());
    }

    public function test_the_kind_and_the_responsible_can_not_be_forged_through_other_fields(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => 'Uno', 'assigneeName' => 'Jorge Cano', 'assignee' => 'Jorge Cano', 'type' => 'novedad'])
            ->assertSessionHasNoErrors();

        $correction = Correction::query()->sole();
        $this->assertSame('correccion', $correction->kind);
        $this->assertNull($correction->assignee_name);
    }

    // --- changing the responsible ---------------------------------------------------------------

    public function test_the_responsible_is_set_changed_and_cleared_and_each_change_is_audited(): void
    {
        $user = $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $correction = $this->correction($app);
        $url = route('apps.corrections.assign', [$app, $correction->id]);

        $this->put($url, ['assignee_name' => 'Jorge Cano'])
            ->assertRedirect($this->back($app))->assertSessionHas('status', 'Responsable actualizado.');
        $this->assertSame('Jorge Cano', $correction->fresh()->assignee_name);
        $first = $this->lastEntry($correction);
        $this->assertSame('assigned', $first->event);
        $this->assertSame($user->id, $first->user_id);
        $this->assertSame($app->id, $first->app_id);
        $this->assertNull($first->old_values['assignee']);
        $this->assertSame('Jorge Cano', $first->new_values['assignee']);

        $this->put($url, ['assignee_name' => 'luis henao'])->assertSessionHas('status', 'Responsable actualizado.');
        $this->assertSame('Luis Henao', $correction->fresh()->assignee_name);
        $second = $this->lastEntry($correction);
        $this->assertSame('Jorge Cano', $second->old_values['assignee']);
        $this->assertSame('Luis Henao', $second->new_values['assignee']);

        $this->put($url, ['assignee_name' => ''])->assertSessionHas('status', 'Responsable quitado.');
        $this->assertNull($correction->fresh()->assignee_name);
        $this->assertSame('Luis Henao', $this->lastEntry($correction)->old_values['assignee']);
        $this->assertNull($this->lastEntry($correction)->new_values['assignee']);
    }

    public function test_choosing_the_same_responsible_again_changes_nothing_and_is_not_audited(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['assignee_name' => 'Jorge Cano']);
        $entries = AuditEntry::query()->count();

        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'JORGE CANO'])
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Esa corrección ya tenía ese responsable.');

        $this->assertSame($entries, AuditEntry::query()->count());
        $this->assertSame('Jorge Cano', $correction->fresh()->assignee_name);
    }

    public function test_clearing_an_unassigned_correction_changes_nothing(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);
        $entries = AuditEntry::query()->count();

        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => ''])
            ->assertSessionHas('status', 'Esa corrección ya tenía ese responsable.');

        $this->assertSame($entries, AuditEntry::query()->count());
    }

    public function test_a_name_outside_the_catalog_that_the_correction_already_has_is_kept_but_no_other_is_accepted(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['assignee_name' => 'Equipo Antiguo']);
        $url = route('apps.corrections.assign', [$app, $correction->id]);

        $this->put($url, ['assignee_name' => 'Equipo Antiguo'])->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Esa corrección ya tenía ese responsable.');
        $this->assertSame('Equipo Antiguo', $correction->fresh()->assignee_name);

        $this->from(route('apps.show', $app))->put($url, ['assignee_name' => 'Equipo Otro'])
            ->assertRedirect($this->back($app))->assertSessionHasErrors('assignee_name');
        $this->assertSame('Equipo Antiguo', $correction->fresh()->assignee_name);
    }

    #[DataProvider('badAssignees')]
    public function test_a_bad_responsible_is_refused_when_changing_it(mixed $assignee): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['assignee_name' => 'Jorge Cano']);

        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => $assignee])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('assignee_name');

        $this->assertSame('Jorge Cano', $correction->fresh()->assignee_name);
    }

    public function test_only_the_responsible_changes_not_the_text_the_kind_or_the_status(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['kind' => 'novedad', 'description' => 'Texto original']);

        $this->put(route('apps.corrections.assign', [$app, $correction->id]), [
            'assignee_name' => 'Jorge Cano', 'description' => 'Otro', 'kind' => 'correccion', 'status' => 'done', 'app_id' => $this->makeApp('APP-06')->id,
        ])->assertSessionHasNoErrors();

        $fresh = $correction->fresh();
        $this->assertSame('Jorge Cano', $fresh->assignee_name);
        $this->assertSame('Texto original', $fresh->description);
        $this->assertSame('novedad', $fresh->kind);
        $this->assertSame('pending', $fresh->getRawOriginal('status'));
        $this->assertSame($app->id, $fresh->app_id);
    }

    public function test_it_works_on_a_completed_correction_too(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->done()->create();

        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Jorge Cano'])->assertSessionHasNoErrors();

        $fresh = $correction->fresh();
        $this->assertSame('Jorge Cano', $fresh->assignee_name);
        $this->assertTrue($fresh->isDone());
        $this->assertSame('assigned', $this->lastEntry($correction)->event);
    }

    // --- who may --------------------------------------------------------------------------------

    public function test_admin_gerencia_and_the_owner_of_the_app_may_assign(): void
    {
        foreach ([UserRole::Admin, UserRole::Gerencia, UserRole::Owner] as $i => $role) {
            $user = $this->signInAs($role, 'segurex'.$i);
            $app = $this->makeApp('APP-1'.$i, $role === UserRole::Owner ? ['owner_user_id' => $user->id] : []);
            $correction = $this->correction($app);

            $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Jorge Cano'])
                ->assertRedirect($this->back($app));

            $this->assertSame('Jorge Cano', $correction->fresh()->assignee_name, $role->value);
        }
    }

    public function test_an_owner_may_not_assign_on_an_app_that_is_not_theirs(): void
    {
        $this->signInAs(UserRole::Owner);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Jorge Cano'])->assertForbidden();

        $this->assertNull($correction->fresh()->assignee_name);
    }

    public function test_a_reader_gets_403_whatever_the_id_and_a_guest_is_sent_to_sign_in(): void
    {
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Jorge Cano'])->assertRedirect();

        $this->signInAs(UserRole::Reader);
        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Jorge Cano'])->assertForbidden();
        $this->put(route('apps.corrections.assign', [$app, 9999]), ['assignee_name' => 'Jorge Cano'])->assertForbidden();

        $this->assertNull($correction->fresh()->assignee_name);
    }

    public function test_the_correction_of_another_app_or_a_missing_one_is_a_404(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $other = $this->correction($this->makeApp('APP-06'));

        $this->put(route('apps.corrections.assign', [$app, $other->id]), ['assignee_name' => 'Jorge Cano'])->assertNotFound();
        $this->put(route('apps.corrections.assign', [$app, 9999]), ['assignee_name' => 'Jorge Cano'])->assertNotFound();

        $this->assertNull($other->fresh()->assignee_name);
    }

    public function test_the_redirect_never_follows_the_referer(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->from('https://evil.example/')
            ->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Nadie Aqui'])
            ->assertRedirect($this->back($app));
    }

    public function test_the_route_is_throttled_like_the_other_app_writes(): void
    {
        $route = Route::getRoutes()->getByName('apps.corrections.assign');

        $this->assertSame('apps/{app}/correcciones/{correctionId}/responsable', $route->uri());
        $this->assertContains('PUT', $route->methods());
        $this->assertContains('throttle:app-writes', $route->gatherMiddleware());
    }

    // --- the page -------------------------------------------------------------------------------

    public function test_each_item_shows_its_kind_module_and_responsible(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        $module = AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);
        $this->correction($app, ['description' => 'Arreglar', 'assignee_name' => 'Jorge Cano', 'module_id' => $module->id]);
        $this->correction($app, ['description' => 'Agregar', 'kind' => 'novedad']);
        Correction::factory()->for($app, 'app')->done()->create(['description' => 'Hecha', 'kind' => 'novedad', 'assignee_name' => 'Luis Henao']);

        $section = $this->section($app);

        $this->assertStringContainsString('<span class="sr-only">Tipo: </span>Corrección</span>', $section);
        $this->assertSame(2, substr_count($section, '<span class="sr-only">Tipo: </span>Novedad</span>'));
        $this->assertStringContainsString('<span class="sr-only">Responsable: </span>Jorge Cano', $section);
        $this->assertStringContainsString('<span class="sr-only">Responsable: </span>Luis Henao', $section);
        $this->assertStringContainsString('<span class="t-who t-who--none">Sin asignar</span>', $section);
        $this->assertStringContainsString('<span class="sr-only">Módulo: </span>Ventas', $section);
    }

    public function test_a_reader_sees_the_labels_but_no_form(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        $this->correction($app, ['assignee_name' => 'Jorge Cano']);

        $section = $this->section($app);

        $this->assertStringContainsString('<span class="sr-only">Responsable: </span>Jorge Cano', $section);
        $this->assertStringNotContainsString('<form', $section);
        $this->assertStringNotContainsString('name="assignee_name"', $section);
        $this->assertStringNotContainsString('name="kind"', $section);
    }

    public function test_whoever_may_edit_gets_the_assign_form_on_pending_items_only(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $pending = $this->correction($app, ['assignee_name' => 'Luis Henao']);
        $done = Correction::factory()->for($app, 'app')->done()->create();

        $section = $this->section($app);

        $this->assertStringContainsString('<form method="POST" action="'.route('apps.corrections.assign', [$app, $pending->id]).'" class="t-pick">', $section);
        $this->assertStringContainsString('<label for="responsable-'.$pending->id.'" class="sr-only">Responsable de: ', $section);
        $this->assertStringContainsString('<select id="responsable-'.$pending->id.'" name="assignee_name" class="g-select">', $section);
        // A finished item shows its responsible, it no longer offers to change it.
        $this->assertStringNotContainsString(route('apps.corrections.assign', [$app, $done->id]), $section);
        $this->assertSame(1, substr_count($section, 'action="'.route('apps.corrections.assign', [$app, $pending->id]).'"'));
        // The current responsible is the selected option; the list is the catalog.
        $this->assertStringContainsString('<option value="Luis Henao" selected>Luis Henao</option>', $section);
        $this->assertStringContainsString('<option value="Jorge Cano" >Jorge Cano</option>', $section);
    }

    public function test_a_name_outside_the_catalog_stays_selectable_and_marked(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->correction($app, ['assignee_name' => 'Equipo Antiguo']);

        $section = $this->section($app);

        $this->assertStringContainsString('<option value="Equipo Antiguo" selected>Equipo Antiguo (actual, fuera de la lista)</option>', $section);
    }

    public function test_the_add_form_offers_the_kind_and_the_catalog(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        Person::query()->create(['name' => 'Ana Lopez']);

        $section = $this->section($app);

        $this->assertMatchesRegularExpression('/<input type="radio" name="kind" value="correccion" id="correccion-tipo-correccion" checked>\s*<span>Corrección<\/span>/', $section);
        $this->assertMatchesRegularExpression('/<input type="radio" name="kind" value="novedad" id="correccion-tipo-novedad"\s*>\s*<span>Novedad<\/span>/', $section);
        $this->assertStringContainsString('<select id="correccion-responsable" name="assignee_name" class="g-select"', $section);
        $this->assertMatchesRegularExpression('/<option value="">Sin responsable<\/option>\s*<option value="Ana Lopez" >Ana Lopez<\/option>\s*<option value="Jorge Cano" >/', $section);
    }

    public function test_a_failed_add_keeps_the_chosen_kind_and_responsible_and_shows_the_error(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => '', 'kind' => 'novedad', 'assignee_name' => 'Luis Henao']);
        $section = $this->section($app);

        $this->assertMatchesRegularExpression('/<input type="radio" name="kind" value="novedad" id="correccion-tipo-novedad" checked>/', $section);
        $this->assertStringContainsString('<option value="Luis Henao" selected>Luis Henao</option>', $section);
        // The refused add opens again by itself.
        $this->assertStringContainsString('<details id="agregar-correccion" class="t-add" open>', $section);
    }

    public function test_a_hostile_name_is_shown_escaped(): void
    {
        $this->signInAs(UserRole::Admin);
        $evil = '<script>alert(1)</script>';
        Person::query()->create(['name' => $evil]);
        $app = $this->makeApp();
        $this->correction($app, ['assignee_name' => $evil]);

        $section = $this->section($app);

        $this->assertStringNotContainsString($evil, $section);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $section);
    }

    public function test_the_count_in_the_title_is_pending_items_of_both_kinds(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->correction($app);
        $this->correction($app, ['kind' => 'novedad']);
        Correction::factory()->for($app, 'app')->done()->create();

        $this->assertStringContainsString('<span class="t-col__count">2</span><span class="sr-only"> pendientes</span>', $this->section($app));
    }

    // --- the history ----------------------------------------------------------------------------

    /**
     * @return array<string, array{title: string, excerpt: ?string, changes: list<array<string, mixed>>}>
     */
    private function events(TrackedApp $app): array
    {
        $events = [];
        foreach (AuditTimeline::forApp($app->fresh())['entries'] as $entry) {
            $events[$entry['title'].'|'.$entry['excerpt']] = $entry;
        }

        return $events;
    }

    public function test_the_history_words_a_novelty_and_shows_the_responsible(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $this->post(route('apps.corrections.store', $app), ['description' => 'Reporte nuevo', 'kind' => 'novedad', 'assignee_name' => 'Jorge Cano', 'module_id' => (string) $module->id]);
        $this->post(route('apps.corrections.store', $app), ['description' => 'Cambiar el logo']);
        $novelty = Correction::query()->where('description', 'Reporte nuevo')->sole();
        $this->post(route('apps.corrections.complete', [$app, $novelty->id]));
        $this->post(route('apps.corrections.reopen', [$app, $novelty->id]));
        $this->delete(route('apps.corrections.destroy', [$app, $novelty->id]));

        $events = $this->events($app);

        $this->assertArrayHasKey('Agregó una novedad|[Ventas] Reporte nuevo', $events);
        $this->assertArrayHasKey('Marcó una novedad como completada|[Ventas] Reporte nuevo', $events);
        $this->assertArrayHasKey('Reabrió una novedad|[Ventas] Reporte nuevo', $events);
        $this->assertArrayHasKey('Eliminó una novedad|[Ventas] Reporte nuevo', $events);
        $this->assertSame([['label' => 'Responsable', 'old' => null, 'new' => 'Jorge Cano']], $events['Agregó una novedad|[Ventas] Reporte nuevo']['changes']);
        // A correction without a responsible shows no responsible line and keeps its old wording.
        $this->assertArrayHasKey('Agregó una corrección|Cambiar el logo', $events);
        $this->assertSame([], $events['Agregó una corrección|Cambiar el logo']['changes']);
    }

    public function test_the_history_shows_a_change_of_responsible_with_both_names(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);
        $url = route('apps.corrections.assign', [$app, $correction->id]);

        $this->put($url, ['assignee_name' => 'Jorge Cano']);
        $this->put($url, ['assignee_name' => 'Luis Henao']);
        $this->put($url, ['assignee_name' => '']);

        $changes = [];
        foreach (AuditTimeline::forApp($app->fresh())['entries'] as $entry) {
            if ($entry['title'] === 'Cambió el responsable de una corrección') {
                $changes[] = $entry['changes'];
            }
        }

        $this->assertCount(3, $changes);
        $this->assertContains([['label' => 'Responsable', 'old' => 'Sin responsable', 'new' => 'Jorge Cano']], $changes);
        $this->assertContains([['label' => 'Responsable', 'old' => 'Jorge Cano', 'new' => 'Luis Henao']], $changes);
        $this->assertContains([['label' => 'Responsable', 'old' => 'Luis Henao', 'new' => 'Sin responsable']], $changes);
    }

    public function test_the_history_of_a_novelty_names_the_kind_when_the_responsible_changes(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $novelty = $this->correction($app, ['kind' => 'novedad']);

        $this->put(route('apps.corrections.assign', [$app, $novelty->id]), ['assignee_name' => 'Jorge Cano']);

        $this->assertArrayHasKey('Cambió el responsable de una novedad|Cambiar el logo', $this->events($app));
    }

    public function test_old_entries_without_a_kind_or_a_responsible_still_render_as_corrections(): void
    {
        $app = $this->makeApp();
        $correction = $this->correction($app, ['description' => 'Antigua']);
        $entry = $this->lastEntry($correction);

        // An entry written before the kind existed has neither key.
        $entry->new_values = ['correction_id' => $correction->id, 'status' => 'pending', 'description' => 'Antigua', 'module_id' => null, 'module' => null];
        $described = AuditTimeline::describe($entry, []);

        $this->assertSame('Agregó una corrección', $described['title']);
        $this->assertSame('Antigua', $described['excerpt']);
        $this->assertSame([], $described['changes']);
    }

    public function test_the_history_on_the_page_shows_the_responsible_line(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);
        $this->put(route('apps.corrections.assign', [$app, $correction->id]), ['assignee_name' => 'Jorge Cano']);

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertStringContainsString('Cambió el responsable de una corrección', $html);
        $this->assertStringContainsString('<li><strong>Responsable:</strong> Sin responsable → Jorge Cano</li>', $html);
    }
}
