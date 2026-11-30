<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * Moving a correction between the kanban stages and setting its two dates: who may, what is stored and audited, bad
 * input, stale cards, and where each action sends the person back to.
 */
class CorrectionStageDatesEndpointsTest extends TrackerTestCase
{
    private function makeApp(): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);
    }

    private function correction(TrackedApp $app, array $attributes = []): Correction
    {
        return Correction::factory()->for($app, 'app')->create($attributes + ['description' => 'Cambiar el logo']);
    }

    /** Signs in a user with this exact name and role. */
    private function signInNamed(string $name, UserRole $role): User
    {
        $company = Company::query()->where('slug', 'segurex')->first() ?? Company::factory()->create(['slug' => 'segurex']);
        $user = User::factory()->for($company)->create(['role' => $role, 'name' => $name]);
        $this->signIn($user, $company);

        return $user;
    }

    private function stageUrl(TrackedApp $app, Correction $correction): string
    {
        return route('apps.corrections.stage', [$app, $correction->id]);
    }

    private function datesUrl(TrackedApp $app, Correction $correction): string
    {
        return route('apps.corrections.dates', [$app, $correction->id]);
    }

    private function auditCount(TrackedApp $app): int
    {
        return AuditEntry::query()->where('app_id', $app->id)->count();
    }

    // --- stage ---------------------------------------------------------------------------

    public function test_an_admin_moves_a_card_between_pending_stages_and_it_is_audited(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put($this->stageUrl($app, $correction), ['stage' => 'iniciada', 'from' => 'sin_empezar'])
            ->assertRedirect(route('apps.show', $app).'#correccion-'.$correction->id)
            ->assertSessionHas('status', 'Movida a «Iniciada».')
            ->assertSessionHas('status_in', 'correcciones');

        $fresh = $correction->fresh();
        $this->assertSame('iniciada', $fresh->getRawOriginal('stage'));
        $this->assertSame('pending', $fresh->getRawOriginal('status'));
        $this->assertSame('stage_changed', AuditEntry::query()->where('app_id', $app->id)->latest('id')->value('event'));
    }

    public function test_dropping_on_desplegada_completes_it_with_today_as_deployment_date(): void
    {
        Carbon::setTestNow('2026-11-20 10:00:00');
        $admin = $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['stage' => 'en_revision']);

        $this->put($this->stageUrl($app, $correction), ['stage' => 'desplegada', 'from' => 'en_revision'])
            ->assertSessionHas('status', 'Movida a «Desplegada».');

        $fresh = $correction->fresh();
        $this->assertSame('done', $fresh->getRawOriginal('status'));
        $this->assertSame($admin->id, $fresh->completed_by_user_id);
        $this->assertSame('2026-11-20', $fresh->deployed_date->format('Y-m-d'));
        $this->assertSame('completed', AuditEntry::query()->where('app_id', $app->id)->latest('id')->value('event'));
    }

    public function test_dragging_out_of_desplegada_reopens_it_into_that_stage(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['status' => 'done', 'deployed_date' => '2026-11-19']);

        $this->put($this->stageUrl($app, $correction), ['stage' => 'iniciada', 'from' => 'desplegada']);

        $fresh = $correction->fresh();
        $this->assertSame('iniciada', $fresh->getRawOriginal('stage'));
        $this->assertSame('pending', $fresh->getRawOriginal('status'));
        $this->assertNull($fresh->deployed_date);
        $this->assertSame('reopened', AuditEntry::query()->where('app_id', $app->id)->latest('id')->value('event'));
    }

    public function test_a_stale_card_is_refused_and_nothing_changes(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['stage' => 'iniciada']);
        $before = $this->auditCount($app);

        $this->put($this->stageUrl($app, $correction), ['stage' => 'en_revision', 'from' => 'sin_empezar'])
            ->assertSessionHas('status', 'Esa tarjeta ya cambió de etapa. Revisa el tablero e inténtalo de nuevo.');

        $this->assertSame('iniciada', $correction->fresh()->getRawOriginal('stage'));
        $this->assertSame($before, $this->auditCount($app));
    }

    public function test_the_same_stage_is_a_neutral_no_op(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);
        $before = $this->auditCount($app);

        $this->put($this->stageUrl($app, $correction), ['stage' => 'sin_empezar'])
            ->assertSessionHas('status', 'Esa corrección ya estaba en esa etapa.');

        $this->assertSame($before, $this->auditCount($app));
    }

    #[DataProvider('badStages')]
    public function test_a_bad_stage_is_refused(mixed $stage): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put($this->stageUrl($app, $correction), ['stage' => $stage])->assertSessionHasErrors('stage');

        $this->assertSame('sin_empezar', $correction->fresh()->getRawOriginal('stage'));
    }

    /** @return array<string, array{mixed}> */
    public static function badStages(): array
    {
        return ['missing' => [null], 'unknown' => ['archivada'], 'status word' => ['done'], 'array' => [['iniciada']], 'upper case' => ['INICIADA']];
    }

    #[DataProvider('stageRoles')]
    public function test_who_may_move_a_card(UserRole $role, bool $ownsTheApp, bool $allowed): void
    {
        $user = $this->signInAs($role);
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'owner_user_id' => $ownsTheApp ? $user->id : null]);
        $correction = $this->correction($app);

        $response = $this->put($this->stageUrl($app, $correction), ['stage' => 'iniciada']);

        if ($allowed) {
            $response->assertRedirect();
            $this->assertSame('iniciada', $correction->fresh()->getRawOriginal('stage'));
        } else {
            $response->assertForbidden();
            $this->assertSame('sin_empezar', $correction->fresh()->getRawOriginal('stage'));
        }
    }

    /** @return array<string, array{UserRole, bool, bool}> */
    public static function stageRoles(): array
    {
        return [
            'admin' => [UserRole::Admin, false, true],
            'gerencia' => [UserRole::Gerencia, false, true],
            'owner of the app' => [UserRole::Owner, true, true],
            'owner of another app' => [UserRole::Owner, false, false],
            'reader' => [UserRole::Reader, false, false],
        ];
    }

    public function test_a_card_of_another_app_is_a_404(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $other = TrackedApp::factory()->create(['code' => 'APP-06']);
        $foreign = $this->correction($other);

        $this->put($this->stageUrl($app, $foreign), ['stage' => 'iniciada'])->assertNotFound();
        $this->assertSame('sin_empezar', $foreign->fresh()->getRawOriginal('stage'));
    }

    public function test_the_board_view_is_kept_after_a_move(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put($this->stageUrl($app, $correction), ['stage' => 'iniciada', 'vista' => 'tablero'])
            ->assertRedirect(route('apps.show', $app).'?vista=tablero#correccion-'.$correction->id);
    }

    // --- dates ---------------------------------------------------------------------------

    public function test_the_assignee_sets_the_delivery_date_even_as_a_reader_and_it_is_audited(): void
    {
        $this->signInNamed('Luis Henao', UserRole::Reader);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['assignee_name' => 'Luis Henao']);

        $this->put($this->datesUrl($app, $correction), ['delivery_date' => '2026-11-28'])
            ->assertRedirect(route('apps.show', $app).'#correccion-'.$correction->id)
            ->assertSessionHas('status', 'Fecha de entrega guardada.');

        $this->assertSame('2026-11-28', $correction->fresh()->delivery_date->format('Y-m-d'));
        $this->assertSame('dates_changed', AuditEntry::query()->where('app_id', $app->id)->latest('id')->value('event'));
    }

    public function test_the_assignee_cannot_set_the_deployment_date(): void
    {
        $this->signInNamed('Luis Henao', UserRole::Reader);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['assignee_name' => 'Luis Henao', 'status' => 'done']);

        $this->put($this->datesUrl($app, $correction), ['deployed_date' => '2026-12-02'])->assertForbidden();
        $this->assertNull($correction->fresh()->deployed_date);
    }

    public function test_someone_who_is_not_the_assignee_cannot_set_the_delivery_date(): void
    {
        $this->signInNamed('Marta Díaz', UserRole::Reader);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['assignee_name' => 'Luis Henao']);

        $this->put($this->datesUrl($app, $correction), ['delivery_date' => '2026-11-28'])->assertForbidden();
        $this->assertNull($correction->fresh()->delivery_date);
    }

    public function test_an_item_without_assignee_takes_the_delivery_date_from_admins_only(): void
    {
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->signInAs(UserRole::Gerencia);
        $this->put($this->datesUrl($app, $correction), ['delivery_date' => '2026-11-28'])->assertForbidden();

        $this->signInAs(UserRole::Admin);
        $this->put($this->datesUrl($app, $correction), ['delivery_date' => '2026-11-28'])->assertRedirect();
        $this->assertSame('2026-11-28', $correction->fresh()->delivery_date->format('Y-m-d'));
    }

    public function test_an_admin_sets_and_clears_the_deployment_date_of_a_deployed_item(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['status' => 'done']);

        $this->put($this->datesUrl($app, $correction), ['deployed_date' => '2026-12-02'])
            ->assertSessionHas('status', 'Fecha de despliegue guardada.');
        $this->assertSame('2026-12-02', $correction->fresh()->deployed_date->format('Y-m-d'));

        $this->put($this->datesUrl($app, $correction), ['deployed_date' => ''])->assertSessionHas('status', 'Fecha de despliegue guardada.');
        $this->assertNull($correction->fresh()->deployed_date);
    }

    public function test_the_deployment_date_is_refused_on_an_item_that_is_not_deployed(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put($this->datesUrl($app, $correction), ['deployed_date' => '2026-12-02'])->assertSessionHasErrors('deployed_date', null, 'correction-'.$correction->id);
        $this->assertNull($correction->fresh()->deployed_date);
    }

    public function test_saving_the_same_date_is_a_neutral_no_op(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['delivery_date' => '2026-11-28']);
        $before = $this->auditCount($app);

        $this->put($this->datesUrl($app, $correction), ['delivery_date' => '2026-11-28'])
            ->assertSessionHas('status', 'Esa fecha ya estaba así.');

        $this->assertSame($before, $this->auditCount($app));
    }

    #[DataProvider('badDates')]
    public function test_a_bad_date_is_refused(mixed $value): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put($this->datesUrl($app, $correction), ['delivery_date' => $value])->assertSessionHasErrors('delivery_date', null, 'correction-'.$correction->id);
        $this->assertNull($correction->fresh()->delivery_date);
    }

    /** @return array<string, array{mixed}> */
    public static function badDates(): array
    {
        return [
            'text' => ['mañana'],
            'other format' => ['28/11/2026'],
            'impossible day' => ['2026-02-30'],
            'too old' => ['1999-12-31'],
            'too far' => ['2101-01-01'],
            'array' => [['2026-11-28']],
            'with time' => ['2026-11-28 10:00:00'],
        ];
    }

    public function test_a_request_with_no_date_is_refused(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put($this->datesUrl($app, $correction), [])->assertSessionHasErrors('delivery_date', null, 'correction-'.$correction->id);
    }

    public function test_a_date_of_a_correction_of_another_app_is_a_404_and_a_guest_is_sent_to_sign_in(): void
    {
        $app = $this->makeApp();
        $other = TrackedApp::factory()->create(['code' => 'APP-06']);
        $foreign = $this->correction($other);

        $this->put($this->datesUrl($app, $foreign), ['delivery_date' => '2026-11-28'])->assertRedirect();
        $this->assertNull($foreign->fresh()->delivery_date);

        $this->signInAs(UserRole::Admin);
        $this->put($this->datesUrl($app, $foreign), ['delivery_date' => '2026-11-28'])->assertNotFound();
    }

    // --- complete, reopen and the redirects ------------------------------------------------

    public function test_complete_and_reopen_through_the_web_move_the_stage(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, ['stage' => 'iniciada']);

        $this->post(route('apps.corrections.complete', [$app, $correction->id]));
        $this->assertSame('desplegada', $correction->fresh()->getRawOriginal('stage'));

        $this->post(route('apps.corrections.reopen', [$app, $correction->id]));
        $this->assertSame('en_revision', $correction->fresh()->getRawOriginal('stage'));
    }

    public function test_deleting_goes_back_to_the_next_item_so_the_page_stays_in_place(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $first = $this->correction($app, ['description' => 'Primera']);
        $second = $this->correction($app, ['description' => 'Segunda']);
        $third = $this->correction($app, ['description' => 'Tercera']);

        // The middle one: the next one is where the person was looking.
        $this->delete(route('apps.corrections.destroy', [$app, $second->id]))
            ->assertRedirect(route('apps.show', $app).'#correccion-'.$third->id);

        // The last one: the previous one.
        $this->delete(route('apps.corrections.destroy', [$app, $third->id]))
            ->assertRedirect(route('apps.show', $app).'#correccion-'.$first->id);

        // The only one left: the card itself.
        $this->delete(route('apps.corrections.destroy', [$app, $first->id]))
            ->assertRedirect(route('apps.show', $app).'#correcciones');
    }

    public function test_the_neighbour_is_looked_up_among_items_of_the_same_status(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $pending = $this->correction($app, ['description' => 'Pendiente']);
        $deployed = $this->correction($app, ['description' => 'Hecha', 'status' => 'done']);
        $other = TrackedApp::factory()->create(['code' => 'APP-06']);
        $this->correction($other);

        $this->delete(route('apps.corrections.destroy', [$app, $pending->id]))
            ->assertRedirect(route('apps.show', $app).'#correcciones');
        $this->assertNotNull($deployed->fresh());
    }

    public function test_the_board_view_is_kept_after_a_delete(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $one = $this->correction($app);
        $two = $this->correction($app);

        $this->delete(route('apps.corrections.destroy', [$app, $one->id]), ['vista' => 'tablero'])
            ->assertRedirect(route('apps.show', $app).'?vista=tablero#correccion-'.$two->id);
    }

    public function test_an_unknown_view_value_is_ignored(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->put($this->stageUrl($app, $correction), ['stage' => 'iniciada', 'vista' => 'https://evil.example'])
            ->assertRedirect(route('apps.show', $app).'#correccion-'.$correction->id);
    }
}
