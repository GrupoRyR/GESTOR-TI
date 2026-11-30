<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\TrackedApp;

/**
 * "Agregar persona" is folded under the Responsable select (T24). The control keeps working without JavaScript (the
 * button posts the whole form to the catalog route); the fold only hides it until it is needed, and it opens by itself
 * when the last attempt to add somebody was refused.
 */
class TrackerFormAddPersonTest extends TrackerTestCase
{
    private function fold(string $html): string
    {
        $start = strpos($html, '<details id="agregar-persona"');
        $this->assertNotFalse($start, 'the add-person fold is missing');

        return substr($html, $start, strpos($html, '</details>', $start) - $start + 10);
    }

    public function test_the_control_is_folded_under_the_select_on_create_and_edit(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Panel']);

        foreach ([route('apps.create'), route('apps.edit', $app)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $fold = $this->fold($html);

            $this->assertMatchesRegularExpression('/^<details id="agregar-persona" class="t-addperson"\s*>/', $fold);
            $this->assertStringContainsString('<summary class="t-link">¿No está en la lista? Agregar persona</summary>', $fold);
            // The input, its label, the hint and the button are all inside the fold; the select is not.
            $this->assertStringContainsString('id="campo-new_person"', $fold);
            $this->assertStringContainsString('formaction="'.route('people.store').'"', $fold);
            $this->assertStringContainsString('id="campo-new_person-ayuda"', $fold);
            $this->assertStringNotContainsString('id="campo-owner_name"', $fold);

            // The select and the fold share one grid cell, so the link sits right under the select.
            $this->assertMatchesRegularExpression('/<div class="t-stack">\s*<div class="t-field">\s*<label for="campo-owner_name"/', $html);
            $this->assertLessThan(strpos($html, 'id="agregar-persona"'), strpos($html, 'id="campo-owner_name"'));
        }
    }

    public function test_the_hint_says_what_enter_does_without_javascript(): void
    {
        $this->signInAs(UserRole::Admin);

        $fold = $this->fold($this->get(route('apps.create'))->assertOk()->getContent());

        $this->assertStringContainsString('Escribe el nombre y pulsa el botón. No se guarda la aplicación todavía. Sin JavaScript, Enter guarda la aplicación.', $fold);
    }

    public function test_a_refused_name_opens_the_fold_with_its_error_and_what_was_typed(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => 'jorge cano', 'return_to' => 'nuevo']);
        $fold = $this->fold($this->get(route('apps.create'))->assertOk()->getContent());

        $this->assertMatchesRegularExpression('/^<details id="agregar-persona" class="t-addperson" open>/', $fold);
        $this->assertStringContainsString('value="jorge cano"', $fold);
        $this->assertStringContainsString('id="campo-new_person-error"', $fold);
    }

    public function test_an_empty_name_also_opens_the_fold(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => '   ', 'return_to' => 'nuevo']);
        $fold = $this->fold($this->get(route('apps.create'))->assertOk()->getContent());

        $this->assertMatchesRegularExpression('/^<details id="agregar-persona" class="t-addperson" open>/', $fold);
        $this->assertStringContainsString('id="campo-new_person-error"', $fold);
    }

    public function test_after_adding_somebody_the_fold_is_closed_and_the_new_person_is_chosen(): void
    {
        $this->signInAs(UserRole::Admin);

        $target = $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => 'Ana Lopez', 'return_to' => 'nuevo'])
            ->assertRedirect(route('apps.create').'#campo-owner_name')
            ->getTargetUrl();
        $html = $this->get($target)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/^<details id="agregar-persona" class="t-addperson"\s*>/', $this->fold($html));
        $this->assertMatchesRegularExpression('/<option value="Ana Lopez" selected>/', $html);
        $this->assertStringContainsString('Responsable agregado y elegido', $html);
    }

    public function test_a_hostile_typed_name_comes_back_escaped_inside_the_fold(): void
    {
        $this->signInAs(UserRole::Admin);
        $evil = '"><script>alert(1)</script>';

        $this->post(route('people.store'), TrackerSaveTest::payload() + ['new_person' => $evil.str_repeat('a', 200), 'return_to' => 'nuevo']);
        $html = $this->get(route('apps.create'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertMatchesRegularExpression('/^<details id="agregar-persona" class="t-addperson" open>/', $this->fold($html));
    }
}
