<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Gestión IA G2: who verified a check from the panel.
 *
 * A person of a project role can verify without a Tracker account (a member-only session), so `verified_by` (a user)
 * is not enough. The check also keeps the member row and the name the person had when they verified, so the screens and
 * the audit still say who it was after the member is removed (`verified_by_member_id` then becomes null).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('deployment_checks', 'verified_by_member_id')) {
            return;
        }

        Schema::table('deployment_checks', function (Blueprint $table) {
            $table->foreignId('verified_by_member_id')->nullable()->after('verified_by')
                ->constrained('project_role_members')->nullOnDelete();
            $table->string('verified_by_name', 80)->nullable()->after('verified_by_member_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('deployment_checks', 'verified_by_member_id')) {
            return;
        }

        Schema::table('deployment_checks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_by_member_id');
            $table->dropColumn('verified_by_name');
        });
    }
};
