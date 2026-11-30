<?php

namespace App\Models;

use Database\Factories\IdentityFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Microsoft Entra identity (tenant id + object id) linked to one user.
 */
#[Fillable(['object_id', 'email'])]
class Identity extends Model
{
    /** @use HasFactory<IdentityFactory> */
    use HasFactory;

    /**
     * Identities that can sign in right now: their company's tenant is on the allow-list and is the
     * identity's own tenant. The same test EnsureIdentityIsValid applies to a live session. Joins
     * `companies`, so qualify column names (`identities.user_id`). A plain read, for display only: the guards that
     * decide whether an admin keeps access use AdminAccess, which reads under lock.
     *
     * @param  Builder<Identity>  $query
     * @return Builder<Identity>
     */
    public function scopeValid(Builder $query): Builder
    {
        return $query
            ->join('companies', 'companies.id', '=', 'identities.company_id')
            ->whereNotNull('companies.tenant_id')
            ->whereColumn('companies.tenant_id', 'identities.tenant_id')
            ->select('identities.*');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
