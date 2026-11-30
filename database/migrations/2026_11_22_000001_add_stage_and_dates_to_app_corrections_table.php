<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The stage of a correction on the kanban and its two dates.
 *
 * - `stage` is one of sin_empezar, iniciada, en_revision, desplegada. It is kept consistent with `status` by the model
 *   (desplegada <=> done); `status` keeps its meaning because the Panel API filters and completes by it.
 *   Existing rows: a done one becomes desplegada, every other one stays sin_empezar (the column default).
 * - `delivery_date` is set by the assignee or an admin, `deployed_date` by an admin (or filled with today when a card
 *   is dragged into desplegada). Both are plain dates without a time, nullable.
 * - Safe to run again: each column is added only when missing and the backfill only touches rows that still disagree.
 *   `down()` drops the three columns; `status` and everything else stay as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('app_corrections', 'stage')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->string('stage', 20)->default('sin_empezar')->after('status');
            });
        }

        if (! Schema::hasColumn('app_corrections', 'delivery_date')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->date('delivery_date')->nullable()->after('completed_at');
            });
        }

        if (! Schema::hasColumn('app_corrections', 'deployed_date')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->date('deployed_date')->nullable()->after('delivery_date');
            });
        }

        DB::table('app_corrections')->where('status', 'done')->where('stage', '!=', 'desplegada')->update(['stage' => 'desplegada']);
    }

    public function down(): void
    {
        foreach (['stage', 'delivery_date', 'deployed_date'] as $column) {
            if (Schema::hasColumn('app_corrections', $column)) {
                Schema::table('app_corrections', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
