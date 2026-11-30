<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A Microsoft identity that signed in from an allowed tenant but is not
        // linked to any user yet. An admin links it later; nothing links by e-mail.
        Schema::create('identity_requests', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id');
            $table->string('object_id');
            $table->string('email');
            $table->string('name');
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'object_id']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_requests');
    }
};
