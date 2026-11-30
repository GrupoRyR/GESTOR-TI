<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Transactional outbox: a row is written in the same transaction as the change that
        // causes the e-mail, and a queued job sends it later. The unique key makes a retried
        // producer harmless: the same message for the same recipient is stored once.
        // (32 + 120 + 190) chars * 4 bytes (utf8mb4) = 1368 bytes, inside MariaDB's 3072-byte index limit.
        Schema::create('outbound_emails', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 32);                 // new_app | daily_digest
            $table->string('dedupe_key', 120);          // e.g. app:42, digest:2026-11-05
            $table->string('recipient', 190);
            $table->string('subject', 255);
            $table->longText('body_html');
            $table->json('headers')->nullable();        // the custom X- headers
            $table->string('status', 16)->default('pending'); // pending | sending | sent | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();    // sanitized
            $table->timestamp('available_at')->nullable();    // retry backoff: not before this moment
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['kind', 'dedupe_key', 'recipient']);
            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_emails');
    }
};
