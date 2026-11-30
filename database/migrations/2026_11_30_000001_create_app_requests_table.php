<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA G3: requests and improvements filed from inside each app, and their question-and-answer thread.
 *
 * - `ref` is the public reference (`S-` + 10 random Crockford base32 characters): the panel, the bridge API and a
 *   deployment record name a request by it, never by its numeric id.
 * - The requester is the Microsoft account (tenant id + object id) that filed it: «Mis solicitudes» reads by that pair,
 *   whether the person used a member-only session or a Tracker account. The name and the role are kept as they were.
 * - `status` is one of the nine states; App\Support\GestionIa\RequestFlow is the only code that changes it.
 * - Texts are TEXT or VARCHAR with the limits of the forms; they are stored as written and always printed escaped.
 * - Every unique key stays far under the utf8mb4 index limit of MariaDB 10.11 (largest: `ref`, 4 * 12 bytes).
 * - `deployment_checks.app_request_id`: the check a deployment adds for the requester of each request it cites.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_requests')) {
            Schema::create('app_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
                $table->string('ref', 12)->unique('app_requests_ref_unique');
                $table->string('kind', 16);
                $table->foreignId('deployment_check_id')->nullable()->constrained('deployment_checks')->nullOnDelete();
                $table->string('check_text', 500)->nullable();
                $table->foreignId('requester_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('requester_member_id')->nullable()->constrained('project_role_members')->nullOnDelete();
                $table->string('requester_name', 80);
                $table->string('requester_tenant_id', 64);
                $table->string('requester_object_id', 64);
                $table->foreignId('requester_role_id')->nullable()->constrained('project_roles')->nullOnDelete();
                $table->string('requester_role_key', 60)->nullable();
                $table->string('title', 120);
                $table->text('need');
                $table->text('purpose');
                $table->string('image_path', 255)->nullable();
                $table->string('image_mime', 32)->nullable();
                $table->string('status', 16);
                $table->string('risk', 8)->nullable();
                $table->string('risk_class', 32)->nullable();
                $table->string('approved_by_name', 80)->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('authorized_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('authorized_at')->nullable();
                $table->string('rejected_by_side', 16)->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->string('rejection_reason', 500)->nullable();
                $table->foreignId('deployment_id')->nullable()->constrained('deployments')->nullOnDelete();
                $table->timestamps();

                $table->index(['app_id', 'status'], 'app_requests_app_status_index');
                $table->index(['requester_tenant_id', 'requester_object_id'], 'app_requests_requester_index');
                $table->index(['status', 'updated_at'], 'app_requests_status_updated_index');
            });
        }

        if (! Schema::hasTable('app_request_messages')) {
            Schema::create('app_request_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('app_request_id')->constrained('app_requests')->cascadeOnDelete();
                $table->string('side', 16);
                $table->string('author_name', 80)->nullable();
                $table->text('body');
                $table->timestamps();

                $table->index(['app_request_id', 'id'], 'app_request_messages_request_index');
            });
        }

        if (! Schema::hasColumn('deployment_checks', 'app_request_id')) {
            Schema::table('deployment_checks', function (Blueprint $table) {
                $table->foreignId('app_request_id')->nullable()->after('project_role_id')
                    ->constrained('app_requests')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('deployment_checks', 'app_request_id')) {
            Schema::table('deployment_checks', function (Blueprint $table) {
                $table->dropConstrainedForeignId('app_request_id');
            });
        }

        Schema::dropIfExists('app_request_messages');
        Schema::dropIfExists('app_requests');
    }
};
