<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA G6b: the weekly history of the progress board, so the screens can show the trend («hace una semana: 20 %»).
 *
 * - One row per active office and week (`milestone_external_id` = '') and one per active milestone and week (the hub's
 *   milestone id). `week_start` is the Monday of the ISO week in Bogotá time.
 * - `progress` is the office's percent (the average of its active milestones) or the milestone's own progress; `state` is
 *   the office's traffic light (`good`, `warn`, `crit`) or the milestone's status as the hub sent it.
 * - Written only by `php artisan gestion-ia:progress-snapshot`; the first run of a week wins: the unique key
 *   (week, office, milestone) keeps a second run of the same week from changing anything.
 * - Archived offices and milestones are never stored. Rows of a deleted office go with it (the bridge never deletes).
 * - No text of the hub is copied here: numbers, states and ids only.
 * - The unique key stays far under the utf8mb4 index limit of MariaDB 10.11 (3 + 8 + 4 * 60 bytes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gestion_ia_progress_snapshots')) {
            return;
        }

        Schema::create('gestion_ia_progress_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('week_start');
            $table->foreignId('project_id')->constrained('gestion_ia_projects')->cascadeOnDelete();
            $table->string('milestone_external_id', 60)->default('');
            $table->unsignedTinyInteger('progress');
            $table->string('state', 16);
            $table->timestamps();

            $table->unique(['week_start', 'project_id', 'milestone_external_id'], 'gestion_ia_progress_snapshots_week_unique');
            $table->index(['project_id', 'milestone_external_id', 'week_start'], 'gestion_ia_progress_snapshots_trend_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gestion_ia_progress_snapshots');
    }
};
