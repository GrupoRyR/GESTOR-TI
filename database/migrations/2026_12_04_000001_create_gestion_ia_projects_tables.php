<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA G6a (contract 1.4): a copy of the hub's progress per office, published in bulk by the bridge
 * (`PUT /api/v1/gestion-ia/bridge/projects`). The hub is the source of truth; the Tracker keeps this copy for the board.
 *
 * - `gestion_ia_projects`: one row per hub office, upserted by `office`. `apps` is the JSON list of Gestión TI app codes
 *   as the hub sent them; they are matched against `apps.code` when read, so an unknown code is kept but joins nothing,
 *   and an app registered later joins without a new publish.
 * - `gestion_ia_milestones`: one row per milestone, upserted by (`project_id`, `external_id`). `steps` is the JSON list of
 *   the milestone's steps as sent (title, owner, status, pendiente). `position` is the order in the hub's list.
 * - Nothing is ever deleted by the bridge: an office or a milestone the hub stops sending gets `archived_at`, and loses it
 *   when the hub sends it again.
 * - Texts are stored as the hub sent them and always printed escaped: data, never instructions or markup.
 * - Every unique key stays far under the utf8mb4 index limit of MariaDB 10.11 (largest: 8 + 4 * 60 bytes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('gestion_ia_projects')) {
            Schema::create('gestion_ia_projects', function (Blueprint $table) {
                $table->id();
                $table->string('office', 40)->unique('gestion_ia_projects_office_unique');
                $table->string('name', 80);
                $table->json('apps');
                $table->string('summary', 300);
                $table->date('updated_on');
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();

                $table->index('archived_at', 'gestion_ia_projects_archived_index');
            });
        }

        if (! Schema::hasTable('gestion_ia_milestones')) {
            Schema::create('gestion_ia_milestones', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained('gestion_ia_projects')->cascadeOnDelete();
                $table->string('external_id', 60);
                $table->unsignedSmallInteger('position');
                $table->string('title', 200);
                $table->string('status', 16);
                $table->unsignedTinyInteger('progress');
                $table->date('target')->nullable();
                $table->string('blocked_kind', 16)->nullable();
                $table->string('blocked_who', 80)->nullable();
                $table->string('blocked_reason', 300)->nullable();
                $table->date('blocked_since')->nullable();
                $table->json('steps');
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();

                $table->unique(['project_id', 'external_id'], 'gestion_ia_milestones_project_external_unique');
                $table->index(['project_id', 'archived_at', 'position'], 'gestion_ia_milestones_board_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gestion_ia_milestones');
        Schema::dropIfExists('gestion_ia_projects');
    }
};
