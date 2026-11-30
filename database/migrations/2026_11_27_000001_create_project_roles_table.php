<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA: the roles of a project (an app) and the people in each role.
 *
 * - `key` is the role key a deployment record uses (for example `gerente-cartera`); it is unique inside an app.
 * - `is_approver` marks the area approver of the app. At most one role per app has it: enforced in code
 *   (App\Models\ProjectRole::makeApprover), because a partial unique key is not portable to MariaDB 10.11.
 * - A member is a name and a Microsoft e-mail (stored lowercased), unique inside its role.
 * - Lengths keep every unique key well under the utf8mb4 index limit of MariaDB (3072 bytes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('project_roles')) {
            Schema::create('project_roles', function (Blueprint $table) {
                $table->id();
                $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
                $table->string('key', 60);
                $table->string('name', 80);
                $table->boolean('is_approver')->default(false);
                $table->timestamps();

                $table->unique(['app_id', 'key'], 'project_roles_app_key_unique');
            });
        }

        if (! Schema::hasTable('project_role_members')) {
            Schema::create('project_role_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_role_id')->constrained('project_roles')->cascadeOnDelete();
                $table->string('name', 80);
                $table->string('email', 190);
                $table->timestamps();

                $table->unique(['project_role_id', 'email'], 'project_role_members_role_email_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_role_members');
        Schema::dropIfExists('project_roles');
    }
};
