<?php

namespace Tests\Feature\Mail\Reply;

use App\Mail\Graph\InboundEnvelope;
use App\Mail\Reply\InboxCursor;
use App\Mail\Reply\ReplyOutcome;
use App\Mail\Reply\ReplyProcessor;
use App\Models\Comment;
use App\Models\InboundMessage;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\Support\BuildsInboundReplies;
use Tests\Support\FakesGraph;
use Tests\Support\FakesMailbox;
use Tests\TestCase;

/**
 * `dmarc=temperror` is the one authentication verdict that is not final: the message is left for ONE later run (one extra
 * fetch, never more: the headers of a stored message do not change, so repeated fetches would only cost), and after 2 runs or
 * 30 minutes it settles as `ignored` / `auth_temperror`. It is never accepted on the way.
 */
class ReplyAuthTemperrorTest extends TestCase
{
    use BuildsInboundReplies;
    use FakesGraph;
    use FakesMailbox;
    use RefreshDatabase;

    private const TEMPERROR = ['authentication-results' => ['spf=pass; dmarc=temperror action=none header.from=segurex.test']];

    private TrackedApp $tracked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureInbox();
        $this->travelTo(CarbonImmutable::parse('2026-11-05 15:30:00', 'UTC'));
        $this->tracked = $this->replyApp();
        $this->replyUser();
    }

    private function process(InboundEnvelope $envelope, bool $dryRun = false): ReplyOutcome
    {
        return app(ReplyProcessor::class)->process($envelope, $dryRun);
    }

    private function temperrorReply(array $overrides = []): InboundEnvelope
    {
        return $this->reply($this->tracked, 'ana@segurex.test', $overrides + ['headers' => self::TEMPERROR]);
    }

    public function test_a_temperror_is_left_for_a_later_run_and_nothing_is_recorded(): void
    {
        $envelope = $this->temperrorReply();

        $outcome = $this->process($envelope);

        $this->assertSame(ReplyOutcome::DEFERRED, $outcome->outcome);
        $this->assertSame('auth_temperror', $outcome->reason);
        $this->assertSame('deferred:auth_temperror', $outcome->key());
        $this->assertSame(0, InboundMessage::query()->count(), 'Not final: not in the ledger.');
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_on_its_second_run_it_settles_as_ignored_with_its_own_reason(): void
    {
        $envelope = $this->temperrorReply();

        $this->assertSame(ReplyOutcome::DEFERRED, $this->process($envelope)->outcome, 'run 1');
        $this->assertSame(0, InboundMessage::query()->count());

        $second = $this->process($envelope);

        $this->assertSame(ReplyOutcome::IGNORED, $second->outcome, 'run 2: the one extra look is spent');
        $this->assertSame('auth_temperror', $second->reason);
        $row = InboundMessage::query()->sole();
        $this->assertSame('ignored', $row->outcome);
        $this->assertSame('auth_temperror', $row->reason);
        $this->assertSame(0, Comment::query()->count());
        $this->assertSame(ReplyOutcome::DUPLICATE, $this->process($envelope)->outcome, 'And it is final.');
    }

    public function test_after_thirty_minutes_it_settles_whatever_the_number_of_runs(): void
    {
        $envelope = $this->temperrorReply();

        $this->assertSame(ReplyOutcome::DEFERRED, $this->process($envelope)->outcome);
        $this->travel(30)->minutes();

        $outcome = $this->process($envelope);

        $this->assertSame(ReplyOutcome::IGNORED, $outcome->outcome, 'It has waited long enough.');
        $this->assertSame('auth_temperror', InboundMessage::query()->sole()->reason);
    }

    public function test_two_runs_settle_it_however_early_the_second_one_comes(): void
    {
        $envelope = $this->temperrorReply();

        $this->assertSame(ReplyOutcome::DEFERRED, $this->process($envelope)->outcome);
        $this->travel(29)->minutes();

        $this->assertSame(ReplyOutcome::IGNORED, $this->process($envelope)->outcome, 'Two runs: settled.');
        $this->assertSame(1, InboundMessage::query()->count());
    }

    public function test_each_message_has_its_own_counter(): void
    {
        $a = $this->temperrorReply(['internetMessageId' => '<a@x.test>', 'graphId' => 'A']);
        $b = $this->temperrorReply(['internetMessageId' => '<b@x.test>', 'graphId' => 'B']);

        $this->process($a);

        $this->assertSame(ReplyOutcome::DEFERRED, $this->process($b)->outcome, 'B is on its first run.');
        $this->assertSame(ReplyOutcome::IGNORED, $this->process($a)->outcome, 'A is on its second.');
    }

    public function test_a_later_run_that_sees_a_clean_pass_comments(): void
    {
        $this->assertSame(ReplyOutcome::DEFERRED, $this->process($this->temperrorReply())->outcome);

        $outcome = $this->process($this->reply($this->tracked, 'ana@segurex.test', [
            'graphId' => 'AAMkAD-1', 'internetMessageId' => $this->temperrorReply()->internetMessageId,
        ]));

        $this->assertSame(ReplyOutcome::COMMENTED, $outcome->outcome, 'Retrying is only ever about the same gates.');
    }

    public function test_a_mixed_pass_and_temperror_header_is_not_accepted(): void
    {
        $headers = ['authentication-results' => ['dmarc=pass header.from=segurex.test; dmarc=temperror header.from=segurex.test']];

        $outcome = $this->process($this->temperrorReply(['headers' => $headers]));

        $this->assertNotSame(ReplyOutcome::COMMENTED, $outcome->outcome);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_every_other_non_pass_verdict_is_still_final_at_once(): void
    {
        foreach (['fail', 'none', 'permerror', 'bestguesspass', 'quarantine'] as $n => $verdict) {
            $envelope = $this->temperrorReply([
                'internetMessageId' => "<v$n@x.test>", 'graphId' => "V$n",
                'headers' => ['authentication-results' => ["dmarc=$verdict header.from=segurex.test"]],
            ]);

            $outcome = $this->process($envelope);

            $this->assertSame(ReplyOutcome::IGNORED, $outcome->outcome, $verdict);
            $this->assertSame('auth_failed', $outcome->reason, $verdict);
        }
        $this->assertSame(5, InboundMessage::query()->where('reason', 'auth_failed')->count());
    }

    public function test_the_log_names_the_distinct_reason_and_only_a_domain(): void
    {
        $logs = $this->captureLogs();
        $envelope = $this->temperrorReply();

        $this->process($envelope);
        $this->process($envelope);
        $this->process($this->temperrorReply([
            'internetMessageId' => '<f@x.test>', 'graphId' => 'F',
            'headers' => ['authentication-results' => ['dmarc=fail header.from=segurex.test']],
        ]));

        $log = implode("\n", $logs->getArrayCopy());
        $this->assertSame(2, substr_count($log, '"reason":"auth_temperror"'), 'Postponed once, then settled: two lines.');
        $this->assertSame(1, substr_count($log, '"reason":"auth_failed"'));
        $this->assertStringContainsString('"sender_domain":"segurex.test"', $log);
        $this->assertStringNotContainsString('ana@segurex.test', $log);
    }

    public function test_the_gate_switched_off_for_development_is_not_asked(): void
    {
        config(['graph.inbound.require_authentication' => false]);

        $this->assertSame(ReplyOutcome::COMMENTED, $this->process($this->temperrorReply())->outcome);
    }

    public function test_a_dry_run_reports_it_without_touching_the_counter(): void
    {
        $envelope = $this->temperrorReply();

        foreach (range(1, 5) as $_) {
            $this->assertSame(ReplyOutcome::DEFERRED, $this->process($envelope, true)->outcome);
        }

        $this->assertSame(ReplyOutcome::DEFERRED, $this->process($envelope)->outcome, 'The five dry runs did not use up the real ones.');
        $this->assertSame(0, InboundMessage::query()->count());
    }

    public function test_a_cache_whose_put_fails_silently_still_bounds_the_deferral(): void
    {
        Cache::shouldReceive('get')->andReturn(null);
        Cache::shouldReceive('put')->andReturn(false);   // a store that refuses the write without raising anything
        Cache::shouldReceive('forget')->andReturn(true);

        $outcome = $this->process($this->temperrorReply());

        $this->assertSame(ReplyOutcome::IGNORED, $outcome->outcome, 'Nothing could be remembered: fail closed instead of deferring for ever.');
        $this->assertSame('auth_temperror', $outcome->reason);
        $this->assertSame('auth_temperror', InboundMessage::query()->sole()->reason);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_a_cache_that_raises_still_bounds_the_deferral(): void
    {
        Cache::shouldReceive('get')->andThrow(new RuntimeException('cache down'));
        Cache::shouldReceive('forget')->andThrow(new RuntimeException('cache down'));

        $outcome = $this->process($this->temperrorReply());

        $this->assertSame(ReplyOutcome::IGNORED, $outcome->outcome);
        $this->assertSame('auth_temperror', $outcome->reason);
        $this->assertSame(0, Comment::query()->count());
    }

    // --- through the poller -------------------------------------------------------------------------------------------

    private function mailbox(): void
    {
        $this->fakeMailbox();
        InboxCursor::put(CarbonImmutable::parse('2026-11-05 15:00:00', 'UTC'));
    }

    private function inMailbox(int $minute, array $overrides = []): InboundEnvelope
    {
        $envelope = $this->reply($this->tracked, 'ana@segurex.test', $overrides + [
            'receivedAt' => CarbonImmutable::parse('2026-11-05 15:00:00', 'UTC')->addMinutes($minute),
            'internetMessageId' => "<m$minute@mail.example.test>", 'graphId' => "G$minute", 'bodyText' => "Respuesta $minute",
        ]);
        $this->putInMailbox($this->graphItem($envelope));

        return $envelope;
    }

    public function test_the_poller_postpones_it_holds_the_cursor_and_settles_it_on_the_second_run(): void
    {
        $this->mailbox();
        $this->inMailbox(1, ['headers' => self::TEMPERROR]);
        $this->inMailbox(2);
        $at = fn (int $m) => CarbonImmutable::parse('2026-11-05 15:00:00', 'UTC')->addMinutes($m);

        $this->assertSame(0, Artisan::call('mail:poll-replies'), 'run 1: not a failure of the run');

        $this->assertStringContainsString('deferred (auth_temperror): 1', Artisan::output());
        $this->assertSame(['Respuesta 2'], Comment::query()->pluck('body')->all(), 'The message behind it is not held up.');
        $this->assertSame(['G2'], InboundMessage::query()->pluck('graph_id')->all());
        $this->assertEquals($at(1), InboxCursor::get(), 'The cursor stays at the postponed message.');

        $this->assertSame(0, Artisan::call('mail:poll-replies'), 'run 2');

        $this->assertEqualsCanonicalizing(['G1', 'G2'], InboundMessage::query()->pluck('graph_id')->all());
        $this->assertSame('auth_temperror', InboundMessage::query()->where('graph_id', 'G1')->value('reason'));
        $this->assertEquals($at(2), InboxCursor::get(), 'Settled: the cursor moves on.');
        $this->assertSame(1, Comment::query()->count());
    }

    public function test_a_postponed_message_costs_one_extra_fetch_and_never_a_fetch_every_run(): void
    {
        $this->mailbox();
        $this->inMailbox(1, ['headers' => self::TEMPERROR]);

        foreach (range(1, 6) as $run) {
            $this->assertSame(0, Artisan::call('mail:poll-replies'), "run $run");
        }

        $this->assertSame(['G1', 'G1'], $this->fetchedIds(), 'Fetched on the first run, once more on the second, and settled: the other four runs fetch nothing.');
        $this->assertSame('auth_temperror', InboundMessage::query()->sole()->reason);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_a_cache_that_forgets_the_deferral_never_accepts_and_never_crashes(): void
    {
        $this->mailbox();
        $this->inMailbox(1, ['headers' => self::TEMPERROR]);

        foreach (range(1, 3) as $run) {
            Cache::forget('mail:poll-replies:auth-deferrals:'.hash('sha256', 'm1@mail.example.test'));
            $this->assertSame(0, Artisan::call('mail:poll-replies'), "run $run");
        }

        $this->assertSame(0, Comment::query()->count(), 'A lost counter only gives the message more runs.');
    }

    public function test_a_dry_run_of_the_poller_lists_it_as_deferred_and_writes_nothing(): void
    {
        $this->mailbox();
        $this->inMailbox(1, ['headers' => self::TEMPERROR]);

        $this->assertSame(0, Artisan::call('mail:poll-replies', ['--dry-run' => true]));

        $this->assertStringContainsString('deferred (auth_temperror): 1', Artisan::output());
        $this->assertSame(0, InboundMessage::query()->count());
    }
}
