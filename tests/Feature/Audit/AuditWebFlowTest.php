<?php

namespace Tests\Feature\Audit;

use App\Actions\SetAppPriority;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\TrackedApp;
use App\Models\User;
use Database\Seeders\TrackedAppSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\WithoutAuditTriggers;
use Tests\Feature\Tracker\TrackerSaveTest;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * Entries produced through the real routes (and the seeder).
 */
class AuditWebFlowTest extends TrackerTestCase
{
    use WithoutAuditTriggers;

    private function forgetEntries(): void
    {
        $this->withoutAuditTriggers();
        DB::table('audit_log')->delete();
    }

    private function rank(TrackedApp $app, int $rank, PriorityTier $tier = PriorityTier::Corto): void
    {
        $app->forceFill(['priority_rank' => $rank, 'priority_tier' => $tier])->save();
    }

    public function test_creating_an_app_through_the_form_records_one_web_entry(): void
    {
        $user = $this->signInAs(UserRole::Gerencia);

        $this->post(route('apps.store'), TrackerSaveTest::payload())->assertRedirect();

        $entry = AuditEntry::query()->sole();
        $app = TrackedApp::query()->where('code', 'APP-90')->sole();
        $this->assertSame('created', $entry->event);
        $this->assertSame($app->id, $entry->auditable_id);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertSame('Nueva app', $entry->new_values['name']);
        $this->assertSame('sgx', $entry->new_values['company_scope']);
        $this->assertSame(['Ventas', 'Cartera'], $entry->new_values['areas']);
    }

