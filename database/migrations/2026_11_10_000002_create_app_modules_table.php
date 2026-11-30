<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The module catalog of an app (for example Panel: Ventas, Compras) and the link from a correction to a module.
 *
 * - `app_modules` holds one row per module. `name_key` is the lower-case form of the name and carries the unique
 *   index (app + key): a name is unique inside its app whatever the case, on MariaDB and on SQLite alike (SQLite
 *   compares text case-sensitively, MariaDB with its collation, so the rule is not left to the column collation).
 * - `app_corrections.module_id` was created by the previous migration as a plain nullable column with no foreign
 *   key. This one adds it, with ON DELETE SET NULL: removing a module keeps its corrections, which then belong to
 *   the app as a whole. No module is created here; each app starts with an empty catalog.
 * - `down()` drops the foreign key first and the table after it. The column stays, as the previous migration made it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('app_modules')) {
            Schema::create('app_modules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
                $table->string('name', 80);
                $table->string('name_key', 80);
                $table->timestamps();

                $table->unique(['app_id', 'name_key']);
            });
        }

        // The previous migration never wrote this column, but a foreign key must not meet a stray value.
        DB::table('app_corrections')->whereNotNull('module_id')->update(['module_id' => null]);

        Schema::table('app_corrections', function (Blueprint $table) {
            $table->foreign('module_id')->references('id')->on('app_modules')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('app_corrections')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->dropForeign(['module_id']);
            });
        }

        Schema::dropIfExists('app_modules');
    }
};
