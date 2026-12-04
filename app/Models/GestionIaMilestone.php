<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One milestone of an office on the progress board (G6a, contract 1.4), copied through the bridge. Unique by its project
 * and the hub's id (`external_id`); `position` is its place in the hub's list.
 *
 * - `blocked_*` is set only while `status` is `blocked`: who has to move, why and since when.
 * - `steps` is the hub's list as sent: `{title, owner, status, pendiente}`. A step's `pendiente` names one of the owner's
 *   tasks (contract 1.3); ProjectBoard::steps resolves it when read and never writes it back.
 * - A milestone the hub stops sending is archived (`archived_at`), never deleted.
 *
 * Every text is the hub's data, stored as given and printed escaped. Nothing is mass assignable.
 *
 * @property list<array{title: string, owner: string, status: string, pendiente: ?string}> $steps
 */
class GestionIaMilestone extends Model
{
    public const STATUS_PLANNED = 'planned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_DONE = 'done';

    public const STATUSES = [self::STATUS_PLANNED, self::STATUS_IN_PROGRESS, self::STATUS_BLOCKED, self::STATUS_DONE];

    /** Who has to move: a third party, the user, another office, or a decision nobody took yet. */
    public const BLOCKED_KINDS = ['external', 'user', 'office', 'decision'];

    public const STEP_PENDING = 'pending';

    public const STEP_IN_PROGRESS = 'in_progress';

    public const STEP_DONE = 'done';

    public const STEP_STATUSES = [self::STEP_PENDING, self::STEP_IN_PROGRESS, self::STEP_DONE];

    /** The most milestones one office may carry, and the most steps one milestone may carry. */
    public const MAX_MILESTONES = 20;

    public const MAX_STEPS = 15;

    public const MAX_EXTERNAL_ID = 60;

    public const MAX_TITLE = 200;

    public const MAX_WHO = 80;

    public const MAX_REASON = 300;

    public const MAX_STEP_TITLE = 200;

    protected $table = 'gestion_ia_milestones';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'progress' => 'integer',
            'target' => 'date',
            'blocked_since' => 'date',
            'steps' => 'array',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GestionIaProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(GestionIaProject::class, 'project_id');
    }

    public function isBlocked(): bool
    {
        return $this->status === self::STATUS_BLOCKED;
    }
}
