<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Reply\PollHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

/**
 * The poller's last-run record: one cache key with the time, the outcome (ok, or the class of the error) and how many
 * messages it saw. Nothing sensitive, and it must never be the reason a poll or a page fails.
 */
class PollHeartbeatTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->travelTo(CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC'));
    }

    public function test_nothing_is_recorded_until_a_run_records_it(): void
    {
        $this->assertNull(PollHeartbeat::read());
    }

    public function test_a_successful_run_round_trips(): void
    {
        PollHeartbeat::record(true, null, 7);

        $beat = PollHeartbeat::read();

        $this->assertSame(true, $beat['ok']);
        $this->assertNull($beat['error']);
        $this->assertSame(7, $beat['seen']);
        $this->assertTrue($beat['at']->equalTo(CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC')));
    }

    public function test_a_failed_run_keeps_the_class_name_only(): void
    {
        PollHeartbeat::record(false, RuntimeException::class, 0);
        $this->assertSame('RuntimeException', PollHeartbeat::read()['error']);
        $this->assertSame(false, PollHeartbeat::read()['ok']);

        // Anything that is not a plain class name is replaced, never stored: a message could carry an address.
        PollHeartbeat::record(false, 'Boom: ana@segurex.test said no', 0);
        $this->assertSame('Error', PollHeartbeat::read()['error']);

        PollHeartbeat::record(false, null, 0);
        $this->assertSame('Error', PollHeartbeat::read()['error'], 'A failure always names something.');
    }

    public function test_it_lives_under_one_key_and_a_newer_run_replaces_it(): void
    {
        PollHeartbeat::record(true, null, 1);
        $this->travel(2)->minutes();
        PollHeartbeat::record(false, RuntimeException::class, 2);

        $this->assertSame(2, PollHeartbeat::read()['seen']);
        $this->assertSame('mail:poll-replies:heartbeat', PollHeartbeat::KEY);
        $this->assertTrue(Cache::has(PollHeartbeat::KEY));
    }

    public function test_unreadable_values_read_as_nothing(): void
    {
        foreach ([
            'text', 5, [], ['at' => 'x'], ['at' => '2026-11-05T15:30:00Z'],
            ['at' => '2026-11-05T15:30:00Z', 'ok' => 'yes', 'seen' => 1],
            ['at' => 'not a date', 'ok' => true, 'seen' => 1],
            ['at' => '2026-11-05T15:30:00Z', 'ok' => true, 'seen' => -3],
            ['at' => '2026-11-05T15:30:00Z', 'ok' => true, 'seen' => 'many'],
            ['at' => '2026-11-05T15:30:00Z', 'ok' => false, 'seen' => 1, 'error' => '<b>x</b>'],
        ] as $stored) {
            Cache::forever(PollHeartbeat::KEY, $stored);
            $this->assertNull(PollHeartbeat::read(), json_encode($stored));
        }
    }

    public function test_recording_never_throws_when_the_cache_is_down(): void
    {
        Event::listen(KeyWritten::class, fn (KeyWritten $event) => $event->key === PollHeartbeat::KEY ? throw new RuntimeException('cache down') : null);

        PollHeartbeat::record(true, null, 3);

        $this->assertTrue(true, 'record() returned instead of throwing.');
    }

    public function test_reading_never_throws_when_the_cache_is_down(): void
    {
        PollHeartbeat::record(true, null, 3);
        Event::listen(CacheHit::class, fn (CacheHit $event) => $event->key === PollHeartbeat::KEY ? throw new RuntimeException('cache down') : null);

        $this->assertNull(PollHeartbeat::read());
    }

    public function test_staleness(): void
    {
        $now = CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC');
        $at = fn (int $minutesAgo) => ['at' => $now->subMinutes($minutesAgo), 'ok' => true, 'error' => null, 'seen' => 0];

        $this->assertFalse(PollHeartbeat::isStale($at(0), $now));
        $this->assertFalse(PollHeartbeat::isStale($at(10), $now), 'Exactly ten minutes is still on time.');
        $this->assertTrue(PollHeartbeat::isStale($at(11), $now));
        $this->assertTrue(PollHeartbeat::isStale(null, $now), 'No record at all counts as stale.');
        $this->assertFalse(PollHeartbeat::isStale(['at' => $now->addMinutes(3), 'ok' => true, 'error' => null, 'seen' => 0], $now), 'A clock a little ahead is not stale.');
        $this->assertSame(10, PollHeartbeat::STALE_AFTER_MINUTES);
    }
}
