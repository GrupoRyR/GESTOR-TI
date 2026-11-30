<?php

namespace App\Actions;

use App\Models\NotificationRecipient;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Removes a recipient. What was removed is kept in the audit log. Messages already queued in the outbox keep their
 * own copy of the address and are still sent.
 *
 * Lock order of the administration actions: identity requests, then all companies by id, then users and identities (see AdminAccess);
 * this action locks one recipient row and nothing else.
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
final class RemoveNotificationRecipient
{
    /** Another admin already removed it. */
    public const RECIPIENT_GONE = 'recipient_gone';

    /**
     * @throws DomainException
     */
    public function handle(int|string $recipientId): NotificationRecipient
    {
        return DB::transaction(function () use ($recipientId): NotificationRecipient {
            $recipient = NotificationRecipient::query()->lockForUpdate()->find($recipientId);

            if ($recipient === null) {
                throw new DomainException(self::RECIPIENT_GONE);
            }

            AuditRecorder::record($recipient, null, 'recipient_removed', AddNotificationRecipient::snapshot($recipient), []);

            $recipient->delete();

            return $recipient;
        });
    }
}
