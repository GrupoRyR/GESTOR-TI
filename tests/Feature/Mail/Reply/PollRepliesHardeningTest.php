<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Graph\InboundEnvelope;
use App\Mail\Reply\FetchFailures;
use App\Mail\Reply\InboxCursor;
use App\Models\Comment;
use App\Models\InboundMessage;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BuildsDatabaseErrors;
use Tests\Support\BuildsInboundReplies;
use Tests\Support\FakesGraph;
use Tests\Support\FakesMailbox;
use Tests\TestCase;

/**
 * mail:poll-replies against the failures of round 3: one anonymous or hostile message must never freeze the
 * poller, a partial Graph incident must not eat legitimate replies, and a crash on a message still counts.
 */
class PollRepliesHardeningTest extends TestCase
{
    use BuildsDatabaseErrors;
    use BuildsInboundReplies;
    use FakesGraph;
    use FakesMailbox;
    use RefreshDatabase;

    private TrackedApp $tracked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureInbox();
        $this->travelTo(CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC'));
        $this->tracked = $this->replyApp();
        $this->replyUser();
        $this->fakeMailbox();
    }

    private function at(int $minutesAfter15h, int $seconds = 0): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-05 15:00:00', 'UTC')->addMinutes($minutesAfter15h)->addSeconds($seconds);
    }

    /**
     * A valid reply from Ana that arrives $minute minutes after 15:00 UTC, already in the fake mailbox.
     */
    private function mail(int $minute, array $overrides = []): InboundEnvelope
    {
        $envelope = $this->reply($this->tracked, 'ana@segurex.test', $overrides + [
            'receivedAt' => $this->at($minute),
            'internetMessageId' => "<m$minute@mail.example.test>",
            'graphId' => "G$minute",
            'bodyText' => "Respuesta $minute",
        ]);
        $this->putInMailbox($this->graphItem($envelope));

        return $envelope;
    }

    /**
     * A message of the outside world as the LISTING shows it (subject and From, no body).
     */
    private function outsider(int $minute, string $internetMessageId, string $graphId): void
    {
        $this->putInMailbox([
            'id' => $graphId, 'internetMessageId' => $internetMessageId, 'receivedDateTime' => $this->at($minute)->format('Y-m-d\TH:i:s\Z'),
            'subject' => 'Oferta', 'from' => ['emailAddress' => ['address' => 'spam@spam.example']],
        ]);
    }

    private function poll(array $options = []): int
    {
        return Artisan::call('mail:poll-replies', $options);
    }

    /**
     * @return list<string>
     */
    private function bodies(): array
    {
        return Comment::query()->orderBy('id')->pluck('body')->all();
    }

    // --- H1: a Message-ID that is only angle brackets ----------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function bracketOnlyIds(): array
    {
        return ['empty brackets' => ['<>'], 'a space' => ['< >'], 'doubled' => ['<<>>'], 'a tab' => ["<\t>"]];
    }

    #[DataProvider('bracketOnlyIds')]
    public function test_an_anonymous_message_does_not_freeze_the_poller_on_the_pre_filter_path(string $id): void
    {
        InboxCursor::put($this->at(0));
        $this->outsider(1, $id, 'A1');
        $this->outsider(2, $id, 'A2');
        $this->mail(3);

        $this->assertSame(0, $this->poll(), 'The run must not abort.');

        $this->assertSame(['Respuesta 3'], $this->bodies());
        $this->assertEquals(['graph:A1', 'graph:A2', 'm3@mail.example.test'], InboundMessage::query()->orderBy('received_at')->pluck('internet_message_id')->all());
        $this->assertEquals($this->at(3), InboxCursor::get(), 'The cursor moved past the anonymous mail.');
    }

    #[DataProvider('bracketOnlyIds')]
    public function test_a_valid_reply_without_a_usable_message_id_is_still_processed_under_its_graph_id(string $id): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1, ['internetMessageId' => $id]);
        $this->mail(2);

        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 1', 'Respuesta 2'], $this->bodies());
        $this->assertSame('graph:G1', Comment::query()->orderBy('id')->first()->source_message_id);
        $this->assertEquals($this->at(2), InboxCursor::get());

        $this->assertSame(0, $this->poll(), 'And they are known afterwards.');
        $this->assertCount(2, $this->bodies());
    }

    public function test_a_failure_that_is_not_the_databases_never_aborts_the_pre_filter_path(): void
    {
        InboxCursor::put($this->at(0));
        $this->outsider(1, '<a1@spam.example>', 'A1');
        $this->outsider(2, '<a2@spam.example>', 'A2');
        $this->mail(3);
        // The ledger refuses to record the FIRST ignored message in any form (a bug, a hostile value...).
        InboundMessage::creating(function (InboundMessage $row): void {
            if ($row->graph_id === 'A1') {
                throw new RuntimeException('cannot record with spam@spam.example');
            }
        });
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->poll(), 'The run goes on.');

        $this->assertSame(['Respuesta 3'], $this->bodies());
        $this->assertEqualsCanonicalizing(['A2', 'G3'], InboundMessage::query()->pluck('graph_id')->all());
        $this->assertEquals($this->at(3), InboxCursor::get(), 'The cursor is not held by a message the ledger cannot take.');
        $this->assertStringNotContainsString('spam@spam.example', implode("\n", $logs->getArrayCopy()));
    }

    public function test_an_ignored_message_the_ledger_rejects_is_recorded_as_an_error_with_a_safe_reason(): void
    {
        InboxCursor::put($this->at(0));
        $this->outsider(1, '<a1@spam.example>', 'A1');
        InboundMessage::creating(function (InboundMessage $row): void {
            if ($row->outcome === InboundMessage::OUTCOME_IGNORED) {
                throw new RuntimeException('boom');
            }
        });

        $this->assertSame(0, $this->poll());

        $row = InboundMessage::query()->sole();
        $this->assertSame('error', $row->outcome);
        $this->assertSame('RuntimeException', $row->reason);
        $this->assertStringContainsString('error (RuntimeException): 1', Artisan::output());
    }

    // --- M4: numeric-looking keys stay strings all the way to the database -----------------------------------------

    public function test_message_ids_that_look_like_integers_reach_the_database_as_strings(): void
    {
        InboxCursor::put($this->at(0));
        // A ledger row that a numeric comparison of "0" (MySQL turns both sides into numbers) would match.
        InboundMessage::remember('<abc@x.test>', $this->at(1), 'ignored', 'no_token');
        InboundMessage::remember('<5-not-a-number@x.test>', $this->at(1), 'ignored', 'no_token');
        $this->mail(2, ['internetMessageId' => '<0>']);
        $this->mail(3, ['internetMessageId' => '<12345>']);
        $this->mail(4, ['internetMessageId' => '<-7>']);
        $this->mail(5);

        $bindings = [];
        DB::listen(function ($query) use (&$bindings): void {
            if (str_contains($query->sql, 'select') && str_contains($query->sql, '"inbound_messages"') && str_contains($query->sql, 'in (')) {
                array_push($bindings, ...$query->bindings);
            }
        });

        $this->assertSame(0, $this->poll());

        $this->assertNotSame([], $bindings, 'The unknown-message lookup ran.');
        foreach ($bindings as $value) {
            $this->assertIsString($value, 'Every key is bound as a string, never as an integer.');
        }
        $this->assertContains('0', $bindings);
        $this->assertContains('12345', $bindings);
        $this->assertSame(['Respuesta 2', 'Respuesta 3', 'Respuesta 4', 'Respuesta 5'], $this->bodies(), 'None of them was taken for a known message.');
        $this->assertEqualsCanonicalizing(['abc@x.test', '5-not-a-number@x.test', '0', '12345', '-7', 'm5@mail.example.test'], InboundMessage::query()->pluck('internet_message_id')->all());

        $this->assertSame(0, $this->poll(), 'Next run they are known, by their string keys.');
        $this->assertCount(4, $this->bodies());
        $this->assertSame(['G2', 'G3', 'G4', 'G5'], $this->fetchedIds(), 'Nothing was fetched twice.');
    }

    // --- M1: only a message that is proven to be the problem is given up ----------------------------------------------

    private function keyOf(int $minute): string
    {
        return InboundMessage::keyFor("<m$minute@mail.example.test>", "G$minute");
    }

    /** The reasons of the messages recorded as errors, by Graph id. */
    private function errorReasons(): array
    {
        return InboundMessage::query()->where('outcome', 'error')->orderBy('graph_id')->pluck('reason', 'graph_id')->all();
    }

    /** Minutes a message waits after its n-th transient failure: 1, 2, 4, 8, 16, 30. */
    private function cooldown(int $failures): int
    {
        return intdiv(FetchFailures::backoffSeconds($failures), 60);
    }

    public function test_a_single_poison_message_is_still_given_up_once_it_has_been_failing_for_over_an_hour(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->failMessage('G1', 500);

        $this->assertSame(1, $this->poll(), 'The first failure.');
        $this->assertSame(0, FetchFailures::count($this->keyOf(1)), 'Nothing proves that the message is the problem: it is not counted yet.');

        $this->travel(61)->minutes();
        foreach ([1, 2, 3, 4] as $run) {
            $this->assertSame(1, $this->poll(), "run $run");
            $this->assertSame($run, FetchFailures::count($this->keyOf(1)), "run $run");
            $this->assertSame([], $this->errorReasons());
            $this->travel($this->cooldown($run + 1))->minutes();   // it has failed $run + 1 times by now
        }
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->poll(), 'The fifth counted failure gives it up.');

        $this->assertSame(['G1' => 'graph_unfetchable'], $this->errorReasons());
        $this->assertSame(0, FetchFailures::count($this->keyOf(1)));
        $this->assertEquals($this->at(1), InboxCursor::get());
        $lines = array_values(array_filter($logs->getArrayCopy(), fn (string $l) => str_starts_with($l, 'error') && str_contains($l, 'could not be fetched')));
        $this->assertCount(1, $lines, 'Logged once, at error level.');
        $this->assertStringNotContainsString('ana@segurex.test', $lines[0]);
    }

    public function test_a_message_that_fails_while_others_are_fetched_fine_is_counted_and_given_up_after_five_runs(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->failMessage('G1', 500);

        foreach (range(1, 4) as $run) {
            $this->mail(10 + $run);   // a legitimate message arrives every minute: the endpoint demonstrably works
            $this->assertSame(1, $this->poll(), "run $run");
            $this->assertSame($run, FetchFailures::count($this->keyOf(1)), "run $run");
            $this->travel($this->cooldown($run))->minutes();
        }
        $this->mail(20);

        $this->assertSame(0, $this->poll());

        $this->assertSame(['G1' => 'graph_unfetchable'], $this->errorReasons());
        $this->assertSame(['Respuesta 11', 'Respuesta 12', 'Respuesta 13', 'Respuesta 14', 'Respuesta 20'], $this->bodies(), 'Everything behind it was processed meanwhile.');
        $this->assertEquals($this->at(20), InboxCursor::get());
    }

    public function test_an_outage_over_many_messages_gives_none_of_them_up_and_bounds_the_work_of_every_run(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 10) as $minute) {
            $this->mail($minute);
            $this->failMessage("G$minute", 503);
        }

        $perRun = [];
        foreach (range(1, 12) as $run) {
            $before = count($this->fetchedIds());
            $this->assertSame(1, $this->poll(), "run $run");
            $perRun[] = count($this->fetchedIds()) - $before;
            $this->travel(1)->minutes();
        }

        $this->assertSame([], $this->errorReasons(), 'An outage is not poison.');
        $this->assertSame(0, InboundMessage::query()->count());
        $this->assertSame(0, Comment::query()->count());
        $this->assertEquals($this->at(1), InboxCursor::get(), 'The cursor stays at the first message (the listing is inclusive), so nothing is skipped.');
        $this->assertSame(['G1', 'G2', 'G3', 'G4', 'G5', 'G6'], array_slice($this->fetchedIds(), 0, 6));
        $this->assertSame(FetchFailures::STOP_AFTER, $perRun[0], 'The first run stops after six different messages failed in a row.');
        foreach ($perRun as $run => $fetches) {
            $this->assertLessThanOrEqual(FetchFailures::STOP_AFTER, $fetches, 'Run '.($run + 1).': the waste on a dead endpoint is bounded.');
        }
        $this->assertCount(10, array_unique($this->fetchedIds()), 'The cool-down moves the later runs on to the messages behind the first six.');
        foreach (range(1, 10) as $minute) {
            $this->assertSame(0, FetchFailures::count($this->keyOf($minute)), "G$minute");
        }
    }

    public function test_the_work_of_a_run_is_bounded_however_many_messages_fail(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 60) as $minute) {
            $this->mail($minute);
            $this->failMessage("G$minute", 502);
        }

        foreach (range(1, 8) as $run) {
            $before = count($this->fetchedIds());
            $this->poll();
            $this->assertLessThanOrEqual(FetchFailures::STOP_AFTER, count($this->fetchedIds()) - $before, "run $run");
            $this->travel(1)->minutes();
        }

        $this->assertSame([], $this->errorReasons());
    }

    public function test_an_outage_longer_than_an_hour_still_gives_none_up_while_it_hits_many_messages(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 5) as $minute) {
            $this->mail($minute);
            $this->failMessage("G$minute", 502);
        }

        $this->poll();
        foreach (range(1, 8) as $_) {
            $this->travel(30)->minutes();
            $this->assertSame(1, $this->poll());
        }

        $this->assertSame([], $this->errorReasons(), 'Four hours of outage and nothing was lost.');
    }

    public function test_the_hard_bound_gives_up_what_has_been_failing_for_six_hours_whatever_the_others_do(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 4) as $minute) {
            $this->mail($minute);
            $this->failMessage("G$minute", 502);
        }

        $this->poll();
        $this->travel(361)->minutes();
        foreach (range(1, 5) as $run) {
            $this->poll();
            $this->travel($this->cooldown($run + 1))->minutes();
        }

        $this->assertSame(['G1' => 'graph_unfetchable', 'G2' => 'graph_unfetchable', 'G3' => 'graph_unfetchable', 'G4' => 'graph_unfetchable'], $this->errorReasons());
    }

    public function test_after_the_outage_the_next_run_processes_everything_in_order(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 6) as $minute) {
            $this->mail($minute);
            $this->failMessage("G$minute", 503);
        }
        foreach (range(1, 8) as $_) {
            $this->assertSame(1, $this->poll());
            $this->travel(1)->minutes();
        }

        $this->messageFailures = [];
        $this->travel(31)->minutes();   // every cool-down is over

        $this->assertSame(0, $this->poll());

        $this->assertSame(array_map(fn (int $m) => "Respuesta $m", range(1, 6)), $this->bodies());
        $this->assertEquals($this->at(6), InboxCursor::get());
        $this->assertSame([], $this->errorReasons());
    }

    public function test_a_failure_in_the_middle_of_good_messages_does_not_stop_the_ones_after_it(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 4) as $minute) {
            $this->mail($minute);
        }
        $this->failMessage('G2', 503);

        $this->assertSame(1, $this->poll());

        $this->assertSame(['Respuesta 1', 'Respuesta 3', 'Respuesta 4'], $this->bodies());
        $this->assertSame(['G1', 'G2', 'G3', 'G4'], $this->fetchedIds());
        $this->assertSame(1, FetchFailures::count($this->keyOf(2)), 'It failed while its neighbours were fine: that is counted.');
        $this->assertEquals($this->at(2), InboxCursor::get(), 'The cursor stays at the message that is still to do.');

        unset($this->messageFailures['G2']);
        $this->travel(2)->minutes();   // past its cool-down
        $this->assertSame(0, $this->poll());
        $this->assertSame(['Respuesta 1', 'Respuesta 3', 'Respuesta 4', 'Respuesta 2'], $this->bodies());
        $this->assertEquals($this->at(4), InboxCursor::get());
        $this->assertSame(0, FetchFailures::count($this->keyOf(2)));
    }

    // --- M-B: a failed message backs off instead of stopping the run -----------------------------------------------------

    public function test_the_cool_down_schedule_is_one_two_four_eight_sixteen_then_thirty_minutes(): void
    {
        $this->assertSame([0, 60, 120, 240, 480, 960, 1800, 1800, 1800], array_map(FetchFailures::backoffSeconds(...), [0, 1, 2, 3, 4, 5, 6, 7, 500]));
        $this->assertSame(1800, FetchFailures::backoffSeconds(PHP_INT_MAX), 'No overflow.');
    }

    public function test_a_message_in_its_cool_down_is_skipped_without_a_fetch_and_holds_the_cursor(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1', 503);

        $this->assertSame(1, $this->poll());
        $this->assertSame(['G1', 'G2'], $this->fetchedIds());

        $this->travel(59)->seconds();
        $this->assertSame(1, $this->poll(), 'A message that is cooling down is a pending failure, as it always was.');
        $this->assertSame(['G1', 'G2'], $this->fetchedIds(), 'No fetch inside the cool-down.');
        $this->assertEquals($this->at(1), InboxCursor::get(), 'The cursor stays at the oldest message that is not settled.');
        $this->assertSame(1, FetchFailures::count($this->keyOf(1)), 'Skipping it proves nothing and counts nothing.');
        $this->assertStringContainsString('cool-down', Artisan::output());

        $this->travel(2)->seconds();
        $this->poll();
        $this->assertSame(['G1', 'G2', 'G1'], $this->fetchedIds(), 'Its minute is over: it is tried again.');
    }

    public function test_three_poison_messages_ahead_of_good_ones_never_delay_them(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 3) as $minute) {
            $this->mail($minute);
            $this->failMessage("G$minute", 503);
        }
        foreach (range(4, 8) as $minute) {
            $this->mail($minute);
        }

        $this->assertSame(1, $this->poll());

        $this->assertSame(array_map(fn (int $m) => "Respuesta $m", range(4, 8)), $this->bodies(), 'Reached in the very first run.');
        $this->assertEquals($this->at(1), InboxCursor::get());
        foreach (range(1, 3) as $minute) {
            $this->assertSame(1, FetchFailures::count($this->keyOf($minute)), "G$minute: another fetch came back, so the failure is the message's.");
        }

        $this->mail(9);
        $this->travel(10)->seconds();
        $this->poll();

        $this->assertSame('Respuesta 9', last($this->bodies()), 'Mail that arrives while the poison messages cool down is not held up either.');
        $this->assertSame(['G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8', 'G9'], $this->fetchedIds(), 'Only G9 was fetched in the second run: G1 to G3 were cooling down.');
    }

    public function test_six_poison_messages_ahead_of_good_ones_delay_them_for_two_extra_runs_at_most(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 6) as $minute) {
            $this->mail($minute);
            $this->failMessage("G$minute", 503);
        }
        $this->mail(7);

        $this->poll();   // six different messages failed in a row with no success: an outage, the run stops
        $this->assertSame([], $this->bodies());

        $this->travel(1)->minutes();
        $this->poll();   // their first minute is over: the same six are tried again
        $this->assertSame([], $this->bodies());

        $this->travel(1)->minutes();
        $this->poll();   // now they cool down for two minutes and the run reaches the message behind them
        $this->assertSame(['Respuesta 7'], $this->bodies());
        $this->assertSame([], $this->errorReasons());
    }

    public function test_cooling_messages_do_not_use_the_fetch_budget_of_the_ones_behind_them(): void
    {
        $this->configureInbox(['max_messages_per_run' => 2]);
        InboxCursor::put($this->at(0));
        foreach (range(1, 2) as $minute) {
            $this->mail($minute);
            $this->failMessage("G$minute", 503);
        }
        $this->poll();   // G1 and G2 fail: the budget of two is spent
        $this->mail(3);
        $this->mail(4);

        $this->travel(10)->seconds();
        $this->poll();

        $this->assertSame(['G1', 'G2', 'G3', 'G4'], $this->fetchedIds(), 'G1 and G2 were skipped while they cooled down, so the budget of two went to the messages behind them.');
        $this->assertSame(['Respuesta 3', 'Respuesta 4'], $this->bodies());
    }

    public function test_a_genuine_outage_gives_nothing_up_in_the_first_hour_even_for_two_messages_and_then_only_slowly(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1', 503);
        $this->failMessage('G2', 503);

        foreach (range(0, 59) as $_) {
            $this->assertSame(1, $this->poll());
            $this->travel(1)->minutes();
        }
        $this->assertSame([0, 0], [FetchFailures::count($this->keyOf(1)), FetchFailures::count($this->keyOf(2))], 'Sixty minutes of outage: nothing counted.');
        $this->assertSame([], $this->errorReasons());

        // Fewer than three different messages failing cannot be told from poison once the first hour is over: from then on
        // each failed attempt counts, and the cool-down (30 minutes by now) spaces them, so five of them take about two hours more.
        $this->travel(1)->minutes();   // minute 61
        foreach ([1, 2, 3, 4] as $counted) {
            $this->poll();
            $this->assertSame($counted, FetchFailures::count($this->keyOf(1)), 'minute '.(61 + 30 * ($counted - 1)));
            $this->assertSame([], $this->errorReasons());
            $this->travel(30)->minutes();
        }

        $this->poll();

        $this->assertSame(['G1' => 'graph_unfetchable', 'G2' => 'graph_unfetchable'], $this->errorReasons(), 'Given up at minute 181: just over three hours.');
    }

    public function test_the_cool_down_state_lost_with_the_cache_makes_the_message_fresh_without_a_crash(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1', 503);
        $this->poll();
        $this->assertSame(['G1', 'G2'], $this->fetchedIds());

        Cache::flush();   // the failure record, the cool-down, the cursor: all gone

        $this->assertSame(1, $this->poll(), 'No crash: the message is simply tried again at once.');
        $this->assertSame(['G1', 'G2', 'G1'], $this->fetchedIds());
        $this->assertSame([], $this->errorReasons());
        $this->assertSame(0, FetchFailures::count($this->keyOf(1)), 'And it starts counting from zero: nothing came back in this run, so the failure is not counted.');
    }

    public function test_a_corrupt_failure_record_is_treated_as_no_record(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->failMessage('G1', 503);
        $cacheKey = 'mail:poll-replies:failures:'.hash('sha256', $this->keyOf(1));

        foreach (['junk', 7, ['attempts' => 'x', 'since' => [], 'fails' => -3, 'next' => 'tomorrow'], ['next' => PHP_INT_MAX], null] as $junk) {
            Cache::put($cacheKey, $junk, 3600);

            $this->assertSame(1, $this->poll(), var_export($junk, true));
        }

        $this->assertSame([], $this->errorReasons());
    }

    // --- M-A: a run that ends by an exception does not count what it did not decide ------------------------------------

    public function test_a_systemic_error_that_ends_the_run_does_not_count_the_earlier_transient_failures(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 3) as $minute) {
            $this->mail($minute);
        }
        $this->failMessage('G1', 503);
        $this->failMessage('G2', 503);
        $this->failMessage('G3', 403, 'ErrorAccessDenied');

        foreach (range(1, 6) as $run) {
            $this->assertSame(1, $this->poll(), "run $run");
            $this->assertSame([0, 0, 0], [FetchFailures::count($this->keyOf(1)), FetchFailures::count($this->keyOf(2)), FetchFailures::count($this->keyOf(3))], "run $run");
            $this->travel(31)->minutes();   // every cool-down is over by the next run
        }

        $this->assertSame([], $this->errorReasons(), 'Six runs, and neither G1 nor G2 was given up on the strength of failures nothing vouched for.');
        $this->assertSame(0, InboundMessage::query()->count());
    }

    public function test_a_database_failure_that_ends_the_run_does_not_count_the_earlier_transient_failures(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1', 503);
        $this->failMessage('G2', 503);
        $this->outsider(3, '<o3@spam.example>', 'O3');
        InboundMessage::creating(function (): void {
            throw $this->deadlock();
        });

        foreach (range(1, 6) as $run) {
            $this->assertSame(1, $this->poll(), "run $run");
            $this->assertSame([0, 0], [FetchFailures::count($this->keyOf(1)), FetchFailures::count($this->keyOf(2))], "run $run");
            $this->travel(31)->minutes();
        }

        $this->assertSame([], $this->errorReasons());
    }

    public function test_an_unexpected_throwable_that_ends_the_run_does_not_count_the_earlier_transient_failures(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->mail(3);
        $this->failMessage('G1', 503);
        $this->failMessage('G2', 503);
        $this->crashOn('G3');

        foreach (range(1, 4) as $run) {
            $this->assertSame('Allowed memory size exhausted', $this->pollThatMayCrash(), "run $run");
            $this->assertSame([0, 0], [FetchFailures::count($this->keyOf(1)), FetchFailures::count($this->keyOf(2))], "run $run");
            $this->assertSame($run, FetchFailures::count($this->keyOf(3)), 'The attempt that killed the run still counts, as it always did.');
            $this->travel(31)->minutes();
        }

        $this->assertSame([], $this->errorReasons());
    }

    public function test_an_exception_after_a_success_in_the_same_run_leaves_the_earlier_failures_counted(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->mail(3);
        $this->failMessage('G1', 503);
        $this->failMessage('G3', 403, 'ErrorAccessDenied');

        $this->assertSame(1, $this->poll());

        $this->assertSame(['Respuesta 2'], $this->bodies());
        $this->assertSame(1, FetchFailures::count($this->keyOf(1)), 'G2 came back before the run ended: the failure of G1 is the message\'s, exactly as when the run ends normally.');
        $this->assertSame(0, FetchFailures::count($this->keyOf(3)), 'The systemic error says nothing about G3.');
    }

    public function test_the_budget_stop_leaves_the_counters_consistent(): void
    {
        $this->configureInbox(['max_messages_per_run' => 2]);
        InboxCursor::put($this->at(0));
        foreach (range(1, 3) as $minute) {
            $this->mail($minute);
        }
        $this->failMessage('G1', 503);
        $this->failMessage('G2', 503);

        $this->assertSame(1, $this->poll());

        $this->assertSame(['G1', 'G2'], $this->fetchedIds(), 'The budget of two is spent; G3 waits for the next run.');
        $this->assertSame([0, 0, 0], [FetchFailures::count($this->keyOf(1)), FetchFailures::count($this->keyOf(2)), FetchFailures::count($this->keyOf(3))], 'No success in the run: nothing counted, nothing left over.');
        $this->assertEquals($this->at(1), InboxCursor::get());
    }

    public function test_the_time_stop_leaves_the_counters_consistent(): void
    {
        $this->configureInbox(['time_budget_seconds' => 30]);
        $this->clockStep = 40;
        InboxCursor::put($this->at(0));
        foreach (range(1, 3) as $minute) {
            $this->mail($minute);
        }
        $this->failMessage('G1', 503);

        $this->assertSame(1, $this->poll());

        $this->assertSame(['G1'], $this->fetchedIds(), 'The clock ran past the budget during the first fetch.');
        $this->assertSame([0, 0, 0], [FetchFailures::count($this->keyOf(1)), FetchFailures::count($this->keyOf(2)), FetchFailures::count($this->keyOf(3))]);
        $this->assertEquals($this->at(1), InboxCursor::get());
    }

    /** Answers like the fake mailbox, except that the single-message GET of the given ids is throttled (429 with Retry-After). */
    private function throttle(array $graphIds, int $retryAfter = 120): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($graphIds, $retryAfter) {
            $url = $request->url();

            if ($url === self::GRAPH_TOKEN_URL) {
                return Http::response($this->tokenBody());
            }

            if (str_contains($url, '/mailFolders/')) {
                return $this->answerListing($url);
            }

            $id = rawurldecode((string) preg_replace('#^.*/messages/([^?]*).*$#', '$1', $url));
            if (in_array($id, $graphIds, true)) {
                $this->trace[] = 'fetch '.$id;

                return Http::response(['error' => ['code' => 'ApplicationThrottled', 'message' => 'slow down']], 429, ['Retry-After' => (string) $retryAfter]);
            }

            return $this->answerMessage($url);
        });
    }

    public function test_a_429_is_never_counted_and_stops_the_fetch_phase_even_after_hours(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 4) as $minute) {
            $this->mail($minute);
        }
        $this->throttle(['G2']);
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->poll());

        $this->assertSame(['Respuesta 1'], $this->bodies());
        $this->assertSame(['G1', 'G2'], $this->fetchedIds(), 'It stops at the throttled message: Retry-After says to wait.');
        $this->assertSame(0, FetchFailures::count($this->keyOf(2)));
        $this->assertStringContainsString('"retry_after":120', implode("\n", $logs->getArrayCopy()));
        $this->assertEquals($this->at(2), InboxCursor::get());

        foreach (range(1, 12) as $_) {
            $this->travel(30)->minutes();
            $this->assertSame(1, $this->poll());
        }

        $this->assertSame(0, FetchFailures::count($this->keyOf(2)), 'A throttled message is never counted, however long it lasts.');
        $this->assertSame([], $this->errorReasons());
        $this->assertSame(['Respuesta 1'], $this->bodies());

        $this->fakeMailbox();
        $this->assertSame(0, $this->poll(), 'Recovered.');
        $this->assertSame(['Respuesta 1', 'Respuesta 2', 'Respuesta 3', 'Respuesta 4'], $this->bodies());
    }

    public function test_a_429_after_a_transient_failure_does_not_add_to_its_count(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1', 500);

        $this->poll();   // G1 fails, G2 succeeds: counted once
        $this->assertSame(1, FetchFailures::count($this->keyOf(1)));

        $this->throttle(['G1']);
        $this->poll();

        $this->assertSame(1, FetchFailures::count($this->keyOf(1)), 'The throttled attempt was undone.');
    }

    // --- M2: an attempt counts from the moment it starts ----------------------------------------------------------------

    /** Makes the single-message GET of the given id kill the run, like a message that exhausts the memory of the process. */
    private function crashOn(string $graphId): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($graphId) {
            $url = $request->url();

            if ($url === self::GRAPH_TOKEN_URL) {
                return Http::response($this->tokenBody());
            }

            if (str_contains($url, '/mailFolders/')) {
                return $this->answerListing($url);
            }

            $id = rawurldecode((string) preg_replace('#^.*/messages/([^?]*).*$#', '$1', $url));
            if ($id === $graphId) {
                $this->trace[] = 'fetch '.$id;

                throw new RuntimeException('Allowed memory size exhausted');
            }

            return $this->answerMessage($url);
        });
    }

    private function pollThatMayCrash(): ?string
    {
        try {
            $this->poll();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function test_a_message_that_kills_the_run_is_counted_and_given_up_without_a_sixth_fetch(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->crashOn('G1');

        foreach (range(1, 5) as $run) {
            $this->assertSame('Allowed memory size exhausted', $this->pollThatMayCrash(), "run $run");
            $this->assertSame($run, FetchFailures::count($this->keyOf(1)), "The attempt of run $run was recorded before the fetch.");
        }
        $this->assertSame(array_fill(0, 5, 'fetch G1'), $this->trace);
        $logs = $this->captureLogs();

        $this->assertNull($this->pollThatMayCrash(), 'The sixth run does not try again.');

        $this->assertSame(5, count(array_filter($this->trace, fn (string $t) => $t === 'fetch G1')), 'G1 was not fetched a sixth time.');
        $this->assertSame(['G1' => 'graph_unfetchable'], $this->errorReasons());
        $this->assertSame(['Respuesta 2'], $this->bodies());
        $this->assertEquals($this->at(2), InboxCursor::get());
        $this->assertSame(0, FetchFailures::count($this->keyOf(1)));
        $this->assertCount(1, array_filter($logs->getArrayCopy(), fn (string $l) => str_starts_with($l, 'error') && str_contains($l, 'could not be fetched')));
    }

    public function test_the_counter_is_cleared_once_the_message_is_settled(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2, ['headers' => ['auto-submitted' => ['auto-replied']]]);
        $this->outsider(3, '<o3@spam.example>', 'O3');

        $this->assertSame(0, $this->poll());

        foreach ([1, 2] as $minute) {
            $this->assertSame(0, FetchFailures::count($this->keyOf($minute)), "G$minute");
        }
    }

    public function test_a_crash_on_one_run_is_forgotten_when_the_next_run_gets_the_message_through(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->crashOn('G1');
        $this->pollThatMayCrash();
        $this->assertSame(1, FetchFailures::count($this->keyOf(1)));

        $this->fakeMailbox();
        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 1'], $this->bodies());
        $this->assertSame(0, FetchFailures::count($this->keyOf(1)));
    }

    public function test_a_database_failure_while_processing_says_nothing_about_the_message(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        Comment::creating(function (): void {
            throw $this->deadlock();
        });

        foreach (range(1, 6) as $_) {
            $this->assertSame(1, $this->poll());
        }

        $this->assertSame(0, FetchFailures::count($this->keyOf(1)), 'The attempt was undone: it was the database, not the message.');
        $this->assertSame([], $this->errorReasons());
        $this->assertCount(6, $this->fetchedIds(), 'And it is fetched again every time.');
    }

    public function test_a_dry_run_leaves_the_failure_counters_alone(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1', 500);

        $this->poll(['--dry-run' => true]);

        $this->assertSame(0, FetchFailures::count($this->keyOf(1)));
        $this->assertNull(cache()->get('mail:poll-replies:failures:'.hash('sha256', $this->keyOf(1))));
    }

    /**
     * The single-message GET of the given id declares a body over the limit (the HTTP client aborts the transfer from the
     * on_headers check, like cURL does), so no megabyte-sized body has to exist in the test.
     */
    private function declareHuge(string $graphId): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request, array $options) use ($graphId) {
            $url = $request->url();

            if ($url === self::GRAPH_TOKEN_URL) {
                return Http::response($this->tokenBody());
            }

            if (str_contains($url, '/mailFolders/')) {
                return $this->answerListing($url);
            }

            $id = rawurldecode((string) preg_replace('#^.*/messages/([^?]*).*$#', '$1', $url));
            if ($id === $graphId) {
                $this->trace[] = 'fetch '.$id;

                try {
                    $options['on_headers'](new PsrResponse(200, ['Content-Length' => '5000000']));
                } catch (\Throwable $e) {
                    throw new ConnectionException('An error was encountered during the on_headers event', 0, $e);
                }
            }

            return $this->answerMessage($url);
        });
    }

    public function test_a_response_over_the_size_limit_is_recorded_as_too_large_and_never_fetched_again(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->declareHuge('G1');

        $this->assertSame(0, $this->poll(), 'One huge message is not a failure of the run.');

        $this->assertSame(['G1' => 'too_large'], $this->errorReasons());
        $this->assertSame(['Respuesta 2'], $this->bodies());
        $this->assertEquals($this->at(2), InboxCursor::get());
        $this->assertSame(0, FetchFailures::count($this->keyOf(1)));

        $this->assertSame(0, $this->poll());
        $this->assertSame(['fetch G1', 'fetch G2'], $this->trace, 'Nothing is fetched twice.');
    }

    public function test_a_dry_run_reports_a_too_large_message_and_writes_nothing(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->declareHuge('G1');

        $this->assertSame(0, $this->poll(['--dry-run' => true]));

        $this->assertSame(0, InboundMessage::query()->count());
        $this->assertStringContainsString('error (too_large): 1', Artisan::output());
        $this->assertSame(0, FetchFailures::count($this->keyOf(1)));
    }

    // --- L3: the time budget starts before the listing ----------------------------------------------------------------

    /** A mailbox whose every LISTING request takes the given number of (fake) seconds. */
    private function slowListing(int $seconds): void
    {
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($seconds) {
            $url = $request->url();

            if ($url === self::GRAPH_TOKEN_URL) {
                return Http::response($this->tokenBody());
            }

            if (str_contains($url, '/mailFolders/')) {
                Carbon::setTestNow(Carbon::now()->addSeconds($seconds));

                return $this->answerListing($url);
            }

            return $this->answerMessage($url);
        });
    }

    public function test_a_slow_listing_cannot_outlast_the_lock_it_stops_at_half_the_budget_and_skips_the_lookback(): void
    {
        $this->configureInbox(['time_budget_seconds' => 100, 'page_size' => 1]);
        InboxCursor::put($this->at(0));
        foreach (range(1, 6) as $minute) {
            $this->mail($minute);
        }
        $this->slowListing(40);
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->poll());

        $this->assertCount(2, $this->listingRequests(), 'Pages at 40 s and 80 s: past half of the 100 s budget, no more pages and no look-back.');
        $this->assertSame(['G1', 'G2'], $this->fetchedIds(), 'What was listed is processed; the budget still had time left.');
        $this->assertSame(['Respuesta 1', 'Respuesta 2'], $this->bodies());
        $this->assertEquals($this->at(2), InboxCursor::get());
        $this->assertStringContainsString('"truncated":true', implode("\n", $logs->getArrayCopy()));

        $this->fakeMailbox();
        $this->assertSame(0, $this->poll());
        $this->assertCount(6, $this->bodies(), 'The next run continues.');
    }

    public function test_a_listing_that_eats_the_whole_budget_leaves_no_new_work_and_still_ends_cleanly(): void
    {
        $this->configureInbox(['time_budget_seconds' => 100, 'page_size' => 1]);
        InboxCursor::put($this->at(0));
        foreach (range(1, 6) as $minute) {
            $this->mail($minute);
        }
        $this->slowListing(120);
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->poll());

        $this->assertCount(1, $this->listingRequests(), 'One page took longer than the budget: nothing else is asked of Graph.');
        $this->assertSame([], $this->fetchedIds());
        $this->assertStringContainsString('time budget', implode("\n", $logs->getArrayCopy()));
    }

    public function test_a_fast_listing_is_not_affected(): void
    {
        $this->configureInbox(['time_budget_seconds' => 100, 'page_size' => 1]);
        InboxCursor::put($this->at(0));
        foreach (range(1, 6) as $minute) {
            $this->mail($minute);
        }

        $this->assertSame(0, $this->poll());

        $this->assertCount(6, $this->bodies());
        $this->assertGreaterThanOrEqual(6, count($this->listingRequests()));
    }
}
