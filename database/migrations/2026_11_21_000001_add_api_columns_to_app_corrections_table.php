<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What the Panel API needs on a correction.
 *
 * - `external_ref` is the reference the caller gives an item (for example `E10`), stored uppercased. It is unique
 *   inside an app, so creating the same reference twice cannot duplicate an item. Items made on the web keep null
 *   (every database allows many nulls in a unique key).
 * - `completion_note` is the short evidence written when an item is completed through the API (release and commit).
 *   It is cleared when the item is reopened; the audit log keeps the history.
 * - Safe to run again: each column is added only when missing. `down()` drops the key and both columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('app_corrections', 'external_ref')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->string('external_ref', 64)->nullable()->after('kind');
                $table->unique(['app_id', 'external_ref'], 'app_corrections_app_ref_unique');
            });
        }

        if (! Schema::hasColumn('app_corrections', 'completion_note')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->string('completion_note', 500)->nullable()->after('completed_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('app_corrections', 'external_ref')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->dropUnique('app_corrections_app_ref_unique');
            });
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->dropColumn('external_ref');
            });
        }

        if (Schema::hasColumn('app_corrections', 'completion_note')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->dropColumn('completion_note');
            });
        }
    }
};
