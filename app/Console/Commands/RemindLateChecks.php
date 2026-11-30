<?php

namespace App\Console\Commands;

use App\Mail\GestionIa\LateChecksNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queues the Gestión IA reminders (24 h) and escalations (48 h) of checks still pending. Scheduled hourly; safe to run any
 * number of times: a check is reminded once and escalated once. Prints counts only, never an address.
 * See App\Mail\GestionIa\LateChecksNotifier.
 */
#[Signature('gestion-ia:remind')]
#[Description('Remind checks pending for 24 h to their role and escalate those pending for 48 h to the owner')]
class RemindLateChecks extends Command
{
    public function handle(LateChecksNotifier $notifier): int
    {
        $totals = $notifier->run();

        $this->line(sprintf(
            'Gestión IA: %d reminder e-mail(s) for %d check(s), %d escalation e-mail(s) for %d check(s), %d delivery(ies) failed.',
            $totals['reminder_emails'],
            $totals['reminded_checks'],
            $totals['escalation_emails'],
            $totals['escalated_checks'],
            $totals['failed'],
        ));

        return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
