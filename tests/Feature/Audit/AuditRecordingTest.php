<?php

namespace Tests\Feature\Audit;

use App\Enums\AppStatus;
use App\Enums\PriorityTier;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\Feature\Concerns\WithoutAuditTriggers;
use Tests\TestCase;

/**
 * What the model observers write. They run outside an HTTP request here, so the
 * channel is `console` (the HTTP channel is covered by AuditWebFlowTest).
 */
class AuditRecordingTest extends TestCase
{
    use RefreshDatabase;
    use WithoutAuditTriggers;

    private function makeApp(array $attributes = []): TrackedApp
    {
        return TrackedApp::factory()->create(array_merge([
            'code' => 'APP-05',
            'name' => 'Gestor Cartera',
            'status' => AppStatus::Pendiente,
            'progress' => 10,
            'target_date' => '2027-05-01',
            'areas' => ['Ventas', 'Cartera'],
            'description' => 'Texto',
            'possible_duplicate' => false,
        ], $attributes));
    }

    private function forgetEntries(): void
    {
        // The query builder bypasses model events, so this is not itself audited; the append-only triggers would refuse it.
        $this->withoutAuditTriggers();
        DB::table('audit_log')->delete();
    }

    public function test_creating_an_app_records_the_initial_audited_values_and_the_actor(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $app = $this->makeApp();

        $entry = AuditEntry::query()->sole();
        $this->assertSame($app->getMorphClass(), $entry->auditable_type);
        $this->assertSame($app->id, $entry->auditable_id);
        $this->assertSame($app->id, $entry->app_id);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('created', $entry->event);
        $this->assertSame('console', $entry->channel);
        $this->assertSame([], $entry->old_values);
        $this->assertNotNull($entry->created_at);

        $new = $entry->new_values;
        $this->assertSame('APP-05', $new['code']);
        $this->assertSame('Gestor Cartera', $new['name']);
        $this->assertSame('pendiente', $new['status']);
        $this->assertSame(10, $new['progress']);
        $this->assertSame('2027-05-01', $new['target_date']);
        $this->assertSame(['Ventas', 'Cartera'], $new['areas']);
        $this->assertFalse($new['possible_duplicate']);
        $this->assertSame('Texto', $new['description']);
    }

    public function test_a_created_entry_includes_the_database_defaults_of_unset_columns(): void
    {
        $app = TrackedApp::query()->create(['code' => 'APP-1', 'name' => 'X', 'origin' => 'ti']);

        $new = AuditEntry::query()->sole()->new_values;
        $this->assertSame('pendiente', $new['status']);
        $this->assertSame(0, $new['progress']);
        $this->assertFalse($new['possible_duplicate']);
        // What the entry says is what the row holds.
        $row = TrackedApp::query()->findOrFail($app->id);
        $this->assertSame($row->getRawOriginal('status'), $new['status']);
        $this->assertSame((int) $row->getRawOriginal('progress'), $new['progress']);
    }

    public function test_only_whitelisted_columns_are_ever_stored(): void
    {
        $app = $this->makeApp();
        $app->progress = 55;
        $app->save();

        $allowed = TrackedApp::AUDITED_COLUMNS;
        foreach (AuditEntry::query()->get() as $entry) {
            foreach ([$entry->old_values, $entry->new_values] as $values) {
                $this->assertSame([], array_diff(array_keys($values), $allowed));
            }
        }
        foreach (['id', 'created_at', 'updated_at', 'remember_token', 'password', 'email'] as $never) {
            $this->assertNotContains($never, $allowed);
        }
    }

    public function test_updating_records_only_the_changed_audited_columns_with_old_and_new_values(): void
    {
        $user = User::factory()->create();
        $app = $this->makeApp();
        $this->forgetEntries();

        $this->actingAs($user);
        $app->status = AppStatus::EnDesarrollo;
        $app->progress = 40;
        $app->areas = ['Ventas', 'TI'];
        $app->target_date = '2027-06-15';
        $app->possible_duplicate = true;
        $app->save();

        $entry = AuditEntry::query()->sole();
        $this->assertSame('updated', $entry->event);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame($app->id, $entry->app_id);
        $this->assertEquals([
            'status' => 'pendiente',
            'progress' => 10,
            'areas' => ['Ventas', 'Cartera'],
            'target_date' => '2027-05-01',
            'possible_duplicate' => false,
        ], $entry->old_values);
        $this->assertEquals([
            'status' => 'en_desarrollo',
            'progress' => 40,
            'areas' => ['Ventas', 'TI'],
            'target_date' => '2027-06-15',
            'possible_duplicate' => true,
        ], $entry->new_values);
    }

    public function test_priority_changes_are_recorded_with_null_as_the_empty_value(): void
    {
        $app = $this->makeApp();
        $this->forgetEntries();

        $app->priority_rank = 3;
        $app->priority_tier = PriorityTier::Corto;
        $app->save();

        $entry = AuditEntry::query()->sole();
        $this->assertSame(['priority_rank' => null, 'priority_tier' => null], $entry->old_values);
        $this->assertSame(['priority_rank' => 3, 'priority_tier' => 'corto'], $entry->new_values);
    }

    public function test_a_save_that_changes_nothing_writes_no_entry(): void
    {
        $app = $this->makeApp();
        $this->forgetEntries();

        $app->name = $app->name;
        $app->save();

        $this->assertSame(0, AuditEntry::query()->count());
    }

    public function test_a_save_that_changes_only_non_audited_columns_writes_no_entry(): void
    {
        $app = $this->makeApp();
        $this->forgetEntries();

        $app->updated_at = now()->addDay();
        $app->save();
        $app->touch();

        $this->assertSame(0, AuditEntry::query()->count());
    }

