<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\TrackedApp;
use App\Support\Audit\AuditTimeline;
use Illuminate\Support\Facades\Route;

/**
 * Moving an app to another status from a board card: POST /apps/{app}/estado.
 * Same ability as editing (`update`), only the status column changes, the change goes through the model
 * so the audit observer records it, and a card that shows an outdated status is refused.
 */
class TrackerStatusMoveTest extends TrackerTestCase
{
    private function makeApp(string $code = 'APP-05', array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge([
            'code' => $code,
            'name' => 'Gestor Cartera',
            'status' => 'en_desarrollo',
            'progress' => 40,
        ], $attributes));
    }

    /** @return array<string, string> */
    private function body(string $to, string $from = 'en_desarrollo'): array
    {
        return ['to' => $to, 'from' => $from];
    }

    private function auditCount(TrackedApp $app): int
    {
        return AuditEntry::query()->where('app_id', $app->id)->count();
    }

    // --- the move -------------------------------------------------------------------

    public function test_an_admin_moves_an_app_and_the_audit_log_records_old_and_new(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $before = $this->auditCount($app);

        $this->post(route('apps.status.update', $app), $this->body('en_pruebas'))
            ->assertRedirect(route('home', ['view' => 'board']))
            ->assertSessionHas('status', 'APP-05 pasó a En pruebas.');

        $this->assertSame('en_pruebas', $app->fresh()->getRawOriginal('status'));
        $this->assertSame($before + 1, $this->auditCount($app));
        $entry = AuditEntry::query()->where('app_id', $app->id)->latest('id')->first();
        $this->assertSame('updated', $entry->event);
        $this->assertSame(['status' => 'en_desarrollo'], $entry->old_values);
        $this->assertSame(['status' => 'en_pruebas'], $entry->new_values);
    }

    public function test_only_the_status_changes_even_for_produccion(): void
    {
        $this->signInAs(UserRole::Gerencia);
        $app = $this->makeApp(attributes: ['progress' => 40, 'next_step' => 'Pruebas con usuarios']);

        $this->post(route('apps.status.update', $app), $this->body('produccion'))->assertRedirect();

        $fresh = $app->fresh();
        $this->assertSame('produccion', $fresh->getRawOriginal('status'));
        $this->assertSame(40, $fresh->progress);
        $this->assertSame('Pruebas con usuarios', $fresh->next_step);
        $this->assertSame('Gestor Cartera', $fresh->name);
    }

    public function test_an_owner_moves_only_the_apps_assigned_to_them(): void
    {
        $owner = $this->signInAs(UserRole::Owner);
        $mine = $this->makeApp('APP-01', ['owner_user_id' => $owner->id]);
        $other = $this->makeApp('APP-02');

        $this->post(route('apps.status.update', $mine), $this->body('pendiente'))->assertRedirect();
        $this->assertSame('pendiente', $mine->fresh()->getRawOriginal('status'));

        $this->post(route('apps.status.update', $other), $this->body('pendiente'))->assertForbidden();
        $this->assertSame('en_desarrollo', $other->fresh()->getRawOriginal('status'));
    }

    public function test_a_reader_cannot_move_an_app(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        $before = $this->auditCount($app);

        $this->post(route('apps.status.update', $app), $this->body('en_pruebas'))->assertForbidden();

        $this->assertSame('en_desarrollo', $app->fresh()->getRawOriginal('status'));
        $this->assertSame($before, $this->auditCount($app));
    }

    public function test_a_guest_is_sent_to_the_sign_in_page(): void
    {
        $app = $this->makeApp();

        $this->post(route('apps.status.update', $app), $this->body('en_pruebas'))->assertRedirect(route('login'));

        $this->assertSame('en_desarrollo', $app->fresh()->getRawOriginal('status'));
    }

    // --- refusals -------------------------------------------------------------------

    public function test_an_unknown_missing_or_array_status_is_rejected_and_nothing_changes(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $before = $this->auditCount($app);

        foreach ([['to' => 'archivado', 'from' => 'en_desarrollo'], ['from' => 'en_desarrollo'], ['to' => ['en_pruebas'], 'from' => 'en_desarrollo'], ['to' => '', 'from' => 'en_desarrollo']] as $body) {
            $this->post(route('apps.status.update', $app), $body)
                ->assertRedirect(route('home', ['view' => 'board']))
                ->assertSessionHasErrors('to');
        }

        $this->assertSame('en_desarrollo', $app->fresh()->getRawOriginal('status'));
        $this->assertSame($before, $this->auditCount($app));
    }

    public function test_the_filter_named_status_in_the_url_never_becomes_the_target(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        // No `to` in the body: the `status` filter of the page must not be read as the new status.
        $this->post(route('apps.status.update', ['app' => $app, 'status' => 'produccion']), ['from' => 'en_desarrollo'])
            ->assertSessionHasErrors('to');

        $this->assertSame('en_desarrollo', $app->fresh()->getRawOriginal('status'));
    }

    public function test_moving_to_the_same_status_changes_nothing_and_says_so(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $before = $this->auditCount($app);
        $stamp = $app->fresh()->updated_at;

        $this->post(route('apps.status.update', $app), $this->body('en_desarrollo'))
            ->assertRedirect(route('home', ['view' => 'board']))
            ->assertSessionHas('status', 'APP-05 ya estaba en En desarrollo.');

        $this->assertSame($before, $this->auditCount($app));
        $this->assertEquals($stamp, $app->fresh()->updated_at);
    }

    public function test_a_card_that_shows_an_outdated_status_is_refused(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $app->forceFill(['status' => 'produccion'])->save(); // somebody else moved it after the board was drawn
        $before = $this->auditCount($app);

        $this->post(route('apps.status.update', $app), $this->body('pendiente', from: 'en_desarrollo'))
            ->assertSessionHasErrors('to');

        $this->assertSame('produccion', $app->fresh()->getRawOriginal('status'));
        $this->assertSame($before, $this->auditCount($app));
    }

    // --- redirect and flash ---------------------------------------------------------

    public function test_the_redirect_keeps_the_filters_and_the_board_view(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $response = $this->post(
            route('apps.status.update', ['app' => $app, 'q' => 'Gestor', 'company' => 'sgx', 'priority' => 'ranked', 'status' => 'en_desarrollo', 'view' => 'board']),
            $this->body('en_pruebas'),
        );

        $response->assertRedirect(route('home', ['q' => 'Gestor', 'company' => 'sgx', 'priority' => 'ranked', 'status' => 'en_desarrollo', 'view' => 'board']));
    }

    public function test_the_board_shows_the_flash_and_escapes_stored_text(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('<i>X-1');

        $this->followingRedirects()
            ->post(route('apps.status.update', $app), $this->body('en_pruebas'))
            ->assertOk()
            ->assertSee('role="status"', false)
            ->assertSee('&lt;i&gt;X-1 pasó a En pruebas.', false)
            ->assertDontSee('<i>X-1 pasó', false);
    }

    public function test_the_board_shows_a_refusal_as_an_alert(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->followingRedirects()
            ->post(route('apps.status.update', $app), $this->body('archivado'))
            ->assertOk()
            ->assertSee('role="alert"', false);
    }

    // --- history, digest and limits -------------------------------------------------

    public function test_the_history_timeline_shows_the_move(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.status.update', $app), $this->body('en_pruebas'))->assertRedirect();

        $timeline = AuditTimeline::forApp($app->fresh());
        $change = $timeline['entries'][0]['changes'][0];
        $this->assertSame('Estado', $change['label']);
        $this->assertSame('En desarrollo', $change['old']);
        $this->assertSame('En pruebas', $change['new']);
    }

    public function test_the_route_is_throttled_like_the_other_app_writes(): void
    {
        $route = Route::getRoutes()->getByName('apps.status.update');

        $this->assertSame(['POST'], $route->methods());
        $this->assertSame('apps/{app}/estado', $route->uri());
        $this->assertContains('throttle:app-writes', $route->gatherMiddleware());
    }
}
