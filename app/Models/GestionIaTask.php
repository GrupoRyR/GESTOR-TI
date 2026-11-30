<?php

namespace App\Models;

use App\Support\Audit\AuditRecorder;
use Database\Factories\GestionIaTaskFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * One of the hub's manual to-dos for the owner (G4b «Mis pendientes»), copied through the bridge. The hub is the source
 * of truth: the Tracker keeps this copy and records the owner's «Hecho» marks, which the bridge reads back.
 *
 * Every text is the hub's data, stored as given and printed escaped. Nothing is mass assignable: the bridge and the
 * factory set fields explicitly.
 *
 * @property list<string> $steps
 */
class GestionIaTask extends Model
{
    /** @use HasFactory<GestionIaTaskFactory> */
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DONE = 'done';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_DONE];

    public const DONE_BY_HUB = 'hub';

    public const DONE_BY_TRACKER = 'tracker';

    public const LEVELS = [1, 2, 3];

    public const MAX_EXTERNAL_ID = 100;

    public const MAX_OFFICE = 40;

    public const MAX_TITLE = 200;

    public const MAX_MINUTES = 1440;

    public const MAX_UNBLOCKS = 200;

    public const MAX_STEPS = 20;

    public const MAX_STEP = 1000;

    public const MAX_WHY = 1000;

    protected $table = 'gestion_ia_tasks';

    protected $guarded = ['*'];

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'minutes' => 'integer',
            'steps' => 'array',
            'done_at' => 'datetime',
            'taken_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function isDone(): bool
    {
        return $this->status === self::STATUS_DONE;
    }

    /**
     * The owner's «Hecho»: done, now, by the Tracker, with an audit entry, in one transaction. Only a pending task
     * changes (a conditional UPDATE, so two taps at once close it once); a task already done, by the hub or by the
     * Tracker, is left exactly as it is. Returns whether this call closed it.
     *
     * The audit entry carries the state only, never the task's texts: the activity screen is seen by every Admin.
     */
    public function markDoneByTracker(): bool
    {
        return DB::transaction(function (): bool {
            $now = now();
            $changed = self::query()->whereKey($this->getKey())->where('status', self::STATUS_PENDING)->update([
                'status' => self::STATUS_DONE,
                'done_at' => $now,
                'done_by' => self::DONE_BY_TRACKER,
                'updated_at' => $now,
            ]);

            if ($changed !== 1) {
                return false;
            }

            $this->refresh();
            AuditRecorder::record($this, null, 'done', ['status' => self::STATUS_PENDING], ['status' => self::STATUS_DONE, 'done_by' => self::DONE_BY_TRACKER]);

            return true;
        });
    }
}
