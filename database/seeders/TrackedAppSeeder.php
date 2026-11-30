<?php

namespace Database\Seeders;

use App\Models\Correction;
use App\Models\Person;
use App\Models\TrackedApp;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TrackedAppSeeder extends Seeder
{
    /**
     * Initial load only: loads the inventory and its known overlaps into an
     * EMPTY apps table. When any app exists it writes nothing, so a later
     * `db:seed` can never overwrite status, progress or priority entered in the
     * app, nor collide with the unique `priority_rank`.
     *
     * Columns are assigned explicitly (not mass-assigned) because the priority
     * columns are guarded on the model.
     */
    public function run(): void
    {
        if (TrackedApp::query()->exists()) {
            return;
        }

        /** @var list<array<string, mixed>> $inventory */
        $inventory = require __DIR__.'/data/apps.php';

        // The initial load is not a user change: without events no audit entry is written, so 23
        // "created" rows do not bury the first real change of every app. The seeder only runs
        // against an empty table, and later edits are audited as usual.
        TrackedApp::withoutEvents(fn () => DB::transaction(function () use ($inventory) {
            $overlaps = [];

            foreach ($inventory as $row) {
                $overlaps[$row['code']] = $row['overlaps'] ?? [];
                $corrections = $row['corrections'] ?? [];
                unset($row['overlaps'], $row['corrections']);

                $row['name'] = self::cleanName($row['name']);

                $app = (new TrackedApp)->forceFill($row);
                $app->save();

                // The responsible of the inventory is a choice of the dropdown too (the catalog migration seeded
                // the existing owners of a database that already had apps; a fresh load adds them here).
                if (is_string($row['owner_name'] ?? null) && trim($row['owner_name']) !== '') {
                    Person::ensure($row['owner_name']);
                }

                // Pending corrections, one row each; created by the system, like the rest of the initial load.
                foreach ($corrections as $description) {
                    $correction = new Correction(['description' => $description]);
                    $correction->app_id = $app->getKey();
                    $correction->status = Correction::STATUS_PENDING;
                    $correction->save();
                }
            }

            foreach ($overlaps as $code => $others) {
                foreach ($others as $otherCode) {
                    TrackedApp::query()->where('code', $code)->firstOrFail()
                        ->markOverlap(TrackedApp::query()->where('code', $otherCode)->firstOrFail());
                }
            }
        }));
    }

    /**
     * Strips the stray ordinal mark (and spaces) the old artifact put before some names.
     */
    public static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/^[\s\x{00BA}\x{00B0}]+/u', '', $name));
    }
}
