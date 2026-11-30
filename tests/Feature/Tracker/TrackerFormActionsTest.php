<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\TrackedApp;

/**
 * The save bar of the form (sticky on narrow screens, a plain row from 1024 px) and the clearer name of the
 * "owner user" field (T24). Nothing about what the form posts changes.
 */
class TrackerFormActionsTest extends TrackerTestCase
{
    private function makeApp(): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Panel']);
    }

    /** The markup of the save bar. */
    private function bar(string $html): string
    {
        $start = strpos($html, '<div class="t-formbar">');
        $this->assertNotFalse($start, 'the save bar is missing');

        return substr($html, $start, strpos($html, '</div>', $start) - $start + 6);
    }

    public function test_the_edit_form_ends_with_the_save_bar_and_says_what_is_being_edited(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $bar = $this->bar($html);

        $this->assertStringContainsString('<button type="submit" class="g-btn g-btn--primary">Guardar cambios</button>', $bar);
        $this->assertStringContainsString('<a href="'.route('apps.show', $app).'" class="g-btn">Cancelar</a>', $bar);
        $this->assertStringContainsString('<p class="t-formbar__hint">Editando APP-05</p>', $bar);
        // The bar is the last thing of the form, after every field.
        $this->assertGreaterThan(strpos($html, 'id="campo-risk_governance"'), strpos($html, '<div class="t-formbar">'));
        $this->assertMatchesRegularExpression('/<div class="t-formbar">.*?<\/div>\s*<\/form>/s', $html);
    }

    public function test_the_create_form_has_its_own_labels_in_the_bar(): void
    {
        $this->signInAs(UserRole::Admin);

        $bar = $this->bar($this->get(route('apps.create'))->assertOk()->getContent());

        $this->assertStringContainsString('>Crear aplicación</button>', $bar);
        $this->assertStringContainsString('<a href="'.route('home').'" class="g-btn">Cancelar</a>', $bar);
        $this->assertStringContainsString('<p class="t-formbar__hint">Aplicación nueva</p>', $bar);
    }

    public function test_the_visible_save_button_is_the_last_submit_button_and_the_hidden_one_stays_first(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();
        $form = substr($html, strpos($html, '<form method="POST" action="'.route('apps.update', $app).'"'));
        $form = substr($form, 0, strpos($form, '</form>'));

        preg_match_all('/<button type="submit"[^>]*>[^<]*<\/button>/', $form, $buttons);
        $this->assertSame('<button type="submit" class="sr-only" tabindex="-1" aria-hidden="true">Guardar cambios</button>', $buttons[0][0]);
        $this->assertSame('<button type="submit" class="g-btn g-btn--primary">Guardar cambios</button>', end($buttons[0]));
        $this->assertCount(3, $buttons[0], 'hidden save, add person, visible save');
    }

    public function test_the_owner_user_field_has_its_clearer_name_and_a_hint(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        $this->assertStringContainsString('<label for="campo-owner_user_id" class="g-label">Usuario dueño en el sistema</label>', $html);
        $this->assertStringContainsString('Quién puede editar esta aplicación aunque no sea administrador. No es lo mismo que el responsable.', $html);
        $this->assertStringContainsString('aria-describedby="campo-owner_user_id-ayuda"', $html);
        $this->assertStringNotContainsString('Responsable (usuario)', $html);
        // The field itself did not change.
        $this->assertStringContainsString('name="owner_user_id"', $html);
    }

    public function test_the_error_summary_uses_the_new_name_of_the_owner_user_field(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $html = $this->followingRedirects()
            ->from(route('apps.edit', $app))
            ->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['owner_user_id' => '999999']))
            ->getContent();

        $this->assertMatchesRegularExpression('/<a href="#campo-owner_user_id"[^>]*>Usuario dueño en el sistema: /', $html);
        $this->assertStringNotContainsString('Responsable (usuario)', $html);
    }

    public function test_the_owner_user_field_is_still_not_offered_to_who_cannot_assign_owners(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();

        $html = $this->get(route('apps.edit', $app))->assertOk()->getContent();

        $this->assertStringNotContainsString('campo-owner_user_id', $html);
        $this->assertStringNotContainsString('Usuario dueño en el sistema', $html);
    }
}
