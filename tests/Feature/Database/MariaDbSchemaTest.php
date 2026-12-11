<?php

namespace Tests\Feature\Database;

use App\Models\AuditEntry;
use App\Models\User;
use App\Support\Hardening\AuditTriggers;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * What only the production engine can show: the migrations on an empty MariaDB database leave the key tables, and the
 * audit_log triggers (SIGNAL SQLSTATE '45000') really refuse an UPDATE and a DELETE. The CI job `mysql` runs this group
 * on a MariaDB 10.11 service; on any other driver (the local SQLite suite) every test is skipped.
 */
#[Group('mysql')]
class MariaDbSchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mariadb', 'mysql'], true)) {
            $this->markTestSkipped("Needs MariaDB or MySQL; the connection is {$driver}.");
        }
    }

    public function test_the_gestion_ia_tables_and_their_unique_keys_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('gestion_ia_projects', ['id', 'office', 'name', 'apps', 'summary', 'updated_on', 'archived_at']));
        $this->assertTrue(Schema::hasColumns('gestion_ia_milestones', [
            'id', 'project_id', 'external_id', 'position', 'title', 'status', 'progress', 'target',
            'blocked_kind', 'blocked_who', 'blocked_reason', 'blocked_since', 'steps', 'archived_at',
        ]));

        $this->assertContains('gestion_ia_projects_office_unique', $this->uniqueIndexes('gestion_ia_projects'));
        $this->assertContains('gestion_ia_milestones_project_external_unique', $this->uniqueIndexes('gestion_ia_milestones'));

        // G6b: the weekly history, one row per office or milestone and week.
        $this->assertTrue(Schema::hasColumns('gestion_ia_progress_snapshots', [
            'id', 'week_start', 'project_id', 'milestone_external_id', 'progress', 'state',
        ]));
        $this->assertContains('gestion_ia_progress_snapshots_week_unique', $this->uniqueIndexes('gestion_ia_progress_snapshots'));

        // Contract 1.5: the bridge change events, append-only, with the index the pruning and the cursor use.
        $this->assertTrue(Schema::hasColumns('gestion_ia_bridge_events', ['id', 'type', 'created_at']));
        $this->assertContains('gestion_ia_bridge_events_created_index', collect(Schema::getIndexes('gestion_ia_bridge_events'))->pluck('name')->all());
        $this->assertTrue(Schema::hasColumns('gestion_ia_tokens', ['changes_seen_at', 'silence_alerted_at']));
    }

    public function test_the_inbound_ledger_key_is_compared_byte_for_byte(): void
    {
        $column = collect(Schema::getColumns('inbound_messages'))->firstWhere('name', 'internet_message_id');

        $this->assertSame('utf8mb4_bin', $column['collation'] ?? null);
    }

    public function test_the_migrations_install_both_audit_triggers(): void
    {
        $this->assertTrue(app(AuditTriggers::class)->exists(), 'The trigger migration only logs a warning when it fails; here it must have worked.');
    }

    public function test_the_database_refuses_to_update_an_audit_row(): void
    {
        $entry = AuditEntry::factory()->create(['event' => 'created']);

        try {
            DB::table('audit_log')->where('id', $entry->id)->update(['event' => 'tampered']);
            $this->fail('The update should have been refused by the database.');
        } catch (QueryException $e) {
            $this->assertSame('45000', (string) $e->getCode());
            $this->assertStringContainsString('audit_log is append-only: rows cannot be updated', $e->getMessage());
        }

        $this->assertSame('created', DB::table('audit_log')->where('id', $entry->id)->value('event'));
    }

    public function test_the_database_refuses_to_delete_an_audit_row(): void
    {
        $entry = AuditEntry::factory()->create();

        try {
            DB::statement('delete from audit_log where id = ?', [$entry->id]);
            $this->fail('The delete should have been refused by the database.');
        } catch (QueryException $e) {
            $this->assertSame('45000', (string) $e->getCode());
            $this->assertStringContainsString('audit_log is append-only: rows cannot be deleted', $e->getMessage());
        }

        $this->assertDatabaseHas('audit_log', ['id' => $entry->id]);
    }

    public function test_inserting_an_audit_row_still_works(): void
    {
        $before = DB::table('audit_log')->count();

        DB::table('audit_log')->insert(['auditable_type' => 'x', 'auditable_id' => 1, 'event' => 'created', 'channel' => 'console', 'created_at' => now()]);

        $this->assertSame($before + 1, DB::table('audit_log')->count());
    }

    public function test_removing_a_user_keeps_their_audit_entries_as_system(): void
    {
        // InnoDB runs ON DELETE SET NULL without firing triggers, so the entry stays and loses its user (README, limits
        // of the triggers). SQLite refuses instead; AuditTriggersTest covers that side.
        $user = User::factory()->create();
        $entry = AuditEntry::factory()->create(['user_id' => $user->id]);

        DB::table('users')->where('id', $user->id)->delete();

        $this->assertDatabaseHas('audit_log', ['id' => $entry->id, 'user_id' => null]);
    }

    /** @return list<string> */
    private function uniqueIndexes(string $table): array
    {
        return collect(Schema::getIndexes($table))->where('unique', true)->pluck('name')->values()->all();
    }
}
