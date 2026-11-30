<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('apps', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('company_scope')->nullable();
            $table->string('origin');
            $table->string('status')->default('pendiente');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('owner_name')->nullable();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('target_date')->nullable();
            $table->json('areas')->nullable();
            $table->text('description')->nullable();
            $table->text('next_step')->nullable();
            $table->text('pending_corrections')->nullable();
            $table->string('expected_impact')->nullable();
            $table->string('risk_governance')->nullable();
            // 1..N set by Gerencia; null means "Sin priorizar".
            $table->unsignedSmallInteger('priority_rank')->nullable()->unique();
            $table->string('priority_tier')->nullable();
            // The manual duplicate flag from the original inventory.
            $table->boolean('possible_duplicate')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apps');
    }
};
