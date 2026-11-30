<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Http\Controllers\CorrectionController;
use App\Http\Requests\StoreCorrectionRequest;
use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * Adding, completing, reopening and deleting corrections: who may do it, what is stored and audited,
 * what happens with bad input, repeated clicks and ids of other apps.
 */
class CorrectionEndpointsTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge(['code' => $code, 'name' => 'Gestor Cartera'], $attributes));
    }

    private function correction(TrackedApp $app, string $description = 'Cambiar el logo', bool $done = false): Correction
    {
        $factory = Correction::factory()->for($app, 'app');

        return ($done ? $factory->done() : $factory)->create(['description' => $description]);
    }

    private function back(TrackedApp $app): string
    {
        return route('apps.show', $app).'#correcciones';
    }

    private function auditCount(TrackedApp $app): int
    {
        return AuditEntry::query()->where('app_id', $app->id)->count();
    }

    // --- add ----------------------------------------------------------------------------

    public function test_an_admin_adds_a_pending_correction_by_name_and_it_is_audited(): void
    {
        $admin = $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $before = $this->auditCount($app);

        $this->post(route('apps.corrections.store', $app), ['description' => '  Cambiar el logo  '])
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Corrección agregada.');

        $correction = Correction::query()->sole();
        $this->assertSame('Cambiar el logo', $correction->description);
        $this->assertSame($app->id, $correction->app_id);
        $this->assertSame('pending', $correction->getRawOriginal('status'));
        $this->assertSame($admin->id, $correction->created_by_user_id);
        $this->assertNull($correction->completed_by_user_id);
        $this->assertSame($before + 1, $this->auditCount($app));
        $entry = AuditEntry::query()->where('app_id', $app->id)->latest('id')->first();
        $this->assertSame('created', $entry->event);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame('Cambiar el logo', $entry->new_values['description']);
    }

    public function test_line_breaks_are_stored_as_one_character_each(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => "Primera\r\nSegunda"])->assertRedirect();

        $this->assertSame("Primera\nSegunda", Correction::query()->sole()->description);
    }

    public function test_the_app_status_and_author_cannot_be_chosen_by_the_request(): void
    {
        $user = $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $other = $this->makeApp('APP-06');

        $this->post(route('apps.corrections.store', $app), [
            'description' => 'Texto', 'app_id' => $other->id, 'status' => 'done', 'created_by_user_id' => 999, 'completed_by_user_id' => 999,
        ])->assertRedirect();

        $correction = Correction::query()->sole();
        $this->assertSame($app->id, $correction->app_id);
        $this->assertSame('pending', $correction->getRawOriginal('status'));
        $this->assertSame($user->id, $correction->created_by_user_id);
        $this->assertNull($correction->completed_by_user_id);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badTexts(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'only spaces' => ["  \n\t "],
            'an array' => [['uno', 'dos']],
            'too long' => [str_repeat('a', StoreCorrectionRequest::MAX_LENGTH + 1)],
            'not utf-8' => ["Texto \xB1\xFF roto"],
        ];
    }

    #[DataProvider('badTexts')]
    public function test_a_bad_text_is_refused_with_a_message_and_stores_nothing(mixed $text): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $body = $text === null ? [] : ['description' => $text];

        $this->from(route('apps.show', $app))
            ->post(route('apps.corrections.store', $app), $body)
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('description');

        $this->assertSame(0, Correction::query()->count());
    }

    public function test_a_text_of_exactly_the_limit_is_accepted(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => str_repeat('á', StoreCorrectionRequest::MAX_LENGTH)])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, Correction::query()->count());
    }

    public function test_the_error_is_shown_inline_next_to_the_form_with_the_typed_text_kept(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $long = str_repeat('x', StoreCorrectionRequest::MAX_LENGTH + 1);

        // No assertSessionHasErrors() here: it consumes the flashed errors the page must show.
        $this->post(route('apps.corrections.store', $app), ['description' => $long])->assertRedirect();
        $html = $this->get(route('apps.show', $app))->getContent();

        $this->assertStringContainsString('id="correccion-error"', $html);
        $this->assertStringContainsString('aria-describedby="correccion-error"', $html);
        $this->assertStringContainsString('La corrección no puede superar 1000 caracteres.', $html);
        $this->assertStringContainsString('>'.$long.'</textarea>', $html);
    }

    public function test_an_app_holds_at_most_the_limit_of_corrections(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::factory()->count(CorrectionController::MAX_PER_APP)->for($app, 'app')->create();

        $this->post(route('apps.corrections.store', $app), ['description' => 'Una más'])
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors('description');

        $this->assertSame(CorrectionController::MAX_PER_APP, Correction::query()->count());
    }

    // --- complete, reopen, delete ------------------------------------------------------

    public function test_completing_records_who_and_when_and_is_audited(): void
    {
        $user = $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp();
        $correction = $this->correction($app);
        $before = $this->auditCount($app);

        $this->post(route('apps.corrections.complete', [$app, $correction->id]))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Corrección marcada como completada.');

        $done = $correction->fresh();
        $this->assertTrue($done->isDone());
        $this->assertSame($user->id, $done->completed_by_user_id);
        $this->assertNotNull($done->completed_at);
        $this->assertSame($before + 1, $this->auditCount($app));
        $entry = AuditEntry::query()->where('app_id', $app->id)->latest('id')->first();
        $this->assertSame('completed', $entry->event);
        $this->assertSame($user->id, $entry->user_id);
    }

    public function test_completing_twice_is_harmless_and_audited_once(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->post(route('apps.corrections.complete', [$app, $correction->id]));
        $completedAt = $correction->fresh()->completed_at;
        $count = $this->auditCount($app);
        $this->post(route('apps.corrections.complete', [$app, $correction->id]))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Esa corrección ya estaba completada.');

        $this->assertSame($count, $this->auditCount($app));
        $this->assertEquals($completedAt, $correction->fresh()->completed_at);
    }

    public function test_reopening_clears_who_and_when_and_is_audited(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, done: true);
        $before = $this->auditCount($app);

        $this->post(route('apps.corrections.reopen', [$app, $correction->id]))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Corrección reabierta.');

        $open = $correction->fresh();
        $this->assertFalse($open->isDone());
        $this->assertNull($open->completed_at);
        $this->assertNull($open->completed_by_user_id);
        $this->assertSame($before + 1, $this->auditCount($app));
        $this->assertSame('reopened', AuditEntry::query()->where('app_id', $app->id)->latest('id')->value('event'));
    }

    public function test_reopening_a_pending_one_is_harmless(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);
        $count = $this->auditCount($app);

        $this->post(route('apps.corrections.reopen', [$app, $correction->id]))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Esa corrección ya estaba pendiente.');

        $this->assertSame($count, $this->auditCount($app));
    }

    public function test_deleting_removes_it_and_leaves_its_text_in_the_history(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app, 'Cambiar el logo');

        $this->delete(route('apps.corrections.destroy', [$app, $correction->id]))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Corrección eliminada.');

        $this->assertSame(0, Correction::query()->count());
        $entry = AuditEntry::query()->where('app_id', $app->id)->latest('id')->first();
        $this->assertSame('deleted', $entry->event);
        $this->assertSame('Cambiar el logo', $entry->old_values['description']);
        $this->get(route('apps.show', $app))->assertSee('Eliminó una corrección')->assertSee('Cambiar el logo');
    }

    // --- who may ---------------------------------------------------------------------------

    /**
     * Every write endpoint of a correction, as a way to call it.
     *
     * @return array<string, array{0: string}>
     */
    public static function actions(): array
    {
        return ['add' => ['add'], 'complete' => ['complete'], 'reopen' => ['reopen'], 'delete' => ['delete']];
    }

    private function hit(string $action, TrackedApp $app, Correction $correction): TestResponse
    {
        return match ($action) {
            'add' => $this->post(route('apps.corrections.store', $app), ['description' => 'Texto nuevo']),
            'complete' => $this->post(route('apps.corrections.complete', [$app, $correction->id])),
            'reopen' => $this->post(route('apps.corrections.reopen', [$app, $correction->id])),
            'delete' => $this->delete(route('apps.corrections.destroy', [$app, $correction->id])),
        };
    }

    #[DataProvider('actions')]
    public function test_admin_and_gerencia_may_use_every_endpoint_on_any_app(string $action): void
    {
        foreach ([UserRole::Admin, UserRole::Gerencia] as $role) {
            $this->signInAs($role);
            $app = $this->makeApp('APP-'.random_int(100, 99999));
            $correction = $this->correction($app, done: $action === 'reopen');

            $this->hit($action, $app, $correction)->assertRedirect($this->back($app));
        }
    }

    #[DataProvider('actions')]
    public function test_an_owner_may_use_every_endpoint_on_their_own_app_only(string $action): void
    {
        $owner = $this->signInAs(UserRole::Owner);
        $mine = $this->makeApp('APP-01', ['owner_user_id' => $owner->id]);
        $other = $this->makeApp('APP-02');
        $myCorrection = $this->correction($mine, done: $action === 'reopen');
        $otherCorrection = $this->correction($other, done: $action === 'reopen');

        $this->hit($action, $mine, $myCorrection)->assertRedirect($this->back($mine));
        $this->hit($action, $other, $otherCorrection)->assertForbidden();
    }

    #[DataProvider('actions')]
    public function test_a_reader_gets_403_and_changes_nothing(string $action): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        $correction = $this->correction($app, 'Intacta', done: $action === 'reopen');
        $before = $correction->fresh()->getAttributes();
        $count = Correction::query()->count();
        $audit = AuditEntry::query()->count();

        $this->hit($action, $app, $correction)->assertForbidden();

        $this->assertSame($count, Correction::query()->count());
        $this->assertSame($audit, AuditEntry::query()->count());
        $this->assertEquals($before, $correction->fresh()->getAttributes());
    }

    #[DataProvider('actions')]
    public function test_a_guest_is_sent_to_the_sign_in(string $action): void
    {
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->hit($action, $app, $correction)->assertRedirect('/login');

        $this->assertSame(1, Correction::query()->count());
    }

    // --- ids ----------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function idActions(): array
    {
        return ['complete' => ['complete'], 'reopen' => ['reopen'], 'delete' => ['delete']];
    }

    #[DataProvider('idActions')]
    public function test_an_unknown_correction_is_a_404_for_who_may_edit_and_a_403_for_who_may_not(string $action): void
    {
        $app = $this->makeApp();
        $ghost = new Correction;
        $ghost->id = 987654;

        $this->signInAs(UserRole::Admin);
        $this->hit($action, $app, $ghost)->assertNotFound();

        $this->signInAs(UserRole::Reader);
        $this->hit($action, $app, $ghost)->assertForbidden();
    }

    #[DataProvider('idActions')]
    public function test_the_correction_of_another_app_is_a_404_and_is_not_touched(string $action): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $other = $this->makeApp('APP-02');
        $theirs = $this->correction($other, 'De la otra', done: $action === 'reopen');
        $before = $theirs->fresh()->getAttributes();

        $this->hit($action, $app, $theirs)->assertNotFound();

        $this->assertEquals($before, $theirs->fresh()->getAttributes());
    }

    public function test_an_unknown_app_is_a_404(): void
    {
        $this->signInAs(UserRole::Admin);

        $this->post('/apps/NOPE-1/correcciones', ['description' => 'Texto'])->assertNotFound();
        $this->post('/apps/NOPE-1/correcciones/1/completar')->assertNotFound();
    }

    public function test_a_non_numeric_correction_id_does_not_match_a_route(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post('/apps/'.$app->code.'/correcciones/abc/completar')->assertNotFound();
        $this->delete('/apps/'.$app->code.'/correcciones/1;DROP')->assertNotFound();
    }

    // --- routes ------------------------------------------------------------------------------

    public function test_every_write_route_is_throttled_like_the_other_app_writes(): void
    {
        foreach ([
            'apps.corrections.store' => ['POST', 'apps/{app}/correcciones'],
            'apps.corrections.complete' => ['POST', 'apps/{app}/correcciones/{correctionId}/completar'],
            'apps.corrections.reopen' => ['POST', 'apps/{app}/correcciones/{correctionId}/reabrir'],
            'apps.corrections.destroy' => ['DELETE', 'apps/{app}/correcciones/{correctionId}'],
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
            $this->post(route('apps.corrections.store', $app), ['description' => "Corrección $i"])->assertRedirect();
        }

        $this->post(route('apps.corrections.store', $app), ['description' => 'Una más'])->assertStatus(429);
        $this->assertSame(60, Correction::query()->count());
    }

    // --- the whole flow -----------------------------------------------------------------------

    public function test_add_complete_reopen_shows_up_in_the_history_of_the_app(): void
    {
        $user = $this->signInAs(UserRole::Admin);
        $user->forceFill(['name' => 'Ana Pérez'])->save();
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => 'Cambiar el logo']);
        $correction = Correction::query()->sole();
        $this->post(route('apps.corrections.complete', [$app, $correction->id]));
        $this->post(route('apps.corrections.reopen', [$app, $correction->id]));

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();
        preg_match('/<section id="historial".*?<\/section>/s', $html, $match);
        $history = trim((string) preg_replace('/\s+/u', ' ', strip_tags($match[0])));

        $this->assertStringContainsString('Agregó una corrección', $history);
        $this->assertStringContainsString('Marcó una corrección como completada', $history);
        $this->assertStringContainsString('Reabrió una corrección', $history);
        $this->assertSame(3, substr_count($history, '«Cambiar el logo»'));
        // Three correction entries plus the creation of the app, all by the same user.
        $this->assertSame(4, substr_count($history, 'Ana Pérez'));
    }

    public function test_another_apps_corrections_never_show_on_this_page(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $other = $this->makeApp('APP-02');
        $this->correction($app, 'Mía');
        $this->correction($other, 'Ajena');

        $this->get(route('apps.show', $app))->assertSee('Mía')->assertDontSee('Ajena');
    }

    public function test_deleting_the_user_who_wrote_a_correction_keeps_the_correction(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $author = User::factory()->create(['name' => 'Luis Gómez']);
        Correction::factory()->for($app, 'app')->create(['description' => 'Texto', 'created_by_user_id' => $author->id]);
        $author->delete();

        $this->get(route('apps.show', $app))->assertOk()->assertSee('Texto')->assertSee('Sistema');
    }
}
