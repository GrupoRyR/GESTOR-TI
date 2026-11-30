<?php

namespace Tests\Feature\Modules;

use App\Enums\UserRole;
use App\Models\AppModule;
use App\Models\Correction;
use App\Models\TrackedApp;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The "Módulos" card of the detail page, the module select of the correction form and the module label on a
 * correction: what an editor sees, what a reader sees, errors next to the right field, escaping.
 */
class ModuleSectionTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code, 'name' => 'Panel']);
    }

    private function module(TrackedApp $app, string $name = 'Ventas'): AppModule
    {
        return AppModule::factory()->for($app, 'app')->create(['name' => $name]);
    }

    private function html(TrackedApp $app): string
    {
        return $this->get(route('apps.show', $app))->assertOk()->getContent();
    }

    private function section(string $html, string $id): string
    {
        $pattern = $id === 'modulos' ? '/<details id="modulos".*?(?=<details id="detalle")/s' : '/<section id="'.$id.'".*?<\/section>/s';
        $this->assertSame(1, preg_match($pattern, $html, $match), "Section $id not found.");

        return $match[0];
    }

    public function test_an_editor_sees_the_list_with_rename_and_remove_forms_and_the_add_form(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $sales = $this->module($app, 'Ventas');
        $buying = $this->module($app, 'Compras');

        $section = $this->section($this->html($app), 'modulos');

        // Alphabetical: Compras before Ventas.
        $this->assertLessThan(strpos($section, 'value="Ventas"'), strpos($section, 'value="Compras"'));
        $this->assertStringContainsString('<span class="t-module__name">Compras</span>', $section);
        $this->assertStringContainsString('action="'.route('apps.modules.update', [$app, $sales->id]).'"', $section);
        $this->assertStringContainsString('action="'.route('apps.modules.destroy', [$app, $buying->id]).'"', $section);
        $this->assertSame(2, substr_count($section, 'name="_method" value="PUT"'));
        $this->assertSame(2, substr_count($section, 'name="_method" value="DELETE"'));
        $this->assertSame(5, substr_count($section, 'name="_token"'));
        $this->assertStringContainsString('<details id="agregar-modulo" class="t-add">', $section);
        $this->assertStringContainsString('<form method="POST" action="'.route('apps.modules.store', $app).'"', $section);
        $this->assertMatchesRegularExpression('/<input id="modulo-nuevo" name="name" type="text" maxlength="80" required/', $section);
        $this->assertStringContainsString('<span class="t-col__count">2</span>', $section);
        $this->assertStringContainsString('Nombre del módulo Ventas', $section);
        $this->assertStringContainsString('<span class="sr-only">Renombrar el módulo Ventas</span>', $section);
    }

    public function test_an_app_without_modules_says_so_and_the_editor_is_told_what_for(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $section = $this->section($this->html($app), 'modulos');

        $this->assertStringContainsString('Esta aplicación aún no tiene módulos.', $section);
        $this->assertStringContainsString('Agrégalos para poder decir de qué parte es cada corrección.', $section);
        $this->assertStringContainsString('<span class="t-col__count">0</span>', $section);
    }

    public function test_a_reader_sees_the_names_and_counts_but_no_form(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        $module = $this->module($app, 'Ventas');
        Correction::factory()->count(2)->for($app, 'app')->create(['module_id' => $module->id]);

        $html = $this->html($app);
        $section = $this->section($html, 'modulos');

        $this->assertStringContainsString('Ventas', $section);
        $this->assertStringContainsString('2 correcciones pendientes', $section);
        $this->assertStringNotContainsString('<form', $section);
        $this->assertStringNotContainsString('<input', $section);
        $this->assertStringNotContainsString('Agrégalos para poder', $this->section($this->html($this->makeApp('APP-06')), 'modulos'));
        $this->assertStringNotContainsString('name="module_id"', $html);
    }

    public function test_the_count_is_of_pending_corrections_only_with_singular_and_plural(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $sales = $this->module($app, 'Ventas');
        $buying = $this->module($app, 'Compras');
        $none = $this->module($app, 'Almacén');
        Correction::factory()->for($app, 'app')->create(['module_id' => $sales->id]);
        Correction::factory()->done()->for($app, 'app')->create(['module_id' => $sales->id]);
        Correction::factory()->count(2)->for($app, 'app')->create(['module_id' => $buying->id]);

        $section = $this->section($this->html($app), 'modulos');

        $this->assertStringContainsString('1 corrección pendiente', $section);
        $this->assertStringContainsString('2 correcciones pendientes', $section);
        // A module with nothing pending says nothing about it.
        $this->assertStringNotContainsString('0 correcciones pendientes', $section);
        $this->assertSame(2, substr_count($section, 't-module__count'));
        $this->assertNotNull($none);
    }

    public function test_the_correction_form_has_a_module_select_with_the_apps_modules_only(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $sales = $this->module($app, 'Ventas');
        $this->module($this->makeApp('APP-02'), 'Ajeno');

        $form = $this->section($this->html($app), 'correcciones');

        $this->assertMatchesRegularExpression('/<label for="correccion-modulo" class="g-label">Módulo<\/label>/', $form);
        $this->assertStringContainsString('<select id="correccion-modulo" name="module_id" class="g-select"', $form);
        $this->assertStringContainsString('<option value="">Sin módulo</option>', $form);
        $this->assertStringContainsString('<option value="'.$sales->id.'" >Ventas</option>', $form);
        $this->assertStringNotContainsString('Ajeno', $form);
    }

    public function test_without_modules_the_correction_form_has_no_select_and_points_to_the_modules_section(): void
    {
        $this->signInAs(UserRole::Admin);
        $form = $this->section($this->html($this->makeApp()), 'correcciones');

        // No module select (the kind and the responsible selects are always there).
        $this->assertStringNotContainsString('name="module_id"', $form);
        $this->assertStringContainsString('agrega primero sus módulos en la sección Módulos', $form);
    }

    public function test_a_refused_module_keeps_the_typed_text_and_shows_the_error_by_the_select(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $this->module($app, 'Ventas');
        $foreign = $this->module($this->makeApp('APP-02'), 'Ajeno');

        // No assertSessionHasErrors() here: it consumes the flashed errors the page must show.
        $this->post(route('apps.corrections.store', $app), ['description' => 'Texto que se conserva', 'module_id' => $foreign->id])->assertRedirect();
        $form = $this->section($this->html($app), 'correcciones');

        $this->assertStringContainsString('Elige un módulo de esta aplicación o deja «Sin módulo».', $form);
        $this->assertStringContainsString('id="correccion-modulo-error"', $form);
        $this->assertStringContainsString('aria-describedby="correccion-modulo-error"', $form);
        $this->assertStringContainsString('>Texto que se conserva</textarea>', $form);
    }

    public function test_a_correction_shows_its_module_as_a_label_pending_and_done(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app, 'Ventas');
        Correction::factory()->for($app, 'app')->create(['description' => 'Pendiente con módulo', 'module_id' => $module->id]);
        Correction::factory()->done()->for($app, 'app')->create(['description' => 'Hecha con módulo', 'module_id' => $module->id]);
        Correction::factory()->for($app, 'app')->create(['description' => 'Sin ninguno']);

        $section = $this->section($this->html($app), 'correcciones');

        $this->assertSame(2, substr_count($section, '<span class="g-pill t-module-tag"><span class="sr-only">Módulo: </span>Ventas</span>'));
        $this->assertSame(2, substr_count($section, 'class="g-pill t-module-tag"'));
    }

    public function test_a_removed_module_leaves_the_correction_without_a_label(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app, 'Ventas');
        Correction::factory()->for($app, 'app')->create(['description' => 'Sigue aquí', 'module_id' => $module->id]);
        $module->delete();

        $section = $this->section($this->html($app), 'correcciones');

        $this->assertStringContainsString('Sigue aquí', $section);
        $this->assertStringNotContainsString('t-module-tag', $section);
    }

    public function test_the_rename_error_is_shown_next_to_that_modules_row_only(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->module($app, 'Compras');
        $module = $this->module($app, 'Ventas');
        $other = $this->module($app, 'Almacén');

        // No assertSessionHasErrors() here: it consumes the flashed errors the page must show.
        $this->put(route('apps.modules.update', [$app, $module->id]), ['name' => 'Compras'])->assertRedirect();
        $section = $this->section($this->html($app), 'modulos');

        $this->assertSame(1, substr_count($section, 'Esta aplicación ya tiene un módulo con ese nombre.'));
        $this->assertStringContainsString('id="modulo-'.$module->id.'-error"', $section);
        $this->assertStringContainsString('aria-describedby="modulo-'.$module->id.'-error"', $section);
        $this->assertStringNotContainsString('id="modulo-'.$other->id.'-error"', $section);
        // The row keeps what was typed; the add form stays empty.
        // Whitespace-tolerant: the markup's indentation depends on where the card sits in the page.
        $this->assertMatchesRegularExpression('/id="modulo-'.$module->id.'" name="name" type="text" maxlength="80" required class="g-input"\s+value="Compras"/', $section);
        $this->assertStringNotContainsString('id="modulo-nuevo-error"', $section);
    }

    public function test_the_add_error_is_shown_by_the_add_form_with_the_typed_text_kept(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->module($app, 'Ventas');

        $this->post(route('apps.modules.store', $app), ['name' => 'ventas'])->assertRedirect();
        $section = $this->section($this->html($app), 'modulos');

        $this->assertStringContainsString('id="modulo-nuevo-error"', $section);
        $this->assertStringContainsString('aria-describedby="modulo-nuevo-error"', $section);
        $this->assertSame(1, substr_count($section, 'Esta aplicación ya tiene un módulo con ese nombre.'));
        $this->assertMatchesRegularExpression('/id="modulo-nuevo"[^>]*value="ventas"/s', $section);
    }

    public function test_module_names_are_escaped_everywhere_on_the_page(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app, '<script>alert(1)</script>');
        Correction::factory()->for($app, 'app')->create(['module_id' => $module->id]);

        $html = $this->html($app);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_the_page_uses_unique_ids_and_no_inline_styles_with_modules(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        foreach (['Ventas', 'Compras', 'Almacén'] as $name) {
            $this->module($app, $name);
        }

        $html = $this->html($app);

        preg_match_all('/\sid="([^"]+)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1], 'Duplicate ids on the detail page.');
        $this->assertStringNotContainsString(' style=', $this->section($html, 'modulos'));
        $this->assertStringNotContainsString(' style=', $this->section($html, 'correcciones'));
    }

    public function test_another_apps_modules_never_show_on_this_page(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $this->module($app, 'Mío');
        $this->module($this->makeApp('APP-02'), 'Ajeno');

        $this->assertStringNotContainsString('Ajeno', $this->html($app));
    }
}
