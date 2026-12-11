<?php

namespace App\Models;

use Database\Factories\OutboundEmailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One e-mail waiting to be sent (or already sent) to one recipient: the transactional outbox.
 *
 * Only the message content is mass assignable. The delivery state (status, attempts,
 * available_at, sent_at, last_error) is assigned explicitly by the outbox and the sender job.
 */
#[Fillable(['kind', 'dedupe_key', 'recipient', 'subject', 'body_html', 'headers'])]
class OutboundEmail extends Model
{
    /** @use HasFactory<OutboundEmailFactory> */
    use HasFactory;

    public const KIND_NEW_APP = 'new_app';

    public const KIND_DAILY_DIGEST = 'daily_digest';

    /** Gestión IA (G4): a new delivery, to the owner, each area person and TI; a rolled-back one to the owner only. */
    public const KIND_GIA_DELIVERY = 'gia_delivery';

    /** Gestión IA (G4): a check marked «No funciona», to the owner. */
    public const KIND_GIA_CHECK_FAILED = 'gia_check_failed';

    /** Gestión IA (G4): a check still pending 24 h after its delivery, to its role's members. */
    public const KIND_GIA_REMINDER = 'gia_reminder';

    /** Gestión IA (G4): checks still pending 48 h after their delivery, to the owner. */
    public const KIND_GIA_ESCALATION = 'gia_escalation';

    /** Gestión IA (G4): a request changed state, to whoever must act or know. */
    public const KIND_GIA_REQUEST = 'gia_request';

    /** Gestión IA (G4b): the weekly count of the owner's pending tasks, to the owner only. Counts and a link, no task text. */
    public const KIND_GIA_OWNER_TASKS = 'gia_owner_tasks';

    /** Gestión IA (contract 1.5): the hub stopped calling the bridge change feed, to the owners. The time only. */
    public const KIND_GIA_BRIDGE_SILENT = 'gia_bridge_silent';

    public const KINDS = [
        self::KIND_NEW_APP,
        self::KIND_DAILY_DIGEST,
        self::KIND_GIA_DELIVERY,
        self::KIND_GIA_CHECK_FAILED,
        self::KIND_GIA_REMINDER,
        self::KIND_GIA_ESCALATION,
        self::KIND_GIA_REQUEST,
        self::KIND_GIA_OWNER_TASKS,
        self::KIND_GIA_BRIDGE_SILENT,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'attempts' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }
}
