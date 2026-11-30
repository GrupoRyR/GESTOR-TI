<?php

namespace Database\Seeders;

use App\Models\NotificationRecipient;
use Illuminate\Database\Seeder;

class NotificationRecipientSeeder extends Seeder
{
    /**
     * The people who receive both e-mails. Idempotent: matches by kind + e-mail, creates what
     * is missing as active, and never changes an existing row, so a recipient an operator
     * switched off stays off when this runs again.
     */
    public function run(): void
    {
        $kinds = [NotificationRecipient::KIND_NEW_APP, NotificationRecipient::KIND_DAILY_DIGEST];
        $emails = ['elena.ramos@segurex.com', 'jorge.cano@segurex.com'];

        foreach ($kinds as $kind) {
            foreach ($emails as $email) {
                NotificationRecipient::query()->firstOrCreate(
                    ['kind' => $kind, 'email' => $email],
                    ['active' => true],
                );
            }
        }
    }
}
