<?php

namespace Tests\Feature\Modules;

use App\Enums\UserRole;
use App\Models\AppModule;
use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\TrackedApp;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * Adding, renaming and removing the modules of an app: who may do it, what is stored and audited, what happens
 * with bad names, duplicates, the limit and the ids of other apps.
 */
class ModuleEndpointsTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge(['code' => $code, 'name' => 'Panel'], $attributes));
    }

    private function module(TrackedApp $app, string $name = 'Ventas'): AppModule
    {
        return AppModule::factory()->for($app, 'app')->create(['name' => $name]);
    }

    private function back(TrackedApp $app): string
    {
        return route('apps.show', $app).'#modulos';
    }

    private function auditCount(TrackedApp $app): int
    {
        return AuditEntry::query()->where('app_id', $app->id)->count();
    }

    // --- add ------------------------------------------------------------------------------------

    public function test_an_admin_adds_a_module_and_it_is_audited(): void
    {
        $admin = $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $before = $this->auditCount($app);

        $this->post(route('apps.modules.store', $app), ['name' => "  Ventas \t  web  "])
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Módulo agregado.');

        $module = AppModule::query()->sole();
        $this->assertSame('Ventas web', $module->name);
        $this->assertSame('ventas web', $module->name_key);
        $this->assertSame($app->id, $module->app_id);
        $this->assertSame($before + 1, $this->auditCount($app));
        $entry = AuditEntry::query()->where('app_id', $app->id)->latest('id')->first();
        $this->assertSame('created', $entry->event);
        $this->assertSame($admin->id, $entry->user_id);
    }

    public function test_the_app_cannot_be_chosen_by_the_request(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $other = $this->makeApp('APP-06');

        $this->post(route('apps.modules.store', $app), ['name' => 'Ventas', 'app_id' => $other->id, 'name_key' => 'otro'])->assertRedirect();

        $module = AppModule::query()->sole();
        $this->assertSame($app->id, $module->app_id);
        $this->assertSame('ventas', $module->name_key);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badNames(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'only spaces' => ["  \n\t "],
            'an array' => [['uno', 'dos']],
            'too long' => [str_repeat('a', AppModule::MAX_NAME + 1)],
            'not utf-8' => ["Ven\xB1\xFFtas"],
            'control character' => ["Ven\x07tas"],
        ];
    }

    #[DataProvider('badNames')]
    public function test_a_bad_name_is_refused_and_stores_nothing(mixed $name): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $body = $name === null ? [] : ['name' => $name];

        $this->from(route('apps.show', $app))
            ->post(route('apps.modules.store', $app), $body)
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('name');

        $this->assertSame(0, AppModule::query()->count());
    }

    public function test_a_name_of_exactly_the_limit_is_accepted(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.modules.store', $app), ['name' => str_repeat('á', AppModule::MAX_NAME)])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, AppModule::query()->count());
    }

    public function test_a_duplicate_name_in_the_same_app_is_refused_whatever_the_case(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->module($app, 'Ventas');

        $this->post(route('apps.modules.store', $app), ['name' => 'vENTAS'])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors(['name' => 'Esta aplicación ya tiene un módulo con ese nombre.']);

        $this->assertSame(1, AppModule::query()->count());
    }

    public function test_the_same_name_is_fine_in_another_app(): void
    {
        $this->signInAs(UserRole::Admin);
        $this->module($this->makeApp('APP-01'), 'Ventas');
        $app = $this->makeApp('APP-02');

        $this->post(route('apps.modules.store', $app), ['name' => 'Ventas'])->assertSessionHasNoErrors();

        $this->assertSame(2, AppModule::query()->count());
    }

    public function test_an_app_holds_at_most_the_limit_of_modules(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        foreach (range(1, AppModule::MAX_PER_APP) as $i) {
            $this->module($app, "Módulo $i");
        }

        $this->post(route('apps.modules.store', $app), ['name' => 'Uno más'])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('name');

        $this->assertSame(AppModule::MAX_PER_APP, AppModule::query()->count());
    }

    // --- rename ---------------------------------------------------------------------------------

    public function test_renaming_changes_the_name_and_is_audited_with_both_names(): void
    {
        $user = $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $module = $this->module($app, 'Ventas');
        $before = $this->auditCount($app);

        $this->put(route('apps.modules.update', [$app, $module->id]), ['name' => 'Ventas web'])
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Módulo renombrado.');

        $this->assertSame('Ventas web', $module->fresh()->name);
        $this->assertSame($before + 1, $this->auditCount($app));
        $entry = AuditEntry::query()->where('app_id', $app->id)->latest('id')->first();
        $this->assertSame('renamed', $entry->event);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('Ventas', $entry->old_values['name']);
        $this->assertSame('Ventas web', $entry->new_values['name']);
    }

    public function test_changing_only_the_case_of_a_name_is_a_rename_not_a_duplicate(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app, 'ventas');

        $this->put(route('apps.modules.update', [$app, $module->id]), ['name' => 'Ventas'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Módulo renombrado.');

        $this->assertSame('Ventas', $module->fresh()->name);
    }

    public function test_renaming_to_the_same_name_changes_nothing_and_is_not_audited(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app, 'Ventas');
        $count = $this->auditCount($app);

        $this->put(route('apps.modules.update', [$app, $module->id]), ['name' => ' Ventas '])
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'El módulo ya se llamaba así.');

        $this->assertSame($count, $this->auditCount($app));
    }

    public function test_renaming_to_the_name_of_another_module_is_refused_in_that_modules_error_bag(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $this->module($app, 'Compras');
        $module = $this->module($app, 'Ventas');

        $this->put(route('apps.modules.update', [$app, $module->id]), ['name' => 'compras'])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrorsIn('module-'.$module->id, 'name');

        $this->assertSame('Ventas', $module->fresh()->name);
    }

    // --- remove ---------------------------------------------------------------------------------

    public function test_removing_a_module_keeps_its_corrections_without_a_module_and_is_audited(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $module = $this->module($app, 'Ventas');
        $correction = Correction::factory()->for($app, 'app')->create(['module_id' => $module->id]);

        $this->delete(route('apps.modules.destroy', [$app, $module->id]))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Módulo eliminado. Sus correcciones se conservaron, ahora sin módulo.');

        $this->assertSame(0, AppModule::query()->count());
        $this->assertNull($correction->fresh()->module_id);
        $entry = AuditEntry::query()->where('app_id', $app->id)->latest('id')->first();
        $this->assertSame('deleted', $entry->event);
        $this->assertSame('Ventas', $entry->old_values['name']);
    }

    // --- who may --------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function actions(): array
    {
        return ['add' => ['add'], 'rename' => ['rename'], 'remove' => ['remove']];
    }

    private function hit(string $action, TrackedApp $app, AppModule $module): TestResponse
    {
        return match ($action) {
            'add' => $this->post(route('apps.modules.store', $app), ['name' => 'Nuevo']),
            'rename' => $this->put(route('apps.modules.update', [$app, $module->id]), ['name' => 'Renombrado']),
            'remove' => $this->delete(route('apps.modules.destroy', [$app, $module->id])),
        };
    }

    #[DataProvider('actions')]
    public function test_admin_and_gerencia_may_use_every_endpoint_on_any_app(string $action): void
    {
        foreach ([UserRole::Admin, UserRole::Gerencia] as $role) {
            $this->signInAs($role);
            $app = $this->makeApp('APP-'.random_int(100, 99999));

            $this->hit($action, $app, $this->module($app))->assertRedirect($this->back($app));
        }
    }

    #[DataProvider('actions')]
    public function test_an_owner_may_use_every_endpoint_on_their_own_app_only(string $action): void
    {
        $owner = $this->signInAs(UserRole::Owner);
        $mine = $this->makeApp('APP-01', ['owner_user_id' => $owner->id]);
        $other = $this->makeApp('APP-02');

        $this->hit($action, $mine, $this->module($mine))->assertRedirect($this->back($mine));
        $this->hit($action, $other, $this->module($other))->assertForbidden();
    }

    #[DataProvider('actions')]
    public function test_a_reader_gets_403_and_changes_nothing(string $action): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        $module = $this->module($app, 'Intacto');
        $audit = AuditEntry::query()->count();

        $this->hit($action, $app, $module)->assertForbidden();

        $this->assertSame(1, AppModule::query()->count());
        $this->assertSame('Intacto', $module->fresh()->name);
        $this->assertSame($audit, AuditEntry::query()->count());
    }

    #[DataProvider('actions')]
    public function test_a_guest_is_sent_to_the_sign_in(string $action): void
    {
        $app = $this->makeApp();

        $this->hit($action, $app, $this->module($app))->assertRedirect('/login');

        $this->assertSame(1, AppModule::query()->count());
    }

    public function test_a_module_of_another_app_is_a_404_for_rename_and_remove(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $foreign = $this->module($this->makeApp('APP-02'), 'Ajeno');

        $this->put(route('apps.modules.update', [$app, $foreign->id]), ['name' => 'Robado'])->assertNotFound();
        $this->put(route('apps.modules.update', [$app, $foreign->id]), ['name' => ''])->assertNotFound();
        $this->delete(route('apps.modules.destroy', [$app, $foreign->id]))->assertNotFound();
        $this->put(route('apps.modules.update', [$app, 99999]), ['name' => 'X'])->assertNotFound();

        $this->assertSame('Ajeno', $foreign->fresh()->name);
    }

    public function test_a_non_numeric_id_does_not_match_a_route(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->delete('/apps/'.$app->code.'/modulos/abc')->assertNotFound();
    }

    // --- routes ---------------------------------------------------------------------------------

    public function test_every_write_route_is_throttled_like_the_other_app_writes(): void
    {
        foreach ([
            'apps.modules.store' => ['POST', 'apps/{app}/modulos'],
            'apps.modules.update' => ['PUT', 'apps/{app}/modulos/{moduleId}'],
            'apps.modules.destroy' => ['DELETE', 'apps/{app}/modulos/{moduleId}'],
        ] as $name => [$method, $uri]) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertContains($method, $route->methods(), $name);
            $this->assertSame($uri, $route->uri(), $name);
            $this->assertContains('throttle:app-writes', $route->gatherMiddleware(), $name);
        }
    }

    public function test_the_sixty_first_write_in_a_minute_is_refused(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        foreach (range(1, 60) as $i) {
            $this->post(route('apps.modules.store', $app), ['name' => "Módulo $i"])->assertRedirect();
            if ($i % 40 === 0) {
                AppModule::query()->where('app_id', $app->id)->delete();
            }
        }

        $this->post(route('apps.modules.store', $app), ['name' => 'Uno más'])->assertStatus(429);
    }
}
