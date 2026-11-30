<?php

namespace Tests\Feature\GestionIa;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\GestionIaTask;
use App\Models\Setting;
use App\Models\User;
use App\Support\GestionIa\PanelViewer;
use App\Support\Settings;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * G4b «Mis pendientes»: the owner's manual to-dos copied from the hub. Only the one owner account (an Admin, signed in
 * with a valid identity) sees the screen and its link and marks a task «Hecho»; everyone else, other Admins included,
 * gets 404, and with no owner set nobody sees it. Invented tasks only.
 */
class GestionIaTasksScreenTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    private Company $segurex;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
        $this->segurex = Company::factory()->create(['slug' => 'segurex', 'tenant_id' => '11111111-1111-4111-8111-111111111111']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    private function makeOwner(User $user): void
    {
        Setting::query()->updateOrCreate(['key' => Settings::GESTION_IA_OWNER], ['value' => (string) $user->id]);
    }

    private function signedInOwner(): User
    {
        $user = User::factory()->admin()->create();
        $this->makeOwner($user);
        $this->signIn($user, $this->segurex);

        return $user;
    }

    private function signedInAs(string $role): User
    {
        $user = User::factory()->{$role}()->create();
        $this->signIn($user, $this->segurex);

        return $user;
    }

    private function assertHidden(GestionIaTask $task): void
    {
        $this->get(route('gestion-ia.tasks.index'))->assertNotFound();
        $this->put(route('gestion-ia.tasks.done', $task->id))->assertNotFound();
        $this->assertSame(GestionIaTask::STATUS_PENDING, $task->fresh()->status);
    }

    // ---- Who sees it ------------------------------------------------------------------------------------------------

    public function test_the_owner_sees_the_screen_the_tab_and_the_bar_link(): void
    {
        $this->signedInOwner();
        GestionIaTask::factory()->create(['title' => 'Dar el alias SSH del servidor de pruebas']);

        $this->get(route('gestion-ia.tasks.index'))->assertOk()
            ->assertSee('Mis pendientes')
            ->assertSee('Dar el alias SSH del servidor de pruebas');

        // The bar and the module's tabs link to it on the other Gestión IA screens.
        $this->get(route('gestion-ia.deployments.index'))->assertOk()
            ->assertSee(route('gestion-ia.tasks.index'), false);
        $this->get(route('home'))->assertOk()->assertSee(route('gestion-ia.tasks.index'), false);
    }

    public function test_another_admin_gerencia_and_a_reader_get_404_and_never_see_the_link(): void
    {
        $owner = User::factory()->admin()->create();
        $this->makeOwner($owner);
        $task = GestionIaTask::factory()->create();

        foreach (['admin', 'gerencia', 'reader'] as $role) {
            $this->signedInAs($role);

            $this->assertHidden($task);
            $this->get(route('home'))->assertOk()->assertDontSee(route('gestion-ia.tasks.index'), false);
            if ($role !== 'reader') {
                $this->get(route('gestion-ia.deployments.index'))->assertOk()->assertDontSee(route('gestion-ia.tasks.index'), false);
            }
        }
    }

    public function test_a_member_only_panel_session_gets_404(): void
    {
        $owner = User::factory()->admin()->create();
        $this->makeOwner($owner);
        $task = GestionIaTask::factory()->create();

        $this->withSession([PanelViewer::SESSION_KEY => [
            'email' => 'laura@example.test', 'name' => 'Laura Méndez', 'tenant_id' => $this->segurex->tenant_id,
            'object_id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'started_at' => now()->getTimestamp(),
        ]]);

        $this->assertHidden($task);
    }

    public function test_with_no_owner_set_everyone_gets_404_the_would_be_owner_included(): void
    {
        $task = GestionIaTask::factory()->create();
        $this->signedInAs('admin');

        $this->assertHidden($task);
        $this->get(route('gestion-ia.deployments.index'))->assertOk()->assertDontSee(route('gestion-ia.tasks.index'), false);
    }

    public function test_an_owner_demoted_from_admin_gets_404(): void
    {
        $owner = $this->signedInOwner();
        $task = GestionIaTask::factory()->create();
        $owner->forceFill(['role' => UserRole::Gerencia])->save();

        $this->assertHidden($task);
    }

    public function test_a_stored_owner_value_that_is_not_an_id_counts_as_no_owner(): void
    {
        $user = User::factory()->admin()->create();
        Setting::query()->create(['key' => Settings::GESTION_IA_OWNER, 'value' => ' '.$user->id]);
        $this->signIn($user, $this->segurex);

        $this->assertHidden(GestionIaTask::factory()->create());
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $owner = User::factory()->admin()->create();
        $this->makeOwner($owner);
        $task = GestionIaTask::factory()->create();

        $this->get(route('gestion-ia.tasks.index'))->assertRedirect('/login');
        $this->put(route('gestion-ia.tasks.done', $task->id))->assertRedirect('/login');
        $this->assertSame(GestionIaTask::STATUS_PENDING, $task->fresh()->status);
    }

    public function test_the_owner_with_an_invalid_identity_is_signed_out(): void
    {
        $owner = User::factory()->admin()->create();
        $this->makeOwner($owner);
        $this->actingAs($owner);

        $this->get(route('gestion-ia.tasks.index'))->assertRedirect(route('login'));
    }

    // ---- The screen -------------------------------------------------------------------------------------------------

    public function test_tasks_are_grouped_by_office_easiest_first(): void
    {
        $this->signedInOwner();
        GestionIaTask::factory()->create(['external_id' => 'p-b', 'office' => 'portal', 'title' => 'Portal nivel dos', 'level' => 2, 'minutes' => 10]);
        GestionIaTask::factory()->create(['external_id' => 'p-c', 'office' => 'portal', 'title' => 'Portal uno c', 'level' => 1, 'minutes' => 30]);
        GestionIaTask::factory()->create(['external_id' => 'p-a', 'office' => 'portal', 'title' => 'Portal uno a', 'level' => 1, 'minutes' => 30]);
        GestionIaTask::factory()->create(['external_id' => 'z-1', 'office' => 'zeta', 'title' => 'Zeta difícil', 'level' => 3, 'minutes' => 1]);
        GestionIaTask::factory()->create(['external_id' => 'c-1', 'office' => 'cartera', 'title' => 'Cartera rápida', 'level' => 1, 'minutes' => 5]);
        GestionIaTask::factory()->create(['external_id' => 'b-1', 'office' => 'bodega', 'title' => 'Bodega uno', 'level' => 1, 'minutes' => 30]);

        $this->get(route('gestion-ia.tasks.index'))->assertOk()->assertSeeInOrder([
            'cartera', 'Cartera rápida',
            // Same easiest task (level 1, 30 min): by office name.
            'bodega', 'Bodega uno',
            'portal', 'Portal uno a', 'Portal uno c', 'Portal nivel dos',
            'zeta', 'Zeta difícil',
        ]);
    }

    public function test_a_task_shows_its_minutes_what_it_unblocks_its_level_and_its_steps(): void
    {
        $this->signedInOwner();
        GestionIaTask::factory()->create([
            'title' => 'Crear el token del puente', 'minutes' => 15, 'level' => 2,
            'unblocks' => 'Publicar las tareas en el Tracker',
            'steps' => ['Abrir una consola en el servidor', 'Copiar el token una sola vez'],
            'why' => 'Sin token el centro no puede publicar.',
        ]);

        $this->get(route('gestion-ia.tasks.index'))->assertOk()
            ->assertSee('15 min')
            ->assertSee('Desbloquea: Publicar las tareas en el Tracker')
            ->assertSee('Nivel 2')
            ->assertSeeInOrder(['Abrir una consola en el servidor', 'Copiar el token una sola vez', 'Sin token el centro no puede publicar.'])
            // One open at a time: the disclosures share a name (an exclusive accordion).
            ->assertSee('<details class="t-task__steps" name="pendientes-pasos"', false);
    }

    public function test_done_tasks_are_hidden(): void
    {
        $this->signedInOwner();
        GestionIaTask::factory()->create(['title' => 'Tarea pendiente visible']);
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_HUB)->create(['title' => 'Hecha por el centro']);
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_TRACKER)->create(['title' => 'Hecha desde el Tracker']);

        $this->get(route('gestion-ia.tasks.index'))->assertOk()
            ->assertSee('Tarea pendiente visible')
            ->assertDontSee('Hecha por el centro')
            ->assertDontSee('Hecha desde el Tracker');
    }

    public function test_texts_are_escaped_and_steps_keep_their_line_breaks(): void
    {
        $this->signedInOwner();
        GestionIaTask::factory()->create([
            'office' => 'cartera',
            'title' => 'Revisar <script>alert(1)</script> título',
            'unblocks' => '<b>negrita</b> desbloquea',
            'steps' => ["Primera línea\n<img src=x onerror=alert(2)>segunda línea", '<a href="https://example.test">enlace</a>'],
            'why' => '<script>alert(3)</script> porque sí',
        ]);

        $response = $this->get(route('gestion-ia.tasks.index'))->assertOk();
        $html = $response->getContent();

        $this->assertStringNotContainsString('<script>alert(', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b>negrita</b>', $html);
        $this->assertStringNotContainsString('<a href="https://example.test">', $html);
        $response->assertSee('Revisar &lt;script&gt;alert(1)&lt;/script&gt; título', false)
            ->assertSee("Primera línea\n&lt;img src=x onerror=alert(2)&gt;segunda línea", false)
            ->assertSee('&lt;script&gt;alert(3)&lt;/script&gt; porque sí', false)
            ->assertSee('&lt;b&gt;negrita&lt;/b&gt; desbloquea', false);
    }

    public function test_the_empty_state(): void
    {
        $this->signedInOwner();
        GestionIaTask::factory()->done(GestionIaTask::DONE_BY_HUB)->create();

        $this->get(route('gestion-ia.tasks.index'))->assertOk()
            ->assertSee('No tienes pendientes.')
            ->assertDontSee('<details class="t-task__steps"', false);
    }

    public function test_a_get_on_the_screen_changes_nothing(): void
    {
        $this->signedInOwner();
        $task = GestionIaTask::factory()->create();
        $before = $task->fresh()->getAttributes();
        $audits = AuditEntry::query()->count();

        $this->get(route('gestion-ia.tasks.index'))->assertOk();

        $this->assertSame($before, $task->fresh()->getAttributes());
        $this->assertSame($audits, AuditEntry::query()->count());
    }

    // ---- «Hecho» ----------------------------------------------------------------------------------------------------

    public function test_hecho_marks_the_task_done_by_the_tracker_and_audits_it(): void
    {
        $owner = $this->signedInOwner();
        $task = GestionIaTask::factory()->create(['title' => 'Dar el alias SSH']);
        $this->travelTo(now()->startOfMinute());

        $this->from(route('gestion-ia.tasks.index'))
            ->put(route('gestion-ia.tasks.done', $task->id))
            ->assertRedirect(route('gestion-ia.tasks.index'))
            ->assertSessionHas('status');

        $task->refresh();
        $this->assertSame(GestionIaTask::STATUS_DONE, $task->status);
        $this->assertSame(GestionIaTask::DONE_BY_TRACKER, $task->done_by);
        $this->assertTrue($task->done_at->equalTo(now()));
        $this->assertNull($task->taken_at);

        $entry = AuditEntry::query()->where('auditable_type', $task->getMorphClass())->sole();
        $this->assertSame('done', $entry->event);
        $this->assertSame($task->id, (int) $entry->auditable_id);
        $this->assertSame($owner->id, (int) $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertSame(['status' => 'pending'], $entry->old_values);
        $this->assertSame(['status' => 'done', 'done_by' => 'tracker'], $entry->new_values);

        $this->get(route('gestion-ia.tasks.index'))->assertOk()->assertDontSee('Dar el alias SSH');
    }

    public function test_a_second_put_changes_nothing(): void
    {
        $this->signedInOwner();
        $task = GestionIaTask::factory()->create();
        $this->put(route('gestion-ia.tasks.done', $task->id))->assertRedirect();
        $after = $task->fresh()->getAttributes();

        $this->travel(5)->minutes();
        $this->put(route('gestion-ia.tasks.done', $task->id))->assertRedirect();

        $this->assertSame($after, $task->fresh()->getAttributes());
        $this->assertSame(1, AuditEntry::query()->where('auditable_type', $task->getMorphClass())->count());
    }

    public function test_a_task_done_by_the_hub_stays_as_it_is(): void
    {
        $this->signedInOwner();
        $task = GestionIaTask::factory()->done(GestionIaTask::DONE_BY_HUB)->create();
        $before = $task->fresh()->getAttributes();

        $this->put(route('gestion-ia.tasks.done', $task->id))->assertRedirect();

        $this->assertSame($before, $task->fresh()->getAttributes());
        $this->assertSame(0, AuditEntry::query()->where('auditable_type', $task->getMorphClass())->count());
    }

    public function test_an_unknown_id_gives_404_and_a_get_is_not_allowed(): void
    {
        $this->signedInOwner();
        $task = GestionIaTask::factory()->create();

        $this->put(route('gestion-ia.tasks.done', $task->id + 1000))->assertNotFound();
        $this->put('/gestion-ia/pendientes/abc/hecho')->assertNotFound();
        $this->get(route('gestion-ia.tasks.done', $task->id))->assertStatus(405);
        $this->assertSame(GestionIaTask::STATUS_PENDING, $task->fresh()->status);
    }

    public function test_hecho_requires_the_csrf_token(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->signedInOwner();
        $task = GestionIaTask::factory()->create();

        $this->put(route('gestion-ia.tasks.done', $task->id))->assertStatus(419);
        $this->assertSame(GestionIaTask::STATUS_PENDING, $task->fresh()->status);
    }

    public function test_the_hecho_button_uses_the_page_confirmation_dialog(): void
    {
        $this->signedInOwner();
        GestionIaTask::factory()->create(['title' => 'Crear el token del puente']);

        $this->get(route('gestion-ia.tasks.index'))->assertOk()
            ->assertSee('data-confirm-dialog', false)
            ->assertSee('data-confirm-title="¿Marcar esta tarea como hecha?"', false)
            ->assertSee('data-confirm-quote="Crear el token del puente"', false)
            ->assertSee('name="_method" value="PUT"', false);
    }
}
