<?php

namespace Tests\Feature\Corrections;

use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The correction model: defaults, relations and the audit entries its observer writes.
 */
class CorrectionModelTest extends TestCase
{
    use RefreshDatabase;

    private function makeApp(): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);
    }

    /** @return list<AuditEntry> */
    private function entries(Correction $correction): array
    {
        return AuditEntry::query()
            ->where('auditable_type', $correction->getMorphClass())
            ->where('auditable_id', $correction->getKey())
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function test_a_new_correction_is_pending_and_belongs_to_its_app(): void
    {
        $app = $this->makeApp();
        $correction = new Correction(['description' => 'Cambiar el logo']);
        $correction->app_id = $app->id;
        $correction->save();

        $fresh = $correction->fresh();
        $this->assertSame('pending', $fresh->getRawOriginal('status'));
        $this->assertFalse($fresh->isDone());
        $this->assertNull($fresh->completed_at);
        $this->assertNull($fresh->completed_by_user_id);
        $this->assertTrue($fresh->app->is($app));
        $this->assertSame([$fresh->id], $app->corrections()->pluck('id')->all());
    }

    public function test_only_the_description_is_mass_assignable(): void
    {
        $app = $this->makeApp();
        $correction = new Correction([
            'description' => 'Texto', 'app_id' => 999, 'status' => 'done', 'completed_by_user_id' => 1, 'created_by_user_id' => 1,
        ]);
        $correction->app_id = $app->id;
        $correction->save();

        $fresh = $correction->fresh();
        $this->assertSame($app->id, $fresh->app_id);
        $this->assertSame('pending', $fresh->getRawOriginal('status'));
        $this->assertNull($fresh->completed_by_user_id);
        $this->assertNull($fresh->created_by_user_id);
    }

    public function test_complete_and_reopen_set_and_clear_who_and_when(): void
    {
        $app = $this->makeApp();
        $ana = User::factory()->create(['name' => 'Ana Pérez']);
        $correction = Correction::factory()->for($app, 'app')->create();

        $correction->complete($ana);

        $done = $correction->fresh();
        $this->assertTrue($done->isDone());
        $this->assertSame($ana->id, $done->completed_by_user_id);
        $this->assertNotNull($done->completed_at);
        $this->assertSame('Ana Pérez', $done->completer->name);

        $done->reopen();

        $open = $correction->fresh();
        $this->assertFalse($open->isDone());
        $this->assertNull($open->completed_by_user_id);
        $this->assertNull($open->completed_at);
    }

    public function test_corrections_go_with_their_app_and_lose_only_the_creator_when_the_user_goes(): void
    {
        $app = $this->makeApp();
        $user = User::factory()->create();
        $correction = Correction::factory()->for($app, 'app')->create(['created_by_user_id' => $user->id]);

        $user->delete();
        $this->assertNull($correction->fresh()->created_by_user_id);

        DB::table('apps')->where('id', $app->id)->delete();
        $this->assertSame(0, Correction::query()->count());
    }

    public function test_creating_a_correction_writes_one_audit_entry_under_its_app(): void
    {
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);

        $entries = $this->entries($correction);

        $this->assertCount(1, $entries);
        $this->assertSame('created', $entries[0]->event);
        $this->assertSame($app->id, $entries[0]->app_id);
        $this->assertSame([], $entries[0]->old_values);
        $this->assertSame([
            'correction_id' => $correction->id, 'status' => 'pending', 'description' => 'Cambiar el logo',
            'module_id' => null, 'module' => null, 'kind' => 'correccion', 'assignee' => null,
            'stage' => 'sin_empezar', 'delivery_date' => null, 'deployed_date' => null, 'image' => false,
        ], $entries[0]->new_values);
    }

    public function test_completing_reopening_and_deleting_are_audited(): void
    {
        $app = $this->makeApp();
        $user = User::factory()->create();
        $correction = Correction::factory()->for($app, 'app')->create(['description' => 'Cambiar el logo']);

        $correction->complete($user);
        $correction->fresh()->reopen();
        $correction->fresh()->delete();

        $entries = $this->entries($correction);
        $this->assertSame(['created', 'completed', 'reopened', 'deleted'], array_map(fn ($e) => $e->event, $entries));
        $this->assertSame(['status' => 'pending'], $entries[1]->old_values);
        $this->assertSame('done', $entries[1]->new_values['status']);
        $this->assertSame(['status' => 'done'], $entries[2]->old_values);
        $this->assertSame('pending', $entries[2]->new_values['status']);
        $this->assertSame('Cambiar el logo', $entries[3]->old_values['description']);
        $this->assertSame([], $entries[3]->new_values);
        foreach ($entries as $entry) {
            $this->assertSame($app->id, $entry->app_id);
        }
    }

    public function test_saving_without_a_status_change_writes_no_audit_entry(): void
    {
        $app = $this->makeApp();
        $correction = Correction::factory()->for($app, 'app')->create();
        $before = count($this->entries($correction));

        $correction->touch();

        $this->assertCount($before, $this->entries($correction));
    }
}
