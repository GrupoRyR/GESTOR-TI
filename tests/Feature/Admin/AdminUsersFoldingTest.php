<?php

namespace Tests\Feature\Admin;

use App\Models\User;

/**
 * T25: the users screen keeps the list in front. "Crear usuario" is a folded disclosure that opens by itself when the
 * form was refused, and "Cambiar rol" opens a compact picker on demand (it also opens by itself when the change was
 * refused). Both are native disclosures, so they work without JavaScript.
 */
class AdminUsersFoldingTest extends AdminTestCase
{
    public function test_the_create_user_form_is_folded_and_the_list_is_there(): void
    {
        $this->signInAsAdmin();
        User::factory()->reader()->create(['name' => 'Luis Gómez']);

        $html = $this->get(route('admin.users.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details class="t-add" id="nuevo-usuario">#', $html, 'Closed by default.');
        $this->assertDoesNotMatchRegularExpression('#<details[^>]*id="nuevo-usuario"[^>]*\sopen#', $html);
        $this->assertMatchesRegularExpression('#<details class="t-add" id="nuevo-usuario">\s*<summary[^>]*>.*?Crear usuario#s', $html);
        $this->assertStringContainsString('action="'.route('admin.users.store').'"', $html);
        $this->assertStringContainsString('Luis Gómez', $html);
    }

    public function test_the_create_user_form_opens_by_itself_when_it_was_refused(): void
    {
        $this->signInAsAdmin();

        $html = $this->from(route('admin.users.index'))->followingRedirects()
            ->post(route('admin.users.store'), ['name' => '', 'email' => 'no-es-correo', 'role' => ''])->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details class="t-add" id="nuevo-usuario" open>#', $html);
        $this->assertStringContainsString('role="alert"', $html);
    }

    public function test_changing_a_role_is_on_demand_inside_a_disclosure(): void
    {
        $this->signInAsAdmin();
        $luis = User::factory()->reader()->create(['name' => 'Luis Gómez']);
        $url = route('admin.users.role.update', $luis->id);

        $html = $this->get(route('admin.users.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details class="t-role-edit"[^>]*>\s*<summary[^>]*>\s*Cambiar rol<span class="sr-only"> de Luis Gómez</span>#', $html);
        preg_match('#<details class="t-role-edit"[^>]*>(.*?)</details>#s', $html, $block);
        $this->assertStringContainsString('action="'.e($url).'"', $block[1]);
        $this->assertStringContainsString('<select id="rol-'.$luis->id.'"', $block[1]);
        $this->assertStringContainsString('Guardar', $block[1]);
        $this->assertSame(1, substr_count($html, 'class="t-role-edit"'), 'Only the other user: nobody changes their own role.');
        $this->assertStringContainsString('No puedes cambiar tu propio rol', $html);
    }

    public function test_a_refused_role_change_opens_its_disclosure_so_the_error_is_seen(): void
    {
        $this->signInAsAdmin();
        $luis = User::factory()->reader()->create(['name' => 'Luis Gómez']);

        $html = $this->from(route('admin.users.index'))->followingRedirects()
            ->put(route('admin.users.role.update', $luis->id), ['role' => 'no-existe'])->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details class="t-role-edit" open>#', $html);
        $this->assertStringContainsString('id="rol-'.$luis->id.'-error"', $html);
    }
}
