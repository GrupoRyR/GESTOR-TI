<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database. The companies are upserted by slug; the
     * app inventory is loaded only into an empty apps table, so running this
     * again never overwrites apps edited in the application. The notification
     * recipients are created when missing and never changed afterwards.
     *
     * Production must still not re-run seeding blindly: run a single seeder
     * on purpose (`db:seed --class=NotificationRecipientSeeder --force`).
     */
    public function run(): void
    {
        $this->call([
            CompanySeeder::class,
            TrackedAppSeeder::class,
            NotificationRecipientSeeder::class,
        ]);
    }
}
