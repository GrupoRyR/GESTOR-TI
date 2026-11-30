<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only: rows are never updated, so there is no updated_at.
        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->string('auditable_type');
            $table->unsignedBigInteger('auditable_id');
            // The app the entry belongs to: the app itself, or the app a comment was written on.
            // No foreign key on purpose: the entries of a deleted app must survive it.
            $table->unsignedBigInteger('app_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event');
            // Where the change came from: web, console or email.
            $table->string('channel', 16);
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->timestamp('created_at')->nullable();

            // Lookup of one record's history.
            $table->index(['auditable_type', 'auditable_id', 'id']);
            // Per-app timeline (newest first by id).
            $table->index(['app_id', 'id']);
            // Daily digest: everything since the last run.
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log');
    }
};
