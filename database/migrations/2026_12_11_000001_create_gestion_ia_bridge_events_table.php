<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA contract 1.5 (T2): the append-only change events that `GET /api/v1/gestion-ia/bridge/changes` counts.
 *
 * - One row per change the hub's bridges care about: `marks`, `requests`, `answers` or `checks`
 *   (App\Support\GestionIa\BridgeEvents). Written in the same transaction as the change, so a rolled-back change leaves no
 *   row. Never updated.
 * - No text, name, e-mail, ref or id of the change: the type and the time only. The hub's bridges read the details.
 * - The id is the hub's cursor. Rows older than 30 days are deleted by `gestion-ia:bridge-events-prune`, which always
 *   keeps the newest row so the cursor never goes back.
 * - `created_at` is indexed for the pruning and the settle time of the cursor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gestion_ia_bridge_events')) {
            return;
        }

        Schema::create('gestion_ia_bridge_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->timestamp('created_at')->nullable(false)->useCurrent();

            $table->index('created_at', 'gestion_ia_bridge_events_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gestion_ia_bridge_events');
    }
};
