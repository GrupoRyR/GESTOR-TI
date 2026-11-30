<?php

namespace App\Actions;

use App\Models\Identity;
use App\Models\User;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Removes the link between a Microsoft identity and a user. The person can sign in again later; the
 * identity comes back as a pending request.
 *
 * Two guards keep every admin from being locked out. An identity is "valid" when its company still
 * has the same tenant on the allow-list (AdminAccess::isValid), which is what the sign-in checks.
 *
 * - SESSION_IDENTITY: the actor's own session identity is kept when it is the only valid one they have.
 * - LAST_ADMIN_IDENTITY: the last valid identity of an Admin user is kept.
 *
 * Removing an identity that is already invalid never reduces anyone's access, so it is always allowed.
 * Refusals are DomainExceptions whose message is one of the constants below.
 *
 * Locks (see AdminAccess for the order and for why every read that decides a guard is a locking read): the owner
 * is found with one read BEFORE the transaction, only to know whose identities to lock; inside it the first
 * statement locks all companies by id (AdminAccess::tenants), then all of the owner's identities in ONE query ordered
 * by id (the target is found among them, never locked on its own), then the owner's user row. Validity, the other
 * valid identities and the owner's role are all evaluated from rows read under those locks. The whole unit is
 * retried when the database reports a deadlock.
 */
class UnlinkIdentity
{
    public const IDENTITY_GONE = 'identity_gone';

    public const SESSION_IDENTITY = 'session_identity';

    public const LAST_ADMIN_IDENTITY = 'last_admin_identity';

    /** Attempts of the unit when the database reports a deadlock (same as SetAppPriority). */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(private readonly AdminAccess $access) {}

    /**
     * @param  int|null  $sessionIdentityId  the identity the actor signed in with (session `identity_id`)
     *
     * @throws DomainException
     */
    public function handle(User $actor, int|string $identityId, ?int $sessionIdentityId = null): Identity
    {
        // Outside the transaction on purpose: it pins no snapshot, and nothing decided here is trusted.
        $ownerId = Identity::query()->whereKey($identityId)->value('user_id');

        if ($ownerId === null) {
            throw new DomainException(self::IDENTITY_GONE);
        }

        return DB::transaction(function () use ($actor, $identityId, $ownerId, $sessionIdentityId): Identity {
            $tenants = $this->access->tenants();

            $owned = $this->access->get(Identity::query()->where('user_id', $ownerId)->orderBy('id'));
            $identity = $owned->first(fn (Identity $each) => (string) $each->id === (string) $identityId);

            if (! $identity instanceof Identity) {
                throw new DomainException(self::IDENTITY_GONE);
            }

            if ($this->access->isValid($identity, $tenants)) {
                $keepsAnother = $owned->contains(fn (Identity $each) => $each->id !== $identity->id && $this->access->isValid($each, $tenants));
                $this->guard($actor, $identity, $sessionIdentityId, $keepsAnother, (int) $ownerId);
            }

            AuditRecorder::record($identity, null, 'unlinked', [
                'user_id' => $identity->user_id,
                'company_id' => $identity->company_id,
                'tenant_id' => $identity->tenant_id,
                'object_id' => $identity->object_id,
                'email' => $identity->email,
            ], []);

            $identity->delete();

            return $identity;
        }, self::DEADLOCK_ATTEMPTS);
    }

    private function guard(User $actor, Identity $identity, ?int $sessionIdentityId, bool $keepsAnother, int $ownerId): void
    {
        if ($sessionIdentityId !== null && $identity->id === $sessionIdentityId
            && $identity->user_id === $actor->id && ! $keepsAnother) {
            throw new DomainException(self::SESSION_IDENTITY);
        }

        if ($keepsAnother) {
            return;
        }

        $owner = $this->access->first(User::query()->whereKey($ownerId));

        if ($owner instanceof User && $owner->isAdmin()) {
            throw new DomainException(self::LAST_ADMIN_IDENTITY);
        }
    }
}
