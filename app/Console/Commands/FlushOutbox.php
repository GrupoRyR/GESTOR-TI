<?php

namespace App\Console\Commands;

use App\Jobs\SendOutboundEmail;
use App\Mail\Graph\GraphMailClient;
use App\Mail\Graph\GraphMailConfigurationException;
use App\Models\OutboundEmail;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Queues the sender for every pending outbox row that is due: the cron-friendly way to
 * retry after downtime, after a lost queue job, or after Graph mail was switched on.
 * Safe to run at any time and as often as wanted: the sender claims each row atomically.
 */
#[Signature('mail:flush-outbox {--limit=100 : Most rows to queue in one run}')]
#[Description('Queue the sender for pending outbound e-mails that are due')]
class FlushOutbox extends Command
{
    /** A row "sending" for longer than this was probably left behind by a crashed worker. */
    private const STUCK_AFTER_MINUTES = 30;

    public function handle(GraphMailClient $client): int
    {
        $limit = (string) $this->option('limit');

        if (preg_match('/^[1-9][0-9]*$/', $limit) !== 1) {
            $this->error('--limit must be a positive integer.');

            return self::FAILURE;
        }

        $this->warnAboutStuckRows();

        if (config('graph.enabled') !== true) {
            $this->warn('Graph mail is disabled (GRAPH_MAIL_ENABLED is not true): nothing was queued, pending rows keep waiting.');

            return self::SUCCESS;
        }

        try {
            $client->assertConfigured();
        } catch (GraphMailConfigurationException $e) {
            $this->warn("Graph mail is not configured ({$e->setting}): nothing was queued, pending rows keep waiting.");

            return self::SUCCESS;
        }

        $ids = OutboundEmail::query()
            ->where('status', OutboundEmail::STATUS_PENDING)
            ->where(fn ($query) => $query->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('id')
            ->limit((int) $limit)
            ->pluck('id');

        foreach ($ids as $id) {
            SendOutboundEmail::dispatch($id);
        }

        $this->info("Queued {$ids->count()} pending e-mail(s).");

        return self::SUCCESS;
    }

    /**
     * Never resent automatically: the message may or may not have left, and resending could duplicate it.
     */
    private function warnAboutStuckRows(): void
    {
        $stuck = OutboundEmail::query()
            ->where('status', OutboundEmail::STATUS_SENDING)
            ->where('updated_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))
            ->count();

        if ($stuck > 0) {
            $this->warn("{$stuck} row(s) have been in \"sending\" for more than ".self::STUCK_AFTER_MINUTES.' minutes (a worker probably died). They are not retried automatically; check whether the message was delivered.');
        }
    }
}
