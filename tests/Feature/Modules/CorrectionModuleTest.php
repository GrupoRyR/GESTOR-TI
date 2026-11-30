<?php

namespace Tests\Feature\Modules;

use App\Enums\UserRole;
use App\Models\AppModule;
use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\TrackedApp;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * A correction may be about one module of its own app: what is accepted, what is refused and what happens
 * when the module goes away.
 */
class CorrectionModuleTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code, 'name' => 'Panel']);
    }

    private function module(TrackedApp $app, string $name = 'Ventas'): AppModule
    {
        return AppModule::factory()->for($app, 'app')->create(['name' => $name]);
    }

    private function back(TrackedApp $app): string
    {
        return route('apps.show', $app).'#correcciones';
    }

    public function test_a_correction_can_be_about_a_module_of_its_app_and_the_audit_keeps_the_module_name(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app);

        $this->post(route('apps.corrections.store', $app), ['description' => 'Cambiar el logo', 'module_id' => (string) $module->id])
            ->assertRedirect($this->back($app))->assertSessionHasNoErrors();

        $correction = Correction::query()->sole();
        $this->assertSame($module->id, $correction->module_id);
        $this->assertSame('Ventas', $correction->module->name);
        $entry = AuditEntry::query()->where('auditable_type', $correction->getMorphClass())->sole();
        $this->assertSame($module->id, $entry->new_values['module_id']);
        $this->assertSame('Ventas', $entry->new_values['module']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function noModule(): array
    {
        return ['absent' => [null], 'empty (Sin módulo)' => ['']];
    }

    #[DataProvider('noModule')]
    public function test_a_correction_without_a_module_is_about_the_app_as_a_whole(mixed $value): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->module($app);
        $body = ['description' => 'General'] + ($value === null ? [] : ['module_id' => $value]);

        $this->post(route('apps.corrections.store', $app), $body)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNull(Correction::query()->sole()->module_id);
    }

    public function test_a_module_of_another_app_is_refused(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $foreign = $this->module($this->makeApp('APP-02'), 'Ajeno');

        $this->post(route('apps.corrections.store', $app), ['description' => 'Texto', 'module_id' => $foreign->id])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('module_id');

        $this->assertSame(0, Correction::query()->count());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badModules(): array
    {
        return [
            'unknown id' => ['99999'],
            'zero' => ['0'],
            'negative' => ['-1'],
            'text' => ['ventas'],
            'decimal' => ['1.5'],
            'huge number' => [str_repeat('9', 40)],
            'an array' => [['1']],
        ];
    }

    #[DataProvider('badModules')]
    public function test_a_module_that_is_not_one_of_the_apps_is_refused_and_stores_nothing(mixed $value): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->module($app);

        $this->post(route('apps.corrections.store', $app), ['description' => 'Texto', 'module_id' => $value])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('module_id');

        $this->assertSame(0, Correction::query()->count());
    }

    public function test_removing_the_module_leaves_the_correction_without_a_module(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app);
        $this->post(route('apps.corrections.store', $app), ['description' => 'Texto', 'module_id' => $module->id]);

        $this->delete(route('apps.modules.destroy', [$app, $module->id]))->assertRedirect();

        $correction = Correction::query()->sole();
        $this->assertNull($correction->module_id);
        $this->assertSame('Texto', $correction->description);
    }

    public function test_completing_a_correction_keeps_its_module(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app);
        $correction = Correction::factory()->for($app, 'app')->create(['module_id' => $module->id]);

        $this->post(route('apps.corrections.complete', [$app, $correction->id]))->assertRedirect();

        $this->assertSame($module->id, $correction->fresh()->module_id);
        $this->assertTrue($correction->fresh()->isDone());
    }
}
