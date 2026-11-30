<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA: the bearer tokens of its API. Only the SHA-256 of a token is stored; the token itself is printed once by
 * `php artisan gestion-ia:token` and kept by its holder.
 *
 * - `scope` `project`: one app's coordinator sends that app's deployments (`app_id` required).
 * - `scope` `bridge`: the hub's bridge (G3); `app_id` stays null. The column exists now so G3 needs no schema change.
 * - A revoked token keeps its row (`revoked_at`), so the audit log and `last_used_at` still explain it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gestion_ia_tokens')) {
            return;
        }

        Schema::create('gestion_ia_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 16);
            $table->foreignId('app_id')->nullable()->constrained('apps')->cascadeOnDelete();
            $table->string('name', 60);
            $table->char('token_hash', 64)->unique('gestion_ia_tokens_hash_unique');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gestion_ia_tokens');
    }
};
