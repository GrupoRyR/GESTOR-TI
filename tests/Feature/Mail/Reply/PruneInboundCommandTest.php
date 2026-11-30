<?php

namespace Tests\Feature\Mail\Reply;

use App\Models\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PruneInboundCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC'));
    }

    private function row(string $id, int $daysAgo): void
    {
        InboundMessage::remember($id, now()->subDays($daysAgo), 'ignored', 'no_token');
    }

    /**
     * @return list<string>
     */
    private function remaining(): array
    {
        return InboundMessage::query()->orderBy('id')->pluck('internet_message_id')->all();
    }

    public function test_it_deletes_only_rows_older_than_ninety_days_by_default(): void
    {
        $this->row('very-old', 120);
        $this->row('old', 91);
        $this->row('edge', 89);
        $this->row('recent', 1);

        $this->assertSame(0, Artisan::call('mail:prune-inbound'));

        $this->assertSame(['edge', 'recent'], $this->remaining());
        $this->assertStringContainsString('2', Artisan::output());
    }

    public function test_the_age_can_be_changed(): void
    {
        $this->row('a', 40);
        $this->row('b', 20);

        $this->assertSame(0, Artisan::call('mail:prune-inbound', ['--days' => 30]));

        $this->assertSame(['b'], $this->remaining());
    }

    public function test_seven_days_is_the_shortest_allowed(): void
    {
        $this->row('a', 8);
        $this->row('b', 6);

        $this->assertSame(0, Artisan::call('mail:prune-inbound', ['--days' => 7]));

        $this->assertSame(['b'], $this->remaining());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refusedDays(): array
    {
        return ['six' => ['6'], 'zero' => ['0'], 'negative' => ['-5'], 'text' => ['abc'], 'decimal' => ['10.5'], 'empty' => ['']];
    }

    #[DataProvider('refusedDays')]
    public function test_a_shorter_or_invalid_age_is_refused_and_nothing_is_deleted(string $days): void
    {
        $this->row('old', 400);

        $this->assertSame(1, Artisan::call('mail:prune-inbound', ['--days' => $days]));

        $this->assertSame(['old'], $this->remaining());
        $this->assertStringContainsString('7', Artisan::output());
    }

    // --- the schedule --------------------------------------------------------------------------------

    private function scheduled(string $command): Event
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, $command));

        $this->assertCount(1, $events, "$command must be scheduled exactly once.");

        return $events->first();
    }

    public function test_the_poller_runs_every_minute_and_never_overlaps_itself(): void
    {
        $event = $this->scheduled('mail:poll-replies');

        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertLessThanOrEqual(5, $event->expiresAt);
    }

    public function test_the_ledger_is_pruned_weekly(): void
    {
        $this->assertSame('0 0 * * 0', $this->scheduled('mail:prune-inbound')->expression);
    }
}
