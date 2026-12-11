<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA contract 1.5 (T2): the heartbeat of the hub's change feed, on the bridge token.
 *
 * - `changes_seen_at`: the last call of `GET /api/v1/gestion-ia/bridge/changes` with this token, written at most once a
 *   minute (GestionIaToken::touchChanges). Null until the hub's vigía calls it: the heartbeat is not armed before.
 * - `silence_alerted_at`: when the owners were last e-mailed that the hub stopped calling (BridgeSilenceNotifier). One
 *   e-mail per outage: a new outage starts when `changes_seen_at` is later than this.
 * - Both nullable, no default and no index: one bridge token, read by a check every 5 minutes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gestion_ia_tokens', function (Blueprint $table) {
            if (! Schema::hasColumn('gestion_ia_tokens', 'changes_seen_at')) {
                $table->timestamp('changes_seen_at')->nullable();
            }
            if (! Schema::hasColumn('gestion_ia_tokens', 'silence_alerted_at')) {
                $table->timestamp('silence_alerted_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('gestion_ia_tokens', function (Blueprint $table) {
            $table->dropColumn(['changes_seen_at', 'silence_alerted_at']);
        });
    }
};
