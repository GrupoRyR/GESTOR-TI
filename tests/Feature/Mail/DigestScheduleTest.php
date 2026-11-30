<?php

namespace Tests\Feature\Mail;

use App\Mail\Digest\DigestSchedule;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesGraph;
use Tests\TestCase;

class DigestScheduleTest extends TestCase
{
    use FakesGraph;

    private function digestEvent(): Event
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'digest:send'));

        $this->assertCount(1, $events, 'digest:send must be scheduled exactly once.');

        return $events->first();
    }

    // Changed in T9c: the time is editable on screen, so the scheduler no longer holds a fixed cron expression. The event
    // runs every minute and a filter, evaluated only when schedule:run runs, decides (see DigestDueTest).
    public function test_the_digest_is_scheduled_every_minute_in_bogota_behind_a_filter_without_overlapping(): void
    {
        $event = $this->digestEvent();

        $this->assertSame('* * * * *', $event->expression);
        $this->assertSame('America/Bogota', (string) $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    public function test_booting_and_listing_the_schedule_touches_neither_the_database_nor_the_cache(): void
    {
        // No migrations ran in this test: the settings table does not exist, like during `php artisan migrate`.
        $this->assertFalse(Schema::hasTable('settings'));

        $this->refreshApplication();
        $this->digestEvent();

        $this->assertSame('06:00', DigestSchedule::effectiveTime());
        $this->assertFalse(Schema::hasTable('settings'));
    }

    public function test_the_shipped_default_time_is_0600_and_comes_from_digest_time(): void
    {
        $source = file_get_contents(config_path('digest.php'));

        $this->assertStringContainsString("env('DIGEST_TIME', '06:00')", $source);
        $this->assertSame('06:00', DigestSchedule::time());
    }

    // T9c fix round: the two tests that put DIGEST_TIME in $_SERVER and asked dueNow() were removed. dueNow() now also
    // reads digest_runs (a read it cannot make is "not due"), so it needs the migrated database of DigestDueTest, which
    // covers the configured time directly (a missing settings table, a stored value that is not a time). The wiring from
    // the environment to config is the test above that reads config/digest.php.

    public function test_the_invalid_time_warning_is_written_once_a_day_not_on_every_boot(): void
    {
        config(['digest.time' => 'whenever']);
        $logs = $this->captureLogs();

        foreach (range(1, 5) as $_) {
            $this->assertSame('06:00', DigestSchedule::time());
        }

        $this->assertCount(1, $logs->getArrayCopy());

        // The next day it warns again.
        $this->travel(1)->days();
        $this->assertSame('06:00', DigestSchedule::time());
        $this->assertCount(2, $logs->getArrayCopy());
    }

    public function test_a_broken_cache_never_stops_the_application_from_booting(): void
    {
        config(['digest.time' => 'whenever', 'cache.default' => 'database', 'cache.stores.database.table' => 'missing_cache_table']);

        $this->assertSame('06:00', DigestSchedule::time());
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function times(): array
    {
        return [
            'valid morning' => ['07:30', '07:30'],
            'valid midnight' => ['00:00', '00:00'],
            'valid late' => ['23:59', '23:59'],
            'padded with spaces' => [' 07:30 ', '07:30'],
        ];
    }

    #[DataProvider('times')]
    public function test_a_valid_time_is_used(mixed $configured, string $expected): void
    {
        config(['digest.time' => $configured]);
        $logs = $this->captureLogs();

        $this->assertSame($expected, DigestSchedule::time());
        $this->assertCount(0, $logs->getArrayCopy());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidTimes(): array
    {
        return [
            'hour 24' => ['24:00'],
            'minute 60' => ['12:60'],
            'no colon' => ['0600'],
            'one digit hour' => ['6:00'],
            'seconds' => ['06:00:00'],
            'words' => ['mañana'],
            'empty' => [''],
            'null' => [null],
            'trailing newline' => ["06:00\n"],
            'array' => [['06:00']],
        ];
    }

    #[DataProvider('invalidTimes')]
    public function test_an_invalid_time_falls_back_to_0600_and_warns_once(mixed $configured): void
    {
        config(['digest.time' => $configured]);
        $logs = $this->captureLogs();

        $this->assertSame('06:00', DigestSchedule::time());

        $lines = $logs->getArrayCopy();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('warning', $lines[0]);
        $this->assertStringContainsString('DIGEST_TIME', $lines[0]);
    }
}
