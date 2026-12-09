<?php

namespace App\Console\Commands;

use App\Support\GestionIa\ProgressHistory;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Stores this week's photo of the progress board (Gestión IA G6b): the percent and light of each active office and the
 * progress and status of each active milestone. Scheduled Fridays 18:00 Bogotá; safe to run any number of times: a second
 * run the same ISO week changes nothing. Prints the week and the counts only, never a text of the hub.
 * See App\Support\GestionIa\ProgressHistory.
 */
#[Signature('gestion-ia:progress-snapshot')]
#[Description('Store this week\'s progress of every active office and milestone of the Gestión IA board (once per week)')]
class SnapshotGestionIaProgress extends Command
{
    public function handle(): int
    {
        $result = ProgressHistory::snapshot();

        $this->line(sprintf(
            'Gestión IA progress snapshot, week of %s: %d stored, %d already there.',
            $result['week'],
            $result['stored'],
            $result['kept'],
        ));

        return self::SUCCESS;
    }
}
