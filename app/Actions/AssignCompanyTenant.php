<?php

namespace App\Actions;

use App\Models\Company;
use App\Models\Identity;
use App\Support\Audit\AuditRecorder;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sets (or clears) the Microsoft Entra tenant a company allows to sign in. The one place that holds the
 * tenant rules, used by `companies:set-tenant` and by the admin screen:
 *
 * - the value is trimmed, lower-cased and must be a GUID; blank or null clears it;
 * - one tenant belongs to one company (checked here against the companies read under lock, and by the unique index
 *   on companies.tenant_id);
 * - SESSION_COMPANY: a change that would make the actor's own session identity invalid is refused;
 * - ADMIN_ACCESS: a change after which no Admin identity could sign in any more is refused and rolled back, when
 *   at least one could before. This is what stops two admins in different companies from each cutting the other's
 *   tenant at the same time. AdminAccess locks all companies first, so the second change waits for the first, and it
 *   re-reads with locking reads (a plain re-check would still show its old snapshot on MariaDB; see AdminAccess);
 * - a change is recorded in the audit log; an unchanged value writes nothing.
 *
 * Clearing or replacing a tenant ends the sessions of that company's identities on their next request
 * (EnsureIdentityIsValid) and nobody from the old tenant can sign in afterwards.
 *
 * Locks, in this order and nothing read before them: all companies by id (AdminAccess::tenants), the target company,
 * the actor's session identity, then the admin users and their identities inside AdminAccess::signableAdminExists.
 * Every one of those reads is a locking read. The whole unit is retried when the database reports a deadlock.
 *
 * Refusals are DomainExceptions whose message is one of the constants below.
 */
class AssignCompanyTenant
{
    public const GUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public const INVALID_TENANT = 'invalid_tenant';

    public const TENANT_TAKEN = 'tenant_taken';

    public const SESSION_COMPANY = 'session_company';

    /** The change would leave no Admin identity able to sign in. */
    public const ADMIN_ACCESS = 'admin_access';

    public const COMPANY_GONE = 'company_gone';

    /** Attempts of the unit when the database reports a deadlock (same as SetAppPriority). */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(private readonly AdminAccess $access) {}

    /**
     * @param  int|null  $sessionIdentityId  the identity the actor signed in with, when there is one
     *
     * @throws DomainException
     */
    public function handle(Company $company, ?string $tenantId, ?int $sessionIdentityId = null): Company
    {
        $tenantId = $tenantId === null ? '' : Str::lower(trim($tenantId));
        $tenantId = $tenantId === '' ? null : $tenantId;

        if ($tenantId !== null && preg_match(self::GUID, $tenantId) !== 1) {
            throw new DomainException(self::INVALID_TENANT);
        }

        try {
            return DB::transaction(fn () => $this->assign($company, $tenantId, $sessionIdentityId), self::DEADLOCK_ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException(self::TENANT_TAKEN);
        }
    }

    /**
     * The other company that holds this tenant, to name it in a message. A plain read for the console to word an
     * error after the action refused; the action itself decides from rows read under lock.
     */
    public static function holder(string $tenantId, Company $except): ?Company
    {
        return Company::query()->where('tenant_id', Str::lower(trim($tenantId)))->where('id', '!=', $except->id)->first();
    }

    private function assign(Company $company, ?string $tenantId, ?int $sessionIdentityId): Company
    {
        // First statement: locks every company and serialises every access decision (see AdminAccess).
        $tenants = $this->access->tenants();

        $locked = $this->access->first(Company::query()->whereKey($company->getKey()));

        if (! $locked instanceof Company) {
            throw new DomainException(self::COMPANY_GONE);
        }

        // From the tenants just read under lock: no second query.
        if ($tenantId !== null && array_diff(array_keys($tenants, $tenantId, true), [$locked->id]) !== []) {
            throw new DomainException(self::TENANT_TAKEN);
        }

        $previous = $locked->tenant_id;

        if ($previous === $tenantId) {
            return $locked;
        }

        // The actor's own session identity would stop matching its company's tenant: they would be signed out
        // on the next request, and if they are the only admin nobody could undo it from the screen.
        if ($sessionIdentityId !== null) {
            $session = $this->access->first(Identity::query()->whereKey($sessionIdentityId));

            if ($session instanceof Identity && (int) $session->company_id === (int) $locked->id && $session->tenant_id !== ($tenantId ?? '')) {
                throw new DomainException(self::SESSION_COMPANY);
            }
        }

        $adminCouldSignIn = $this->access->signableAdminExists();

        $locked->tenant_id = $tenantId;
        $locked->save();

        // Checked after the write, inside the transaction: the exception rolls the change back. Not applied when
        // nobody could sign in before (first-time setup, before any admin exists).
        if ($adminCouldSignIn && ! $this->access->signableAdminExists()) {
            throw new DomainException(self::ADMIN_ACCESS);
        }

        AuditRecorder::record($locked, null, 'tenant_changed', ['tenant_id' => $previous], ['tenant_id' => $tenantId]);

        return $locked;
    }
}
