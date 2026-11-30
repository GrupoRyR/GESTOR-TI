<?php

namespace App\Support\Hardening;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Database-level append-only protection of `audit_log`: a BEFORE UPDATE and a BEFORE DELETE trigger that abort with a
 * clear message. Eloquent already refuses to change an entry; this stops the query builder, raw SQL and a mistaken script too.
 *
 * Supported: MariaDB/MySQL and SQLite (the test engine). Any other driver is skipped silently.
 *
 * Limits, all documented in the README:
 *  - TRUNCATE and DROP TABLE do not fire row triggers on MariaDB/MySQL, and anyone with the TRIGGER privilege can drop the triggers.
 *  - Cascaded foreign key actions do not fire triggers on InnoDB, so `ON DELETE SET NULL` can still clear `user_id`
 *    when a user is removed (SQLite does fire them and refuses).
 *  - Creating triggers needs the TRIGGER privilege and, with binary logging, either SUPER or
 *    log_bin_trust_function_creators (error 1419). Shared hosting often lacks them, which is why the migration never
 *    fails the deploy and `app:preflight` reports whether the triggers exist.
 */
class AuditTriggers
{
    public const TABLE = 'audit_log';

    public const NO_UPDATE = 'audit_log_no_update';

    public const NO_DELETE = 'audit_log_no_delete';

    private const MESSAGE_UPDATE = 'audit_log is append-only: rows cannot be updated';

    private const MESSAGE_DELETE = 'audit_log is append-only: rows cannot be deleted';

    public function __construct(private readonly ?Connection $connection = null) {}

    /** Whether this connection's driver is one the triggers are written for. */
    public function supported(): bool
    {
        return self::driverIsSupported($this->connection()->getDriverName());
    }

    /**
     * (Re)creates both triggers: dropped first, so running it twice is harmless. Throws when the database refuses
     * (missing privilege, binary logging...); the caller decides what that means.
     *
     * @return bool false when the driver is not supported (nothing was done)
     */
    public function install(): bool
    {
        if (! $this->supported()) {
            return false;
        }

        foreach (self::statements($this->connection()->getDriverName()) as $sql) {
            $this->connection()->unprepared($sql);
        }

        return true;
    }

    /** Drops both triggers (a no-op for an unsupported driver). */
    public function drop(): void
    {
        if (! $this->supported()) {
            return;
        }

        foreach (self::dropStatements() as $sql) {
            $this->connection()->unprepared($sql);
        }
    }

    /**
     * @return bool|null true when both triggers exist, false when one or both are missing, null when it cannot be
     *                   known (unsupported driver, or the catalog could not be read)
     */
    public function exists(): ?bool
    {
        if (! $this->supported()) {
            return null;
        }

        try {
            if ($this->connection()->getDriverName() === 'sqlite') {
                $rows = $this->connection()->select(
                    "select count(*) as total from sqlite_master where type = 'trigger' and tbl_name = ? and name in (?, ?)",
                    [self::TABLE, self::NO_UPDATE, self::NO_DELETE],
                );
            } else {
                $rows = $this->connection()->select(
                    'select count(*) as total from information_schema.TRIGGERS where TRIGGER_SCHEMA = DATABASE() and EVENT_OBJECT_TABLE = ? and TRIGGER_NAME in (?, ?)',
                    [self::TABLE, self::NO_UPDATE, self::NO_DELETE],
                );
            }
        } catch (Throwable) {
            return null;
        }

        return (int) ($rows[0]->total ?? 0) === 2;
    }

    /**
     * The statements for a driver, one per call (PDO cannot send several, and DELIMITER is a client command): both
     * drops, then both creates. Empty for an unsupported driver.
     *
     * @return list<string>
     */
    public static function statements(string $driver): array
    {
        if (! self::driverIsSupported($driver)) {
            return [];
        }

        $table = self::TABLE;

        if ($driver === 'sqlite') {
            return [
                ...self::dropStatements(),
                'CREATE TRIGGER '.self::NO_UPDATE." BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '".self::MESSAGE_UPDATE."'); END",
                'CREATE TRIGGER '.self::NO_DELETE." BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '".self::MESSAGE_DELETE."'); END",
            ];
        }

        return [
            ...self::dropStatements(),
            'CREATE TRIGGER '.self::NO_UPDATE." BEFORE UPDATE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE_UPDATE."'",
            'CREATE TRIGGER '.self::NO_DELETE." BEFORE DELETE ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE_DELETE."'",
        ];
    }

    /** @return list<string> */
    private static function dropStatements(): array
    {
        return ['DROP TRIGGER IF EXISTS '.self::NO_UPDATE, 'DROP TRIGGER IF EXISTS '.self::NO_DELETE];
    }

    private static function driverIsSupported(string $driver): bool
    {
        return in_array($driver, ['mariadb', 'mysql', 'sqlite'], true);
    }

    private function connection(): Connection
    {
        return $this->connection ?? DB::connection();
    }
}
