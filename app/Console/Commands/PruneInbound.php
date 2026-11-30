<?php

namespace App\Console\Commands;

use App\Models\InboundMessage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes old rows of the inbound ledger. The ledger is what stops a message from being handled twice,
 * so it is kept far longer than the poller's look-back; at least 7 days are always kept.
 */
#[Signature('mail:prune-inbound {--days=90 : Delete ledger rows received more than this many days ago (at least 7)}')]
#[Description('Delete old rows of the inbound e-mail ledger')]
class PruneInbound extends Command
{
    private const MIN_DAYS = 7;

    public function handle(): int
    {
        $days = (string) $this->option('days');

        if (preg_match('/^[0-9]+$/', $days) !== 1 || (int) $days < self::MIN_DAYS) {
            $this->error('--days must be a whole number of at least '.self::MIN_DAYS.'.');

            return self::FAILURE;
        }

        $deleted = InboundMessage::query()->where('received_at', '<', now()->subDays((int) $days))->delete();

        $this->info("Deleted {$deleted} ledger row(s) received more than {$days} days ago.");

        return self::SUCCESS;
    }
}
