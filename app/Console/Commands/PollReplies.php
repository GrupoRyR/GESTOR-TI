<?php

namespace App\Console\Commands;

use App\Mail\Graph\GraphInboxReader;
use App\Mail\Graph\GraphMailConfigurationException;
use App\Mail\Graph\GraphPermanentException;
use App\Mail\Graph\GraphTooLargeException;
use App\Mail\Graph\GraphTransientException;
use App\Mail\Graph\InboxRef;
use App\Mail\Reply\DatabaseFailure;
use App\Mail\Reply\FetchFailures;
use App\Mail\Reply\InboxCursor;
use App\Mail\Reply\PollHeartbeat;
use App\Mail\Reply\ReplyOutcome;
use App\Mail\Reply\ReplyPrefilter;
use App\Mail\Reply\ReplyProcessor;
use App\Mail\Reply\ReplyReasons;
use App\Models\InboundMessage;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the service mailbox and turns valid replies into comments (see ReplyProcessor for the gates).
 *
 * Scheduled every minute; it does nothing, and makes no HTTP call, while GRAPH_INBOUND_ENABLED is not true.
 *
 * The messages are never marked as read (the app has Mail.Read only), so the memory is the
 * `inbound_messages` ledger, and a run has two phases:
 *
 *  1. LIST light references (id, Message-ID, date), oldest first, from the forward cursor, plus a look-back
 *     of `overlap_minutes` before it for messages that were delivered late, and keep only those the ledger
 *     does not know.
 *  2. For each unknown message, oldest first: the cheap PRE-FILTER settles anonymous mail from the listing
 *     alone (no valid tag for its own sender: no fetch, no use of the fetch budget); the rest is FETCHED by
 *     itself and processed before the next one, at most `max_messages_per_run` fetches per run and no new
 *     work after `time_budget_seconds` (the clock starts before the listing, which may use half of it). Memory
 *     stays bounded however much mail arrives.
 *
 * A message that cannot be fetched does not hold the others back and is not given up lightly (see FetchFailures):
 * the attempt is recorded before the fetch; a 429 stops the fetch phase and is never counted; a transient failure
 * puts the message into a cool-down (1, 2, 4, 8, 16, 30 minutes) during which it is skipped, so the messages behind it
 * are reached in the same run, and it counts toward giving up only when something else was fetched in the same run (or
 * it has been failing for hours with no outage in sight); six different messages failing in a row with no success are an
 * outage and stop the phase, counting nothing. A run that ends by an exception counts the failures it saw earlier only
 * when a fetch succeeded in the same run. A response over GraphInboxReader::MAX_RESPONSE_BYTES is refused before it is
 * decoded (`error:too_large`).
 *
 * The cursor (InboxCursor) never stalls: it moves past everything listed and known, and when a run leaves messages
 * undone (it ended early, or some could not be fetched yet or are cooling down, or their sender could not be verified
 * yet) it stops at the oldest of them, so the next run starts exactly there. While it is held, a run lists at most
 * `page_size` x `max_pages` references from it (a bound, see the README). With no
 * cursor, the run starts at the newest ledger row, or, with an empty ledger, one day ago (the whole
 * history of the mailbox is never imported).
 *
 * Exit code 1: Graph unavailable or refusing, bad configuration, or the database failing.
 */
#[Signature('mail:poll-replies {--dry-run : Read and classify the messages, write nothing and print the counts}')]
#[Description('Read the service mailbox and turn valid e-mail replies into comments')]
class PollReplies extends Command
{
    private const LOCK = 'mail:poll-replies';

    /** Seconds the lock lasts at most, so a crashed run cannot block the next ones for long (the scheduler's mutex lasts as long). */
    public const LOCK_SECONDS = 300;

    /**
     * The longest one iteration of the fetch loop can take: a fetch, the token refresh after a 401 and the retried fetch, each
     * bounded by the 10 s HTTP timeout. No new iteration starts after the time budget, so a run ends at the budget plus this.
     */
    public const WORST_ITERATION_SECONDS = 30;

    /** The largest time budget: the budget plus the slowest iteration plus an equal margin (listing overshoot, bookkeeping) stays inside the lock. */
    public const MAX_TIME_BUDGET_SECONDS = self::LOCK_SECONDS - 2 * self::WORST_ITERATION_SECONDS;

