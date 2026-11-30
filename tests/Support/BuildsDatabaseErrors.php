<?php

namespace Tests\Support;

use Illuminate\Database\QueryException;
use PDOException;

/**
 * Database exceptions shaped like the real ones: the driver reports SQLSTATE and a driver code in
 * `errorInfo`; the message also embeds the bound values, which can be attacker-controlled text.
 */
trait BuildsDatabaseErrors
{
    protected function pdoError(string $sqlState, int $driverCode, string $message): PDOException
    {
        $e = new PDOException("SQLSTATE[$sqlState]: $message");
        $e->errorInfo = [$sqlState, $driverCode, $message];

        return $e;
    }

    protected function queryError(string $sqlState, int $driverCode, string $message, string $sql = 'insert into comments'): QueryException
    {
        return new QueryException('mysql', $sql, [], $this->pdoError($sqlState, $driverCode, $message));
    }

    protected function deadlock(): QueryException
    {
        return $this->queryError('40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction');
    }

    protected function lockWaitTimeout(): QueryException
    {
        return $this->queryError('HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction');
    }

    protected function connectionLost(): QueryException
    {
        return $this->queryError('HY000', 2006, 'MySQL server has gone away');
    }
}
