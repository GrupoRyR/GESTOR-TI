<?php

namespace App\Console\Commands;

use App\Models\NotificationRecipient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Read-only: shows who receives which e-mail, so the operator can confirm what is configured.
 */
#[Signature('recipients:list')]
#[Description('List the notification recipients (read-only)')]
class ListRecipients extends Command
{
    public function handle(): int
    {
        $recipients = NotificationRecipient::query()->orderBy('kind')->orderBy('email')->get();

        if ($recipients->isEmpty()) {
            $this->warn('No notification recipients are configured. Run: php artisan db:seed --class=NotificationRecipientSeeder');

            return self::SUCCESS;
        }

        $this->table(
            ['Kind', 'E-mail', 'Active'],
            $recipients->map(fn (NotificationRecipient $recipient) => [
                $recipient->kind,
                $recipient->email,
                $recipient->active ? 'yes' : 'no',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
