<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Identity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * The one place that decides "can any Admin still sign in", used by ChangeUserRole, AssignCompanyTenant and
 * UnlinkIdentity.
 *
 * Why every read here is a LOCKING read (`SELECT ... FOR UPDATE`). MariaDB's default isolation level is REPEATABLE
 * READ: a plain SELECT reads the snapshot taken by the transaction's FIRST plain read, however long ago, while a
 * locking read (and UPDATE, DELETE) always reads the latest committed data. Two admins demoting each other at the
 * same time would each snapshot "A and B are admins", the second would get the locks after the first committed and
 * write, and its own plain re-check would still see the old snapshot: both commit and no Admin is left. So:
 *
 * - the first statement of every access decision is tenants(): it locks ALL companies in id order (a handful of
 *   rows). Two decisions therefore never run at the same time: the second waits there, and everything it reads
 *   afterwards is current;
 * - no plain SELECT on companies, users or identities may run before that statement in the transaction, and none
 *   after it where the answer decides a guard: reads go through get() / first(), which add the lock;
 * - signableAdminExists() reads the admin users and their identities with locking reads too, never through a
 *   subquery or `exists()` (a subselect inside a locking read is still a consistent read) and evaluates validity
 *   in PHP against the tenants it just read under lock. It is called before the write and again after it, inside
 *   the same transaction; a locking read sees the transaction's own write.
 *
 * Lock order of the administration actions: identity request rows, then ALL companies by id, then users and
 * identities (the statement order inside a decision is companies, the target user, the admin users, identities),
 * then the row written. Sign-in (IdentityResolver) takes none of these locks; a deadlock with it is rare and the
 * actions that lock retry on one.
 *
 * Tests cannot show snapshots on SQLite (it has no row locks and its grammar omits `for update`), so they spy on
 * get(): see AdminAccessLockingTest.
 */
class AdminAccess
{
    /**
     * Locks every company in id order and returns their tenants: company id => tenant id or null. The first
     * statement of every access decision.
     *
     * @return array<int, string|null>
     */
    public function tenants(): array
    {
        return $this->get(Company::query()->orderBy('id'), ['id', 'tenant_id'])
            ->mapWithKeys(fn (Company $company) => [$company->id => $company->tenant_id])
            ->all();
    }

    /**
     * The single place a read becomes a locking read. Rows come back from the latest committed data.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  list<string>  $columns
     * @return Collection<int, Model>
     */
    public function get(Builder $query, array $columns = ['*']): Collection
    {
        return $query->lockForUpdate()->get($columns);
    }

    /**
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  list<string>  $columns
     */
    public function first(Builder $query, array $columns = ['*']): ?Model
    {
        return $this->get($query->limit(1), $columns)->first();
    }

    /**
     * A company's tenant is on the allow-list and is the identity's own tenant: the test EnsureIdentityIsValid
     * applies to a live session.
     *
     * @param  array<int, string|null>  $tenants  from tenants()
     */
    public function isValid(Identity $identity, array $tenants): bool
    {
        $tenant = $tenants[$identity->company_id] ?? null;

        return $tenant !== null && $tenant === $identity->tenant_id;
    }

    /**
     * Does at least one Admin user have an identity that can sign in right now? Reads, with locks, the companies,
     * the Admin users and their identities as they are at this moment, including this transaction's own writes.
     */
    public function signableAdminExists(): bool
    {
        $tenants = $this->tenants();

        $adminIds = $this->get(User::query()->where('role', UserRole::Admin->value)->orderBy('id'), ['id'])->modelKeys();

        if ($adminIds === []) {
            return false;
        }

        $identities = $this->get(Identity::query()->whereIn('user_id', $adminIds)->orderBy('id'), ['id', 'company_id', 'tenant_id']);

        return $identities->contains(fn (Identity $identity) => $this->isValid($identity, $tenants));
    }
}
