<?php

namespace App\Mail\GestionIa;

use App\Enums\UserRole;
use App\Mail\Outbox\Outbox;
use App\Models\AppRequest;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who gets a Gestión IA notice. Every address is trimmed, lowercased and acceptable to the outbox; one person is one
 * address, so a person in several roles appears once.
 *
 * - Owner: every Tracker admin. No other address source.
 * - TI: the members of the app's role with key `ti-seguridad`.
 * - Area: the members of the roles that have checks in a delivery and are named in `deployments.audiences` (every role
 *   with checks when `audiences` is empty or null).
 * - Precedence for one delivery: owner > TI > area. An admin who is also a member gets only the owner e-mail.
 */
final class GiaAudience
{
    public const OWNER = 'owner';

    public const TI = 'ti';

    public const AREA = 'area';

    public const TI_ROLE_KEY = 'ti-seguridad';

    /** @return list<string> */
    public static function owners(): array
    {
        $emails = User::query()->where('role', UserRole::Admin->value)->orderBy('id')->pluck('email')->all();

        return self::clean($emails);
    }

    /**
     * The members of these roles, each address once with the roles it is in.
     *
     * @param  list<int>  $roleIds
     * @return array<string, list<int>> address => role ids, sorted by address
     */
    public static function membersOf(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $members = [];
        foreach (ProjectRoleMember::query()->whereIn('project_role_id', $roleIds)->get(['email', 'project_role_id']) as $member) {
            $email = mb_strtolower(trim((string) $member->email));
            if (! Outbox::isAcceptableRecipient($email)) {
                continue;
            }
            $members[$email][] = (int) $member->project_role_id;
        }

        ksort($members);

        return array_map(fn (array $ids) => array_values(array_unique($ids)), $members);
    }

    /**
     * A request's requester: the member's e-mail (requester_member_id) first, then the requester user's e-mail; only
     * acceptable addresses, each once.
     *
     * @return list<string>
     */
    public static function requesterAddresses(AppRequest $request): array
    {
        return self::clean([
            $request->requester_member_id === null ? null : ProjectRoleMember::query()->whereKey($request->requester_member_id)->value('email'),
            $request->requester_user_id === null ? null : User::query()->whereKey($request->requester_user_id)->value('email'),
        ]);
    }

    /**
     * The recipients of a new delivery and, for each, the roles whose checks they read. The owner reads every check, so
     * its role list is empty. A rolled-back delivery goes to the owner only; a good one without checks to nobody.
     *
     * @return array<string, array{audience: string, roles: list<int>}>
     */
    public static function delivery(Deployment $deployment): array
    {
        $checks = $deployment->checks()->get();

        if (! $deployment->isRolledBack() && $checks->isEmpty()) {
            return [];
        }

        $recipients = [];
        foreach (self::owners() as $email) {
            $recipients[$email] = ['audience' => self::OWNER, 'roles' => []];
        }

        if ($deployment->isRolledBack()) {
            return $recipients;
        }

        $counted = self::countedRoles($deployment, $checks);
        $tiId = ProjectRole::query()->where('app_id', $deployment->app_id)->where('key', self::TI_ROLE_KEY)->value('id');
        $readable = $tiId === null ? $counted : array_values(array_unique([...$counted, (int) $tiId]));

        foreach (self::membersOf($readable) as $email => $roles) {
            if (isset($recipients[$email])) {
                continue;
            }

            $isTi = $tiId !== null && in_array((int) $tiId, $roles, true);
            $recipients[$email] = ['audience' => $isTi ? self::TI : self::AREA, 'roles' => $roles];
        }

        return $recipients;
    }

    /**
     * The checks an area or TI reader sees: those of their roles. A check made for a request's requester is left out:
     * it names that person's request, and the requester hears about it through the request notice.
     *
     * @param  Collection<int, DeploymentCheck>  $checks
     * @param  list<int>  $roles
     * @return Collection<int, DeploymentCheck>
     */
    public static function checksFor(Collection $checks, array $roles): Collection
    {
        return $checks->filter(fn (DeploymentCheck $check) => $check->app_request_id === null
            && $check->project_role_id !== null
            && in_array((int) $check->project_role_id, $roles, true))->values();
    }

    /**
     * @param  Collection<int, DeploymentCheck>  $checks
     * @return list<int>
     */
    private static function countedRoles(Deployment $deployment, Collection $checks): array
    {
        $audiences = is_array($deployment->audiences) ? $deployment->audiences : [];
        $ids = [];

        foreach ($checks as $check) {
            if ($check->app_request_id !== null || $check->project_role_id === null) {
                continue;
            }
            if ($audiences === [] || in_array($check->role_key, $audiences, true)) {
                $ids[] = (int) $check->project_role_id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<int, mixed>  $emails
     * @return list<string>
     */
    private static function clean(array $emails): array
    {
        $clean = [];
        foreach ($emails as $email) {
            $email = mb_strtolower(trim((string) $email));
            if (Outbox::isAcceptableRecipient($email)) {
                $clean[$email] = true;
            }
        }

        return array_keys($clean);
    }
}
