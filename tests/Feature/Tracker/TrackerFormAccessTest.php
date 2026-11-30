<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\TrackedApp;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

class TrackerFormAccessTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code, 'name' => 'Gestor Cartera']);
    }

    private function roleLess(): User
    {
        $user = User::factory()->create();
        $user->setRawAttributes(array_merge($user->getAttributes(), ['role' => 'nonsense']));
        $this->signIn($user);

        return $user;
    }

    /** @return array<string, array{UserRole, bool}> */
    public static function createMatrix(): array
    {
        return [
            'admin' => [UserRole::Admin, true],
            'gerencia' => [UserRole::Gerencia, true],
            'owner' => [UserRole::Owner, false],
            'reader' => [UserRole::Reader, false],
        ];
    }

    // --- routes ---------------------------------------------------------------

    public function test_routes_exist_with_the_expected_names_and_paths(): void
    {
        $app = $this->makeApp();

        $this->assertSame('/apps/create', route('apps.create', absolute: false));
        $this->assertSame('/apps', route('apps.store', absolute: false));
        $this->assertSame('/apps/APP-05/edit', route('apps.edit', $app, absolute: false));
        $this->assertSame('/apps/APP-05', route('apps.update', $app, absolute: false));
    }

    public function test_create_is_not_captured_by_the_detail_route(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->get('/apps/create')->assertOk()->assertSee('Nueva aplicación');
    }

    // --- create ---------------------------------------------------------------

    #[DataProvider('createMatrix')]
    public function test_create_form_and_store_follow_the_policy(UserRole $role, bool $allowed): void
    {
        $this->signInAs($role);

        $form = $this->get(route('apps.create'));
        $store = $this->post(route('apps.store'), TrackerSaveTest::payload());

        if ($allowed) {
            $form->assertOk();
            $store->assertRedirect(route('apps.show', 'APP-90'));
            $this->assertDatabaseHas('apps', ['code' => 'APP-90']);
        } else {
            $form->assertForbidden();
            $store->assertForbidden();
            $this->assertDatabaseMissing('apps', ['code' => 'APP-90']);
        }
    }

    public function test_role_less_user_gets_403_on_create_and_store(): void
    {
        $this->roleLess();

        $this->get(route('apps.create'))->assertForbidden()->assertSee('Acceso denegado');
        $this->post(route('apps.store'), TrackerSaveTest::payload())->assertForbidden();
        $this->assertDatabaseCount('apps', 0);
    }

    public function test_guests_are_redirected_everywhere(): void
    {
        $app = $this->makeApp();

        $this->get(route('apps.create'))->assertRedirect('/login');
        $this->post(route('apps.store'), TrackerSaveTest::payload())->assertRedirect('/login');
        $this->get(route('apps.edit', $app))->assertRedirect('/login');
        $this->put(route('apps.update', $app), ['name' => 'x'])->assertRedirect('/login');
        $this->assertSame('Gestor Cartera', $app->fresh()->name);
    }

    // --- edit -----------------------------------------------------------------

    #[DataProvider('createMatrix')]
    public function test_edit_of_a_foreign_app_follows_the_policy(UserRole $role, bool $allowed): void
    {
        $this->signInAs($role);
        $app = $this->makeApp();

        $form = $this->get(route('apps.edit', $app));
        $update = $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'Cambiado']));

        if ($allowed) {
            $form->assertOk();
            $update->assertRedirect(route('apps.show', $app));
            $this->assertSame('Cambiado', $app->fresh()->name);
        } else {
            $form->assertForbidden();
            $update->assertForbidden();
            $this->assertSame('Gestor Cartera', $app->fresh()->name);
        }
    }

    public function test_owner_role_can_edit_only_the_app_assigned_to_them(): void
    {
        $user = $this->signInAs(UserRole::Owner);
        $mine = $this->makeApp('APP-01');
        $mine->forceFill(['owner_user_id' => $user->id])->save();
        $theirs = $this->makeApp('APP-02');

        $this->get(route('apps.edit', $mine))->assertOk();
        $this->put(route('apps.update', $mine->fresh()), TrackerSaveTest::updatePayload($mine->fresh(), ['name' => 'Mia']))
            ->assertRedirect(route('apps.show', $mine));
        $this->assertSame('Mia', $mine->fresh()->name);

        $this->get(route('apps.edit', $theirs))->assertForbidden();
        $this->put(route('apps.update', $theirs), TrackerSaveTest::updatePayload($theirs, ['name' => 'Ajena']))->assertForbidden();
        $this->assertSame('Gestor Cartera', $theirs->fresh()->name);
    }

    public function test_role_less_user_gets_403_on_edit_and_update(): void
    {
        $this->roleLess();
        $app = $this->makeApp();

        $this->get(route('apps.edit', $app))->assertForbidden();
        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'x']))->assertForbidden();
        $this->assertSame('Gestor Cartera', $app->fresh()->name);
    }

    public function test_unknown_code_is_404_on_edit_and_update(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->get('/apps/NOPE-1/edit')->assertNotFound();
        $this->put('/apps/NOPE-1', ['name' => 'x'])->assertNotFound();
    }

    // --- entry points ------------------------------------------------------------

    #[DataProvider('createMatrix')]
    public function test_new_app_button_on_the_list_only_for_who_can_create(UserRole $role, bool $allowed): void
    {
        $this->signInAs($role);

        $response = $this->get('/')->assertOk();

        $allowed
            ? $response->assertSee('href="'.route('apps.create').'"', false)->assertSee('Nueva aplicación')
            : $response->assertDontSee('Nueva aplicación')->assertDontSee(route('apps.create'));
    }

    #[DataProvider('createMatrix')]
    public function test_edit_button_on_the_detail_page_only_for_who_can_update(UserRole $role, bool $allowed): void
    {
        $this->signInAs($role);
        $app = $this->makeApp();

        $response = $this->get(route('apps.show', $app))->assertOk();

        $allowed
            ? $response->assertSee('href="'.route('apps.edit', $app).'"', false)
            : $response->assertDontSee(route('apps.edit', $app));
    }

    public function test_owner_role_sees_the_edit_button_on_their_own_app_only(): void
    {
        $user = $this->signInAs(UserRole::Owner);
        $mine = $this->makeApp('APP-01');
        $mine->forceFill(['owner_user_id' => $user->id])->save();
        $theirs = $this->makeApp('APP-02');

        $this->get(route('apps.show', $mine))->assertSee(route('apps.edit', $mine));
        $this->get(route('apps.show', $theirs))->assertDontSee(route('apps.edit', $theirs));
    }

    // --- page invariants -------------------------------------------------------------

    public function test_forms_have_unique_ids_one_h1_spanish_titles_and_the_brand(): void
    {
        $this->signInAs(UserRole::Admin, 'derivados');
        $app = $this->makeApp();

        foreach ([route('apps.create') => 'Nueva aplicación', route('apps.edit', $app) => 'Editar aplicación'] as $url => $heading) {
            $html = $this->get($url)->assertOk()->getContent();
            preg_match_all('/\sid="([^"]+)"/', $html, $matches);

            $this->assertSame(array_values(array_unique($matches[1])), $matches[1], "ids in $url");
            $this->assertSame(1, substr_count($html, '<h1'));
            $this->assertStringContainsString($heading, $html);
            $this->assertStringContainsString('<html lang="es" data-brand="derivados">', $html);
            $this->assertStringContainsString('<form', $html);
            $this->assertStringNotContainsString('/images/glass/', $html);
        }
    }

    public function test_every_field_has_a_label_and_a_matching_control(): void
    {
        $this->signInAs(UserRole::Admin);

        $html = $this->get(route('apps.create'))->assertOk()->getContent();

        foreach (['code', 'name', 'company_scope', 'origin', 'status', 'progress', 'target_date', 'areas', 'owner_name',
            'description', 'next_step', 'expected_impact', 'risk_governance', 'possible_duplicate',
            'priority_rank', 'priority_tier', 'owner_user_id'] as $field) {
            $this->assertMatchesRegularExpression('/<label for="campo-'.$field.'"/', $html, "label $field");
            $this->assertMatchesRegularExpression('/<(input|select|textarea)[^>]*id="campo-'.$field.'"[^>]*name="'.$field.'"/', $html, "control $field");
        }
        $this->assertMatchesRegularExpression('/<input type="hidden" name="_token"/', $html);
    }

    public function test_edit_form_is_prefilled_uses_put_and_locks_the_code(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create([
            'code' => 'APP-05', 'name' => 'Gestor "Cartera"', 'progress' => 64, 'target_date' => '2027-03-15',
            'areas' => ['Cartera', 'Cobranza'], 'description' => "Linea 1\nLinea 2", 'possible_duplicate' => true,
        ]);

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="_method" value="PUT">', $html);
        $this->assertMatchesRegularExpression('/id="campo-name"[^>]*value="Gestor &quot;Cartera&quot;"/', $html);
        $this->assertMatchesRegularExpression('/id="campo-progress"[^>]*value="64"/', $html);
        $this->assertMatchesRegularExpression('/id="campo-target_date"[^>]*value="2027-03-15"/', $html);
        $this->assertMatchesRegularExpression('/id="campo-areas"[^>]*value="Cartera, Cobranza"/', $html);
        $this->assertMatchesRegularExpression('/id="campo-description"[^>]*>Linea 1\nLinea 2<\/textarea>/', $html);
        $this->assertMatchesRegularExpression('/id="campo-possible_duplicate"[^>]*checked/', $html);
        // The code is shown but cannot be edited, and is not a form field.
        $this->assertStringContainsString('APP-05', $html);
        $this->assertStringNotContainsString('name="code"', $html);
        $this->assertSame(1, preg_match('/name="version" value="(\d+)"/', $html, $m));
        $this->assertSame((string) $app->updated_at->getTimestamp(), $m[1]);
    }
}
