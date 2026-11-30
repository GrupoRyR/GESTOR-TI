<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Who is responsible for a correction, and whether it is a correction or a new thing to add to the app.
 *
 * - `assignee_name` is the responsible, stored by name like `apps.owner_name` (a person of the `people` catalog when
 *   it is chosen; a removed or old name keeps showing). Null = nobody assigned. Existing rows stay unassigned.
 * - `kind` is `correccion` (something to fix) or `novedad` (something new to add). Every existing row is a
 *   correction: the column default says so, so no data is rewritten.
 * - Safe to run again: each column is added only when missing. `down()` drops both columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('app_corrections', 'assignee_name')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->string('assignee_name', 150)->nullable()->after('module_id');
            });
        }

        if (! Schema::hasColumn('app_corrections', 'kind')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->string('kind', 20)->default('correccion')->after('status');
            });
        }
    }

    public function down(): void
    {
        foreach (['kind', 'assignee_name'] as $column) {
            if (Schema::hasColumn('app_corrections', $column)) {
                Schema::table('app_corrections', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
