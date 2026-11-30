<?php

namespace App\Mail\Reply;

use App\Mail\Support\MailAddress;
use App\Models\Identity;
use App\Models\NotificationRecipient;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who is the person behind a sender address? Never creates anything: an address that matches no
 * user stays unknown, and so does one that matches more than one.
 *
 * First the linked sign-in identities, valid by the same rule as the EnsureIdentityIsValid
 * middleware (the identity's company has a tenant, and it is the identity's own tenant). Only when no
 * valid identity has that address, the active notification recipients that are linked to a user. That
 * fallback must not outlive the revocation of the person's access, so such a user also needs at least one
 * valid identity of their own (with any address).
 */
final class SenderResolver
{
    public const UNKNOWN = 'unknown_sender';

    public const AMBIGUOUS = 'ambiguous_sender';

    /**
     * @return User|string the user, or the reason code (`unknown_sender`, `ambiguous_sender`)
     */
    public function resolve(string $address): User|string
    {
        $address = MailAddress::normalize($address);

        $ids = $this->identityUserIds($address);

        if ($ids === []) {
            $ids = $this->recipientUserIds($address);
        }

        if (count($ids) > 1) {
            return self::AMBIGUOUS;
        }

        $user = $ids === [] ? null : User::query()->find($ids[0]);

        return $user ?? self::UNKNOWN;
    }

    /**
     * @return list<int>
     */
    private function identityUserIds(string $address): array
    {
        return $this->userIds($this->validIdentities()->whereRaw('lower(identities.email) = ?', [$address]));
    }

    /**
     * @return list<int>
     */
    private function recipientUserIds(string $address): array
    {
        $linked = NotificationRecipient::query()
            ->where('active', true)
            ->whereNotNull('user_id')
            ->whereRaw('lower(email) = ?', [$address])
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($linked === []) {
            return [];
        }

        // Only users who can still sign in count: a revoked person stays revoked.
        return array_values(array_intersect($linked, $this->userIds($this->validIdentities()->whereIn('identities.user_id', $linked))));
    }

    /**
     * Identities that are valid by the rule of EnsureIdentityIsValid and belong to a user.
     *
     * @return Builder<Identity>
     */
    private function validIdentities(): Builder
    {
        return Identity::query()
            ->join('companies', 'companies.id', '=', 'identities.company_id')
            ->whereNotNull('companies.tenant_id')
            ->whereColumn('companies.tenant_id', 'identities.tenant_id')
            ->whereNotNull('identities.user_id');
    }

    /**
     * @param  Builder<Identity>  $identities
     * @return list<int>
     */
    private function userIds(Builder $identities): array
    {
        return $identities->distinct()->pluck('identities.user_id')->map(fn ($id) => (int) $id)->all();
    }
}
