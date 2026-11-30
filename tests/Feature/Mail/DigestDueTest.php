<?php

namespace Tests\Feature\Mail;

use App\Actions\ChangeSetting;
use App\Mail\Digest\DigestSchedule;
use App\Models\DigestRun;
use App\Models\Setting;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Tests\TestCase;

/**
 * When the digest is due. digest:send is scheduled every minute behind a `when()` filter that is READ ONLY, and a
 * `before()` callback that consumes the day's attempt marker only when the event really runs. Due means: the Bogota
 * clock is inside the catch-up window that starts at the effective time, today was not attempted (cache marker) and no
 * digest was queued today (digest_runs). A failure to read the settings or digest_runs means "not due", never "due".
 *
 * Changed in the T9c fix round (the first version consumed the marker inside the filter and had no window).
 */
class DigestDueTest extends TestCase
{
    use RefreshDatabase;

    private bool $failReads = false;

    /** SQL fragment of the queries that must fail while $failReads is true. */
    private string $failing = '';

    protected function setUp(): void
    {
        parent::setUp();

        // Simulates a database that cannot be read, for the queries that mention $failing.
        DB::connection()->beforeExecuting(function (string $query) {
            if ($this->failReads && $this->failing !== '' && str_contains($query, $this->failing)) {
                throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        });
    }

    private function at(string $bogota): void
    {
        $this->travelTo(CarbonImmutable::parse($bogota, 'America/Bogota'));
    }

    private function setTime(?string $time): void
    {
        app(ChangeSetting::class)->handle(Settings::DIGEST_TIME, $time);
    }

    private function event(): Event
    {
        return collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, 'digest:send'));
    }

    /**
     * One scheduler minute as schedule:run does it: the filters, then, when the event runs, its before callbacks.
     */
    private function minute(): bool
    {
        $event = $this->event();

        if (! $event->filtersPass($this->app)) {
            return false;
        }

        $event->callBeforeCallbacks($this->app);

        return true;
    }

    private function breakReads(string $fragment): void
    {
        $this->failing = $fragment;
        $this->failReads = true;
    }

    // --- the clock -------------------------------------------------------------------

    public function test_it_is_not_due_before_the_time(): void
    {
        $this->at('2026-11-06 05:59:00');

        $this->assertFalse($this->minute());
        $this->assertFalse(Cache::has('digest:attempt:2026-11-06'));
    }

    public function test_it_is_due_at_the_time_once_and_not_again_the_same_day(): void
    {
        $this->at('2026-11-06 06:00:00');
        $this->assertTrue($this->minute());

        $this->at('2026-11-06 06:00:40');
        $this->assertFalse($this->minute());
        $this->at('2026-11-06 06:01:00');
        $this->assertFalse($this->minute());
        $this->at('2026-11-06 07:30:00');
        $this->assertFalse($this->minute());
    }

    public function test_a_missed_minute_is_caught_up_inside_the_window(): void
    {
        $this->at('2026-11-06 06:14:00');

        $this->assertTrue($this->minute());
        $this->at('2026-11-06 06:15:00');
        $this->assertFalse($this->minute());
    }

    public function test_the_catch_up_window_is_two_hours_and_then_the_day_is_given_up(): void
    {
        $this->assertSame(120, DigestSchedule::CATCH_UP_MINUTES);

        $this->at('2026-11-06 07:59:00');
        $this->assertTrue(DigestSchedule::dueNow(), 'Last minute of the window.');
        $this->at('2026-11-06 08:00:00');
        $this->assertFalse(DigestSchedule::dueNow(), 'Two hours after 06:00 the window is closed.');
        $this->at('2026-11-06 22:40:00');
        $this->assertFalse(DigestSchedule::dueNow());
    }

    public function test_a_deploy_or_a_cron_that_comes_back_late_does_not_fire_at_an_arbitrary_hour(): void
    {
        $this->at('2026-11-06 22:40:00');
        $this->assertFalse($this->minute());
        $this->assertFalse(Cache::has('digest:attempt:2026-11-06'));

        // The next day's window applies normally.
        $this->at('2026-11-07 06:00:00');
        $this->assertTrue($this->minute());
    }

    public function test_the_next_day_is_due_again(): void
    {
        $this->at('2026-11-06 06:00:00');
        $this->assertTrue($this->minute());

        $this->at('2026-11-07 05:59:00');
        $this->assertFalse($this->minute());
        $this->at('2026-11-07 06:00:00');
        $this->assertTrue($this->minute());
    }

    public function test_a_window_that_would_cross_midnight_ends_at_midnight_and_the_day_is_the_bogota_day(): void
    {
        // 23:30 in Bogota on the 6th is already the 7th in UTC.
        $this->setTime('23:00');
        $this->at('2026-11-06 23:30:00');
        $this->assertTrue($this->minute());

        // 00:10 in Bogota on the 7th is a new day: before 23:00, and yesterday's window does not carry over.
        $this->at('2026-11-07 00:10:00');
        $this->assertFalse($this->minute());
        $this->at('2026-11-07 23:00:00');
        $this->assertTrue($this->minute());
    }

    public function test_a_stored_time_replaces_the_configured_one(): void
    {
        $this->setTime('07:30');

        $this->at('2026-11-06 06:00:00');
        $this->assertFalse(DigestSchedule::dueNow());
        $this->at('2026-11-06 07:29:00');
        $this->assertFalse(DigestSchedule::dueNow());
        $this->at('2026-11-06 07:30:00');
        $this->assertTrue(DigestSchedule::dueNow());
    }

    public function test_changing_the_time_to_an_earlier_hour_after_todays_attempt_never_sends_twice(): void
    {
        $this->at('2026-11-06 06:00:00');
        $this->assertTrue($this->minute());

        $this->at('2026-11-06 06:30:00');
        $this->setTime('05:00');

        $this->assertFalse($this->minute());
        $this->at('2026-11-06 06:59:00');
        $this->assertFalse($this->minute());
        // Tomorrow the new, earlier time applies.
        $this->at('2026-11-07 05:00:00');
        $this->assertTrue($this->minute());
    }

    public function test_changing_the_time_to_a_later_hour_before_the_old_one_delays_the_run(): void
    {
        $this->at('2026-11-06 05:00:00');
        $this->setTime('09:00');

        $this->at('2026-11-06 06:00:00');
        $this->assertFalse(DigestSchedule::dueNow());
        $this->at('2026-11-06 09:00:00');
        $this->assertTrue(DigestSchedule::dueNow());
    }

    // --- the settings: no row is not the same as a read error -------------------------

    public function test_a_missing_settings_table_counts_as_nothing_stored_and_uses_the_configured_time(): void
    {
        Schema::drop('settings');
        config(['digest.time' => '05:00']);

        $this->at('2026-11-06 04:59:00');
        $this->assertFalse(DigestSchedule::dueNow());
        $this->at('2026-11-06 05:00:00');
        $this->assertTrue(DigestSchedule::dueNow());
    }

    public function test_a_stored_value_that_is_not_a_time_uses_the_configured_time(): void
    {
        Setting::query()->create(['key' => Settings::DIGEST_TIME, 'value' => 'banana']);

        $this->at('2026-11-06 05:59:00');
        $this->assertFalse(DigestSchedule::dueNow());
        $this->at('2026-11-06 06:00:00');
        $this->assertTrue(DigestSchedule::dueNow());
    }

    public function test_a_read_error_with_a_stored_time_is_not_due_and_touches_no_marker(): void
    {
        // 18:00 is stored; at 06:30 (inside the window of the 06:00 default) reading the settings fails. Falling back to
        // 06:00 would have sent at the wrong hour and burned the day.
        $this->setTime('18:00');
        $this->at('2026-11-06 06:30:00');
        $this->breakReads('from "settings"');

        $this->assertFalse($this->minute());
        $this->assertFalse(Cache::has('digest:attempt:2026-11-06'), 'No marker was consumed.');

        // The database is back at 18:00: the stored time still rules and the day was not lost.
        $this->failReads = false;
        $this->at('2026-11-06 18:00:00');
        $this->assertTrue($this->minute());
    }

    public function test_a_database_that_is_down_entirely_is_not_due(): void
    {
        config(['digest.time' => '06:00']);
        $this->at('2026-11-06 06:00:00');
        $this->breakReads('select');

        $this->assertFalse($this->minute());

        $this->failReads = false;
        $this->assertTrue($this->minute(), 'The next minute retries and the day is still open.');
    }

    // --- the database guard against a lost cache -----------------------------------------

    public function test_a_digest_queued_today_blocks_another_even_after_the_cache_was_wiped(): void
    {
        $this->at('2026-11-06 06:00:00');
        $this->assertTrue($this->minute());
        DigestRun::factory()->create(['created_at' => '2026-11-06 06:00:05']);

        Cache::flush();

        $this->at('2026-11-06 06:10:00');
        $this->assertFalse($this->minute());
    }

    public function test_a_digest_of_yesterday_does_not_block_today(): void
    {
        DigestRun::factory()->create(['created_at' => '2026-11-05 06:00:05']);

        $this->at('2026-11-06 06:00:00');

        $this->assertTrue($this->minute());
    }

    public function test_a_digest_run_counts_by_its_bogota_date_not_the_utc_date(): void
    {
        // 23:50 Bogota on the 5th is 04:50 UTC on the 6th: still the 5th for the digest.
        DigestRun::factory()->create(['created_at' => '2026-11-05 23:50:00']);

        $this->at('2026-11-06 06:00:00');

        $this->assertTrue($this->minute());
    }

    public function test_a_read_error_on_digest_runs_is_not_due(): void
    {
        $this->at('2026-11-06 06:00:00');
        $this->breakReads('"digest_runs"');

        $this->assertFalse($this->minute());
        $this->assertFalse(Cache::has('digest:attempt:2026-11-06'));
    }

    public function test_the_database_is_only_asked_inside_the_window_and_before_the_marker(): void
    {
        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, '"digest_runs"')) {
                $queries++;
            }
        });

        $this->at('2026-11-06 05:00:00');
        $this->assertFalse(DigestSchedule::dueNow());
        $this->at('2026-11-06 09:00:00');
        $this->assertFalse(DigestSchedule::dueNow());
        $this->assertSame(0, $queries, 'Outside the window no digest_runs query is made.');

        $this->at('2026-11-06 06:00:00');
        $this->assertTrue($this->minute());
        $asked = $queries;
        $this->at('2026-11-06 06:01:00');
        $this->assertFalse($this->minute());
        $this->assertSame($asked, $queries, 'With the marker set a minute costs no digest_runs query.');
    }

    // --- the cache ---------------------------------------------------------------------------

    public function test_a_broken_cache_falls_back_to_the_exact_minute_so_it_cannot_run_every_minute(): void
    {
        config(['cache.default' => 'database', 'cache.stores.database.table' => 'missing_cache_table']);

        $this->at('2026-11-06 05:59:00');
        $this->assertFalse($this->minute());
        $this->at('2026-11-06 06:00:00');
        $this->assertTrue($this->minute());
        $this->at('2026-11-06 06:01:00');
        $this->assertFalse($this->minute());
        $this->at('2026-11-06 07:00:00');
        $this->assertFalse($this->minute());
    }

    // --- the event: the filter is read only, the callback consumes -----------------------------

    public function test_the_scheduled_event_runs_every_minute_in_bogota_without_overlapping(): void
    {
        $event = $this->event();

        $this->assertSame('* * * * *', $event->expression);
        $this->assertSame('America/Bogota', (string) $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_asking_the_filter_never_consumes_the_attempt(): void
    {
        $this->at('2026-11-06 06:00:00');
        $event = $this->event();

        $this->assertTrue($event->filtersPass($this->app));
        $this->assertTrue($event->filtersPass($this->app), 'Asking again changes nothing.');
        $this->assertFalse(Cache::has('digest:attempt:2026-11-06'));
    }

    public function test_the_before_callback_consumes_the_attempt_and_the_filter_then_refuses(): void
    {
        $this->at('2026-11-06 06:00:00');
        $event = $this->event();

        $this->assertTrue($event->filtersPass($this->app));
        $event->callBeforeCallbacks($this->app);

        $this->assertTrue(Cache::has('digest:attempt:2026-11-06'));
        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_an_event_skipped_because_the_previous_run_is_still_going_does_not_burn_the_day(): void
    {
        $this->at('2026-11-06 06:00:00');
        $event = $this->event();

        // The overlap mutex of a still running digest:send. Laravel asks the `when` filter BEFORE this rejection.
        $this->assertTrue($event->mutex->create($event));
        $this->assertFalse($event->filtersPass($this->app), 'Skipped: the previous run holds the mutex.');
        $this->assertFalse(Cache::has('digest:attempt:2026-11-06'), 'A skipped event consumed nothing.');

        // The run finishes; the next minute is still inside the window and goes ahead.
        $event->mutex->forget($event);
        $this->at('2026-11-06 06:01:00');
        $this->assertTrue($event->filtersPass($this->app));
        $event->callBeforeCallbacks($this->app);
        $this->assertTrue(Cache::has('digest:attempt:2026-11-06'));
    }

    // --- display -------------------------------------------------------------------------------

    public function test_the_next_run_is_today_before_the_time_tomorrow_after_the_attempt_and_next_minute_when_due(): void
    {
        $this->at('2026-11-06 05:00:00');
        $this->assertSame('2026-11-06 06:00', DigestSchedule::nextRun()->format('Y-m-d H:i'));

        $this->at('2026-11-06 06:00:00');
        $this->minute();
        $this->assertSame('2026-11-07 06:00', DigestSchedule::nextRun()->format('Y-m-d H:i'));

        $this->at('2026-11-07 06:30:20');
        $this->assertSame('2026-11-07 06:31', DigestSchedule::nextRun()->format('Y-m-d H:i'));
    }

    public function test_after_the_window_without_an_attempt_the_next_run_is_tomorrow(): void
    {
        $this->at('2026-11-06 22:40:00');

        $this->assertSame('2026-11-07 06:00', DigestSchedule::nextRun()->format('Y-m-d H:i'));
    }

    public function test_the_attempt_marker_lives_in_the_cache_under_the_bogota_date(): void
    {
        $this->at('2026-11-06 06:00:00');

        $this->minute();

        $this->assertTrue(Cache::has('digest:attempt:2026-11-06'));
    }
}
