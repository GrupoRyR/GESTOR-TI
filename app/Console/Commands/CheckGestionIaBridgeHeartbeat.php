<?php

namespace App\Console\Commands;

use App\Mail\GestionIa\BridgeSilenceNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The hub's heartbeat (Gestión IA contract 1.5): e-mails the owners once per outage when the hub stopped calling
 * `GET /bridge/changes` for 15 minutes in working hours. Scheduled every 5 minutes; safe to run any number of times.
 * Prints the result and the number of e-mails only, never an address. See App\Mail\GestionIa\BridgeSilenceNotifier.
 */
#[Signature('gestion-ia:bridge-heartbeat')]
#[Description('E-mail the Gestión IA owners once when the hub stops calling the change feed in working hours')]
class CheckGestionIaBridgeHeartbeat extends Command
{
    public function handle(BridgeSilenceNotifier $notifier): int
    {
        $result = $notifier->run();

        $this->line(sprintf('Gestión IA bridge heartbeat: %s (%d e-mails).', $result['result'], $result['emails']));

        return $result['result'] === BridgeSilenceNotifier::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
