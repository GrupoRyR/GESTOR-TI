<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The catalog of people that can be named as "responsable" of an app (and, later, of a correction).
 *
 * - `people.name_key` is the lower-case form of the name and carries the unique index: a person is unique whatever
 *   the case, on MariaDB and on SQLite alike (SQLite compares text case-sensitively, MariaDB with its collation).
 * - The catalog is only a list of choices. The responsible of an app stays stored by name in `apps.owner_name`, so
 *   nothing that reads that column (list, detail, e-mails, digest, export, old audit rows) changes.
 * - It starts with Jorge Cano and Luis Henao, plus every distinct name already stored in `apps.owner_name`
 *   (trimmed, one entry per name whatever its case), so no current responsible is missing from the dropdown.
 *   `apps` is only read: nothing in it is modified.
 * - Safe to run again: the table is created only when missing and a name that is already there is skipped.
 * - `down()` drops the table; the names stored in `apps.owner_name` stay as they were.
 */
return new class extends Migration
{
    /** The people the team asked to have from day one. */
    private const STARTING = ['Jorge Cano', 'Luis Henao'];

    public function up(): void
    {
        if (! Schema::hasTable('people')) {
            Schema::create('people', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('name_key', 150)->unique();
                $table->timestamps();
            });
        }

        $names = self::STARTING;

        if (Schema::hasTable('apps') && Schema::hasColumn('apps', 'owner_name')) {
            foreach (DB::table('apps')->whereNotNull('owner_name')->orderBy('id')->pluck('owner_name') as $stored) {
                $names[] = (string) $stored;
            }
        }

        $now = now();
        $seen = [];

        foreach ($names as $name) {
            // One line, runs of spaces collapsed, like the form does with a name typed by hand.
            $name = trim((string) preg_replace('/\s+/u', ' ', $name));
            $key = mb_strtolower($name);

            if ($name === '' || mb_strlen($name) > 150 || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            DB::table('people')->insertOrIgnore([
                'name' => $name,
                'name_key' => $key,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('people');
    }
};
