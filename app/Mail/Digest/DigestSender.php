<?php

namespace App\Mail\Digest;

use App\Mail\Outbox\Outbox;
use App\Models\DigestRun;
use App\Models\OutboundEmail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes one digest: the outbox rows and the digest_runs row (the watermark) in ONE transaction.
 *
 * The sender jobs are queued by Laravel after that transaction commits. If queueing them fails the
 * digest IS kept (committed), which is why that case surfaces as DigestCommittedException: the rows
 * are in the outbox and mail:flush-outbox delivers them.
 *
 * Two runs that resolved overlapping windows cannot both win: digest_runs.from_audit_id is unique, so
 * the second insert fails and takes its own outbox rows with it. When the same window was already
 * covered (same dedupe key) nothing is written either. Both cases return null and the next run
 * starts after whichever digest committed.
 */
final class DigestSender
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @param  list<string>  $recipients  valid addresses
     * @return int|null how many e-mails were queued, or null when this window was already taken by another digest
     *
     * @throws DigestCommittedException when the digest was committed but queueing its jobs failed
     * @throws Throwable anything else: nothing was kept
     */
    public function send(DigestWindow $window, array $recipients): ?int
    {
        $committed = false;

        try {
            return DB::transaction(function () use ($window, $recipients, &$committed): ?int {
                // Registered first, so it runs before the callbacks that queue the jobs.
                DB::afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                $email = DigestEmail::build($window, now());
                $rows = $this->outbox->enqueueForRecipients(
                    OutboundEmail::KIND_DAILY_DIGEST,
                    'digest:'.$window->upper,
                    $recipients,
                    $email->subject,
                    $email->html,
                    $email->headers,
                );

                if ($rows === []) {
                    // Every message of this window already exists: another run got here first.
                    return null;
                }

                DigestRun::query()->create([
                    'from_audit_id' => $window->first,
                    'to_audit_id' => $window->upper,
                    'entries_count' => $window->entries->count(),
                    'recipients_count' => count($rows),
                ]);

                return count($rows);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Another run already started a digest at this id: it won, this one is rolled back.
            if (! $committed) {
                return null;
            }

            throw new DigestCommittedException('Digest committed, but queueing its jobs failed.');
        } catch (Throwable $e) {
            throw $committed ? new DigestCommittedException($e->getMessage(), 0, $e) : $e;
        }
    }
}
