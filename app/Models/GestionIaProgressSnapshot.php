<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One week of the progress board's history (G6b): an office's percent and traffic light, or one milestone's progress and
 * status, as they were when `gestion-ia:progress-snapshot` ran that week. `milestone_external_id` is '' for the office row.
 *
 * Written only by App\Support\GestionIa\ProgressHistory, once per week (the first run wins). Numbers, states and ids
 * only, never a text of the hub. Nothing is mass assignable.
 */
class GestionIaProgressSnapshot extends Model
{
    /** The `milestone_external_id` of an office's own row. */
    public const OFFICE = '';

    protected $table = 'gestion_ia_progress_snapshots';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'week_start' => 'date',
            'progress' => 'integer',
        ];
    }

    /** @return BelongsTo<GestionIaProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(GestionIaProject::class, 'project_id');
    }
}
