<?php

namespace App\Actions;

use App\Jobs\SendOutboundEmail;
use App\Models\OutboundEmail;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Puts one FAILED outbox row back in the queue: status pending, attempts 0, due now, no error, and the sender job is
 * dispatched (after the commit: the job holds `afterCommit`). The content of the message is never read or changed,
 * and the row is read WITHOUT its body or headers.
 *
 * - the row is read with a locking read inside the transaction (AdminAccess::first), so two admins cannot retry it
 *   twice and a row the sender has claimed since is not touched;
 * - NOT_FAILED: only a failed row is retried (a pending, sending or sent one is left alone);
 * - ROW_GONE: it no longer exists;
 * - the audit entry (`outbox_retried`, no app) holds the row id (the audited record), the kind and how many attempts the
 *   row had used. Retrying can duplicate: a row can fail after Graph accepted the message but the answer was lost, so the
 *   screen tells the admin to check first whether the person already received it.
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
class RetryOutboundEmail
{
    public const ROW_GONE = 'row_gone';

    public const NOT_FAILED = 'not_failed';

    public function __construct(private readonly AdminAccess $access) {}

    /**
     * @throws DomainException
     */
    public function handle(int|string $rowId): OutboundEmail
    {
        return DB::transaction(function () use ($rowId): OutboundEmail {
            $row = $this->access->first(OutboundEmail::query()->whereKey($rowId), ['id', 'kind', 'status', 'attempts', 'available_at', 'last_error']);

            if (! $row instanceof OutboundEmail) {
                throw new DomainException(self::ROW_GONE);
            }

            if ($row->status !== OutboundEmail::STATUS_FAILED) {
                throw new DomainException(self::NOT_FAILED);
            }

            $previousAttempts = (int) $row->attempts;

            $row->status = OutboundEmail::STATUS_PENDING;
            $row->attempts = 0;
            $row->available_at = now();
            $row->last_error = null;
            $row->save();

            AuditRecorder::record($row, null, 'outbox_retried', [], ['kind' => $row->kind, 'previous_attempts' => $previousAttempts]);

            // Held until the transaction commits (afterCommit), so the job never runs against the old state.
            SendOutboundEmail::dispatch($row->id);

            return $row;
        });
    }
}
