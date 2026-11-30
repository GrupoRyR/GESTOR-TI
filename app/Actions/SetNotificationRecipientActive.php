<?php

namespace App\Actions;

use App\Models\NotificationRecipient;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Switches a recipient on or off by naming the state wanted (not "toggle"), so a double click or two admins at once
 * cannot flip it back. The row is locked inside a transaction; setting the state it already has writes nothing.
 * Messages already queued in the outbox keep their own copy of the address and are not touched.
 *
 * Lock order of the administration actions: identity requests, then all companies by id, then users and identities (see AdminAccess);
 * this action locks one recipient row and nothing else.
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
final class SetNotificationRecipientActive
{
    /** Another admin already removed it. */
    public const RECIPIENT_GONE = 'recipient_gone';

    /**
     * @throws DomainException
     */
    public function handle(int|string $recipientId, bool $active): NotificationRecipient
    {
        return DB::transaction(function () use ($recipientId, $active): NotificationRecipient {
            $recipient = NotificationRecipient::query()->lockForUpdate()->find($recipientId);

            if ($recipient === null) {
                throw new DomainException(self::RECIPIENT_GONE);
            }

            if ($recipient->active === $active) {
                return $recipient;
            }

            $recipient->active = $active;
            $recipient->save();

            AuditRecorder::record(
                $recipient,
                null,
                $active ? 'recipient_activated' : 'recipient_deactivated',
                ['active' => ! $active],
                ['active' => $active],
            );

            return $recipient;
        });
    }
}
