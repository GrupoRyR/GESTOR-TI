<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA: every deployment of an app becomes a delivery to verify, with one check per line of its record.
 *
 * - `external_id` is the id of the deployment record (for example `20261127-1530-bases-sap-b1c2b2e`), unique inside an app.
 * - `payload_hash` is the SHA-256 of the record as it was received (normalised), so the same record sent again is
 *   recognised (200) and a different one under the same id is refused (409).
 * - `changes` and `technical_report` are TEXT (64 KB on MariaDB); the API caps them at 5000 and 10000 characters, which
 *   fit even at four bytes a character.
 * - A check keeps the role key it was sent with (`role_key`), so it still names its role when the role is deleted
 *   (`project_role_id` then becomes null: «sin rol»). The verification columns are filled from G2 on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('deployments')) {
            Schema::create('deployments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
                $table->string('external_id', 100);
                $table->string('office', 40);
                $table->string('version', 64);
                $table->string('previous_version', 64)->nullable();
                $table->json('prs')->nullable();
                $table->string('url', 255)->nullable();
                $table->string('result', 16);
                $table->string('summary', 200);
                $table->json('qa_before')->nullable();
                $table->json('qa_after')->nullable();
                $table->json('audiences')->nullable();
                $table->text('changes')->nullable();
                $table->text('technical_report')->nullable();
                $table->char('payload_hash', 64);
                $table->timestamp('deployed_at')->nullable();
                $table->string('status', 16)->default('open');
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();

                $table->unique(['app_id', 'external_id'], 'deployments_app_external_unique');
                $table->index(['status', 'deployed_at'], 'deployments_status_deployed_index');
            });
        }

        if (! Schema::hasTable('deployment_checks')) {
            Schema::create('deployment_checks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('deployment_id')->constrained('deployments')->cascadeOnDelete();
                $table->foreignId('project_role_id')->nullable()->constrained('project_roles')->nullOnDelete();
                $table->string('role_key', 60);
                $table->unsignedSmallInteger('position');
                $table->string('text', 500);
                $table->string('status', 16)->default('pending');
                $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('verified_at')->nullable();
                $table->string('failure_reason', 1000)->nullable();
                $table->string('image_path', 255)->nullable();
                $table->string('image_mime', 32)->nullable();
                $table->foreignId('correction_id')->nullable()->constrained('app_corrections')->nullOnDelete();
                $table->timestamp('reminded_at')->nullable();
                $table->timestamp('escalated_at')->nullable();
                $table->timestamps();

                $table->unique(['deployment_id', 'position'], 'deployment_checks_position_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('deployment_checks');
        Schema::dropIfExists('deployments');
    }
};
