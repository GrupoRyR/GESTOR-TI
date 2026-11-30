<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One person has one identity per Entra tenant; identities are never merged by email.
        Schema::create('identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained();
            $table->string('tenant_id');
            $table->string('object_id');
            $table->string('email');
            $table->timestamps();

            $table->unique(['tenant_id', 'object_id']);
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('identities');
    }
};
