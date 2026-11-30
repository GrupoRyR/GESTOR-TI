<?php

namespace Tests\Feature\Tracker;

use App\Actions\SetAppPriority;
use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Person;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class TrackerSaveTest extends TrackerTestCase
{
    /**
     * A valid body for POST /apps.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'APP-90',
            'name' => 'Nueva app',
            'company_scope' => 'sgx',
            'origin' => 'ti',
            'status' => 'pendiente',
            'progress' => '10',
            'owner_name' => 'Jorge Cano',
            'target_date' => '2027-05-01',
            'areas' => 'Ventas, Cartera',
            'description' => 'Descripcion',
            'next_step' => 'Siguiente',
            'expected_impact' => 'Impacto',
            'risk_governance' => 'Riesgo',
            'possible_duplicate' => '0',
        ], $overrides);
    }

    /**
     * A valid body for PUT /apps/{code} that changes nothing, plus the lost-update token.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function updatePayload(TrackedApp $app, array $overrides = []): array
    {
        $app = $app->fresh();

        return array_merge([
            'name' => $app->name,
            'company_scope' => $app->company_scope?->value,
            'origin' => $app->origin->value,
            'status' => $app->status->value,
            'progress' => (string) $app->progress,
            'owner_name' => $app->owner_name,
            'target_date' => $app->target_date?->format('Y-m-d'),
            'areas' => implode(', ', $app->areas ?? []),
            'description' => $app->description,
            'next_step' => $app->next_step,
            'expected_impact' => $app->expected_impact,
            'risk_governance' => $app->risk_governance,
            'possible_duplicate' => $app->possible_duplicate ? '1' : '0',
            'version' => (string) ($app->updated_at?->getTimestamp() ?? 0),
        ], $overrides);
    }

    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge(['code' => $code, 'name' => 'Gestor Cartera'], $attributes));
    }

    private function rank(TrackedApp $app, int $rank, ?PriorityTier $tier = PriorityTier::Corto): void
    {
        $app->forceFill(['priority_rank' => $rank, 'priority_tier' => $tier])->save();
    }

    // --- create ---------------------------------------------------------------

    public function test_store_creates_the_app_and_redirects_to_its_detail_page_with_a_flash(): void
    {
        $this->signInAs(UserRole::Gerencia);

        $this->post(route('apps.store'), self::payload())->assertRedirect(route('apps.show', 'APP-90'));

        $app = TrackedApp::query()->where('code', 'APP-90')->sole();
        $this->assertSame('Nueva app', $app->name);
        $this->assertSame(CompanyScope::Sgx, $app->company_scope);
        $this->assertSame(AppOrigin::Ti, $app->origin);
        $this->assertSame(AppStatus::Pendiente, $app->status);
        $this->assertSame(10, $app->progress);
        $this->assertSame('2027-05-01', $app->target_date->format('Y-m-d'));
        $this->assertSame(['Ventas', 'Cartera'], $app->areas);
        $this->assertFalse($app->possible_duplicate);
        $this->assertNull($app->priority_rank);
        $this->assertNull($app->owner_user_id);

        $this->get(route('apps.show', $app))->assertOk()->assertSee('Aplicación creada.');
    }

    public function test_code_is_normalised_to_uppercase_and_trimmed(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), self::payload(['code' => '  app-91 ']))->assertRedirect(route('apps.show', 'APP-91'));

        $this->assertDatabaseHas('apps', ['code' => 'APP-91']);
    }

    public function test_optional_fields_may_be_left_empty(): void
    {
        $this->signInAs(UserRole::Admin);
        $body = self::payload(['company_scope' => '', 'owner_name' => '', 'target_date' => '', 'areas' => '', 'description' => '',
            'next_step' => '', 'expected_impact' => '', 'risk_governance' => '']);

        $this->post(route('apps.store'), $body)->assertRedirect();

        $app = TrackedApp::query()->where('code', 'APP-90')->sole();
        $this->assertNull($app->company_scope);
        $this->assertNull($app->target_date);
        $this->assertNull($app->description);
        $this->assertContains($app->areas, [null, []]);
    }

    public function test_areas_are_split_trimmed_and_deduplicated(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), self::payload(['areas' => " Ventas ,Cartera,, ventas\nTI "]))->assertRedirect();

        $this->assertSame(['Ventas', 'Cartera', 'TI'], TrackedApp::query()->where('code', 'APP-90')->sole()->areas);
    }

    public function test_possible_duplicate_checkbox_is_stored(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), self::payload(['possible_duplicate' => '1']))->assertRedirect();

        $this->assertTrue(TrackedApp::query()->where('code', 'APP-90')->sole()->possible_duplicate);
    }

    // --- validation -------------------------------------------------------------

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidCreateBodies(): array
    {
        $long = fn (int $n) => str_repeat('a', $n);

        return [
            'code missing' => [['code' => ''], 'code'],
            'code without dash' => [['code' => 'APP1'], 'code'],
            'code prefix too long' => [['code' => 'TOOLONG-1'], 'code'],
            'code number too long' => [['code' => 'APP-1234'], 'code'],
            'code array' => [['code' => ['APP-1']], 'code'],
            'code duplicate' => [['code' => 'APP-05'], 'code'],
            'code duplicate other case' => [['code' => 'app-05'], 'code'],
            'name missing' => [['name' => ''], 'name'],
            'name 151 chars' => [['name' => $long(151)], 'name'],
            'name array' => [['name' => ['x']], 'name'],
            'company unknown' => [['company_scope' => 'marte'], 'company_scope'],
            'company array' => [['company_scope' => ['sgx']], 'company_scope'],
            'origin missing' => [['origin' => ''], 'origin'],
            'origin unknown' => [['origin' => 'externo'], 'origin'],
            'status missing' => [['status' => ''], 'status'],
            'status unknown' => [['status' => 'archivada'], 'status'],
            'status array' => [['status' => ['pendiente']], 'status'],
            'progress missing' => [['progress' => ''], 'progress'],
            'progress negative' => [['progress' => '-1'], 'progress'],
            'progress 101' => [['progress' => '101'], 'progress'],
            'progress text' => [['progress' => 'abc'], 'progress'],
            'progress decimal' => [['progress' => '5.5'], 'progress'],
            'progress array' => [['progress' => ['5']], 'progress'],
            'date text' => [['target_date' => 'ayer'], 'target_date'],
            'date impossible' => [['target_date' => '2027-13-45'], 'target_date'],
            'date array' => [['target_date' => ['2027-01-01']], 'target_date'],
            'areas array' => [['areas' => ['Ventas']], 'areas'],
            'areas 11 items' => [['areas' => implode(',', range(1, 11))], 'areas'],
            'area 61 chars' => [['areas' => $long(61)], 'areas'],
            'areas over the raw size cap' => [['areas' => str_repeat('abcdefghij,', 80)], 'areas'],
            'owner_name 151' => [['owner_name' => $long(151)], 'owner_name'],
            'description 5001' => [['description' => $long(5001)], 'description'],
            'next_step 5001' => [['next_step' => $long(5001)], 'next_step'],
            'impact 256' => [['expected_impact' => $long(256)], 'expected_impact'],
            'risk 256' => [['risk_governance' => $long(256)], 'risk_governance'],
            'description array' => [['description' => ['x']], 'description'],
            'description invalid utf8' => [['description' => "roto \xFF\xFE"], 'description'],
            'name invalid utf8' => [['name' => "roto \xFF"], 'name'],
            'duplicate flag junk' => [['possible_duplicate' => 'quizas'], 'possible_duplicate'],
            'duplicate flag array' => [['possible_duplicate' => ['1']], 'possible_duplicate'],
        ];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('invalidCreateBodies')]
    public function test_invalid_create_bodies_are_rejected_without_a_500(array $override, string $field): void
    {
        $this->signInAs(UserRole::Admin);
        $this->makeApp('APP-05');

        $this->post(route('apps.store'), self::payload($override))
            ->assertRedirect(route('apps.create'))
            ->assertSessionHasErrors($field);

        $this->assertSame(1, TrackedApp::query()->count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidUpdateBodies(): array
    {
        return [
            'progress -1' => [['progress' => '-1'], 'progress'],
            'progress 101' => [['progress' => '101'], 'progress'],
            'progress text' => [['progress' => 'abc'], 'progress'],
            'progress array' => [['progress' => ['5']], 'progress'],
            'name empty' => [['name' => ''], 'name'],
            'status unknown' => [['status' => 'x'], 'status'],
            'origin array' => [['origin' => ['ti']], 'origin'],
            'version missing' => [['version' => ''], 'version'],
            'version text' => [['version' => 'abc'], 'version'],
            'version array' => [['version' => ['1']], 'version'],
            'description utf8' => [['description' => "x \xFF"], 'description'],
        ];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('invalidUpdateBodies')]
    public function test_invalid_update_bodies_are_rejected_and_change_nothing(array $override, string $field): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-05', ['progress' => 40]);

        $this->put(route('apps.update', $app), self::updatePayload($app, $override))
            ->assertRedirect(route('apps.edit', $app))
            ->assertSessionHasErrors($field);

        $this->assertSame(40, $app->fresh()->progress);
        $this->assertSame('Gestor Cartera', $app->fresh()->name);
    }

    public function test_progress_boundaries_0_and_100_are_accepted(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        foreach (['0', '100'] as $value) {
            $this->put(route('apps.update', $app), self::updatePayload($app, ['progress' => $value]))
                ->assertRedirect(route('apps.show', $app));
            $this->assertSame((int) $value, $app->fresh()->progress);
        }
    }

    public function test_multibyte_text_counts_characters_not_bytes(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), self::payload(['name' => str_repeat('ñ', 150), 'expected_impact' => str_repeat('é', 255)]))
            ->assertSessionHasNoErrors();

        $this->assertSame(150, mb_strlen(TrackedApp::query()->where('code', 'APP-90')->sole()->name));
    }

    public function test_hostile_text_is_stored_as_text_and_shown_escaped_everywhere(): void
    {
        $this->signInAs(UserRole::Admin);
        $evil = '<script>alert(1)</script>';
        // The responsible is chosen from the catalog, so the hostile name has to be a person first.
        Person::query()->create(['name' => $evil]);

        $this->post(route('apps.store'), self::payload(['name' => $evil, 'description' => $evil, 'areas' => $evil, 'owner_name' => $evil]))
            ->assertRedirect();
        $app = TrackedApp::query()->where('code', 'APP-90')->sole();
        $this->assertSame($evil, $app->name);

        foreach ([route('apps.show', $app), route('apps.edit', $app), route('home')] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString($evil, $html, $url);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html, $url);
        }
    }

    // --- update -------------------------------------------------------------------

    public function test_update_saves_the_fields_redirects_with_a_flash_and_ignores_the_code(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp('APP-05', ['status' => AppStatus::Pendiente, 'progress' => 10]);

        $this->put(route('apps.update', $app), self::updatePayload($app, [
            'code' => 'HACK-1', 'name' => 'Renombrada', 'status' => 'produccion', 'progress' => '100', 'areas' => 'TI',
        ]))->assertRedirect(route('apps.show', $app));

        $fresh = $app->fresh();
        $this->assertSame('APP-05', $fresh->code);
        $this->assertSame('Renombrada', $fresh->name);
        $this->assertSame(AppStatus::Produccion, $fresh->status);
        $this->assertSame(100, $fresh->progress);
        $this->assertSame(['TI'], $fresh->areas);
        $this->get(route('apps.show', $app))->assertSee('Cambios guardados.');
    }

    public function test_update_cannot_change_id_timestamps_or_other_guarded_columns(): void
    {
        $user = $this->signInAs(UserRole::Owner);
        $other = User::factory()->create();
        $app = $this->makeApp('APP-05');
        $app->forceFill(['owner_user_id' => $user->id])->save();
        $this->rank($app->fresh(), 4, PriorityTier::Mediano);
        $before = $app->fresh();

        $this->put(route('apps.update', $app), self::updatePayload($app, [
            'name' => 'Cambiada', 'id' => 99999, 'created_at' => '2000-01-01 00:00:00', 'owner_user_id' => $other->id,
            'priority_rank' => 1, 'priority_tier' => 'inmediato',
        ]))->assertRedirect(route('apps.show', $app));

        $after = TrackedApp::query()->where('code', 'APP-05')->sole();
        $this->assertSame('Cambiada', $after->name);
        $this->assertSame($before->id, $after->id);
        $this->assertSame($before->created_at->getTimestamp(), $after->created_at->getTimestamp());
        $this->assertSame($user->id, $after->owner_user_id);
        $this->assertSame(4, $after->priority_rank);
        $this->assertSame(PriorityTier::Mediano, $after->priority_tier);
    }

    // --- lost update ----------------------------------------------------------------

    public function test_the_old_corrections_text_is_no_longer_accepted_by_the_form(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-05');
        $entries = AuditEntry::query()->where('app_id', $app->id)->count();

        $this->put(route('apps.update', $app), self::updatePayload($app, ['pending_corrections' => 'Texto viejo']))
            ->assertRedirect(route('apps.show', $app));
        $this->post(route('apps.store'), self::payload(['code' => 'APP-91', 'pending_corrections' => 'Texto viejo']))->assertRedirect();

        $this->assertNull($app->fresh()->pending_corrections);
        $this->assertNull(TrackedApp::query()->where('code', 'APP-91')->sole()->pending_corrections);
        // The ignored field leaves no trace in the history either.
        $this->assertSame($entries, AuditEntry::query()->where('app_id', $app->id)->count());
        $this->get(route('apps.edit', $app))->assertDontSee('pending_corrections')->assertDontSee('Correcciones pendientes');
    }

    public function test_a_stale_version_is_rejected_with_a_spanish_message(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $body = self::updatePayload($app, ['name' => 'Mi version']);

        // Somebody else saves after the form was loaded.
        DB::table('apps')->where('id', $app->id)->update(['name' => 'Version ajena', 'updated_at' => now()->addMinutes(5)]);

        $this->put(route('apps.update', $app), $body)->assertRedirect(route('apps.edit', $app));

        $this->assertSame('Version ajena', $app->fresh()->name);
        $this->get(route('apps.edit', $app))->assertOk()
            ->assertSee('cambió mientras la editabas')
            ->assertSee('Mi version');
    }

    public function test_a_current_version_is_accepted_and_the_next_form_carries_the_new_one(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        DB::table('apps')->where('id', $app->id)->update(['updated_at' => now()->subHour()]);

        $this->put(route('apps.update', $app), self::updatePayload($app, ['name' => 'Uno']))->assertRedirect(route('apps.show', $app));

        $html = $this->get(route('apps.edit', $app))->getContent();
        preg_match('/name="version" value="(\d+)"/', $html, $m);
        $this->assertSame((string) $app->fresh()->updated_at->getTimestamp(), $m[1]);
    }

    // --- typed values, errors, ids -------------------------------------------------------

    public function test_typed_values_are_kept_and_errors_are_inline_with_existing_ids(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), self::payload(['name' => 'Mi nombre', 'progress' => 'abc', 'description' => "linea 1\nlinea 2"]));
        $html = $this->get(route('apps.create'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/id="campo-name"[^>]*value="Mi nombre"/', $html);
        $this->assertMatchesRegularExpression('/id="campo-code"[^>]*value="APP-90"/', $html);
        $this->assertMatchesRegularExpression('/id="campo-description"[^>]*>linea 1\nlinea 2<\/textarea>/', $html);
        $this->assertMatchesRegularExpression('/id="campo-progress"[^>]*aria-invalid="true"[^>]*aria-describedby="campo-progress-error"|id="campo-progress"[^>]*aria-describedby="campo-progress-error"[^>]*aria-invalid="true"/', $html);
        $this->assertStringContainsString('role="alert"', $html);

        // Every aria-describedby points at an id that exists on the page.
        preg_match_all('/aria-describedby="([^"]+)"/', $html, $refs);
        foreach (explode(' ', implode(' ', $refs[1])) as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "describedby target $id");
        }
        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_values(array_unique($ids[1])), $ids[1]);
    }

    public function test_error_messages_are_in_spanish(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), []);
        $html = $this->get(route('apps.create'))->getContent();

        $this->assertStringNotContainsString('validation.', $html);
        $this->assertStringNotContainsString('field is required', $html);
        $this->assertStringContainsString('obligatorio', $html);
    }

    public function test_array_input_everywhere_is_rejected_and_the_redirected_form_renders(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $arrays = array_map(fn ($v) => ['x' => ['y']], self::payload());

        $this->post(route('apps.store'), $arrays)->assertRedirect(route('apps.create'));
        $this->get(route('apps.create'))->assertOk()->assertSee('obligatorio');

        $this->put(route('apps.update', $app), $arrays + ['version' => ['1']])->assertRedirect(route('apps.edit', $app));
        $this->get(route('apps.edit', $app))->assertOk();
        $this->assertSame('Gestor Cartera', $app->fresh()->name);
    }

    public function test_failed_validation_ignores_a_hostile_referer(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.store'), [], ['Referer' => 'https://evil.test/'])->assertRedirect(route('apps.create'));
        $this->put(route('apps.update', $app), ['name' => ''], ['Referer' => 'https://evil.test/'])->assertRedirect(route('apps.edit', $app));
    }

    // --- priority and owner ------------------------------------------------------------------

    public function test_priority_fields_are_shown_only_to_who_may_set_them(): void
    {
        $app = $this->makeApp();
        $show = function (UserRole $role): string {
            $this->signInAs($role);

            return $this->get(route('apps.edit', TrackedApp::query()->first()))->getContent();
        };
        $owner = $this->signInAs(UserRole::Owner);
        $app->forceFill(['owner_user_id' => $owner->id])->save();

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="priority_rank"', $html);
        $this->assertStringNotContainsString('name="priority_tier"', $html);
        $this->assertStringNotContainsString('name="owner_user_id"', $html);

        $html = $show(UserRole::Gerencia);
        $this->assertStringContainsString('name="priority_rank"', $html);
        $this->assertStringContainsString('name="priority_tier"', $html);
        $this->assertStringNotContainsString('name="owner_user_id"', $html, 'only Admin assigns owners');

        $html = $show(UserRole::Admin);
        $this->assertStringContainsString('name="priority_rank"', $html);
        $this->assertStringContainsString('name="owner_user_id"', $html);
    }

    public function test_owner_select_lists_users_by_name_and_marks_the_current_one(): void
    {
        $this->signInAs(UserRole::Admin);
        $marta = User::factory()->create(['name' => 'Marta Gomez']);
        User::factory()->create(['name' => 'Zoe <b>Ruiz</b>']);
        $app = $this->makeApp();
        $app->forceFill(['owner_user_id' => $marta->id])->save();

        $html = $this->get(route('apps.edit', $app))->getContent();

        $this->assertMatchesRegularExpression('/<option value="'.$marta->id.'"\s+selected[^>]*>\s*Marta Gomez/', $html);
        $this->assertStringContainsString('Zoe &lt;b&gt;Ruiz&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>Ruiz</b>', $html);
    }

    public function test_non_privileged_users_cannot_set_priority_or_owner_by_submitting_the_fields(): void
    {
        $other = User::factory()->create();

        foreach ([UserRole::Owner, UserRole::Reader] as $role) {
            $user = $this->signInAs($role);
            $app = $this->makeApp('APP-'.($role === UserRole::Owner ? '11' : '12'));
            $app->forceFill(['owner_user_id' => $user->id])->save();
            $body = self::updatePayload($app, ['name' => 'Intento', 'priority_rank' => 1, 'priority_tier' => 'inmediato', 'owner_user_id' => $other->id]);

            $response = $this->put(route('apps.update', $app), $body);

            $role === UserRole::Owner ? $response->assertRedirect(route('apps.show', $app)) : $response->assertForbidden();
            $fresh = $app->fresh();
            $this->assertNull($fresh->priority_rank, $role->value);
            $this->assertNull($fresh->priority_tier, $role->value);
            $this->assertSame($user->id, $fresh->owner_user_id, $role->value);
        }
    }

    public function test_gerencia_sets_priority_through_the_action_and_the_list_shifts(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $holder = $this->makeApp('APP-01');
        $this->rank($holder, 3, PriorityTier::Corto);
        $app = $this->makeApp('APP-05');

        $this->put(route('apps.update', $app), self::updatePayload($app, ['priority_rank' => '3', 'priority_tier' => 'inmediato']))
            ->assertRedirect(route('apps.show', $app));

        $this->assertSame(3, $app->fresh()->priority_rank);
        $this->assertSame(PriorityTier::Inmediato, $app->fresh()->priority_tier);
        $this->assertSame(4, $holder->fresh()->priority_rank, 'the previous holder moves down by one');
    }

    public function test_gerencia_ignores_a_submitted_owner(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $other = User::factory()->create();
        $app = $this->makeApp();

        $this->put(route('apps.update', $app), self::updatePayload($app, ['owner_user_id' => $other->id]))->assertRedirect();

        $this->assertNull($app->fresh()->owner_user_id);
    }

    public function test_admin_assigns_and_clears_the_owner(): void
    {
        $this->signInAs(UserRole::Admin);
        $marta = User::factory()->create();
        $app = $this->makeApp();

        $this->put(route('apps.update', $app), self::updatePayload($app, ['owner_user_id' => $marta->id]))->assertRedirect();
        $this->assertSame($marta->id, $app->fresh()->owner_user_id);

        DB::table('apps')->where('id', $app->id)->update(['updated_at' => now()->addMinute()]);
        $this->put(route('apps.update', $app), self::updatePayload($app, ['owner_user_id' => '']))->assertRedirect();
        $this->assertNull($app->fresh()->owner_user_id);
    }

    public function test_unknown_owner_and_bad_priority_values_are_validation_errors(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        foreach ([
            ['owner_user_id' => '99999'],
            ['owner_user_id' => ['1']],
            ['priority_rank' => '0'],
            ['priority_rank' => '21'],
            ['priority_rank' => 'abc'],
            ['priority_rank' => ['1']],
            ['priority_tier' => 'urgente'],
            ['priority_tier' => ['corto']],
        ] as $bad) {
            $this->put(route('apps.update', $app), self::updatePayload($app, $bad + ['name' => 'No debe guardarse']))
                ->assertRedirect(route('apps.edit', $app))
                ->assertSessionHasErrors(array_key_first($bad));
        }

        $this->assertSame('Gestor Cartera', $app->fresh()->name);
        $this->assertNull($app->fresh()->priority_rank);
    }

    public function test_a_failed_priority_leaves_the_whole_app_unchanged_and_shows_an_inline_error(): void
    {
        $this->signInAs(UserRole::Gerencia);
        foreach (range(1, 20) as $rank) {
            $this->rank($this->makeApp(sprintf('FIL-%02d', $rank)), $rank);
        }
        $app = $this->makeApp('APP-05', ['progress' => 10]);

        // No room: inserting at 5 would push the run past rank 20.
        $this->put(route('apps.update', $app), self::updatePayload($app, ['name' => 'No debe guardarse', 'progress' => '90', 'priority_rank' => '5']))
            ->assertRedirect(route('apps.edit', $app));

        $fresh = $app->fresh();
        $this->assertSame('Gestor Cartera', $fresh->name);
        $this->assertSame(10, $fresh->progress);
        $this->assertNull($fresh->priority_rank);
        $this->assertSame(range(1, 20), TrackedApp::query()->whereNotNull('priority_rank')->orderBy('priority_rank')->pluck('priority_rank')->all());

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $this->assertStringContainsString('No hay espacio', $html);
        $this->assertMatchesRegularExpression('/id="campo-priority_rank"[^>]*aria-invalid="true"/', $html);
        $this->assertStringContainsString('value="No debe guardarse"', $html);
    }

    public function test_a_failed_priority_on_create_stores_nothing(): void
    {
        $this->signInAs(UserRole::Gerencia);
        foreach (range(1, 20) as $rank) {
            $this->rank($this->makeApp(sprintf('FIL-%02d', $rank)), $rank);
        }

        $this->post(route('apps.store'), self::payload(['priority_rank' => '5']))->assertRedirect(route('apps.create'));

        $this->assertDatabaseMissing('apps', ['code' => 'APP-90']);
        $this->assertDatabaseCount('apps', 20);
    }

    public function test_create_applies_priority_and_owner_with_the_same_rules(): void
    {
        $admin = $this->signInAs(UserRole::Admin);

        $this->post(route('apps.store'), self::payload(['priority_rank' => '2', 'priority_tier' => 'corto', 'owner_user_id' => $admin->id]))
            ->assertRedirect();

        $app = TrackedApp::query()->where('code', 'APP-90')->sole();
        $this->assertSame(2, $app->priority_rank);
        $this->assertSame(PriorityTier::Corto, $app->priority_tier);
        $this->assertSame($admin->id, $app->owner_user_id);
    }

    public function test_gerencia_create_ignores_the_owner_but_applies_the_priority(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $other = User::factory()->create();

        $this->post(route('apps.store'), self::payload(['priority_rank' => '1', 'owner_user_id' => $other->id]))->assertRedirect();

        $app = TrackedApp::query()->where('code', 'APP-90')->sole();
        $this->assertSame(1, $app->priority_rank);
        $this->assertNull($app->owner_user_id);
    }

    public function test_the_action_runs_only_when_the_priority_changed(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $this->rank($app->fresh(), 4, PriorityTier::Corto);
        $app = $app->fresh();

        $mock = $this->mock(SetAppPriority::class);
        $mock->shouldNotReceive('handle');
        $this->put(route('apps.update', $app), self::updatePayload($app, ['name' => 'Solo nombre', 'priority_rank' => '4', 'priority_tier' => 'corto']))
            ->assertRedirect();
        $this->post(route('apps.store'), self::payload())->assertRedirect();

        $this->assertSame('Solo nombre', $app->fresh()->name);
        $this->assertNull(TrackedApp::query()->where('code', 'APP-90')->sole()->priority_rank);
    }

    public function test_clearing_the_rank_goes_through_the_action_too(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $this->rank($app, 4, PriorityTier::Corto);

        $this->put(route('apps.update', $app), self::updatePayload($app, ['priority_rank' => '', 'priority_tier' => '']))->assertRedirect();

        $this->assertNull($app->fresh()->priority_rank);
        $this->assertNull($app->fresh()->priority_tier);
    }

    // --- throttle ------------------------------------------------------------------------------------

    public function test_writes_are_limited_to_60_a_minute_per_user_in_their_own_bucket(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        for ($i = 1; $i <= 60; $i++) {
            $this->post(route('apps.store'), [])->assertRedirect(route('apps.create'));
        }
        $html = $this->put(route('apps.update', $app), self::updatePayload($app))->assertStatus(429)->getContent();

        $this->assertStringContainsString('Demasiadas solicitudes', $html);
        $this->get('/')->assertOk();
        $this->post(route('apps.comments.store', $app), ['body' => 'sigue funcionando'])->assertRedirect();
    }
}
