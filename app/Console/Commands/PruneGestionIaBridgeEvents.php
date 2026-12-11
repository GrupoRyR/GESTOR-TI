<?php

namespace App\Console\Commands;

use App\Support\GestionIa\BridgeEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes the Gestión IA bridge change events older than 30 days (contract 1.5), keeping the newest one so the cursor of
 * `GET /bridge/changes` never goes back. Scheduled daily; safe to run any number of times. Prints the count only.
 * See App\Support\GestionIa\BridgeEvents.
 */
#[Signature('gestion-ia:bridge-events-prune')]
#[Description('Delete the Gestión IA bridge change events older than the retention (30 days)')]
class PruneGestionIaBridgeEvents extends Command
{
    public function handle(): int
    {
        $deleted = BridgeEvents::prune();

        $this->line(sprintf('Gestión IA bridge events: %d older than %d days deleted.', $deleted, BridgeEvents::retentionDays()));

        return self::SUCCESS;
    }
}
