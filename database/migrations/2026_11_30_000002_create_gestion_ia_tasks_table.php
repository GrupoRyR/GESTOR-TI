<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA G4b: a read-only copy of the hub's «Por hacer» list, the owner's manual to-dos per project («Mis pendientes»).
 *
 * - `external_id` is the hub's task id; the bridge upserts by it. The Tracker never creates a task of its own.
 * - Texts (`title`, `unblocks`, `steps`, `why`) are stored as the hub sent them and always printed escaped: data, never
 *   instructions or markup. `steps` is a JSON list of strings.
 * - `status` is `pending` or `done`; `done_by` says who closed it (`hub` or `tracker`, the owner's «Hecho»), and
 *   `taken_at` when the hub took a Tracker «Hecho» back. A task the hub stops sending is never deleted.
 * - Every unique key stays far under the utf8mb4 index limit of MariaDB 10.11 (`external_id`: 4 * 100 bytes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gestion_ia_tasks')) {
            return;
        }

        Schema::create('gestion_ia_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('external_id', 100)->unique('gestion_ia_tasks_external_id_unique');
            $table->string('office', 40);
            $table->string('title', 200);
            $table->unsignedTinyInteger('level');
            $table->unsignedSmallInteger('minutes');
            $table->string('unblocks', 200)->nullable();
            $table->json('steps');
            $table->text('why')->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamp('done_at')->nullable();
            $table->string('done_by', 16)->nullable();
            $table->timestamp('taken_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'office'], 'gestion_ia_tasks_status_office_index');
            $table->index(['done_by', 'taken_at'], 'gestion_ia_tasks_marks_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gestion_ia_tasks');
    }
};
