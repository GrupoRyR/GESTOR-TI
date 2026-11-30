<?php

namespace App\Models;

use Database\Factories\NotificationRecipientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who receives a kind of email (`new_app` or `daily_digest`).
 */
#[Fillable(['user_id', 'email', 'kind', 'active'])]
class NotificationRecipient extends Model
{
    /** @use HasFactory<NotificationRecipientFactory> */
    use HasFactory;

    public const KIND_NEW_APP = 'new_app';

    public const KIND_DAILY_DIGEST = 'daily_digest';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    /**
     * Recipients that currently receive the given kind of e-mail.
     *
     * @param  Builder<NotificationRecipient>  $query
     * @return Builder<NotificationRecipient>
     */
    public function scopeActiveFor(Builder $query, string $kind): Builder
    {
        return $query->where('kind', $kind)->where('active', true);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
