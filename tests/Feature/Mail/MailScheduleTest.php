<?php

namespace Tests\Feature\Mail;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class MailScheduleTest extends TestCase
{
    private function flushEvent(): Event
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'mail:flush-outbox'));

        $this->assertCount(1, $events, 'mail:flush-outbox must be scheduled exactly once.');

        return $events->first();
    }

    public function test_the_outbox_is_flushed_every_five_minutes(): void
    {
        $this->assertSame('*/5 * * * *', $this->flushEvent()->expression);
    }

    public function test_the_flush_never_overlaps_itself_and_its_lock_expires(): void
    {
        $event = $this->flushEvent();

        $this->assertTrue($event->withoutOverlapping);
        // The default lock lasts 24 hours, which a crashed run would hold; keep it short.
        $this->assertLessThanOrEqual(30, $event->expiresAt);
    }

    public function test_the_owner_digest_runs_weekly_on_monday_at_eight_bogota_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'gestion-ia:owner-digest'));

        $this->assertCount(1, $events, 'gestion-ia:owner-digest must be scheduled exactly once.');
        $event = $events->first();
        $this->assertSame('0 8 * * 1', $event->expression);
        $this->assertSame('America/Bogota', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }
}
