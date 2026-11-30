<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA G2 (security review M1): a person of a project role is matched by the e-mail of their Microsoft account, and
 * that claim can be changed by the admins of a tenant. The first account (tenant id + object id) that uses a member row
 * is written here, and from then on only that account is that member. Null: not used yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('project_role_members', 'object_id')) {
            return;
        }

        Schema::table('project_role_members', function (Blueprint $table) {
            $table->string('tenant_id', 64)->nullable()->after('email');
            $table->string('object_id', 64)->nullable()->after('tenant_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('project_role_members', 'object_id')) {
            return;
        }

        Schema::table('project_role_members', function (Blueprint $table) {
            $table->dropColumn(['tenant_id', 'object_id']);
        });
    }
};