    public function test_a_legacy_enum_value_does_not_break_recording(): void
    {
        $app = $this->makeApp();
        DB::table('apps')->where('id', $app->id)->update(['status' => 'legacy-estado', 'origin' => 'legacy-origen']);
        $this->forgetEntries();

        $stored = TrackedApp::query()->findOrFail($app->id);
        $stored->progress = 99;
        $stored->save();
        $this->assertSame(['progress' => 99], AuditEntry::query()->sole()->new_values);

        $this->forgetEntries();
        $stored->refresh();
        $stored->status = AppStatus::Produccion;
        $stored->save();
        $entry = AuditEntry::query()->sole();
        $this->assertSame(['status' => 'legacy-estado'], $entry->old_values);
        $this->assertSame(['status' => 'produccion'], $entry->new_values);
    }

    public function test_deleting_an_app_records_its_last_audited_values_and_the_entries_survive(): void
    {
        $app = $this->makeApp();
        $this->forgetEntries();

        $app->delete();

        $entry = AuditEntry::query()->sole();
        $this->assertSame('deleted', $entry->event);
        $this->assertSame($app->id, $entry->auditable_id);
        $this->assertSame($app->id, $entry->app_id);
        $this->assertSame('APP-05', $entry->old_values['code']);
        $this->assertSame('Gestor Cartera', $entry->old_values['name']);
        $this->assertSame([], $entry->new_values);
    }

    public function test_creating_a_comment_records_its_body_and_context(): void
    {
        $user = User::factory()->create();
        $app = $this->makeApp();
        $this->forgetEntries();

        $this->actingAs($user);
        $comment = Comment::factory()->for($app, 'app')->create(['user_id' => $user->id, 'body' => "Primera línea\nsegunda"]);

        $entry = AuditEntry::query()->sole();
        $this->assertSame($comment->getMorphClass(), $entry->auditable_type);
        $this->assertSame($comment->id, $entry->auditable_id);
        $this->assertSame($app->id, $entry->app_id);
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame('created', $entry->event);
        $this->assertSame([], $entry->old_values);
        $this->assertSame([
            'comment_id' => $comment->id,
            'kind' => Comment::KIND_COMMENT,
            'body' => "Primera línea\nsegunda",
        ], $entry->new_values);
    }

    public function test_the_full_comment_body_is_stored_untruncated(): void
    {
        $app = $this->makeApp();
        $body = str_repeat('á', 5000);

        Comment::factory()->for($app, 'app')->create(['body' => $body]);

        $this->assertSame($body, AuditEntry::query()->where('auditable_type', (new Comment)->getMorphClass())->sole()->new_values['body']);
    }

    public function test_without_an_actor_the_entry_has_no_user_and_the_console_channel(): void
    {
        $this->assertGuest();

        $this->makeApp();

        $entry = AuditEntry::query()->sole();
        $this->assertNull($entry->user_id);
        $this->assertSame('console', $entry->channel);
    }

    public function test_audit_context_attributes_changes_made_outside_a_web_session(): void
    {
        $sender = User::factory()->create();
        $app = $this->makeApp();
        $this->forgetEntries();

        $result = AuditContext::using('email', $sender, function () use ($app) {
            return Comment::factory()->for($app, 'app')->fromEmail()->create(['body' => 'Respuesta por correo']);
        });

        $this->assertInstanceOf(Comment::class, $result);
        $entry = AuditEntry::query()->sole();
        $this->assertSame('email', $entry->channel);
        $this->assertSame($sender->id, $entry->user_id);
        $this->assertSame('email', $entry->new_values['kind']);
    }

    public function test_audit_context_can_state_that_there_is_no_actor_even_when_someone_is_signed_in(): void
    {
        $this->actingAs(User::factory()->create());
        $app = $this->makeApp();
        $this->forgetEntries();

        AuditContext::using('email', null, fn () => $app->forceFill(['progress' => 77])->save());

        $this->assertNull(AuditEntry::query()->sole()->user_id);
    }

    public function test_audit_context_refuses_a_channel_the_column_cannot_hold(): void
    {
        foreach (['web', 'console', 'email'] as $channel) {
            $this->assertSame($channel, AuditContext::using($channel, null, fn () => AuditContext::channel()));
        }

        foreach (['', 'telegram', 'WEB', str_repeat('a', 17)] as $bad) {
            try {
                AuditContext::using($bad, null, fn () => $this->fail('The callback must not run.'));
                $this->fail("Channel [$bad] must be refused.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('channel', $e->getMessage());
            }
        }
        $this->assertSame('console', AuditContext::channel());
    }

    public function test_audit_context_is_restored_after_use_even_when_the_callback_throws(): void
    {
        $user = User::factory()->create();

        try {
            AuditContext::using('email', $user, function () {
                $this->assertSame('email', AuditContext::channel());
                throw new RuntimeException('boom');
            });
            $this->fail('The exception must propagate.');
        } catch (RuntimeException) {
        }

        $this->assertSame('console', AuditContext::channel());
        $this->assertNull(AuditContext::actorId());
    }

    public function test_audit_context_calls_nest_and_unwind(): void
    {
        [$a, $b] = User::factory()->count(2)->create();

        AuditContext::using('email', $a, function () use ($a, $b) {
            AuditContext::using('web', $b, function () use ($b) {
                $this->assertSame([$b->id, 'web'], [AuditContext::actorId(), AuditContext::channel()]);
            });
            $this->assertSame([$a->id, 'email'], [AuditContext::actorId(), AuditContext::channel()]);
        });
    }

    public function test_entries_use_the_signed_in_user_when_no_context_is_set(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->assertSame($user->id, AuditContext::actorId());
    }
}
