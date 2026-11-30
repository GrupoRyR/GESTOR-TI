<?php

namespace App\Actions;

use App\Mail\Outbox\Outbox;
use App\Models\Identity;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds an address to the recipients of one kind of e-mail. The rules in one place:
 *
 * - the kind is one of the two NotificationRecipient constants;
 * - the address is trimmed, lower-cased and acceptable to the outbox (a valid address, at most its length limit),
 *   so a stored address can always be queued;
 * - one address once per kind (case-insensitively; the table also has a unique index on (email, kind));
 * - the optional user must exist.
 *
 * Linking a user is a privilege: SenderResolver treats an active linked recipient as proof of who sent an e-mail
 * reply, so whoever controls that mailbox can comment as that user. Therefore:
 *
 * - LINK_UNCONFIRMED: the address must be the user's own (users.email or one of their identity e-mails,
 *   case-insensitively) unless the admin ticked the explicit confirmation;
 * - ADDRESS_LINKED_TO_OTHER: an address already linked to a DIFFERENT user (in any kind) is refused even when
 *   confirmed, because two users behind one address make the sender ambiguous and the reply is dropped;
 * - the audit entry records how the link was allowed: `link_check` is `address_matches`, `confirmed` or null
 *   (not linked).
 *
 * Messages already in the outbox keep their own copy of the address: adding, switching off or removing a recipient
 * changes only the messages queued afterwards. Recorded in the audit log (no app) in the same transaction.
 *
 * This action takes no access-decision locks (it never changes who can sign in): it checks the user and inserts.
 * Two admins linking the same new address to different users at the same instant could both pass the
 * ADDRESS_LINKED_TO_OTHER check; the sender would then be refused as ambiguous, which fails closed.
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
final class AddNotificationRecipient
{
    public const INVALID_KIND = 'invalid_kind';

    public const INVALID_EMAIL = 'invalid_email';

    public const DUPLICATE = 'duplicate';

    public const USER_GONE = 'user_gone';

    public const LINK_UNCONFIRMED = 'link_unconfirmed';

    public const ADDRESS_LINKED_TO_OTHER = 'address_linked_to_other';

    /** @var list<string> */
    public const KINDS = [NotificationRecipient::KIND_NEW_APP, NotificationRecipient::KIND_DAILY_DIGEST];

    /**
     * @param  bool  $confirmed  the admin ticked "anyone with access to this mailbox can comment as this user"
     *
     * @throws DomainException
     */
    public function handle(string $kind, string $email, ?int $userId = null, bool $confirmed = false): NotificationRecipient
    {
        $email = Str::lower(trim($email));

        if (! in_array($kind, self::KINDS, true)) {
            throw new DomainException(self::INVALID_KIND);
        }

        if (! Outbox::isAcceptableRecipient($email)) {
            throw new DomainException(self::INVALID_EMAIL);
        }

        try {
            return DB::transaction(function () use ($kind, $email, $userId, $confirmed): NotificationRecipient {
                $user = $userId === null ? null : User::query()->find($userId);

                if ($userId !== null && $user === null) {
                    throw new DomainException(self::USER_GONE);
                }

                if (NotificationRecipient::query()->where('kind', $kind)->whereRaw('lower(email) = ?', [$email])->exists()) {
                    throw new DomainException(self::DUPLICATE);
                }

                $linkCheck = $user === null ? null : $this->checkLink($user, $email, $confirmed);

                $recipient = new NotificationRecipient;
                $recipient->kind = $kind;
                $recipient->email = $email;
                $recipient->user_id = $userId;
                $recipient->active = true;
                $recipient->save();

                AuditRecorder::record($recipient, null, 'recipient_added', [], self::snapshot($recipient) + ['link_check' => $linkCheck]);

                return $recipient;
            });
        } catch (UniqueConstraintViolationException) {
            throw new DomainException(self::DUPLICATE);
        }
    }

    /**
     * @return 'address_matches'|'confirmed'
     *
     * @throws DomainException
     */
    private function checkLink(User $user, string $email, bool $confirmed): string
    {
        $linkedElsewhere = NotificationRecipient::query()
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $user->id)
            ->whereRaw('lower(email) = ?', [$email])
            ->exists();

        if ($linkedElsewhere) {
            throw new DomainException(self::ADDRESS_LINKED_TO_OTHER);
        }

        $ownAddress = Str::lower($user->email) === $email
            || Identity::query()->where('user_id', $user->id)->whereRaw('lower(email) = ?', [$email])->exists();

        if ($ownAddress) {
            return 'address_matches';
        }

        if (! $confirmed) {
            throw new DomainException(self::LINK_UNCONFIRMED);
        }

        return 'confirmed';
    }

    /**
     * What the audit log keeps of a recipient.
     *
     * @return array{kind: string, email: string, user_id: ?int, active: bool}
     */
    public static function snapshot(NotificationRecipient $recipient): array
    {
        return [
            'kind' => $recipient->kind,
            'email' => $recipient->email,
            'user_id' => $recipient->user_id,
            'active' => (bool) $recipient->active,
        ];
    }
}