    public function test_creating_an_app_with_a_priority_records_the_creation_and_the_priority_change(): void
    {
        $user = $this->signInAs(UserRole::Gerencia);

        $this->post(route('apps.store'), TrackerSaveTest::payload(['priority_rank' => '2', 'priority_tier' => 'corto']))->assertRedirect();

        $entries = AuditEntry::query()->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $entries->pluck('event')->all());
        $this->assertSame(['priority_rank' => null, 'priority_tier' => null], $entries[1]->old_values);
        $this->assertSame(['priority_rank' => 2, 'priority_tier' => 'corto'], $entries[1]->new_values);
        $this->assertSame([$user->id, $user->id], $entries->pluck('user_id')->all());
    }

    public function test_editing_an_app_records_only_what_changed(): void
    {
        $user = $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera', 'progress' => 10]);
        $this->forgetEntries();

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'Gestor Cartera v2', 'progress' => '60']))
            ->assertRedirect(route('apps.show', $app));

        $entry = AuditEntry::query()->sole();
        $this->assertSame('updated', $entry->event);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertSame(['name' => 'Gestor Cartera', 'progress' => 10], $entry->old_values);
        $this->assertSame(['name' => 'Gestor Cartera v2', 'progress' => 60], $entry->new_values);
    }

    public function test_saving_the_form_without_changes_records_nothing(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create(['code' => 'APP-05']);
        $this->forgetEntries();

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app))->assertRedirect();

        $this->assertSame(0, AuditEntry::query()->count());
    }

    public function test_posting_a_comment_records_it_with_its_author_and_body(): void
    {
        $user = $this->signInAs(UserRole::Reader);
        $app = TrackedApp::factory()->create(['code' => 'APP-05']);
        $this->forgetEntries();

        $this->post(route('apps.comments.store', $app), ['body' => 'Revisar con Cartera'])->assertRedirect();

        $comment = Comment::query()->sole();
        $entry = AuditEntry::query()->sole();
        $this->assertSame($comment->getMorphClass(), $entry->auditable_type);
        $this->assertSame($comment->id, $entry->auditable_id);
        $this->assertSame($app->id, $entry->app_id);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('web', $entry->channel);
        $this->assertSame('Revisar con Cartera', $entry->new_values['body']);
    }

    public function test_a_priority_change_that_shifts_other_apps_records_one_entry_per_shifted_app(): void
    {
        $user = $this->signInAs(UserRole::Gerencia);
        [$a, $b, $c] = [
            TrackedApp::factory()->create(['code' => 'APP-01']),
            TrackedApp::factory()->create(['code' => 'APP-02']),
            TrackedApp::factory()->create(['code' => 'APP-03']),
        ];
        $this->rank($a, 1);
        $this->rank($b, 2);
        $this->rank($c, 3);
        $this->forgetEntries();

        // C goes to the top: A and B each move down one place.
        $this->put(route('apps.update', $c), TrackerSaveTest::updatePayload($c, ['priority_rank' => '1', 'priority_tier' => 'corto']))
            ->assertRedirect();

        $entries = AuditEntry::query()->orderBy('id')->get();
        $this->assertCount(3, $entries);
        $byApp = $entries->keyBy('auditable_id');
        $this->assertSame(['priority_rank' => 1], $byApp[$a->id]->old_values);
        $this->assertSame(['priority_rank' => 2, 'shift' => true], $byApp[$a->id]->new_values);
        $this->assertSame(['priority_rank' => 2], $byApp[$b->id]->old_values);
        $this->assertSame(['priority_rank' => 3, 'shift' => true], $byApp[$b->id]->new_values);
        $this->assertSame(['priority_rank' => 3], $byApp[$c->id]->old_values);
        $this->assertSame(['priority_rank' => 1], $byApp[$c->id]->new_values);
        foreach ($entries as $entry) {
            $this->assertSame('updated', $entry->event);
            $this->assertSame($user->id, $entry->user_id);
            $this->assertSame('web', $entry->channel);
            $this->assertSame($entry->auditable_id, $entry->app_id);
        }
    }

    public function test_moving_an_app_down_records_the_apps_pulled_up(): void
    {
        $this->signInAs(UserRole::Gerencia);
        [$a, $b, $c] = TrackedApp::factory()->count(3)->create()->all();
        $this->rank($a, 1);
        $this->rank($b, 2);
        $this->rank($c, 3);
        $this->forgetEntries();

        $this->put(route('apps.update', $a), TrackerSaveTest::updatePayload($a, ['priority_rank' => '3', 'priority_tier' => 'corto']))
            ->assertRedirect();

        $byApp = AuditEntry::query()->get()->keyBy('auditable_id');
        $this->assertCount(3, $byApp);
        $this->assertSame(['priority_rank' => 1], $byApp[$a->id]->old_values);
        $this->assertSame(['priority_rank' => 3], $byApp[$a->id]->new_values);
        $this->assertSame(['priority_rank' => 3], $byApp[$c->id]->old_values);
        $this->assertSame(['priority_rank' => 2, 'shift' => true], $byApp[$c->id]->new_values);
        $this->assertSame(['priority_rank' => 2], $byApp[$b->id]->old_values);
        $this->assertSame(['priority_rank' => 1, 'shift' => true], $byApp[$b->id]->new_values);
    }

    public function test_the_action_attributes_shifted_apps_to_the_actor_it_was_given(): void
    {
        $actor = User::factory()->gerencia()->create();
        [$a, $b] = TrackedApp::factory()->count(2)->create()->all();
        $this->rank($a, 1);
        $this->forgetEntries();

        app(SetAppPriority::class)->handle($actor, $b, 1, PriorityTier::Corto);

        $byApp = AuditEntry::query()->get()->keyBy('auditable_id');
        $this->assertCount(2, $byApp);
        $this->assertSame($actor->id, $byApp[$a->id]->user_id);
        $this->assertSame($actor->id, $byApp[$b->id]->user_id);
    }

    public function test_a_priority_overflow_leaves_no_audit_entries_and_no_change(): void
    {
        $this->signInAs(UserRole::Gerencia);
        foreach (range(1, SetAppPriority::MAX_RANK) as $rank) {
            $this->rank(TrackedApp::factory()->create(), $rank);
        }
        $loose = TrackedApp::factory()->create(['code' => 'APP-77', 'name' => 'Sin puesto']);
        $this->forgetEntries();

        $this->put(route('apps.update', $loose), TrackerSaveTest::updatePayload($loose, [
            'name' => 'Nombre nuevo', 'priority_rank' => '1', 'priority_tier' => 'corto',
        ]))->assertSessionHasErrors('priority_rank');

        $this->assertSame(0, AuditEntry::query()->count());
        $this->assertSame('Sin puesto', $loose->fresh()->name);
    }

    public function test_a_stale_version_leaves_no_audit_entries(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Original']);
        $this->forgetEntries();

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['name' => 'Cambio', 'version' => '1']))
            ->assertSessionHasErrors('version');

        $this->assertSame(0, AuditEntry::query()->count());
        $this->assertSame('Original', $app->fresh()->name);
    }

    public function test_a_validation_error_leaves_no_audit_entries(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create(['code' => 'APP-05']);
        $this->forgetEntries();

        $this->put(route('apps.update', $app), TrackerSaveTest::updatePayload($app, ['progress' => '500']))
            ->assertSessionHasErrors('progress');

        $this->assertSame(0, AuditEntry::query()->count());
    }

    public function test_a_recording_failure_aborts_the_request_and_nothing_is_saved(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Original']);
        $payload = TrackerSaveTest::updatePayload($app, ['name' => 'Cambio']);
        $comments = Comment::query()->count();
        AuditEntry::creating(function () {
            throw new \RuntimeException('audit log is down');
        });
        $this->withoutExceptionHandling();

        try {
            $this->put(route('apps.update', $app), $payload);
            $this->fail('The request must fail when the audit row cannot be written.');
        } catch (\RuntimeException $e) {
            $this->assertSame('audit log is down', $e->getMessage());
        }
        try {
            $this->post(route('apps.comments.store', $app), ['body' => 'Hola']);
            $this->fail('The comment must fail when the audit row cannot be written.');
        } catch (\RuntimeException) {
        }

        $this->assertSame('Original', $app->fresh()->name);
        $this->assertSame($comments, Comment::query()->count());
    }

    public function test_the_inventory_seeder_writes_no_audit_entries(): void
    {
        $this->seed(TrackedAppSeeder::class);

        $this->assertSame(23, TrackedApp::query()->count());
        $this->assertSame(0, AuditEntry::query()->count());
    }

    public function test_changes_after_the_seeder_are_audited_again(): void
    {
        $this->seed(TrackedAppSeeder::class);

        TrackedApp::query()->first()->forceFill(['progress' => 99])->save();

        $this->assertSame(1, AuditEntry::query()->count());
    }
}
