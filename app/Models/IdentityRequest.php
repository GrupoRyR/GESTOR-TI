<?php

namespace App\Models;

use Database\Factories\IdentityRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Microsoft identity (tenant id + object id) that signed in but is not
 * linked to a user yet. Tenant, object and company are set explicitly from
 * verified claims, never mass-assigned.
 */
#[Fillable(['email', 'name'])]
class IdentityRequest extends Model
{
    /** @use HasFactory<IdentityRequestFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
