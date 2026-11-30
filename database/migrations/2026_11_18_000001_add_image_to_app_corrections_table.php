<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One optional picture per correction.
 *
 * - `image_path` is where the file lives on the PRIVATE disk (storage/app/private, never under public/), for example
 *   `corrections/12/<random>.png`. The name is random: the name the person's file had is never stored.
 * - `image_mime` is the type the server checked from the file's content (image/png, image/jpeg or image/webp); it is
 *   the Content-Type the picture is served with.
 * - Both are null for a correction without a picture, which is every row that exists today: no data is rewritten.
 * - Safe to run again: each column is added only when missing. `down()` drops both columns (the files on disk stay).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('app_corrections', 'image_path')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->string('image_path', 255)->nullable()->after('kind');
            });
        }

        if (! Schema::hasColumn('app_corrections', 'image_mime')) {
            Schema::table('app_corrections', function (Blueprint $table) {
                $table->string('image_mime', 40)->nullable()->after('image_path');
            });
        }
    }

    public function down(): void
    {
        foreach (['image_mime', 'image_path'] as $column) {
            if (Schema::hasColumn('app_corrections', $column)) {
                Schema::table('app_corrections', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
