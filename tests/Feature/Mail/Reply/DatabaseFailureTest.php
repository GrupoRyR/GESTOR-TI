<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Reply\DatabaseFailure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BuildsDatabaseErrors;
use Tests\TestCase;

/**
 * A database failure is recognized by the codes the DRIVER reports (SQLSTATE and driver error number), never by
 * the text of the message: a QueryException message embeds the bound values, which an e-mail can control.
 */
class DatabaseFailureTest extends TestCase
{
    use BuildsDatabaseErrors;

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function concurrencyCodes(): array
    {
        return [
            'deadlock' => ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
            'serialization failure' => ['40001', 1213, 'Serialization failure'],
            'lock wait timeout' => ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'],
            'sqlstate only' => ['40001', 0, 'x'],
        ];
    }

    #[DataProvider('concurrencyCodes')]
    public function test_a_deadlock_or_lock_timeout_is_recognized_by_its_codes(string $state, int $code, string $message): void
    {
        $e = $this->queryError($state, $code, $message);

        $this->assertTrue(DatabaseFailure::isConcurrency($e));
        $this->assertFalse(DatabaseFailure::isLostConnection($e));
        $this->assertTrue(DatabaseFailure::isInfrastructure($e));
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function connectionCodes(): array
    {
        return [
            'server has gone away' => ['HY000', 2006],
            'lost connection during query' => ['HY000', 2013],
            'cannot connect' => ['HY000', 2002],
            'host unreachable' => ['HY000', 2003],
            'connection exception class' => ['08006', 0],
            'connection failure class' => ['08S01', 0],
        ];
    }

    #[DataProvider('connectionCodes')]
    public function test_a_lost_connection_is_recognized_by_its_codes(string $state, int $code): void
    {
        $e = $this->queryError($state, $code, 'whatever the driver says');

        $this->assertTrue(DatabaseFailure::isLostConnection($e));
        $this->assertTrue(DatabaseFailure::isInfrastructure($e));
    }

    public function test_a_connection_that_failed_before_a_query_carries_its_code_in_the_exception_code(): void
    {
        // PDO reports a failed connect as a PDOException whose code is the driver number and with no errorInfo.
        $e = new PDOException('SQLSTATE[HY000] [2002] Connection refused', 2002);

        $this->assertTrue(DatabaseFailure::isLostConnection($e));
    }

    public function test_the_codes_are_found_through_laravels_wrappers(): void
    {
        $deadlock = new DeadlockException('wrapped', 0, $this->deadlock());
        $lost = new RuntimeException('outer', 0, $this->connectionLost());

        $this->assertTrue(DatabaseFailure::isConcurrency($deadlock));
        $this->assertTrue(DatabaseFailure::isLostConnection($lost));

        // The wrapper classes alone prove nothing: Laravel picks them by reading the (attacker-influenced) message.
        $this->assertFalse(DatabaseFailure::isConcurrency(new DeadlockException('Deadlock found when trying to get lock')));
        $this->assertFalse(DatabaseFailure::isLostConnection(new LostConnectionException('server has gone away')));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function hostileText(): array
    {
        return [
            'deadlock' => ['Deadlock found when trying to get lock; try restarting transaction'],
            'lock wait' => ['Lock wait timeout exceeded; try restarting transaction'],
            'gone away' => ['MySQL server has gone away'],
            'refused' => ['SQLSTATE[HY000] [2002] Connection refused'],
            'lost' => ['Lost connection to MySQL server during query'],
        ];
    }

    #[DataProvider('hostileText')]
    public function test_text_inside_a_data_error_never_makes_it_an_infrastructure_failure(string $text): void
    {
        // A unique violation whose message embeds the attacker's Message-ID, subject or body.
        $e = $this->queryError('23000', 1062, "Duplicate entry '$text' for key 'inbound_messages_internet_message_id_unique'");

        $this->assertFalse(DatabaseFailure::isConcurrency($e));
        $this->assertFalse(DatabaseFailure::isLostConnection($e));
        $this->assertFalse(DatabaseFailure::isInfrastructure($e));
    }

    #[DataProvider('hostileText')]
    public function test_an_exception_with_only_text_and_no_driver_codes_is_not_infrastructure(string $text): void
    {
        $this->assertFalse(DatabaseFailure::isInfrastructure(new RuntimeException($text)));
        $this->assertFalse(DatabaseFailure::isInfrastructure(new PDOException($text)));
    }

    public function test_a_data_error_that_also_embeds_hostile_text_in_the_sql_is_not_infrastructure(): void
    {
        $e = $this->queryError('22001', 1406, 'Data too long for column subject', "insert into comments (body) values ('Deadlock found when trying to get lock')");

        $this->assertFalse(DatabaseFailure::isInfrastructure($e));
    }
}
