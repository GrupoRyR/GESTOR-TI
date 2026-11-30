<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Corrections of an app as separate items, each one pending or done.
 *
 * Until now an app had one free-text column, `apps.pending_corrections`, and the whole text counted as a
 * single correction. This table holds one row per correction.
 *
 * - `up()` creates the table and copies the old text into it: one pending correction per non-empty line, with
 *   leading bullets and numbers stripped. The old column is left untouched and is no longer read or written,
 *   so a rollback of the release (which does not undo migrations) keeps working against the same database.
 * - `down()` writes the pending corrections back into the old column, one per line, before dropping the table,
 *   so nothing that is still pending is lost. Completed corrections are history and are not written back.
 * - `description` is TEXT, not a short string: a line copied from the old column can be longer than the 1000
 *   characters the form accepts, and the copy must not cut it.
 * - `module_id` has no foreign key on purpose: the module catalog arrives in a later migration, which adds it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_corrections')) {
            return;
        }

        Schema::create('app_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            // The module of the app the correction is about; null = the app as a whole. Foreign key: see above.
            $table->unsignedBigInteger('module_id')->nullable();
            $table->text('description');
            $table->string('status', 16)->default('pending');
            // Null = the system (the copy of the old text) or a user that was deleted.
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // The detail page: the corrections of one app, pending first.
            $table->index(['app_id', 'status', 'id']);
        });

        $this->copyLegacyText();
    }

    public function down(): void
    {
        if (! Schema::hasTable('app_corrections')) {
            return;
        }

        // Apps that had corrections: the old column mirrors what is still pending (null when everything is done).
        $pending = [];
        $withRows = [];
        foreach (DB::table('app_corrections')->orderBy('id')->get(['app_id', 'description', 'status']) as $row) {
            $withRows[(int) $row->app_id] = true;
            if ($row->status === 'pending') {
                $pending[(int) $row->app_id][] = $row->description;
            }
        }
        foreach (array_keys($withRows) as $appId) {
            DB::table('apps')->where('id', $appId)->update([
                'pending_corrections' => isset($pending[$appId]) ? implode("\n", $pending[$appId]) : null,
            ]);
        }

        Schema::dropIfExists('app_corrections');
    }

    /**
     * One pending correction per non-empty line of the old text.
     */
    private function copyLegacyText(): void
    {
        $now = now();

        DB::table('apps')
            ->whereNotNull('pending_corrections')
            ->orderBy('id')
            ->chunkById(100, function ($apps) use ($now): void {
                $rows = [];
                foreach ($apps as $app) {
                    foreach ($this->splitLines((string) $app->pending_corrections) as $line) {
                        $rows[] = [
                            'app_id' => $app->id,
                            'description' => $line,
                            'status' => 'pending',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
                foreach (array_chunk($rows, 200) as $batch) {
                    DB::table('app_corrections')->insert($batch);
                }
            });
    }

    /**
     * The corrections written in a free text: one per non-empty line, without the list marker.
     *
     * A marker is "-", "*", "•", "·", "–" or "—", or a number of up to three digits followed by "." or ")" and,
     * in every case, by a space. Without that space the text is kept as it is ("-5% de error", "1.5 meses").
     * A line that is only a marker is dropped.
     *
     * @return list<string>
     */
    public function splitLines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim((string) preg_replace('/^\s*(?:[-*•·–—]|\d{1,3}[.)])(?:\s+|$)/u', '', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
};
