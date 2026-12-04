<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One office of the hub on the progress board (G6a, contract 1.4), copied through the bridge (`PUT /bridge/projects`).
 * The hub is the source of truth: the Tracker keeps this copy and never edits it.
 *
 * - `apps` is the list of Gestión TI app codes as the hub sent them. It is matched against the tracked apps when read
 *   (trackedApps), so an unknown code joins nothing and an app registered later joins without a new publish.
 * - The owner's pending tasks of the office (contract 1.3) join by `office`.
 * - An office the hub stops sending is archived (`archived_at`), never deleted.
 *
 * Every text is the hub's data, stored as given and printed escaped. Nothing is mass assignable: the bridge sets fields
 * explicitly.
 *
 * @property list<string> $apps
 */
class GestionIaProject extends Model
{
    /** The most offices one body may carry. */
    public const MAX_OFFICES = 40;

    public const MAX_NAME = 80;

    public const MAX_SUMMARY = 300;

    /** The most app codes one office may name. */
    public const MAX_APPS = 10;

    protected $table = 'gestion_ia_projects';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'apps' => 'array',
            'updated_on' => 'date',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * The milestones the hub still sends, in the hub's order.
     *
     * @return HasMany<GestionIaMilestone, $this>
     */
    public function milestones(): HasMany
    {
        return $this->allMilestones()->whereNull('archived_at')->orderBy('position')->orderBy('id');
    }

    /**
     * Every milestone, archived ones included.
     *
     * @return HasMany<GestionIaMilestone, $this>
     */
    public function allMilestones(): HasMany
    {
        return $this->hasMany(GestionIaMilestone::class, 'project_id');
    }

    /**
     * The owner's pending tasks of this office (contract 1.3).
     *
     * @return HasMany<GestionIaTask, $this>
     */
    public function pendingTasks(): HasMany
    {
        return $this->hasMany(GestionIaTask::class, 'office', 'office')
            ->where('status', GestionIaTask::STATUS_PENDING)
            ->orderBy('level')->orderBy('minutes')->orderBy('external_id');
    }

    /**
     * The tracked apps whose code the hub listed, ignoring case and repeats. Unknown codes join nothing. The project's
     * kanban is the corrections and «novedades» of these apps.
     *
     * @return Collection<int, TrackedApp>
     */
    public function trackedApps(): Collection
    {
        $codes = self::normalizedCodes($this->apps ?? []);

        return $codes === []
            ? new Collection
            : TrackedApp::query()->whereIn('code', $codes)->orderBy('code')->get();
    }

    /**
     * App codes upper-cased and without repeats, in their first order.
     *
     * @param  iterable<string>  $codes
     * @return list<string>
     */
    public static function normalizedCodes(iterable $codes): array
    {
        $normalized = [];
        foreach ($codes as $code) {
            $normalized[strtoupper((string) $code)] = true;
        }

        return array_keys($normalized);
    }
}
