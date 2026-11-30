<?php

namespace Tests\Feature\Tracker;

use App\Actions\SetAppPriority;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Follow-up hardening of the create/edit forms (review of T5c).
 */
class TrackerSaveHardeningTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge(['code' => $code, 'name' => 'Gestor Cartera'], $attributes));
    }

    private function versionIn(string $html): string
    {
        $this->assertSame(1, preg_match('/name="version" value="([^"]*)"/', $html, $m), 'hidden version field');

        return $m[1];
    }

    /** Somebody else saves: the stored row changes and its updated_at moves on. */
    private function saveAsSomeoneElse(TrackedApp $app, string $name): void
    {
        DB::table('apps')->where('id', $app->id)->update(['name' => $name, 'updated_at' => now()->addMinutes(5)]);
    }

    private function uniqueViolation(string $column): UniqueConstraintViolationException
    {
        return new UniqueConstraintViolationException(
            'sqlite',
            'update "apps" set "priority_rank" = ?',
            [],
            new PDOException('UNIQUE constraint failed: apps.'.$column),
        );
    }

    // --- F1: the lost-update token survives a failed save --------------------------------

    public function test_the_form_keeps_the_loaded_version_after_a_validation_error_so_a_resubmit_is_still_stale(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $loaded = $this->versionIn($this->get(route('apps.edit', $app))->getContent());
        $mine = TrackerSaveTest::updatePayload($app, ['name' => 'Texto de A', 'progress' => '500']);
        $this->assertSame($loaded, $mine['version']);

        $this->saveAsSomeoneElse($app, 'Cambio de B');

        // A submits something invalid; the redirected form must still carry A's token.
        $this->put(route('apps.update', $app), $mine)->assertRedirect(route('apps.edit', $app));
        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $this->assertSame($loaded, $this->versionIn($html), 'the token must come from old input, not the database');
        $this->assertStringContainsString('value="Texto de A"', $html);

        // A fixes the progress and resubmits exactly what the form holds: still stale.
        $fixed = array_merge($mine, ['progress' => '50', 'version' => $this->versionIn($html)]);
        $this->put(route('apps.update', $app), $fixed)->assertRedirect(route('apps.edit', $app));

        $this->assertSame('Cambio de B', $app->fresh()->name, "B's change survives");
    }

    public function test_resubmitting_the_form_shown_after_a_stale_error_is_rejected_again(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $mine = TrackerSaveTest::updatePayload($app, ['name' => 'Texto de A']);
        $this->saveAsSomeoneElse($app, 'Cambio de B');

        $this->put(route('apps.update', $app), $mine)->assertRedirect(route('apps.edit', $app));
        $html = $this->get(route('apps.edit', $app))->getContent();
        $this->assertStringContainsString('cambió mientras la editabas', $html);

        $this->put(route('apps.update', $app), array_merge($mine, ['version' => $this->versionIn($html)]))
            ->assertRedirect(route('apps.edit', $app));

        $this->assertSame('Cambio de B', $app->fresh()->name);
    }

    public function test_the_stale_error_offers_a_link_that_loads_the_current_version(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $mine = TrackerSaveTest::updatePayload($app, ['name' => 'Texto de A']);
        $this->saveAsSomeoneElse($app, 'Cambio de B');
        $this->put(route('apps.update', $app), $mine);

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<a href="'.preg_quote(route('apps.edit', $app), '/').'"[^>]*>\s*Cargar la versión actual/', $html);
        $this->assertStringNotContainsString('Cargar la versión actual', $this->versionlessGet($app), 'only shown after the stale error');

        // Old input is flashed for one request only: following the link shows the stored data and token.
        $fresh = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $this->assertStringContainsString('value="Cambio de B"', $fresh);
        $this->assertStringNotContainsString('Texto de A', $fresh);
        $this->assertSame((string) $app->fresh()->updated_at->getTimestamp(), $this->versionIn($fresh));

        $this->put(route('apps.update', $app), array_merge($mine, ['name' => 'Rehecho', 'version' => $this->versionIn($fresh)]))
            ->assertRedirect(route('apps.show', $app));
        $this->assertSame('Rehecho', $app->fresh()->name);
    }

    private function versionlessGet(TrackedApp $app): string
    {
        return $this->get(route('apps.edit', $app))->getContent();
    }

    // --- F2: legacy enum values ---------------------------------------------------------------

    private function legacyApp(): TrackedApp
    {
        DB::table('apps')->insert([
            'code' => 'OLD-1', 'name' => 'Vieja', 'origin' => 'externo', 'status' => 'archivada', 'company_scope' => 'otra',
            'priority_tier' => 'urgente', 'progress' => 10, 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);

        return TrackedApp::query()->where('code', 'OLD-1')->firstOrFail();
    }

    /** @return array<string, mixed> what the rendered form would submit for the legacy row */
    private function legacyPayload(array $overrides = []): array
    {
        $row = DB::table('apps')->where('code', 'OLD-1')->first();

        return array_merge([
            'name' => $row->name, 'company_scope' => $row->company_scope, 'origin' => $row->origin, 'status' => $row->status,
            'progress' => (string) $row->progress, 'possible_duplicate' => '0', 'priority_rank' => '',
            'priority_tier' => $row->priority_tier, 'version' => (string) strtotime($row->updated_at),
        ], $overrides);
    }

    public function test_the_form_offers_the_legacy_value_as_the_selected_option(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->legacyApp();

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        foreach (['status' => 'archivada', 'origin' => 'externo', 'company_scope' => 'otra', 'priority_tier' => 'urgente'] as $field => $raw) {
            $this->assertMatchesRegularExpression(
                '/<option value="'.$raw.'"\s+selected[^>]*>\s*Valor actual: «'.$raw.'» \(no válido\)/',
                $html,
                $field,
            );
            // Exactly one option is selected in that control.
            preg_match('/<select id="campo-'.$field.'".*?<\/select>/s', $html, $select);
            $this->assertSame(1, substr_count($select[0], ' selected'), $field);
        }
    }

    public function test_the_legacy_option_is_escaped(): void
    {
        $this->signInAs(UserRole::Gerencia);
        DB::table('apps')->insert([
            'code' => 'OLD-2', 'name' => 'Rara', 'origin' => 'ti', 'status' => '<b>x</b>"', 'progress' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $html = $this->get(route('apps.edit', 'OLD-2'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString('Valor actual: «&lt;b&gt;x&lt;/b&gt;&quot;» (no válido)', $html);
    }

    public function test_an_unrelated_edit_leaves_every_legacy_value_untouched(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->legacyApp();

        $this->put(route('apps.update', $app), $this->legacyPayload(['name' => 'Solo el nombre']))
            ->assertRedirect(route('apps.show', $app));

        $row = DB::table('apps')->where('code', 'OLD-1')->first();
        $this->assertSame('Solo el nombre', $row->name);
        $this->assertSame(['externo', 'archivada', 'otra', 'urgente'], [$row->origin, $row->status, $row->company_scope, $row->priority_tier]);
    }

    /** @return array<string, array{string}> */
    public static function legacyFields(): array
    {
        return ['status' => ['status'], 'origin' => ['origin'], 'company_scope' => ['company_scope'], 'priority_tier' => ['priority_tier']];
    }

    #[DataProvider('legacyFields')]
    public function test_changing_a_legacy_value_to_another_invalid_one_is_still_rejected(string $field): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->legacyApp();

        $this->put(route('apps.update', $app), $this->legacyPayload([$field => 'otro-invalido', 'name' => 'No']))
            ->assertRedirect(route('apps.edit', $app))
            ->assertSessionHasErrors($field);

        $this->assertSame('Vieja', DB::table('apps')->where('code', 'OLD-1')->value('name'));
    }

    public function test_a_legacy_value_can_be_replaced_by_a_valid_one(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->legacyApp();

        $this->put(route('apps.update', $app), $this->legacyPayload(['status' => 'produccion', 'origin' => 'claude', 'company_scope' => 'sgx', 'priority_tier' => 'corto']))
            ->assertRedirect(route('apps.show', $app));

        $row = DB::table('apps')->where('code', 'OLD-1')->first();
        $this->assertSame(['claude', 'produccion', 'sgx', 'corto'], [$row->origin, $row->status, $row->company_scope, $row->priority_tier]);
    }

    public function test_changing_the_rank_while_the_tier_is_legacy_asks_for_a_valid_tier(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->legacyApp();

        $this->put(route('apps.update', $app), $this->legacyPayload(['priority_rank' => '3', 'name' => 'No']))
            ->assertRedirect(route('apps.edit', $app))
            ->assertSessionHasErrors('priority_tier');

        $row = DB::table('apps')->where('code', 'OLD-1')->first();
        $this->assertNull($row->priority_rank);
        $this->assertSame('urgente', $row->priority_tier, 'the stored tier is not wiped');
        $this->assertSame('Vieja', $row->name);
    }

    public function test_a_legacy_value_is_not_accepted_on_create_or_for_another_app(): void
    {
        $this->signInAs(UserRole::Admin);
        $this->legacyApp();
        $other = $this->makeApp('APP-06');

        $this->post(route('apps.store'), TrackerSaveTest::payload(['status' => 'archivada']))->assertSessionHasErrors('status');
        $this->put(route('apps.update', $other), TrackerSaveTest::updatePayload($other, ['status' => 'archivada']))->assertSessionHasErrors('status');
    }

    // --- F3: unique violations are form errors, not 500s ----------------------------------------

    public function test_a_duplicate_code_created_between_validation_and_insert_is_an_inline_error(): void
    {
        $this->signInAs(UserRole::Admin);
        // The rival row appears after validation passed, right before this INSERT.
        TrackedApp::creating(function () {
            DB::table('apps')->insert([
                'code' => 'APP-90', 'name' => 'Ganadora de la carrera', 'origin' => 'ti', 'status' => 'pendiente',
                'progress' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->post(route('apps.store'), TrackerSaveTest::payload())->assertRedirect(route('apps.create'));

        $html = $this->get(route('apps.create'))->assertOk()->getContent();
        $this->assertStringContainsString('Ya existe una aplicación con ese código.', $html);
        $this->assertStringContainsString('value="Nueva app"', $html);
        $this->assertDatabaseCount('apps', 0);
    }

    public function test_a_rank_unique_violation_on_update_is_an_inline_error_and_saves_nothing(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $this->mock(SetAppPriority::class, fn (MockInterface $m) => $m->shouldReceive('handle')->andThrow($this->uniqueViolation('priority_rank')));

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'No debe guardarse', 'priority_rank' => '2']))
            ->assertRedirect(route('apps.edit', $app));

        $this->assertSame('Gestor Cartera', $app->fresh()->name);
        $html = $this->get(route('apps.edit', $app))->getContent();
        $this->assertMatchesRegularExpression('/id="campo-priority_rank"[^>]*aria-invalid="true"/', $html);
        $this->assertStringContainsString('Inténtalo de nuevo', $html);
    }

    public function test_a_rank_unique_violation_on_create_is_an_inline_error_and_stores_nothing(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $this->mock(SetAppPriority::class, fn (MockInterface $m) => $m->shouldReceive('handle')->andThrow($this->uniqueViolation('priority_rank')));

        $this->post(route('apps.store'), TrackerSaveTest::payload(['priority_rank' => '2']))->assertRedirect(route('apps.create'));

        $this->assertDatabaseCount('apps', 0);
        $this->get(route('apps.create'))->assertOk()->assertSee('Inténtalo de nuevo');
    }

    // --- F4: areas limit -------------------------------------------------------------------------------

    public function test_exactly_ten_areas_of_sixty_characters_are_accepted(): void
    {
        $this->signInAs(UserRole::Admin);
        $areas = array_map(fn ($i) => str_repeat((string) $i, 60), range(0, 9));

        $this->post(route('apps.store'), TrackerSaveTest::payload(['areas' => implode(', ', $areas)]))->assertRedirect();

        $this->assertSame($areas, TrackedApp::query()->where('code', 'APP-90')->sole()->areas);
    }

    public function test_an_eleventh_area_or_a_61_character_area_is_rejected(): void
    {
        $this->signInAs(UserRole::Admin);
        $ten = array_map(fn ($i) => str_repeat((string) $i, 60), range(0, 9));

        $this->post(route('apps.store'), TrackerSaveTest::payload(['areas' => implode(', ', [...$ten, 'once'])]))->assertSessionHasErrors('areas');
        $this->post(route('apps.store'), TrackerSaveTest::payload(['areas' => str_repeat('x', 61)]))->assertSessionHasErrors('areas');
        $this->assertDatabaseCount('apps', 0);
    }

    public function test_the_areas_control_allows_the_documented_maximum(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->assertMatchesRegularExpression('/id="campo-areas"[^>]*maxlength="800"/', $this->get(route('apps.create'))->getContent());
    }

    // --- F5: ASCII-only codes --------------------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function nonAsciiCodes(): array
    {
        return ['sharp s' => ['ßß-1'], 'long s' => ['ſſ-2'], 'full width' => ['ＡＰＰ-1'], 'accented' => ['ÁPP-1'], 'trailing newline mid' => ["AP\nP-1"]];
    }

    #[DataProvider('nonAsciiCodes')]
    public function test_codes_must_be_ascii_before_they_are_uppercased(string $code): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), TrackerSaveTest::payload(['code' => $code]))
            ->assertRedirect(route('apps.create'))
            ->assertSessionHasErrors('code');
        $this->assertDatabaseCount('apps', 0);
    }

    // --- P2: null updated_at ------------------------------------------------------------------------------------

    public function test_an_app_with_a_null_updated_at_can_be_edited(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        DB::table('apps')->where('id', $app->id)->update(['updated_at' => null]);

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $this->assertSame('0', $this->versionIn($html));

        $payload = TrackerSaveTest::updatePayload($app, ['name' => 'Editable']);
        $this->put(route('apps.update', $app), $payload)->assertRedirect(route('apps.show', $app));

        $this->assertSame('Editable', $app->fresh()->name);
    }

    // --- P4: absent is not cleared ----------------------------------------------------------------------------------

    public function test_omitting_priority_fields_keeps_the_stored_priority(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $app->forceFill(['priority_rank' => 4, 'priority_tier' => PriorityTier::Corto])->save();
        $body = TrackerSaveTest::updatePayload($app, ['name' => 'Sin campos de prioridad']);

        $this->put(route('apps.update', $app), $body)->assertRedirect(route('apps.show', $app));

        $fresh = $app->fresh();
        $this->assertSame('Sin campos de prioridad', $fresh->name);
        $this->assertSame(4, $fresh->priority_rank);
        $this->assertSame(PriorityTier::Corto, $fresh->priority_tier);
    }

    public function test_omitting_only_the_tier_or_only_the_rank_keeps_the_other_one(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $app->forceFill(['priority_rank' => 4, 'priority_tier' => PriorityTier::Corto])->save();

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['priority_rank' => '6']))->assertRedirect();
        $this->assertSame([6, PriorityTier::Corto], [$app->fresh()->priority_rank, $app->fresh()->priority_tier]);

        DB::table('apps')->where('id', $app->id)->update(['updated_at' => now()->addMinute()]);
        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['priority_tier' => 'mediano']))->assertRedirect();
        $this->assertSame([6, PriorityTier::Mediano], [$app->fresh()->priority_rank, $app->fresh()->priority_tier]);
    }

    public function test_omitting_the_owner_keeps_it_but_an_empty_owner_clears_it(): void
    {
        $this->signInAs(UserRole::Admin);
        $owner = User::factory()->create();
        $app = $this->makeApp();
        $app->forceFill(['owner_user_id' => $owner->id])->save();

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'Sin owner']))->assertRedirect();
        $this->assertSame($owner->id, $app->fresh()->owner_user_id);

        DB::table('apps')->where('id', $app->id)->update(['updated_at' => now()->addMinute()]);
        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['owner_user_id' => '']))->assertRedirect();
        $this->assertNull($app->fresh()->owner_user_id);
    }

    // --- P5: error summary ----------------------------------------------------------------------------------------------

    public function test_the_error_summary_links_to_the_failing_fields(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => '', 'progress' => '500', 'priority_rank' => '99']));
        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<div id="formulario-error"[^>]*>(.*?)<\/div>/s', $html, $summary));
        preg_match_all('/<a href="#(campo-[a-z_]+)"/', $summary[1], $links);
        $this->assertEqualsCanonicalizing(['campo-name', 'campo-progress', 'campo-priority_rank'], $links[1]);
        foreach ($links[1] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "link target $id");
        }
        // Focusable on load without JavaScript; per-field errors stay.
        $this->assertMatchesRegularExpression('/<div id="formulario-error"[^>]*tabindex="-1"[^>]*autofocus|<div id="formulario-error"[^>]*autofocus[^>]*tabindex="-1"/', $html);
        $this->assertStringContainsString('id="campo-progress-error"', $html);
    }

    public function test_no_summary_without_errors(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->get(route('apps.create'))->assertDontSee('formulario-error')->assertDontSee('autofocus', false);
    }
}
