<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per digest that was queued. The watermark of the next digest is MAX(to_audit_id):
        // the row is written in the same transaction as the outbox rows, so they advance together.
        Schema::create('digest_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('from_audit_id');   // first audit_log id included
            $table->unsignedBigInteger('to_audit_id');     // last audit_log id included (the watermark)
            $table->unsignedInteger('entries_count');
            $table->unsignedSmallInteger('recipients_count');
            $table->timestamps();

            $table->index('to_audit_id');
            // Two overlapping runs that resolved the same window both try to start at the same id:
            // the second insert fails and rolls back its own outbox rows.
            $table->unique('from_audit_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digest_runs');
    }
};
