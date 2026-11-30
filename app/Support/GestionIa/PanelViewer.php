<?php

namespace App\Support\GestionIa;

use App\Auth\Microsoft\MicrosoftClaims;
use App\Models\Company;
use App\Models\Identity;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Who is looking at the verification panel of an app (G2), and what they may reach there.
 *
 * Two ways in, nothing else:
 * - A signed-in Tracker user with a valid identity (the same test as EnsureIdentityIsValid). Their e-mail is the one of
 *   the identity they signed in with, which the Microsoft callback refreshes from the verified claims.
 * - A MEMBER-ONLY session: a person listed in `project_role_members` who has no Tracker account (or no approved identity
 *   request yet). The Microsoft callback stores {@see self::SESSION_KEY} instead of calling Auth::login(), so the `auth`
 *   middleware of every other screen still sees a guest and sends them to the sign-in page. It holds the verified e-mail,
 *   the name and the tenant; it counts only while that tenant is still on the allow-list and for at most
 *   {@see self::MEMBER_SESSION_HOURS} hours.
 *
 * Membership is read on every request, never cached in the session: removing a person from a role takes effect at once.
 * A member row is bound to the first Microsoft account (tenant id + object id) that uses it, all rows of that e-mail at
 * once (see memberships()). Until then whoever first signs in with that e-mail claim wins: docs/gestion-ia-api.md.
 * E-mails are compared lower-cased (members are stored lower-cased, claims are lower-cased by MicrosoftOidcClient).
 */
final class PanelViewer
{
    public const SESSION_KEY = 'gestion_ia.member';

    /** The role key whose people also read the technical report of a delivery (B2). */
    public const SECURITY_ROLE = 'ti-seguridad';

    /** The longest a member-only session counts, whatever the session lifetime is. */
    public const MEMBER_SESSION_HOURS = 12;

    /** @var array<int, Collection<int, ProjectRoleMember>> memberships by app id, for this request only */
    private array $memberships = [];

    private function __construct(
        public readonly ?User $user,
        public readonly string $email,
        public readonly string $name,
        /** The company brand of the page (`segurex`, `derivados`), from the account or the member's tenant. */
        public readonly ?string $brand,
        /** The Microsoft account (tenant id + object id) a member row is bound to on first use. */
        public readonly string $tenantId,
        public readonly string $objectId,
    ) {}

    /**
     * Who is looking. A signed-in user whose identity is no longer valid is nobody here: the panel never falls back to an
     * older member-only key in the same session (security review L2).
     */
    public static function fromRequest(Request $request): ?self
    {
        if (Auth::guard('web')->user() instanceof User) {
            return self::signedInUser($request);
        }

        return self::memberSession($request);
    }

