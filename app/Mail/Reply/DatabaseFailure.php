<?php

namespace App\Mail\Reply;

use PDOException;
use Throwable;

/**
 * Tells a failure of the database itself (the connection dropped, a deadlock, a lock wait timeout) from a
 * problem with one message. The first kind says nothing about the message, so it is never recorded as
 * that message's outcome: the message is retried.
 *
 * It looks ONLY at the codes the driver reports (SQLSTATE and the driver's error number, on the PDOException
 * somewhere in the chain), never at the text of a message: a QueryException message embeds the bound SQL
 * values, which an e-mail controls, and a body that says "Deadlock found when trying to get lock" must not
 * be able to make the poller abort and repeat forever. For the same reason the classes Laravel throws
 * (DeadlockException, LostConnectionException) prove nothing: Laravel chooses them by reading the message too.
 * Only the driver codes of the PDOException inside them do.
 */
final class DatabaseFailure
{
    /** MySQL/MariaDB: 1213 deadlock, 1205 lock wait timeout. SQLSTATE 40001 is the standard serialization failure. */
    private const CONCURRENCY_CODES = [1213, 1205];

    private const CONCURRENCY_STATES = ['40001'];

    /** MySQL/MariaDB client codes: 2002/2003 cannot connect, 2006 gone away, 2013 lost during query, 2055 lost connection. */
    private const CONNECTION_CODES = [2002, 2003, 2006, 2013, 2055];

    /** A deadlock, a serialization failure or a lock wait timeout: worth repeating right away. */
    public static function isConcurrency(Throwable $e): bool
    {
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            [$state, $codes] = self::driverCodes($t);

            if (in_array($state, self::CONCURRENCY_STATES, true) || array_intersect($codes, self::CONCURRENCY_CODES) !== []) {
                return true;
            }
        }

        return false;
    }

    public static function isLostConnection(Throwable $e): bool
    {
        for ($t = $e; $t !== null; $t = $t->getPrevious()) {
            [$state, $codes] = self::driverCodes($t);

            // SQLSTATE class 08 is "connection exception".
            if (($state !== null && str_starts_with($state, '08')) || array_intersect($codes, self::CONNECTION_CODES) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the failure belongs to the database and not to the message.
     */
    public static function isInfrastructure(Throwable $e): bool
    {
        return self::isConcurrency($e) || self::isLostConnection($e);
    }

    /**
     * @return array{0: string|null, 1: list<int>} the SQLSTATE and the driver error numbers a PDOException carries
     */
    private static function driverCodes(Throwable $e): array
    {
        if (! $e instanceof PDOException) {
            return [null, []];
        }

        $info = is_array($e->errorInfo) ? $e->errorInfo : [];
        $state = isset($info[0]) && is_string($info[0]) ? $info[0] : null;
        $codes = [];

        if (isset($info[1]) && is_numeric($info[1])) {
            $codes[] = (int) $info[1];
        }

        // A connection that fails before any query has no errorInfo: PDO puts the driver number in the code.
        if (is_int($e->getCode())) {
            $codes[] = $e->getCode();
        } elseif ($state === null && is_string($e->getCode()) && $e->getCode() !== '') {
            $state = $e->getCode();
        }

        return [$state, $codes];
    }
}
