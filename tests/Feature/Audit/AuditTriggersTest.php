<?php

namespace Tests\Feature\Audit;

use App\Models\AuditEntry;
use App\Models\User;
use App\Support\Hardening\AuditTriggers;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Mockery;
use Tests\TestCase;

/**
 * The database itself refuses to change or remove an audit row (BEFORE UPDATE and BEFORE DELETE triggers), so the
 * query builder, raw SQL and a mistaken script are stopped too, not only Eloquent. Tests run on SQLite; the MariaDB
 * statements are checked as text only (no MariaDB server here).
 */
class AuditTriggersTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        $files = glob(database_path('migrations/*_audit_append_only_triggers.php'));
        $this->assertCount(1, $files, 'The audit trigger migration is missing.');

        return require $files[0];
    }

    /** @return list<string> */
    private function triggerNames(): array
    {
        return DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'audit_log')->orderBy('name')->pluck('name')->all();
    }

    public function test_the_migrations_install_both_triggers(): void
    {
        $this->assertSame(['audit_log_no_delete', 'audit_log_no_update'], $this->triggerNames());
        $this->assertTrue(app(AuditTriggers::class)->exists());
    }

    public function test_the_query_builder_cannot_update_a_row(): void
    {
        $entry = AuditEntry::factory()->create(['event' => 'created']);

        try {
            DB::table('audit_log')->where('id', $entry->id)->update(['event' => 'tampered']);
            $this->fail('The update should have been refused by the database.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->assertSame('created', DB::table('audit_log')->where('id', $entry->id)->value('event'));
    }

    public function test_raw_sql_cannot_update_a_row(): void
    {
        $entry = AuditEntry::factory()->create(['event' => 'created']);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('audit_log is append-only: rows cannot be updated');

        DB::statement('update audit_log set event = ? where id = ?', ['tampered', $entry->id]);
    }

    public function test_the_query_builder_and_the_model_query_cannot_delete_rows(): void
    {
        $entry = AuditEntry::factory()->create();

        foreach ([
            fn () => DB::table('audit_log')->where('id', $entry->id)->delete(),
            fn () => AuditEntry::query()->whereKey($entry->id)->delete(),
            fn () => AuditEntry::query()->update(['event' => 'x']),
            fn () => DB::statement('delete from audit_log'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The change should have been refused by the database.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $this->assertDatabaseHas('audit_log', ['id' => $entry->id, 'event' => $entry->event]);
    }

    public function test_truncate_is_refused_on_sqlite_where_it_is_a_delete(): void
    {
        // On MariaDB TRUNCATE does not fire DELETE triggers (documented in the README); SQLite implements it as a DELETE.
        AuditEntry::factory()->create();

        $this->expectException(QueryException::class);

        AuditEntry::query()->truncate();
    }

    public function test_inserting_still_works(): void
    {
        $before = AuditEntry::query()->count();
        $first = AuditEntry::factory()->create();
        $second = AuditEntry::factory()->create();
        DB::table('audit_log')->insert(['auditable_type' => 'x', 'auditable_id' => 1, 'event' => 'created', 'channel' => 'console', 'created_at' => now()]);

        $this->assertGreaterThanOrEqual($before + 3, AuditEntry::query()->count());
        $this->assertGreaterThan($first->id, $second->id);
    }

    public function test_the_eloquent_guard_still_answers_first_with_its_own_message(): void
    {
        $entry = AuditEntry::factory()->create();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('append-only');

        $entry->delete();
    }

    public function test_removing_a_user_is_refused_while_an_audit_entry_names_them_on_sqlite(): void
    {
        // The foreign key is ON DELETE SET NULL. MariaDB/InnoDB runs that action without firing triggers (so a user can
        // be removed and their entries read "Sistema"); SQLite fires the UPDATE trigger and refuses. Nothing in the app
        // deletes users, so this is only a difference between the test engine and production.
        $user = User::factory()->create();
        AuditEntry::factory()->create(['user_id' => $user->id]);

        $this->expectException(QueryException::class);

        DB::table('users')->where('id', $user->id)->delete();
    }

    public function test_the_migration_is_idempotent(): void
    {
        $migration = $this->migration();

        // Re-creating over existing triggers must succeed quietly, not fail and be swallowed by the migration's guard.
        Log::shouldReceive('warning')->never();

        $migration->up();
        $migration->up();
        app(AuditTriggers::class)->install();

        $this->assertSame(['audit_log_no_delete', 'audit_log_no_update'], $this->triggerNames());
        $entry = AuditEntry::factory()->create();
        $this->expectException(QueryException::class);
        DB::table('audit_log')->where('id', $entry->id)->delete();
    }

    public function test_down_removes_the_triggers_and_up_brings_them_back(): void
    {
        $migration = $this->migration();

        $migration->down();
        $this->assertSame([], $this->triggerNames());
        $this->assertFalse(app(AuditTriggers::class)->exists());

        $entry = AuditEntry::factory()->create();
        DB::table('audit_log')->where('id', $entry->id)->delete();
        $this->assertDatabaseMissing('audit_log', ['id' => $entry->id]);

        $migration->up();
        $this->assertSame(['audit_log_no_delete', 'audit_log_no_update'], $this->triggerNames());
    }

    public function test_a_failure_creating_the_triggers_never_blocks_the_migration(): void
    {
        // Shared hosting can lack the TRIGGER privilege or run with binary logging (error 1419). Simulated here by a
        // missing table, which makes CREATE TRIGGER fail.
        $migration = $this->migration();
        $migration->down();
        Schema::drop('audit_log');

        Log::shouldReceive('warning')->once()->withArgs(function (string $message, array $context = []) {
            return str_contains($message, 'audit_log') && isset($context['exception']) && ! str_contains(json_encode($context), 'password');
        });

        $migration->up();

        $this->assertFalse(app(AuditTriggers::class)->exists());
    }

    public function test_other_drivers_are_skipped_silently(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('pgsql');
        $connection->shouldNotReceive('unprepared');
        $connection->shouldNotReceive('statement');

        $triggers = new AuditTriggers($connection);

        $this->assertFalse($triggers->supported());
        $this->assertFalse($triggers->install());
        $this->assertNull($triggers->exists(), 'Presence is unknown on a driver the app does not support.');
        $this->assertSame([], AuditTriggers::statements('pgsql'));
    }

    public function test_the_mariadb_and_mysql_statements(): void
    {
        foreach (['mariadb', 'mysql'] as $driver) {
            $sql = AuditTriggers::statements($driver);

            $this->assertSame([
                'DROP TRIGGER IF EXISTS audit_log_no_update',
                'DROP TRIGGER IF EXISTS audit_log_no_delete',
            ], array_slice($sql, 0, 2));
            $this->assertCount(4, $sql);
            $this->assertStringContainsString('CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log FOR EACH ROW', $sql[2]);
            $this->assertStringContainsString("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only: rows cannot be updated'", $sql[2]);
            $this->assertStringContainsString('CREATE TRIGGER audit_log_no_delete BEFORE DELETE ON audit_log FOR EACH ROW', $sql[3]);
            $this->assertStringContainsString("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only: rows cannot be deleted'", $sql[3]);
            $this->assertStringNotContainsString('DELIMITER', implode(';', $sql), 'PDO sends one statement at a time; DELIMITER is a client command.');
        }
    }

    public function test_the_sqlite_statements(): void
    {
        $sql = AuditTriggers::statements('sqlite');

        $this->assertCount(4, $sql);
        $this->assertStringContainsString('CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log', $sql[2]);
        $this->assertStringContainsString("RAISE(ABORT, 'audit_log is append-only: rows cannot be updated')", $sql[2]);
        $this->assertStringContainsString('CREATE TRIGGER audit_log_no_delete BEFORE DELETE ON audit_log', $sql[3]);
    }

    public function test_the_exists_check_answers_for_mariadb_through_information_schema(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mariadb');
        $connection->shouldReceive('select')
            ->once()
            ->withArgs(fn (string $sql, array $bindings) => str_contains($sql, 'information_schema.TRIGGERS') && str_contains($sql, 'DATABASE()') && $bindings === ['audit_log', 'audit_log_no_update', 'audit_log_no_delete'])
            ->andReturn([(object) ['total' => 2]]);

        $this->assertTrue((new AuditTriggers($connection))->exists());
    }

    public function test_exists_is_false_when_only_one_trigger_is_there_and_null_when_the_check_fails(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mariadb');
        $connection->shouldReceive('select')->once()->andReturn([(object) ['total' => 1]]);
        $this->assertFalse((new AuditTriggers($connection))->exists());

        $failing = Mockery::mock(Connection::class);
        $failing->shouldReceive('getDriverName')->andReturn('mariadb');
        $failing->shouldReceive('select')->andThrow(new \RuntimeException('denied'));
        $this->assertNull((new AuditTriggers($failing))->exists(), 'An unreadable catalog is unknown, not absent.');
    }
}
