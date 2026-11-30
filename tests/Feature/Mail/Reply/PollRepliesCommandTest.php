<?php

namespace Tests\Feature\Mail\Reply;

use App\Console\Commands\PollReplies;
use App\Mail\Graph\InboundEnvelope;
use App\Mail\Reply\FetchFailures;
use App\Mail\Reply\InboxCursor;
use App\Mail\Reply\PollHeartbeat;
use App\Mail\Reply\ReplyToken;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\InboundMessage;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Support\BuildsDatabaseErrors;
use Tests\Support\BuildsInboundReplies;
use Tests\Support\FakesGraph;
use Tests\Support\FakesMailbox;
use Tests\TestCase;

/**
 * mail:poll-replies in two phases: a light listing of ids from a forward cursor, then one GET per message
 * the ledger does not know, oldest first and at most max_messages_per_run per run.
 */
class PollRepliesCommandTest extends TestCase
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
    private function mail(int $minute, int $seconds = 0, array $overrides = []): InboundEnvelope
    {
        $envelope = $this->reply($this->tracked, 'ana@segurex.test', $overrides + [
            'receivedAt' => $this->at($minute, $seconds),
            'internetMessageId' => "<m$minute-$seconds@mail.example.test>",
            'graphId' => "G$minute-$seconds",
            'bodyText' => "Respuesta $minute-$seconds",
        ]);
        $this->putInMailbox($this->graphItem($envelope));

        return $envelope;
    }

    /**
     * Messages that are in the mailbox AND already in the ledger (and so are never fetched again).
     */
    private function knownMessages(int $count, CarbonImmutable $first, string $prefix = 'K'): void
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $at = $first->addSeconds($i);
            $this->putInMailbox(['id' => "$prefix$i", 'internetMessageId' => "<$prefix$i@x.test>", 'receivedDateTime' => $at->format('Y-m-d\TH:i:s\Z')]);
            $rows[] = [
                'internet_message_id' => strtolower("$prefix$i@x.test"), 'received_at' => $at->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                'outcome' => 'ignored', 'reason' => 'no_token', 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('inbound_messages')->insert($chunk);
        }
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

    // --- the switch and the lock -------------------------------------------------------------

    public function test_nothing_happens_and_no_http_call_is_made_while_the_inbox_is_disabled(): void
    {
        $this->configureInbox(['enabled' => false]);
        $this->mail(1);

        $this->assertSame(0, $this->poll());

        Http::assertNothingSent();
        $this->assertSame(0, InboundMessage::query()->count());
        $this->assertSame(0, Comment::query()->count());
        $this->assertStringContainsString('disabled', strtolower(Artisan::output()));
    }

    public function test_a_second_run_while_the_lock_is_held_exits_cleanly_and_reads_nothing(): void
    {
        $lock = Cache::lock('mail:poll-replies', 300);
        $this->assertTrue($lock->get());
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->poll());

        Http::assertNothingSent();
        $this->assertStringContainsString('already running', implode("\n", $logs->getArrayCopy()));
        $lock->release();
    }

    public function test_the_lock_is_released_when_the_run_ends_even_on_failure(): void
    {
        $this->mail(1);
        $this->failMessage('G1-0', 503);

        $this->assertSame(1, $this->poll());
        unset($this->messageFailures['G1-0']);
        $this->travel(2)->minutes();   // past the cool-down of the failed message
        $this->assertSame(0, $this->poll());
    }

    // --- where it starts reading ---------------------------------------------------------------

    public function test_the_first_run_asks_for_the_last_day_only_and_without_a_lookback(): void
    {
        $this->assertSame(0, $this->poll());

        $this->assertCount(1, $this->listingRequests());
        $this->assertSame('receivedDateTime ge 2026-11-04T15:30:00Z', $this->filterOfListing(0));
    }

    public function test_without_a_stored_cursor_it_starts_at_the_newest_ledger_row_and_looks_back_an_hour(): void
    {
        InboundMessage::remember('<old@x.test>', $this->at(5, 5), 'ignored', 'no_token');
        InboundMessage::remember('<older@x.test>', $this->at(1), 'ignored', 'no_token');

        $this->poll();

        $this->assertCount(2, $this->listingRequests());
        $this->assertSame('receivedDateTime ge 2026-11-05T15:05:05Z', $this->filterOfListing(0));
        $this->assertSame('receivedDateTime ge 2026-11-05T14:05:05Z and receivedDateTime lt 2026-11-05T15:05:05Z', $this->filterOfListing(1));
    }

    public function test_the_stored_cursor_wins_over_the_ledger(): void
    {
        InboundMessage::remember('<old@x.test>', $this->at(20), 'ignored', 'no_token');
        InboxCursor::put($this->at(2));

        $this->poll();

        $this->assertSame('receivedDateTime ge 2026-11-05T15:02:00Z', $this->filterOfListing(0));
    }

    public function test_the_lookback_comes_from_the_configuration_and_zero_turns_it_off(): void
    {
        InboxCursor::put($this->at(30));
        $this->configureInbox(['overlap_minutes' => 0]);

        $this->poll();

        $this->assertCount(1, $this->listingRequests());
    }

    public function test_a_late_message_older_than_the_cursor_but_inside_the_lookback_is_still_found(): void
    {
        InboxCursor::put($this->at(30));
        $this->mail(10);   // 20 minutes before the cursor
        $this->mail(-40);  // 70 minutes before: outside the hour, not seen

        $this->poll();

        $this->assertSame(['Respuesta 10-0'], $this->bodies());
        $this->assertSame(['G10-0'], $this->fetchedIds());
    }

    // --- phase 2: only unknown messages are fetched ------------------------------------------------------

    public function test_bodies_are_fetched_only_for_messages_the_ledger_does_not_know(): void
    {
        InboxCursor::put($this->at(0));
        $this->knownMessages(40, $this->at(1));
        $this->mail(3);
        $this->mail(4);

        $this->assertSame(0, $this->poll());

        $this->assertSame(['G3-0', 'G4-0'], $this->fetchedIds());
        $this->assertSame(['Respuesta 3-0', 'Respuesta 4-0'], $this->bodies());
    }

    public function test_replies_become_comments_and_the_rest_are_recorded_as_ignored(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->putInMailbox($this->graphItem($this->reply($this->tracked, 'stranger@example.test', ['receivedAt' => $this->at(2), 'internetMessageId' => '<s@x.test>', 'graphId' => 'GS'])));

        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 1-0'], $this->bodies());
        $this->assertSame(['commented' => 1, 'ignored' => 1], InboundMessage::query()->selectRaw('outcome, count(*) as n')->groupBy('outcome')->pluck('n', 'outcome')->all());
        $this->assertSame('email', AuditEntry::query()->where('auditable_type', (new Comment)->getMorphClass())->sole()->channel);
    }

    public function test_messages_are_fetched_and_processed_oldest_first(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(3);
        $this->mail(1);
        $this->mail(2);

        $this->poll();

        $this->assertSame(['G1-0', 'G2-0', 'G3-0'], $this->fetchedIds());
        $this->assertSame(['Respuesta 1-0', 'Respuesta 2-0', 'Respuesta 3-0'], $this->bodies());
    }

    public function test_each_message_is_processed_before_the_next_one_is_fetched(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 4) as $minute) {
            $this->mail($minute);
        }
        Comment::creating(function (Comment $comment): void {
            $this->trace[] = 'comment '.$comment->body;
        });

        $this->poll();

        $this->assertSame([
            'fetch G1-0', 'comment Respuesta 1-0',
            'fetch G2-0', 'comment Respuesta 2-0',
            'fetch G3-0', 'comment Respuesta 3-0',
            'fetch G4-0', 'comment Respuesta 4-0',
        ], $this->trace, 'No batch of bodies is ever held: one message is fetched, handled and dropped at a time.');
    }

    public function test_polling_twice_creates_one_comment_each_and_fetches_nothing_the_second_time(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);

        $this->poll();
        $fetched = count($this->fetchedIds());
        $this->poll();

        $this->assertSame(2, Comment::query()->count());
        $this->assertSame($fetched, count($this->fetchedIds()), 'The second run fetches no body.');
    }

    public function test_at_most_the_configured_number_of_bodies_are_fetched_per_run_and_the_next_run_goes_on(): void
    {
        $this->configureInbox(['max_messages_per_run' => 3]);
        InboxCursor::put($this->at(0));
        foreach (range(1, 8) as $minute) {
            $this->mail($minute);
        }

        $this->assertSame(0, $this->poll());
        $this->assertSame(['G1-0', 'G2-0', 'G3-0'], $this->fetchedIds());
        $this->assertEquals($this->at(4), InboxCursor::get(), 'The cursor stops at the oldest message not processed yet.');

        $this->poll();
        $this->assertSame(['G1-0', 'G2-0', 'G3-0', 'G4-0', 'G5-0', 'G6-0'], $this->fetchedIds());

        $this->poll();
        $this->assertCount(8, $this->bodies());
        $this->assertSame(['G7-0', 'G8-0'], array_slice($this->fetchedIds(), 6));
        $this->assertEquals($this->at(8), InboxCursor::get());
    }

    // --- the cursor never stalls ------------------------------------------------------------------------------

    public function test_a_burst_of_300_known_messages_does_not_hide_a_later_message(): void
    {
        InboxCursor::put($this->at(0));
        $this->knownMessages(300, $this->at(1));
        $this->mail(20);

        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 20-0'], $this->bodies());
        $this->assertSame(['G20-0'], $this->fetchedIds());
    }

    public function test_a_burst_of_5000_known_messages_is_crossed_in_a_bounded_number_of_runs(): void
    {
        InboxCursor::put($this->at(0));
        $this->knownMessages(5000, $this->at(1));
        $this->mail(120);

        $runs = 0;
        while (Comment::query()->count() === 0 && $runs < 5) {
            $this->assertSame(0, $this->poll());
            $runs++;
        }

        $this->assertSame(['Respuesta 120-0'], $this->bodies());
        $this->assertLessThanOrEqual(4, $runs, '5000 ids at 2000 per run need at most 3 runs plus the last one.');
        $this->assertSame(['G120-0'], $this->fetchedIds(), 'No body of a known message was ever fetched.');
    }

    public function test_130_messages_sharing_one_timestamp_do_not_freeze_the_cursor(): void
    {
        $this->configureInbox(['max_messages_per_run' => 25, 'max_comments_per_sender_per_hour' => 1000]);
        InboxCursor::put($this->at(0));
        $this->knownMessages(100, $this->at(1));
        // Same second for the whole group: 100 known (above) and 30 unknown, then a later legitimate message.
        foreach (range(1, 30) as $i) {
            $this->mail(1, 0, ['internetMessageId' => "<same-$i@mail.example.test>", 'graphId' => "SAME$i", 'receivedAt' => $this->at(1), 'bodyText' => "misma $i"]);
        }
        $this->mail(5);
        // Re-stamp the 100 known ones to the very same second as the group.
        foreach ($this->mailbox as $i => $item) {
            if (str_starts_with($item['id'], 'K')) {
                $this->mailbox[$i]['receivedDateTime'] = '2026-11-05T15:01:00Z';
            }
        }

        $this->poll();
        $this->assertCount(25, $this->bodies());
        $this->assertEquals($this->at(1), InboxCursor::get(), 'Still inside the group: nothing was skipped.');

        $this->poll();
        $this->assertCount(31, $this->bodies(), 'The 5 left of the group and the later message were reached.');
        $this->assertContains('Respuesta 5-0', $this->bodies());
        $this->assertEquals($this->at(5), InboxCursor::get());
    }

    public function test_a_listing_cut_by_the_page_cap_continues_from_where_it_stopped(): void
    {
        $this->configureInbox(['page_size' => 2, 'max_pages' => 1]);
        InboxCursor::put($this->at(0));
        foreach (range(1, 5) as $minute) {
            $this->mail($minute);
        }

        $this->poll();
        $this->assertSame(['Respuesta 1-0', 'Respuesta 2-0'], $this->bodies());
        $this->assertEquals($this->at(2), InboxCursor::get());

        // Each later run starts at the newest message it knows, so it always reaches at least one new one.
        $runs = 1;
        while (count($this->bodies()) < 5 && $runs < 6) {
            $this->poll();
            $runs++;
        }

        $this->assertSame(array_map(fn (int $m) => "Respuesta $m-0", range(1, 5)), $this->bodies());
        $this->assertLessThanOrEqual(5, $runs);
    }

    public function test_the_cursor_never_moves_backwards(): void
    {
        InboxCursor::put($this->at(50));
        $this->mail(10);   // found by the lookback, inside the hour before the cursor
        $this->configureInbox(['max_messages_per_run' => 1]);
        $this->mail(40);

        $this->poll();

        $this->assertSame(['G10-0'], $this->fetchedIds());
        $this->assertEquals($this->at(50), InboxCursor::get());
    }

    public function test_when_the_cursor_is_lost_it_falls_back_to_the_ledger(): void
    {
        $this->mail(10);
        $this->poll();
        Cache::forget(InboxCursor::KEY);
        $this->mail(11);

        $this->poll();

        $this->assertSame(['Respuesta 10-0', 'Respuesta 11-0'], $this->bodies());
        $this->assertSame('receivedDateTime ge 2026-11-05T15:10:00Z', $this->filterOfListing(count($this->listingRequests()) - 2));
    }

    // --- failures ---------------------------------------------------------------------------------------------------

    public function test_a_message_deleted_between_the_listing_and_the_fetch_is_recorded_as_gone(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1-0', 404, 'ErrorItemNotFound');

        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 2-0'], $this->bodies());
        $row = InboundMessage::query()->where('graph_id', 'G1-0')->sole();
        $this->assertSame('ignored', $row->outcome);
        $this->assertSame('gone', $row->reason);
    }

    public function test_a_transient_error_on_one_message_leaves_it_for_the_next_run_and_the_others_go_on(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->mail(3);
        $this->failMessage('G2-0', 503);
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->poll());

        $this->assertSame(['Respuesta 1-0', 'Respuesta 3-0'], $this->bodies(), 'Graph answered for the others: the failed one does not hold them back.');
        $this->assertSame(['G1-0', 'G2-0', 'G3-0'], $this->fetchedIds());
        $this->assertSame(2, InboundMessage::query()->count());
        $this->assertEquals($this->at(2), InboxCursor::get(), 'The cursor stops at the message still to do, so the next run starts exactly there.');
        $this->assertStringContainsString('503', implode('
', $logs->getArrayCopy()));

        unset($this->messageFailures['G2-0']);
        $this->travel(2)->minutes();   // past the cool-down of the failed message
        $this->assertSame(0, $this->poll());
        $this->assertSame(['Respuesta 1-0', 'Respuesta 3-0', 'Respuesta 2-0'], $this->bodies());
        $this->assertEquals($this->at(3), InboxCursor::get());
    }

    public function test_another_client_error_on_one_message_is_recorded_as_an_error_and_the_run_goes_on(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1-0', 400);

        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 2-0'], $this->bodies());
        $row = InboundMessage::query()->where('graph_id', 'G1-0')->sole();
        $this->assertSame('error', $row->outcome);
        $this->assertSame('graph_400', $row->reason);
    }

    public function test_a_403_on_a_message_is_systemic_and_aborts_with_one_error(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1-0', 403);
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->poll());

        $this->assertSame(0, InboundMessage::query()->count(), 'Nothing is recorded as an error for a systemic failure.');
        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('403', $errors[0]);
    }

    public function test_a_listing_failure_exits_1_and_records_nothing(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            'https://graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ServiceNotAvailable', 'message' => 'x']], 503, ['Retry-After' => '30']),
        ]);
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->poll());

        $this->assertSame(0, InboundMessage::query()->count());
        $this->assertNull(InboxCursor::get());
        $this->assertStringContainsString('503', implode("\n", $logs->getArrayCopy()));
    }

    public function test_a_403_on_the_listing_logs_one_error_with_the_status_and_code_and_exits_1(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            'https://graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied']], 403),
        ]);
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->poll());

        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('403', $errors[0]);
        $this->assertStringContainsString('ErrorAccessDenied', $errors[0]);
        $all = implode("\n", $logs->getArrayCopy());
        $this->assertStringNotContainsString(self::GRAPH_SECRET, $all);
        $this->assertStringNotContainsString('graph-access-token-1', $all);
    }

    public function test_rejected_credentials_log_one_error_and_exit_1(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([self::GRAPH_TOKEN_URL => Http::response(['error' => 'invalid_client', 'error_description' => 'AADSTS7000215: bad '.self::GRAPH_SECRET], 401)]);
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->poll());

        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('invalid_client', $errors[0]);
        $this->assertStringNotContainsString(self::GRAPH_SECRET, implode("\n", $logs->getArrayCopy()).Artisan::output());
    }

    public function test_a_configuration_error_exits_1_naming_the_setting_without_any_request(): void
    {
        $this->configureInbox(['folder' => 'drafts']);

        $this->assertSame(1, $this->poll());

        $this->assertStringContainsString('GRAPH_INBOUND_FOLDER', Artisan::output());
        Http::assertNothingSent();
    }

    public function test_a_lost_database_connection_aborts_the_run_and_the_message_is_retried_next_time(): void
    {
        InboxCursor::put($this->at(0));
        Comment::creating(function (Comment $comment): void {
            if ($comment->body === 'Respuesta 2-0') {
                throw $this->queryError('HY000', 2002, 'Connection refused');
            }
        });
        $this->mail(1);
        $this->mail(2);
        $this->mail(3);

        $this->assertSame(1, $this->poll());

        $this->assertSame(['Respuesta 1-0'], $this->bodies());
        $this->assertSame(1, InboundMessage::query()->count(), 'Only the message handled before the failure is in the ledger.');
        $this->assertEquals($this->at(0), InboxCursor::get(), 'The cursor did not move.');
    }

    public function test_a_database_deadlock_that_persists_also_aborts_without_recording(): void
    {
        InboxCursor::put($this->at(0));
        Comment::creating(function (): void {
            throw $this->deadlock();
        });
        $this->mail(1);

        $this->assertSame(1, $this->poll());

        $this->assertSame(0, InboundMessage::query()->count());
    }

    // --- errors are loud ----------------------------------------------------------------------------------------------------

    public function test_a_poison_message_is_recorded_and_the_run_goes_on_with_one_error_level_log(): void
    {
        InboxCursor::put($this->at(0));
        Comment::creating(function (Comment $comment): void {
            if ($comment->body === 'Respuesta 1-0') {
                throw new RuntimeException('poison with ana@segurex.test');
            }
        });
        $this->mail(1);
        $this->mail(2);
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 2-0'], $this->bodies());
        $this->assertSame('RuntimeException', InboundMessage::query()->where('outcome', 'error')->sole()->reason);
        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error')));
        $this->assertCount(1, $errors, 'One error-level line per run that had errors.');
        $this->assertStringContainsString('RuntimeException', $errors[0]);
        $this->assertStringNotContainsString('ana@segurex.test', implode("\n", $logs->getArrayCopy()));
        $this->assertStringNotContainsString('poison', implode("\n", $logs->getArrayCopy()));
    }

    public function test_a_clean_run_logs_no_error(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $logs = $this->captureLogs();

        $this->poll();

        $this->assertSame([], array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_starts_with($line, 'error'))));
    }

    // --- dry run -------------------------------------------------------------------------------------------------------

    public function test_a_dry_run_reads_and_classifies_but_writes_nothing_not_even_the_cursor(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->putInMailbox($this->graphItem($this->reply($this->tracked, 'stranger@example.test', ['receivedAt' => $this->at(2), 'internetMessageId' => '<s@x.test>', 'graphId' => 'GS'])));

        $this->assertSame(0, $this->poll(['--dry-run' => true]));

        $this->assertSame(0, Comment::query()->count());
        $this->assertSame(0, InboundMessage::query()->count());
        $this->assertSame(0, AuditEntry::query()->where('auditable_type', (new Comment)->getMorphClass())->count());
        $this->assertEquals($this->at(0), InboxCursor::get());
        $output = Artisan::output();
        $this->assertStringContainsString('commented: 1', $output);
        $this->assertStringContainsString('ignored (unknown_sender): 1', $output);
        $this->assertStringNotContainsString('stranger@example.test', $output);
        $this->assertStringNotContainsString('Respuesta 1', $output);
    }

    public function test_a_dry_run_does_nothing_while_disabled(): void
    {
        $this->configureInbox(['enabled' => false]);

        $this->assertSame(0, $this->poll(['--dry-run' => true]));

        Http::assertNothingSent();
    }

    // --- the summary ---------------------------------------------------------------------------------------------------------

    public function test_the_summary_has_counts_and_never_a_body_or_a_full_address(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1, 0, ['bodyText' => 'cuerpo-secreto-777']);
        $this->putInMailbox($this->graphItem($this->reply($this->tracked, 'stranger@example.test', ['receivedAt' => $this->at(2), 'internetMessageId' => '<s@x.test>', 'graphId' => 'GS'])));
        $logs = $this->captureLogs();

        $this->poll();

        $lines = array_values(array_filter($logs->getArrayCopy(), fn (string $line) => str_contains($line, 'Reply poll')));
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('"listed":2', $lines[0]);
        $this->assertStringContainsString('"unknown":2', $lines[0]);
        $this->assertStringContainsString('"fetched":2', $lines[0]);
        $this->assertStringContainsString('"commented":1', $lines[0]);
        $this->assertStringContainsString('"ignored:unknown_sender":1', $lines[0]);
        $all = implode("\n", $logs->getArrayCopy());
        foreach (['cuerpo-secreto-777', 'stranger@example.test', 'ana@segurex.test', 'Respuesta 1'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $all);
        }
    }

    public function test_listing_items_that_cannot_be_read_are_skipped_and_counted(): void
    {
        InboxCursor::put($this->at(0));
        $this->putInMailbox(['id' => 'BAD', 'receivedDateTime' => 'yesterday']);
        $this->mail(1);
        $logs = $this->captureLogs();

        $this->poll();

        $this->assertSame(1, Comment::query()->count());
        $this->assertStringContainsString('"skipped":1', implode("\n", $logs->getArrayCopy()));
    }

    // --- the cheap pre-filter: anonymous mail never reaches the fetch path ------------------------------------

    /**
     * A message of the outside world as the LISTING shows it (subject and From, no body).
     */
    private function outsider(int $n, string $subject, ?string $from, int $seconds = 0): void
    {
        $this->putInMailbox([
            'id' => "S$n", 'internetMessageId' => "<s$n@spam.example>", 'receivedDateTime' => $this->at(1, $n + $seconds)->format('Y-m-d\TH:i:s\Z'),
            'subject' => $subject, 'from' => ['emailAddress' => ['address' => $from]],
        ]);
    }

    public function test_sixty_spam_messages_ahead_of_one_reply_cost_no_fetch_and_the_reply_is_processed_in_the_first_run(): void
    {
        InboxCursor::put($this->at(0));
        foreach (range(1, 20) as $n) {
            $this->outsider($n, "Oferta $n", "spam$n@spam.example");
        }
        foreach (range(21, 40) as $n) {
            $this->outsider($n, 'RE: x [#APP-99-0123456789abcdef]', "spam$n@spam.example");
        }
        foreach (range(41, 60) as $n) {
            $this->outsider($n, 'RE: x '.ReplyToken::tag($this->tracked, 'someone@else.example'), "spam$n@spam.example");
        }
        $this->mail(30);

        $this->assertSame(0, $this->poll());

        $this->assertSame(['G30-0'], $this->fetchedIds(), 'Not one spam body was fetched.');
        $this->assertSame(['Respuesta 30-0'], $this->bodies());
        $this->assertSame(
            ['commented' => 1, 'ignored' => 60],
            InboundMessage::query()->selectRaw('outcome, count(*) as n')->groupBy('outcome')->pluck('n', 'outcome')->all(),
        );
        $this->assertEquals(
            ['bad_token' => 20, 'app_not_found' => 20, 'no_token' => 20],
            InboundMessage::query()->where('outcome', 'ignored')->selectRaw('reason, count(*) as n')->groupBy('reason')->pluck('n', 'reason')->all(),
        );
    }

    public function test_the_pre_filter_gives_the_precise_reason_without_a_body(): void
    {
        InboxCursor::put($this->at(0));
        $valid = fn (string $from) => 'RE: x '.ReplyToken::tag($this->tracked, $from);
        $this->outsider(1, 'hola', 'a@spam.example');                                      // no tag
        $this->outsider(2, 'RE: x [#APP-99-0123456789abcdef]', 'b@spam.example');          // unknown app
        $this->outsider(3, 'RE: x [#APP-24-0123456789abcdef]', 'c@spam.example');          // wrong token
        $this->outsider(4, $valid('ñandú@evil.example'), 'ñandú@evil.example');            // From not readable
        $this->outsider(5, $valid('d@spam.example'), null);                                // no From at all
        $this->outsider(6, $valid(self::GRAPH_MAILBOX), self::GRAPH_MAILBOX);              // the mailbox itself
        $this->outsider(7, $valid('Ana@Segurex.TEST'), 'e@spam.example');                  // token of another address
        $this->putInMailbox(['id' => 'S8', 'internetMessageId' => '<s8@spam.example>', 'receivedDateTime' => $this->at(2)->format('Y-m-d\TH:i:s\Z')]); // no subject, no From

        $this->poll();

        $this->assertSame([], $this->fetchedIds());
        $reasons = InboundMessage::query()->orderBy('graph_id')->pluck('reason', 'graph_id')->all();
        $this->assertSame(['S1' => 'no_token', 'S2' => 'app_not_found', 'S3' => 'bad_token', 'S4' => 'no_sender', 'S5' => 'no_sender', 'S6' => 'self', 'S7' => 'bad_token', 'S8' => 'no_sender'], $reasons);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_a_message_that_passes_the_pre_filter_is_still_judged_by_every_gate_of_the_processor(): void
    {
        InboxCursor::put($this->at(0));
        // The listing looks fine (valid tag for this From) but the message itself is an out-of-office reply.
        $envelope = $this->mail(1, 0, ['headers' => ['auto-submitted' => ['auto-replied']]]);

        $this->poll();

        $this->assertSame([$envelope->graphId], $this->fetchedIds());
        $this->assertSame('auto_reply', InboundMessage::query()->sole()->reason);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_spam_does_not_use_up_the_fetch_budget(): void
    {
        $this->configureInbox(['max_messages_per_run' => 3]);
        InboxCursor::put($this->at(0));
        foreach (range(1, 10) as $n) {
            $this->outsider($n, "Oferta $n", "spam$n@spam.example");
        }
        foreach (range(10, 12) as $minute) {
            $this->mail($minute);
        }

        $this->poll();

        $this->assertSame(['G10-0', 'G11-0', 'G12-0'], $this->fetchedIds());
        $this->assertCount(3, $this->bodies());
    }

    public function test_a_dry_run_counts_the_pre_filtered_messages_and_writes_nothing(): void
    {
        InboxCursor::put($this->at(0));
        $this->outsider(1, 'hola', 'a@spam.example');
        $this->mail(2);

        $this->poll(['--dry-run' => true]);

        $this->assertSame(0, InboundMessage::query()->count());
        $this->assertStringContainsString('ignored (no_token): 1', Artisan::output());
        $this->assertSame(['G2-0'], $this->fetchedIds());
    }

    // --- a message that cannot be fetched must not freeze the poller ------------------------------------------------

    public function test_the_failure_counter_starts_again_after_a_success(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->failMessage('G1-0', 503);
        foreach ([1, 2, 3] as $_) {
            $this->assertSame(1, $this->poll());
            $this->travel(31)->minutes();   // every cool-down is over by the next run
        }
        unset($this->messageFailures['G1-0']);

        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 1-0'], $this->bodies());
        $this->assertSame(0, FetchFailures::count(InboundMessage::keyFor('<m1-0@mail.example.test>', 'G1-0')));
    }

    public function test_a_failure_of_one_message_is_counted_per_message(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1-0', 500);

        $this->poll();   // G2 comes back, so the failure of G1 is counted
        $this->mail(3);
        $this->travel(2)->minutes();   // past the cool-down of G1
        $this->poll();

        $this->assertSame(2, FetchFailures::count(InboundMessage::keyFor('<m1-0@mail.example.test>', 'G1-0')));
        $this->assertSame(0, FetchFailures::count(InboundMessage::keyFor('<m2-0@mail.example.test>', 'G2-0')));
    }

    // --- only a missing MESSAGE is "gone" ------------------------------------------------------------------------------

    public function test_a_404_for_a_missing_mailbox_aborts_the_run_with_one_error_and_records_nothing(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1-0', 404, 'MailboxNotFound');
        $logs = $this->captureLogs();

        $this->assertSame(1, $this->poll());

        $this->assertSame(0, InboundMessage::query()->count());
        $errors = array_values(array_filter($logs->getArrayCopy(), fn (string $l) => str_starts_with($l, 'error')));
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('MailboxNotFound', $errors[0]);
        $this->assertSame(['G1-0'], $this->fetchedIds());
    }

    public function test_a_missing_message_is_gone_only_with_the_item_not_found_code(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);
        $this->failMessage('G1-0', 404, 'ErrorItemNotFound');

        $this->assertSame(0, $this->poll());

        $this->assertSame('gone', InboundMessage::query()->where('graph_id', 'G1-0')->sole()->reason);
        $this->assertSame(['Respuesta 2-0'], $this->bodies());
    }

    // --- the wall-clock budget ------------------------------------------------------------------------------------------------

    public function test_the_run_stops_starting_fetches_when_its_time_budget_is_spent(): void
    {
        $this->configureInbox(['time_budget_seconds' => 100]);
        $this->clockStep = 40;
        InboxCursor::put($this->at(0));
        foreach (range(1, 6) as $minute) {
            $this->mail($minute);
        }
        $logs = $this->captureLogs();

        $this->assertSame(0, $this->poll());

        $this->assertSame(['G1-0', 'G2-0', 'G3-0'], $this->fetchedIds(), 'Fetches at 0, 40 and 80 seconds; the one at 120 is not started.');
        $this->assertEquals($this->at(4), InboxCursor::get());
        $this->assertStringContainsString('time budget', implode("\n", $logs->getArrayCopy()));

        $this->poll();
        $this->assertCount(6, $this->bodies());
    }

    public function test_the_budget_is_clamped_between_30_and_240_seconds(): void
    {
        $this->clockStep = 20;
        InboxCursor::put($this->at(0));
        foreach (range(1, 20) as $minute) {
            $this->mail($minute);
        }

        $this->configureInbox(['time_budget_seconds' => 1, 'max_messages_per_run' => 100]);
        $this->poll();
        $this->assertCount(2, $this->fetchedIds(), '1 second is raised to 30: fetches at 0 and 20 seconds.');

        $this->configureInbox(['time_budget_seconds' => 100000, 'max_messages_per_run' => 100]);
        $before = count($this->fetchedIds());
        $this->poll();
        $this->assertCount(12, array_slice($this->fetchedIds(), $before), 'A huge value is lowered to 240: fetches at 0, 20, ... 220.');
    }

    public function test_the_largest_budget_plus_the_slowest_iteration_still_ends_inside_the_lock(): void
    {
        // One iteration is a fetch, a token refresh after a 401 and the retried fetch, each bounded by the HTTP timeout; the
        // run starts nothing new after the budget, so the worst end is budget + one iteration, and that must stay below the lock.
        $iteration = 3 * (int) config('graph.timeout');

        $this->assertLessThanOrEqual(PollReplies::WORST_ITERATION_SECONDS, $iteration);
        $this->assertLessThan(PollReplies::LOCK_SECONDS, PollReplies::MAX_TIME_BUDGET_SECONDS + PollReplies::WORST_ITERATION_SECONDS);
        $this->assertSame(240, PollReplies::MAX_TIME_BUDGET_SECONDS);

        $scheduled = collect(app(Schedule::class)->events())->filter(fn (ScheduledEvent $e) => str_contains((string) $e->command, 'mail:poll-replies'));
        $this->assertCount(1, $scheduled);
        $this->assertSame(PollReplies::LOCK_SECONDS, $scheduled->first()->expiresAt * 60, 'The scheduler mutex lasts as long as the command lock.');
    }

    public function test_a_run_that_ends_on_time_logs_nothing_about_the_budget(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $logs = $this->captureLogs();

        $this->poll();

        $this->assertStringNotContainsString('time budget', implode("\n", $logs->getArrayCopy()));
    }

    // --- the heartbeat -----------------------------------------------------------------------------

    public function test_a_finished_run_records_the_heartbeat_with_the_number_of_messages_seen(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->mail(2);

        $this->assertSame(0, $this->poll());

        $beat = PollHeartbeat::read();
        $this->assertSame(true, $beat['ok']);
        $this->assertSame(2, $beat['seen']);
        $this->assertTrue($beat['at']->equalTo(CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC')));
    }

    public function test_a_run_that_fails_records_the_error_class_only(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        $this->failMessage('G1-0', 403);

        $this->assertSame(1, $this->poll());

        $beat = PollHeartbeat::read();
        $this->assertSame(false, $beat['ok']);
        $this->assertSame('GraphPermanentException', $beat['error']);
    }

    public function test_a_transient_graph_error_is_recorded_as_a_failed_run(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            self::GRAPH_TOKEN_URL => Http::response($this->tokenBody()),
            'https://graph.microsoft.com/*' => Http::response(['error' => ['code' => 'ServiceNotAvailable', 'message' => 'x']], 503),
        ]);

        $this->assertSame(1, $this->poll());

        $this->assertSame('GraphTransientException', PollHeartbeat::read()['error']);
    }

    public function test_a_disabled_inbox_a_dry_run_and_a_held_lock_record_nothing(): void
    {
        $this->mail(1);
        $this->configureInbox(['enabled' => false]);
        $this->poll();
        $this->assertNull(PollHeartbeat::read(), 'Disabled: no run happened.');

        $this->configureInbox();
        $this->poll(['--dry-run' => true]);
        $this->assertNull(PollHeartbeat::read(), 'A dry run is not the scheduled poller.');

        $lock = Cache::lock('mail:poll-replies', 300);
        $this->assertTrue($lock->get());
        $this->poll();
        $lock->release();
        $this->assertNull(PollHeartbeat::read(), 'A run that did not start is not a run.');
    }

    public function test_a_cache_that_cannot_store_the_heartbeat_does_not_change_the_run(): void
    {
        InboxCursor::put($this->at(0));
        $this->mail(1);
        Event::listen(KeyWritten::class, fn (KeyWritten $event) => $event->key === PollHeartbeat::KEY ? throw new RuntimeException('cache down') : null);

        $this->assertSame(0, $this->poll());

        $this->assertSame(['Respuesta 1-0'], $this->bodies());
    }
}
