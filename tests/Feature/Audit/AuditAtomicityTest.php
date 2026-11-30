<?php

namespace Tests\Feature\Audit;

use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\TrackedApp;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Recording is part of the save: if the audit row cannot be written, the change
 * is rolled back and the failure is not swallowed.
 *
 * DatabaseMigrations (no wrapping test transaction) makes the model's own
 * transaction the outermost one, as for a save outside a controller.
 */
class AuditAtomicityTest extends TestCase
{
    use DatabaseMigrations;

    private function breakAuditInserts(): void
    {
        AuditEntry::creating(function () {
            throw new RuntimeException('audit log is down');
        });
    }

    public function test_a_failing_audit_insert_rolls_back_a_create(): void
    {
        $this->breakAuditInserts();

        try {
            TrackedApp::factory()->create(['code' => 'APP-05']);
            $this->fail('The save must fail when the audit row cannot be written.');
        } catch (RuntimeException $e) {
            $this->assertSame('audit log is down', $e->getMessage());
        }

        $this->assertSame(0, DB::table('apps')->count());
    }

    public function test_a_failing_audit_insert_rolls_back_an_update(): void
    {
        $app = TrackedApp::factory()->create(['name' => 'Original', 'progress' => 10]);
        $this->breakAuditInserts();

        try {
            $app->forceFill(['name' => 'Changed', 'progress' => 90])->save();
            $this->fail('The save must fail when the audit row cannot be written.');
        } catch (RuntimeException) {
        }

        $stored = DB::table('apps')->where('id', $app->id)->first();
        $this->assertSame('Original', $stored->name);
        $this->assertSame(10, (int) $stored->progress);
    }

    public function test_a_failing_audit_insert_rolls_back_a_delete(): void
    {
        $app = TrackedApp::factory()->create();
        $this->breakAuditInserts();

        try {
            $app->delete();
            $this->fail('The delete must fail when the audit row cannot be written.');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, DB::table('apps')->count());
    }

    public function test_a_failing_audit_insert_rolls_back_a_comment(): void
    {
        $app = TrackedApp::factory()->create();
        $this->breakAuditInserts();

        try {
            Comment::factory()->for($app, 'app')->create();
            $this->fail('The comment must not be saved when the audit row cannot be written.');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, DB::table('comments')->count());
    }

    public function test_a_failure_after_the_save_in_an_outer_transaction_leaves_neither_change_nor_entry(): void
    {
        $app = TrackedApp::factory()->create(['name' => 'Original']);
        $before = DB::table('audit_log')->count();

        try {
            DB::transaction(function () use ($app) {
                $app->forceFill(['name' => 'Changed'])->save();
                throw new RuntimeException('later step failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame('Original', DB::table('apps')->where('id', $app->id)->value('name'));
        $this->assertSame($before, DB::table('audit_log')->count());
    }

    public function test_a_successful_save_commits_change_and_entry_together(): void
    {
        $app = TrackedApp::factory()->create(['name' => 'Original']);
        $app->forceFill(['name' => 'Changed'])->save();

        $this->assertSame('Changed', DB::table('apps')->where('id', $app->id)->value('name'));
        $this->assertSame(1, DB::table('audit_log')->where('event', 'updated')->count());
    }
}
