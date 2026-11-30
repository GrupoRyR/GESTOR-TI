<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Who acted when it was not a signed-in user: the label of a machine caller, such as "Panel (coordinador)".
 *
 * Null for every existing row and for every change made by a person. The append-only triggers block UPDATE and
 * DELETE only, so adding a column is fine. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('audit_log', 'actor_label')) {
            Schema::table('audit_log', function (Blueprint $table) {
                $table->string('actor_label', 60)->nullable()->after('channel');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('audit_log', 'actor_label')) {
            Schema::table('audit_log', function (Blueprint $table) {
                $table->dropColumn('actor_label');
            });
        }
    }
};