    /**
     * Puts a member-only session in place of whatever the browser had: any Tracker login in it ends, and the session gets
     * a new id (no fixation).
     */
    public static function startMemberSession(Request $request, MicrosoftClaims $claims): void
    {
        Auth::guard('web')->logout();
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, [
            'email' => ProjectRoleMember::normalizeEmail($claims->email),
            'name' => mb_substr($claims->name, 0, ProjectRoleMember::MAX_NAME),
            'tenant_id' => $claims->tenantId,
            'object_id' => $claims->objectId,
            'started_at' => now()->getTimestamp(),
        ]);
    }

    /** Ends a member-only session (the panel's «Salir»). */
    public static function endMemberSession(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);

        if (! Auth::guard('web')->check()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    /** Whether these claims may be a member somewhere: the e-mail is listed in a row that is free or bound to this account. */
    public static function isListed(MicrosoftClaims $claims): bool
    {
        return self::rowsFor(ProjectRoleMember::normalizeEmail($claims->email), $claims->tenantId, $claims->objectId)->exists();
    }

    public function isAdmin(): bool
    {
        return $this->user?->isAdmin() ?? false;
    }

    public function isMemberOnly(): bool
    {
        return $this->user === null;
    }

    /**
     * The person's member rows in the roles of this app (with their role). A row is matched by the e-mail of the Microsoft
     * account, then bound to that account (tenant id + object id) the first time it is used: a later account that claims
     * the same e-mail is not that member (security review M1). Rows bound here are written at once, without an audit
     * entry (the binding changes no permission an admin gave).
     *
     * @return Collection<int, ProjectRoleMember>
     */
    public function memberships(TrackedApp $app): Collection
    {
        if (isset($this->memberships[(int) $app->getKey()])) {
            return $this->memberships[(int) $app->getKey()];
        }

        // Every free row of this e-mail, in every app, is bound to this account in one statement (review round 2, N1).
        // Then only rows bound to THIS account are read: an account that lost a simultaneous first use gets none (N2).
        ProjectRoleMember::query()
            ->where('email', $this->email)
            ->whereNull('object_id')
            ->update(['tenant_id' => $this->tenantId, 'object_id' => $this->objectId]);

        return $this->memberships[(int) $app->getKey()] = ProjectRoleMember::query()
            ->with('role:id,app_id,key,name,is_approver')
            ->where('email', $this->email)
            ->where('tenant_id', $this->tenantId)
            ->where('object_id', $this->objectId)
            ->whereHas('role', fn ($query) => $query->where('app_id', $app->getKey()))
            ->orderBy('id')
            ->get();
    }

    /** @return list<int> */
    public function roleIds(TrackedApp $app): array
    {
        return $this->memberships($app)->pluck('project_role_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function isInRole(TrackedApp $app, string $key): bool
    {
        return $this->memberships($app)->contains(fn (ProjectRoleMember $member) => $member->role?->key === $key);
    }

    /** The person's row in the app's approver role (G3), or null when they are not the area approver of this app. */
    public function approverMembership(TrackedApp $app): ?ProjectRoleMember
    {
        return $this->memberships($app)->first(fn (ProjectRoleMember $member) => (bool) $member->role?->is_approver);
    }

    public function isApprover(TrackedApp $app): bool
    {
        return $this->approverMembership($app) !== null;
    }

    public function canOpen(TrackedApp $app): bool
    {
        return $this->isAdmin() || $this->memberships($app)->isNotEmpty();
    }

    /** The name the screens and the audit use: the member's name in this app when there is one. */
    public function displayName(TrackedApp $app): string
    {
        $member = $this->memberships($app)->first();

        return $member?->name ?? ($this->user?->name ?? $this->name);
    }

    /** The audit label of a verification made in a member-only session (it has no user): «<name> (Gestión IA)». */
    public function auditLabel(TrackedApp $app): ?string
    {
        return $this->user === null ? $this->displayName($app).' (Gestión IA)' : null;
    }

    /** @return Builder<ProjectRoleMember> rows of this e-mail that are free or bound to this account */
    private static function rowsFor(string $email, string $tenantId, string $objectId): Builder
    {
        return ProjectRoleMember::query()
            ->where('email', $email)
            ->where(fn ($query) => $query->whereNull('object_id')
                ->orWhere(fn ($bound) => $bound->where('tenant_id', $tenantId)->where('object_id', $objectId)));
    }

    private static function signedInUser(Request $request): ?self
    {
        $user = Auth::guard('web')->user();
        $identityId = $request->hasSession() ? $request->session()->get('identity_id') : null;

        if (! $user instanceof User || ! ctype_digit((string) $identityId)) {
            return null;
        }

        $identity = Identity::query()
            ->valid()
            ->where('identities.id', $identityId)
            ->where('identities.user_id', $user->getKey())
            ->first();

        if ($identity === null) {
            return null;
        }

        return new self(
            $user,
            ProjectRoleMember::normalizeEmail((string) $identity->email),
            (string) $user->name,
            $user->company?->slug,
            (string) $identity->tenant_id,
            (string) $identity->object_id,
        );
    }

    private static function memberSession(Request $request): ?self
    {
        $stored = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;

        if (! is_array($stored)
            || ! is_string($stored['email'] ?? null) || $stored['email'] === ''
            || ! is_string($stored['tenant_id'] ?? null) || $stored['tenant_id'] === ''
            || ! is_string($stored['object_id'] ?? null) || $stored['object_id'] === ''
            || ! is_int($stored['started_at'] ?? null)) {
            return null;
        }

        if (now()->getTimestamp() - $stored['started_at'] > self::MEMBER_SESSION_HOURS * 3600) {
            return null;
        }

        $company = Company::query()->whereNotNull('tenant_id')->where('tenant_id', $stored['tenant_id'])->first();

        if ($company === null) {
            return null;
        }

        return new self(
            null,
            ProjectRoleMember::normalizeEmail($stored['email']),
            (string) ($stored['name'] ?? ''),
            $company->slug,
            $stored['tenant_id'],
            $stored['object_id'],
        );
    }
}
