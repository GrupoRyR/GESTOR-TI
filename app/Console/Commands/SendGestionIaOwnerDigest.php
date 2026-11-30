<?php

namespace App\Console\Commands;

use App\Mail\GestionIa\OwnerTasksNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queues the owner's weekly count of pending tasks (Gestión IA G4b). Scheduled Mondays 08:00 Bogotá; safe to run any
 * number of times: one e-mail per ISO week. Prints the result and the counts only, never an address or a task.
 * See App\Mail\GestionIa\OwnerTasksNotifier.
 */
#[Signature('gestion-ia:owner-digest')]
#[Description('E-mail the owner of «Mis pendientes» the weekly count of easy and total pending tasks')]
class SendGestionIaOwnerDigest extends Command
{
    public function handle(OwnerTasksNotifier $notifier): int
    {
        $result = $notifier->run();

        $this->line(sprintf(
            'Gestión IA owner digest: %s (%d easy of %d pending).',
            $result['result'],
            $result['easy'],
            $result['pending'],
        ));

        return $result['result'] === OwnerTasksNotifier::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
