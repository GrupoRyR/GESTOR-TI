<?php

namespace App\Models;

use Database\Factories\AuditEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Append-only audit record: who changed what, before and after.
 *
 * Entries are written only by App\Support\Audit\AuditRecorder. Through
 * Eloquent a stored entry cannot be saved again or deleted: the model throws a
 * LogicException on update, delete and force delete.
 *
 * Known limit: this guard lives in model events, and `AuditEntry::query()->update()`,
 * `->delete()`, `truncate()` and raw SQL fire none. Nothing at the database level
 * stops them yet; a trigger or a restricted database account is a production
 * hardening item (T10), not something this class can enforce.
 */
#[Fillable(['auditable_type', 'auditable_id', 'user_id', 'event', 'old_values', 'new_values'])]
class AuditEntry extends Model
{
    /** @use HasFactory<AuditEntryFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'audit_log';

    protected static function booted(): void
    {
        static::saving(function (self $entry): void {
            if ($entry->exists) {
                throw self::appendOnly('updated');
            }
        });
        static::updating(fn () => throw self::appendOnly('updated'));
        static::deleting(fn () => throw self::appendOnly('deleted'));
    }

    private static function appendOnly(string $what): LogicException
    {
        return new LogicException("The audit log is append-only: an entry cannot be {$what}.");
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