    public const MIN_TIME_BUDGET_SECONDS = 30;

    /**
     * A message on its own fails with these statuses only when the whole mailbox access does: no access, or (a 404
     * that is not "item not found") a missing mailbox or user. The run aborts with one error and records nothing.
     */
    private const SYSTEMIC = [401, 403, 404];

    /** Messages the last run listed, and the class of the error that ended it (for the heartbeat; no message text ever). */
    private int $seen = 0;

    private ?string $failure = null;

    public function handle(GraphInboxReader $reader, ReplyProcessor $processor, ReplyPrefilter $prefilter): int
    {
        if (! $reader->isEnabled()) {
            $this->info('Inbound replies are disabled (GRAPH_INBOUND_ENABLED is not true): nothing was read.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $lock = null;
        $this->seen = 0;
        $this->failure = null;

        // A dry run only reads, so it neither needs nor blocks the lock.
        if (! $dryRun) {
            $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

            if (! $lock->get()) {
                Log::info('mail:poll-replies skipped: already running.');
                $this->warn('Another mail:poll-replies run is already running: nothing was read.');

                return self::SUCCESS;
            }
        }

        try {
            $exit = $this->poll($reader, $processor, $prefilter, $dryRun);
        } catch (Throwable $e) {
            // An unexpected error still counts as a run that ended badly.
            $this->heartbeat($dryRun, false, $e::class);

            throw $e;
        } finally {
            $lock?->release();
        }

        $this->heartbeat($dryRun, $exit === self::SUCCESS, $this->failure);

        return $exit;
    }

    /**
     * Records when this run ended, how, and how many messages it listed (a dry run is not the scheduled poller, so it records nothing).
     * PollHeartbeat swallows its own errors: the cache being down must not change the result of a run.
     */
    private function heartbeat(bool $dryRun, bool $ok, ?string $errorClass): void
    {
        if (! $dryRun) {
            PollHeartbeat::record($ok, $errorClass, $this->seen);
        }
    }

    private function poll(GraphInboxReader $reader, ReplyProcessor $processor, ReplyPrefilter $prefilter, bool $dryRun): int
    {
        $counts = [];
        $totals = ['listed' => 0, 'unknown' => 0, 'fetched' => 0, 'skipped' => 0, 'refused_links' => 0, 'pages' => 0];
        $truncated = false;
        $transient = null;
        $timedOut = false;
        $cooling = 0;             // messages skipped because they are cooling down after a transient failure
        $unknown = [];
        $failed = [];             // index => seconds the message had been failing, for each transient failure of this run
        $succeeded = 0;           // fetches that came back: proof that the endpoint works

        try {
            // The clock starts BEFORE the listing: the lock lasts 300 s whatever Graph does, so a slow listing must eat into
            // the time budget too. It may use half of it at most, so that what it listed can still be worked on.
            $started = now()->getTimestamp();
            $timeBudget = $this->timeBudget();
            $listingDeadline = CarbonImmutable::createFromTimestamp($started + intdiv($timeBudget, 2));

            $budget = $reader->messageBudget();
            [$cursor, $lookBack] = $this->start();

            $listing = $reader->listSince($cursor, null, $listingDeadline);
            $refs = $listing->refs;
            $this->add($totals, $listing->skipped, $listing->refusedLinks, $listing->pages);
            $truncated = $listing->truncated;
            $lastListed = $refs === [] ? null : $refs[array_key_last($refs)]->receivedAt;

            // Late deliveries: a best-effort look at the hour before the cursor. It can be cut by the page cap
            // without harm, because progress comes from the forward listing alone.
            $overlap = max(0, (int) config('graph.inbound.overlap_minutes', 60));
            if ($lookBack && $overlap > 0 && now()->lessThan($listingDeadline)) {
                $earlier = $reader->listSince($cursor->subMinutes($overlap), $cursor, $listingDeadline);
                $this->add($totals, $earlier->skipped, $earlier->refusedLinks, $earlier->pages);
                $refs = array_merge($earlier->refs, $refs);
            }

            $unknown = $this->unknown($refs);
            $totals['listed'] = count($refs);
            $this->seen = $totals['listed'];
            $totals['unknown'] = count($unknown);
            $stopAt = null;       // index of the first message the run did not get to (budget, time, throttling, outage)
            $stuck = [];          // indexes of messages fetched but not settled: they hold the cursor back
            $streak = 0;          // different messages that failed transiently in a row
            $fetches = 0;

            foreach ($unknown as $i => $ref) {
                // Never outlive the lock: no new work once the wall-clock budget is spent.
                if (now()->getTimestamp() - $started >= $timeBudget) {
                    $stopAt = $i;
                    $timedOut = true;
                    break;
                }

                // Mail that can never become a comment is settled from what the listing shows, with no fetch and
                // without using the fetch budget. The processor still judges every message it does get.
                $reason = $prefilter->check($ref);
                if ($reason !== null) {
                    $this->settle($counts, $ref, ReplyOutcome::ignored($reason), $dryRun);

                    continue;
                }

                $key = $ref->key();

                // A message that failed transiently not long ago is left alone until its cool-down is over: no fetch, no use
                // of the fetch budget, so the messages behind it are reached in this very run. It holds the cursor back.
                if (! $dryRun && FetchFailures::coolingDown($key)) {
                    $stuck[] = $i;
                    $cooling++;

                    continue;
                }

                if ($fetches >= $budget) {
                    $stopAt = $i;
                    break;
                }

                // The attempt is recorded BEFORE the fetch, so a message that kills the process (memory exhaustion on
                // a huge body) still counts. One that has been tried this often is not tried again.
                if (! $dryRun && FetchFailures::begin($key) >= FetchFailures::THRESHOLD) {
                    $this->giveUp($counts, $ref);

                    continue;
                }

                $fetches++;

                try {
                    $envelope = $reader->fetchMessage($ref->graphId);
                } catch (GraphTransientException $e) {
                    $transient = $e;

                    // Asked to slow down: that says nothing about the message. Stop fetching for this run.
                    if ($e->status === 429) {
                        $this->undo($key, $dryRun);
                        $stopAt = $i;
                        break;
                    }

                    // Whether it counts is decided when the run ends, when it is known if anything else came back.
                    $failed[$i] = $dryRun ? 0 : FetchFailures::markFailed($key);

                    // Six different messages in a row and nothing else coming back: an outage, not poison. Stop (the work spent
                    // on a dead endpoint is bounded) and leave the cursor before them.
                    if (++$streak >= FetchFailures::STOP_AFTER) {
                        $stopAt = $i + 1 < count($unknown) ? $i + 1 : null;
                        break;
                    }

                    continue;
                } catch (GraphTooLargeException) {
                    // Refused before it was decoded; retrying cannot make it smaller.
                    $this->finish($counts, $ref, ReplyOutcome::error(ReplyReasons::TOO_LARGE), $dryRun);

                    continue;
                } catch (GraphMailConfigurationException $e) {
                    // A setting is wrong: that says nothing about the message.
                    $this->undo($key, $dryRun);

                    throw $e;
                } catch (GraphPermanentException $e) {
                    if (in_array($e->status, self::SYSTEMIC, true)) {
                        $this->undo($key, $dryRun);

                        throw $e;
                    }

                    $this->finish($counts, $ref, ReplyOutcome::error($e->status === 200 ? ReplyReasons::GRAPH_MALFORMED : 'graph_'.($e->status ?? 'unknown')), $dryRun);

                    continue;
                }

                $streak = 0;
                $succeeded++;
                $totals['fetched']++;

                if ($envelope === null) {
                    $this->finish($counts, $ref, ReplyOutcome::ignored(ReplyReasons::GONE), $dryRun);

                    continue;
                }

                try {
                    $outcome = $processor->process($envelope, $dryRun);
                } catch (Throwable $e) {
                    // The database failing says nothing about the message.
                    if (DatabaseFailure::isInfrastructure($e)) {
                        $this->undo($key, $dryRun);
                    }

                    throw $e;
                }

                $counts[$outcome->key()] = ($counts[$outcome->key()] ?? 0) + 1;
                unset($envelope);

                // Not decided yet (the sender could not be verified just now): it holds the cursor back until it is.
                if ($outcome->outcome === ReplyOutcome::DEFERRED) {
                    $stuck[] = $i;
                }

                if (! $dryRun) {
                    FetchFailures::clear($key);
                }
            }

            // The transient failures of this run: each one counts only if the run shows that the message is the problem. Every
            // one is taken out of $failed as it is decided, so the `finally` below only ever sees what is still undecided.
            $outage = $succeeded === 0 && count($failed) >= FetchFailures::OUTAGE_AFTER;
            $pendingFailure = $cooling > 0;
            $giveUps = [];

            foreach ($failed as $i => $failingFor) {
                unset($failed[$i]);
                $ref = $unknown[$i];

                if ($dryRun) {
                    $stuck[] = $i;
                    $pendingFailure = true;

                    continue;
                }

                $counted = $succeeded > 0
                    || $failingFor > FetchFailures::HARD_BOUND_SECONDS
                    || ($failingFor > FetchFailures::STALE_AFTER_SECONDS && ! $outage);

                if (! $counted) {
                    FetchFailures::forgive($ref->key());
                    $stuck[] = $i;
                    $pendingFailure = true;
                } elseif (FetchFailures::count($ref->key()) >= FetchFailures::THRESHOLD) {
                    $giveUps[] = $i;
                } else {
                    $stuck[] = $i;
                    $pendingFailure = true;
                }
            }

            // Only now, with every failure decided, is anything written to the ledger (a database failure there leaves no
            // undecided counter behind).
            foreach ($giveUps as $i) {
                $this->giveUp($counts, $unknown[$i], $transient);
            }

            if ($cooling > 0) {
                $transient ??= new GraphTransientException('Some messages could not be fetched and are waiting out a cool-down.');
            }

            if ($stopAt !== null && $transient !== null && $transient->status === 429) {
                $pendingFailure = true;
            }

            if (! $pendingFailure) {
                $transient = null;
            }

            if ($timedOut) {
                Log::info('Reply poll stopped by its time budget; the next run continues.', ['seconds' => $timeBudget]);
            }

            // The cursor moves past everything listed and known; if the run left messages undone (it stopped early, or
            // some could not be fetched), only up to the oldest of them. It never moves back, and a dry run never moves it.
            $hold = array_filter([$stopAt, ...$stuck], fn (?int $index) => $index !== null);
            $unprocessed = $hold === [] ? null : min($hold);
            $next = $unprocessed !== null ? $unknown[$unprocessed]->receivedAt : $lastListed;
            if (! $dryRun && $next !== null && $next > $cursor) {
                InboxCursor::put($next);
            }

            $truncated = $truncated || $unprocessed !== null;
        } catch (GraphMailConfigurationException $e) {
            $this->failure = $e::class;
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (GraphPermanentException $e) {
            // Missing Mail.Read, the Application Access Policy or rejected credentials: it will not fix itself.
            $this->failure = $e::class;
            Log::error('Reply poll failed: Graph refused the request.', ['status' => $e->status, 'code' => $e->graphCode]);
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (GraphTransientException $e) {
            $this->failure = $e::class;
            $this->logTransient($e);

            return self::FAILURE;
        } catch (Throwable $e) {
            if (! DatabaseFailure::isInfrastructure($e)) {
                throw $e;
            }

            // The message that was being handled is not in the ledger, so the next run handles it again.
            $this->failure = $e::class;
            Log::error('Reply poll aborted: the database failed.', ['exception' => $e::class]);
            $this->error('The database failed; the run was aborted and will be repeated.');

            return self::FAILURE;
        } finally {
            $this->abandon($failed, $unknown, $succeeded, $dryRun);
        }

        $totals['cooling'] = $cooling;
        $this->summarize($counts, $totals, $truncated, $dryRun);

        if ($transient !== null) {
            $this->failure = $transient::class;
            $this->logTransient($transient);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Settles a fetched or unreadable message for good and forgets its failures.
     *
     * @param  array<string, int>  $counts
     */
    private function finish(array &$counts, InboxRef $ref, ReplyOutcome $outcome, bool $dryRun): void
    {
        try {
            $this->settle($counts, $ref, $outcome, $dryRun);
        } catch (Throwable $e) {
            if (DatabaseFailure::isInfrastructure($e)) {
                $this->undo($ref->key(), $dryRun);
            }

            throw $e;
        }

        if (! $dryRun) {
            FetchFailures::clear($ref->key());
        }
    }

    /**
     * Records a message that could not be fetched often enough as a final error and goes on.
     *
     * @param  array<string, int>  $counts
     */
    private function giveUp(array &$counts, InboxRef $ref, ?GraphTransientException $last = null): void
    {
        Log::error('A message could not be fetched after repeated failures; it is recorded as an error and skipped.', [
            'attempts' => FetchFailures::THRESHOLD, 'status' => $last?->status, 'code' => $last?->graphCode,
        ]);

        $this->finish($counts, $ref, ReplyOutcome::error(ReplyReasons::GRAPH_UNFETCHABLE), false);
    }

    /**
     * The run is ending by an exception (a systemic Graph error, a failing database, anything unexpected): the transient failures
     * it saw earlier but did not decide yet were never put to the test of the end of the run. They count only with the same
     * evidence as ever (a fetch that succeeded in this run, or the hard bound); everything else is taken back, so that a run that
     * keeps dying elsewhere cannot give up legitimate messages. It must never raise: it runs while another exception is in flight.
     *
     * @param  array<int, int>  $failed  index => seconds the message had been failing
     * @param  list<InboxRef>  $unknown
     */
    private function abandon(array $failed, array $unknown, int $succeeded, bool $dryRun): void
    {
        if ($dryRun || $failed === []) {
            return;
        }

        try {
            foreach ($failed as $i => $failingFor) {
                if ($succeeded === 0 && $failingFor <= FetchFailures::HARD_BOUND_SECONDS && isset($unknown[$i])) {
                    FetchFailures::forgive($unknown[$i]->key());
                }
            }
        } catch (Throwable) {
            // Taking a counter back is a courtesy to the message; it never changes how the run ends.
        }
    }

    /**
     * The attempt that was recorded before the fetch says nothing about the message: take it back.
     */
    private function undo(string $key, bool $dryRun): void
    {
        if (! $dryRun) {
            FetchFailures::forgive($key);
        }
    }

    private function logTransient(GraphTransientException $e): void
    {
        Log::warning('Reply poll postponed: Graph is not available.', ['status' => $e->status, 'code' => $e->graphCode, 'retry_after' => $e->retryAfterSeconds]);
        $this->warn($e->getMessage());
    }

    /**
     * Seconds after which no new message is started: clamped to 30..240 so that the budget plus the slowest iteration (30 s)
     * and a margin of as much again always ends inside the 300 s lock.
     */
    private function timeBudget(): int
    {
        return max(self::MIN_TIME_BUDGET_SECONDS, min(self::MAX_TIME_BUDGET_SECONDS, (int) config('graph.inbound.time_budget_seconds', 200)));
    }

    /**
     * Where to list from, and whether there is history before it to look back over: the stored cursor, else the
     * newest row of the ledger, else one day ago.
     *
     * @return array{0: CarbonImmutable, 1: bool}
     */
    private function start(): array
    {
        $stored = InboxCursor::get();

        if ($stored !== null) {
            return [$stored, true];
        }

        $latest = InboundMessage::query()->max('received_at');

        if ($latest === null) {
            return [CarbonImmutable::instance(now())->subDay(), false];
        }

        return [CarbonImmutable::instance(Carbon::parse((string) $latest, (string) config('app.timezone')))->utc(), true];
    }

    /**
     * The references the ledger does not know, oldest first (the order Graph gave inside one timestamp is kept).
     *
     * Keys are handled as STRINGS everywhere: a PHP array turns a key like "0" or "12345" into an integer, and a
     * value bound as an integer is compared NUMERICALLY by MySQL/MariaDB (`'abc' = 0` is true there), which would make
     * `<0>` match nearly the whole ledger. So the keys travel in lists and in maps whose keys carry a prefix.
     *
     * @param  list<InboxRef>  $refs
     * @return list<InboxRef>
     */
    private function unknown(array $refs): array
    {
        $unique = [];
        $seen = [];
        foreach ($refs as $ref) {
            $key = $ref->key();

            if (! isset($seen['k:'.$key])) {
                $seen['k:'.$key] = true;
                $unique[] = [$key, $ref];
            }
        }

        $known = [];
        foreach (array_chunk(array_column($unique, 0), 500) as $keys) {
            foreach (InboundMessage::query()->whereIn('internet_message_id', array_map('strval', $keys))->pluck('internet_message_id') as $key) {
                $known['k:'.$key] = true;
            }
        }

        $unknown = [];
        foreach ($unique as [$key, $ref]) {
            if (! isset($known['k:'.$key])) {
                $unknown[] = $ref;
            }
        }

        usort($unknown, fn (InboxRef $a, InboxRef $b) => $a->receivedAt <=> $b->receivedAt);

        return $unknown;
    }

    /**
     * Records what happened to a message that never reached the processor (deleted meanwhile, unreadable, or settled from
     * the listing alone), and counts it.
     *
     * One message must never stop the run: a failure that is not the database's (a value the ledger cannot take, a bug)
     * is logged by class and the message is recorded as an `error` with that class as the reason; if even that cannot be
     * recorded the message is skipped. Only a failure of the database itself propagates, so the message is retried.
     *
     * @param  array<string, int>  $counts
     */
    private function settle(array &$counts, InboxRef $ref, ReplyOutcome $outcome, bool $dryRun): void
    {
        try {
            $this->record($ref, $outcome, $dryRun);
        } catch (Throwable $e) {
            if (DatabaseFailure::isInfrastructure($e)) {
                throw $e;
            }

            // Class only: the message of an exception can carry data from the mail or the database.
            Log::warning('A message could not be recorded; it is recorded as an error and skipped.', ['exception' => $e::class]);
            $outcome = ReplyOutcome::error(mb_substr(class_basename($e), 0, 64));

            try {
                $this->record($ref, $outcome, $dryRun);
            } catch (Throwable $inner) {
                if (DatabaseFailure::isInfrastructure($inner)) {
                    throw $inner;
                }

                Log::error('The error outcome of a message could not be recorded; the message is skipped.', ['exception' => $inner::class]);
            }
        }

        $counts[$outcome->key()] = ($counts[$outcome->key()] ?? 0) + 1;
    }

    private function record(InboxRef $ref, ReplyOutcome $outcome, bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }

        InboundMessage::remember(
            $ref->internetMessageId, $ref->receivedAt,
            $outcome->outcome === ReplyOutcome::ERROR ? InboundMessage::OUTCOME_ERROR : InboundMessage::OUTCOME_IGNORED,
            $outcome->reason, $ref->fromAddress, $ref->subject, $ref->graphId,
        );
    }

    /**
     * @param  array<string, int>  $totals
     */
    private function add(array &$totals, int $skipped, int $refused, int $pages): void
    {
        $totals['skipped'] += $skipped;
        $totals['refused_links'] += $refused;
        $totals['pages'] += $pages;
    }

    /**
     * @param  array<string, int>  $counts  by outcome key (`commented`, `ignored:no_token`...)
     * @param  array<string, int>  $totals
     */
    private function summarize(array $counts, array $totals, bool $truncated, bool $dryRun): void
    {
        ksort($counts);

        // Counts only: no subject, body or address ever reaches the log or the screen.
        Log::info($dryRun ? 'Reply poll dry run finished.' : 'Reply poll finished.', $totals + ['truncated' => $truncated] + $counts);

        $errors = array_filter($counts, fn (string $key) => str_starts_with($key, 'error:'), ARRAY_FILTER_USE_KEY);
        if ($errors !== [] && ! $dryRun) {
            // Final outcomes (they are not retried): make them visible where errors are watched.
            Log::error('Reply poll: some messages failed and were recorded as errors; they are not retried.', ['errors' => array_sum($errors)] + $errors);
        }

        $this->info(($dryRun ? 'Dry run: nothing was written. ' : '')."Messages fetched: {$totals['fetched']} of {$totals['unknown']} unknown ({$totals['listed']} listed).");

        foreach ($counts as $key => $count) {
            $this->line('  '.(str_contains($key, ':') ? preg_replace('/^([^:]+):(.*)$/', '$1 ($2)', $key) : $key).": {$count}");
        }

        if ($totals['skipped'] > 0) {
            $this->warn("  {$totals['skipped']} item(s) could not be read and were skipped.");
        }

        if (($totals['cooling'] ?? 0) > 0) {
            $this->warn("  {$totals['cooling']} message(s) failed to download recently and are waiting out a cool-down.");
        }

        if ($totals['refused_links'] > 0) {
            $this->warn("  {$totals['refused_links']} next link(s) pointed outside Graph and were refused.");
        }

        if ($truncated) {
            $this->warn('  More messages are waiting; the next run continues.');
        }
    }
}
