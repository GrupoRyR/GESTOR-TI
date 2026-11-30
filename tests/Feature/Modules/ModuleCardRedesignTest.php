<?php

namespace Tests\Feature\Modules;

use App\Enums\UserRole;
use App\Models\AppModule;
use App\Models\TrackedApp;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The modules card of the detail page after the UX refresh (T22): the name as text, "Renombrar" and "Agregar módulo"
 * on demand, and a two-step delete.
 */
class ModuleCardRedesignTest extends TrackerTestCase
{
    private function makeApp(): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);
    }

    private function section(TrackedApp $app): string
    {
        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<details id="modulos".*?(?=<details id="detalle")/s', $html, $match), 'Modules section not found.');

        return $match[0];
    }

    public function test_the_name_is_text_and_the_rename_form_is_behind_a_disclosure(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $section = $this->section($app);

        $this->assertStringContainsString('<span class="t-module__name">Ventas</span>', $section);
        $this->assertMatchesRegularExpression('/<details class="t-module__edit">\s*<summary class="g-btn t-icon-btn[^"]*" title="Renombrar">[\s\S]*?<span class="sr-only">Renombrar el módulo Ventas<\/span>\s*<\/summary>\s*<form method="POST" action="'.preg_quote(route('apps.modules.update', [$app, $module->id]), '/').'"/', $section);
        $this->assertStringNotContainsString('<details class="t-module__edit" open', $section);
    }

    public function test_deleting_a_module_asks_a_second_time_and_says_what_happens_to_its_corrections(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $section = $this->section($app);
        // Rename and delete share the URL (PUT and DELETE): the delete form is the one that spoofs DELETE.
        $destroy = 'name="_method" value="DELETE"';

        $this->assertSame(1, substr_count($section, $destroy));
        $this->assertLessThan(strpos($section, $destroy), strpos($section, 'Eliminar el módulo Ventas'));
        $this->assertStringContainsString('¿Eliminar el módulo «Ventas»? Sus correcciones se conservan, ahora sin módulo.', $section);
        $this->assertStringContainsString('>Eliminar módulo</button>', $section);
        $this->assertStringContainsString('data-cancel hidden>Conservar</button>', $section);
    }

    public function test_a_refused_rename_opens_only_that_modules_disclosure(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        AppModule::factory()->for($app, 'app')->create(['name' => 'Compras']);
        $module = AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        // No assertSessionHasErrors() here: it consumes the flashed errors the page must show.
        $this->put(route('apps.modules.update', [$app, $module->id]), ['name' => 'Compras'])->assertRedirect();
        $section = $this->section($app);

        $this->assertSame(1, substr_count($section, '<details class="t-module__edit" open>'));
        $this->assertSame(1, substr_count($section, 'role="alert"'));
    }

    public function test_adding_a_module_is_folded_and_opens_by_itself_when_refused(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $this->assertMatchesRegularExpression('/<details id="agregar-modulo" class="t-add">\s*<summary class="g-btn[^"]*">.*?Añadir módulo<\/summary>/s', $this->section($app));

        $this->post(route('apps.modules.store', $app), ['name' => 'ventas'])->assertRedirect();

        $this->assertStringContainsString('<details id="agregar-modulo" class="t-add" open>', $this->section($app));
    }

    public function test_a_reader_gets_only_text(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $section = $this->section($app);

        $this->assertStringContainsString('<span class="t-module__name">Ventas</span>', $section);
        $this->assertStringNotContainsString('t-module__edit', $section);
        $this->assertStringNotContainsString('t-trash-wrap', $section);
        $this->assertStringNotContainsString('<form', $section);
        $this->assertStringNotContainsString('Renombrar', $section);
    }

    public function test_a_module_message_goes_to_the_modules_card_not_the_corrections_card(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = AppModule::factory()->for($app, 'app')->create(['name' => 'Ventas']);

        $this->delete(route('apps.modules.destroy', [$app, $module->id]));
        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        preg_match('/<section id="correcciones".*?<\/section>/s', $html, $corrections);
        preg_match('/<details id="modulos".*?(?=<details id="detalle")/s', $html, $modules);
        $this->assertStringNotContainsString('Módulo eliminado', $corrections[0]);
        $this->assertStringContainsString('<div class="t-flash" role="status">', $modules[0]);
        $this->assertStringContainsString('Módulo eliminado.', $modules[0]);
        $this->assertSame(1, substr_count($html, 'Módulo eliminado.'));
    }
}
