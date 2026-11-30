<?php

namespace App\Models;

use Database\Factories\DigestRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A digest that was queued: the range of audit_log ids it covered. The highest `to_audit_id` is
 * the watermark the next digest starts after. Written only by digest:send, in the same transaction
 * as the outbox rows.
 */
#[Fillable(['from_audit_id', 'to_audit_id', 'entries_count', 'recipients_count'])]
class DigestRun extends Model
{
    /** @use HasFactory<DigestRunFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_audit_id' => 'integer',
            'to_audit_id' => 'integer',
            'entries_count' => 'integer',
            'recipients_count' => 'integer',
        ];
    }
}
