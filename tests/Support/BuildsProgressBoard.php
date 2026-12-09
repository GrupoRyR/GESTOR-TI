<?php

namespace Tests\Support;

use App\Models\GestionIaMilestone;
use App\Models\GestionIaProject;

/**
 * Builds the hub's copy of the progress board (G6a tables) straight in the database, the way the bridge leaves it.
 * Invented offices, milestones and steps only.
 */
trait BuildsProgressBoard
{
    /** @param  list<string>  $apps */
    protected function office(string $office, string $name, array $apps = [], array $attributes = []): GestionIaProject
    {
        $project = new GestionIaProject;
        $project->forceFill(array_merge([
            'office' => $office,
            'name' => $name,
            'apps' => $apps,
            'summary' => 'Resumen de prueba de '.$name.'.',
            'updated_on' => '2026-12-07',
            'archived_at' => null,
        ], $attributes))->save();

        return $project;
    }

    /**
     * @param  array{kind: string, who: string, reason: string, since: string}|null  $blockedBy
     * @param  list<array{title: string, owner: string, status: string, pendiente?: ?string}>  $steps
     */
    protected function milestone(GestionIaProject $project, string $id, string $title, string $status, int $progress, ?array $blockedBy = null, array $steps = [], array $attributes = []): GestionIaMilestone
    {
        $milestone = new GestionIaMilestone;
        $milestone->forceFill(array_merge([
            'project_id' => $project->id,
            'external_id' => $id,
            'position' => GestionIaMilestone::query()->where('project_id', $project->id)->count(),
            'title' => $title,
            'status' => $status,
            'progress' => $progress,
            'target' => null,
            'blocked_kind' => $blockedBy['kind'] ?? null,
            'blocked_who' => $blockedBy['who'] ?? null,
            'blocked_reason' => $blockedBy['reason'] ?? null,
            'blocked_since' => $blockedBy['since'] ?? null,
            'steps' => array_map(fn (array $step) => $step + ['pendiente' => null], $steps),
            'archived_at' => null,
        ], $attributes))->save();

        return $milestone;
    }

    /** @return array{kind: string, who: string, reason: string, since: string} */
    protected function blockedBy(string $kind, string $who = 'Proveedor de ejemplo', string $reason = 'No entrega el acceso de prueba.', string $since = '2026-12-01'): array
    {
        return ['kind' => $kind, 'who' => $who, 'reason' => $reason, 'since' => $since];
    }
}
