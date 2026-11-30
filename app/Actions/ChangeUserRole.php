<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Audit\AuditRecorder;
use App\Support\GestionIa\Owner;
use App\Support\Settings;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Changes the role of a user, from the users screen and `users:create-admin` (promotion). The role comes from the
 * caller as a UserRole, never from an identity claim, and is assigned by property.
 *
 * - SELF_ROLE: an actor cannot change their own role (another admin must do it). Not applied without an actor
 *   (the console).
 * - ADMIN_ACCESS: no change may leave zero Admin users who can sign in (an Admin with at least one valid identity).
 *   AdminAccess answers it with locking reads, before the write and again after it inside the transaction, so the
 *   exception rolls the change back. See AdminAccess for why plain reads would be wrong on MariaDB: with two admins
 *   demoting each other at once, a plain re-check would still show the first transaction's snapshot. When nobody
 *   could sign in before (first-time setup), or when the change cannot lower the count (a promotion), it never
 *   refuses.
 * - the same role is a no-op: nothing is written or recorded.
 * - a user who stops being an Admin while they own Gestión IA's «Mis pendientes» (Owner) also stops owning it: the
 *   setting is cleared through ChangeSetting in the same transaction (its own `setting_changed` entry). Promoting them
 *   again does not bring the mark back; `gestion-ia:owner` sets it again.
 *
 * Locks, in this order and nothing read before them: all companies by id (AdminAccess::tenants), the target user,
 * then the admin users and their identities inside AdminAccess::signableAdminExists, and last the owner setting row
 * when it is cleared. Documented in AdminAccess.
 * The whole unit is retried when the database reports a deadlock.
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
class ChangeUserRole
{
    public const USER_GONE = 'user_gone';

    public const SELF_ROLE = 'self_role';

    /** The change would leave no Admin able to sign in. */
    public const ADMIN_ACCESS = 'admin_access';

    /** Attempts of the unit when the database reports a deadlock (same as SetAppPriority). */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(private readonly AdminAccess $access, private readonly ChangeSetting $settings) {}

    /**
     * @param  User|null  $actor  who asks; null for the console
     *
     * @throws DomainException
     */
    public function handle(User $user, UserRole $role, ?User $actor = null): User
    {
        if ($actor !== null && $actor->getKey() === $user->getKey()) {
            throw new DomainException(self::SELF_ROLE);
        }

        return DB::transaction(fn () => $this->change($user, $role), self::DEADLOCK_ATTEMPTS);
    }

    private function change(User $user, UserRole $role): User
    {
        // First statement: serialises every access decision (see AdminAccess).
        $this->access->tenants();

        $locked = $this->access->first(User::query()->whereKey($user->getKey()));

        if (! $locked instanceof User) {
            throw new DomainException(self::USER_GONE);
        }

        // The raw column: a stored value that is not a UserRole is replaced, not a ValueError.
        $previous = $locked->getRawOriginal('role');

        if ($previous === $role->value) {
            return $locked;
        }

        $adminCouldSignIn = $this->access->signableAdminExists();

        $locked->role = $role;
        $locked->save();

        if ($adminCouldSignIn && ! $this->access->signableAdminExists()) {
            throw new DomainException(self::ADMIN_ACCESS);
        }

        AuditRecorder::record($locked, null, 'role_changed', ['role' => $previous], ['role' => $role->value]);

        if ($role !== UserRole::Admin && Owner::id() === (int) $locked->getKey()) {
            $this->settings->handle(Settings::GESTION_IA_OWNER, null);
        }

        return $locked;
    }
}
