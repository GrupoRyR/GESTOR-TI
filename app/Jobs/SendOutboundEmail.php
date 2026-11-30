<?php

namespace App\Jobs;

use App\Mail\Graph\GraphMailClient;
use App\Mail\Graph\GraphMailConfigurationException;
use App\Mail\Graph\GraphMessage;
use App\Mail\Graph\GraphPermanentException;
use App\Mail\Graph\GraphTransientException;
use App\Models\OutboundEmail;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one outbox row through Microsoft Graph.
 *
 * Delivery state lives in the row, not in the queue: the queue's own retry is switched
 * off ($tries = 1) and this job re-queues itself, with a delay, after a transient failure.
 * Claiming the row is one atomic UPDATE, so duplicate dispatches (a retried producer, the
 * flush command, a delayed copy) can never send the same message twice.
 *
 * Retry policy: up to MAX_ATTEMPTS attempts; the wait before the next one is the larger of the
 * server's Retry-After (capped at one hour) and 1, 5, 15, 60, 60 minutes. A permanent error fails
 * the row at once.
 *
 * Problems an operator fixes in the environment never fail a row: a missing or invalid setting leaves
 * it untouched (pending, no attempt used), and rejected credentials (Entra invalid_client, or a 401 that
 * survives a token refresh) park it for HELD_SECONDS. Once the .env is fixed the backlog goes out by itself.
 * While Graph mail is disabled the row simply stays pending.
 */
final class SendOutboundEmail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const MAX_ATTEMPTS = 6;

    /** Minutes to wait after the 1st, 2nd, 3rd... failed attempt; the last value repeats. */
    private const BACKOFF_MINUTES = [1, 5, 15, 60];

    private const MAX_RETRY_AFTER_SECONDS = 3600;

    private const MAX_ERROR_LENGTH = 500;

    /** How long a row waits after the credentials were rejected: the secret has to be fixed by a person. */
    private const HELD_SECONDS = 21600;

    /** Delay before the single re-queue made by failed(). */
    private const REQUEUE_SECONDS = 60;

    /** The row carries the retry state; the queue must not run this job a second time on its own. */
    public int $tries = 1;

    /**
     * @param  bool  $redispatched  true for the copy queued by failed(), which must not queue another
     */
    public function __construct(
        public readonly int $outboundEmailId,
        public readonly bool $redispatched = false,
    ) {
        // Queued only once the transaction that wrote the row has committed.
        $this->afterCommit = true;
    }

    public function handle(GraphMailClient $client): void
    {
        if (config('graph.enabled') !== true) {
            // Not an error: enabling Graph later (and running mail:flush-outbox) sends the backlog.
            Log::info('Outbound e-mail not sent: Graph mail is disabled, the row stays pending.', [
                'outbound_email_id' => $this->outboundEmailId,
            ]);

            return;
        }

        // Validate before claiming: a settings mistake must not use up an attempt or touch the row.
        try {
            $client->assertConfigured();
        } catch (GraphMailConfigurationException $e) {
            $this->logHeldForConfiguration($e);

            return;
        }

        $row = $this->claim();

        if ($row === null) {
            return;
        }

        try {
            $client->sendMail(new GraphMessage($row->recipient, $row->subject, $row->body_html, $row->headers ?? []));
        } catch (GraphTransientException $e) {
            $this->retryLater($row, $e);

            return;
        } catch (GraphMailConfigurationException $e) {
            // The settings changed between the check and the call: same as an invalid configuration.
            $this->release($row, 'Graph no configurado ('.$e->getMessage().')');
            $this->logHeldForConfiguration($e);

            return;
        } catch (GraphPermanentException $e) {
            if ($e->status === 401 || $e->graphCode === 'invalid_client') {
                $this->holdForCredentials($row, $e);

                return;
            }

            $this->markFailed($row, 'Error permanente: '.$e->getMessage(), $e->status, $e->graphCode);

            return;
        } catch (Throwable $e) {
            // A bug, not a Graph answer. Park the row (it would otherwise stay "sending" forever)
            // and let the queue record the failure too. Only the class name is stored.
            $this->markFailed($row, 'Error inesperado ('.$e::class.')');

            throw $e;
        }

        $row->status = OutboundEmail::STATUS_SENT;
        $row->sent_at = now();
        $row->available_at = null;
        $row->last_error = null;
        $row->save();
    }

    /**
     * Last resort when the queue gives up on the job. Logs the row id and the error class only:
     * never a recipient, a body or a secret.
     */
    public function failed(Throwable $exception): void
    {
        Log::error('Outbound e-mail job failed.', [
            'outbound_email_id' => $this->outboundEmailId,
            'exception' => $exception::class,
        ]);

        // A worker killed before it could claim leaves the row pending with no job behind it: queue
        // one more copy (never a chain of them). Any other state is not ours to touch.
        if ($this->redispatched) {
            return;
        }

        try {
            $stillPending = OutboundEmail::query()
                ->whereKey($this->outboundEmailId)
                ->where('status', OutboundEmail::STATUS_PENDING)
                ->exists();

            if ($stillPending) {
                self::dispatch($this->outboundEmailId, true)->delay(now()->addSeconds(self::REQUEUE_SECONDS));
            }
        } catch (Throwable) {
            // The database is probably the reason we are here; mail:flush-outbox will pick the row up.
        }
    }

    /**
     * Atomically takes the row: pending and due becomes sending, and the attempt is counted.
     * Whoever gets zero affected rows lost the race (or the row is not theirs to send) and stops.
     */
    private function claim(): ?OutboundEmail
    {
        $claimed = OutboundEmail::query()
            ->whereKey($this->outboundEmailId)
            ->where('status', OutboundEmail::STATUS_PENDING)
            ->where(fn ($query) => $query->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->update([
                'status' => OutboundEmail::STATUS_SENDING,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        return $claimed === 1 ? OutboundEmail::query()->find($this->outboundEmailId) : null;
    }

    private function retryLater(OutboundEmail $row, GraphTransientException $e): void
    {
        if ($row->attempts >= self::MAX_ATTEMPTS) {
            $this->markFailed($row, 'Se agotaron los reintentos. '.$e->getMessage(), $e->status, $e->graphCode);

            return;
        }

        $backoff = self::BACKOFF_MINUTES[min($row->attempts, count(self::BACKOFF_MINUTES)) - 1] * 60;
        $hint = min($e->retryAfterSeconds ?? 0, self::MAX_RETRY_AFTER_SECONDS);

        $row->status = OutboundEmail::STATUS_PENDING;
        $row->available_at = now()->addSeconds(max($backoff, $hint));
        $row->last_error = $this->clip('Error temporal: '.$e->getMessage());
        $row->save();

        // The row is the source of truth for "when"; this delayed job is only the nudge.
        // If it is lost, mail:flush-outbox picks the row up once it is due.
        self::dispatch($row->id)->delay($row->available_at);
    }

    /**
     * Gives up on the row. A failure nobody is told about is the worst kind, so it is logged with
     * the row id, kind, HTTP status and Graph error code only: never the recipient, subject, body, token or secret.
     */
    private function markFailed(OutboundEmail $row, string $error, ?int $status = null, ?string $graphCode = null): void
    {
        $row->status = OutboundEmail::STATUS_FAILED;
        $row->last_error = $this->clip($error);
        $row->save();

        Log::error('Outbound e-mail failed permanently.', [
            'outbound_email_id' => $row->id,
            'kind' => $row->kind,
            'status' => $status,
            'graph_code' => $graphCode,
        ]);
    }

    /**
     * Rejected credentials: retrying every few minutes only hammers Entra. Park the row for HELD_SECONDS
     * (it does not use up an attempt) and log one error so someone fixes the secret.
     */
    private function holdForCredentials(OutboundEmail $row, GraphPermanentException $e): void
    {
        $this->release($row, 'Credenciales rechazadas: '.$e->getMessage(), now()->addSeconds(self::HELD_SECONDS));

        Log::error('Outbound e-mail held: Graph rejected the credentials, fix GRAPH_CLIENT_SECRET.', [
            'outbound_email_id' => $row->id,
            'status' => $e->status,
            'graph_code' => $e->graphCode,
        ]);

        self::dispatch($row->id)->delay($row->available_at);
    }

    /**
     * Puts a claimed row back to pending without counting the attempt.
     */
    private function release(OutboundEmail $row, string $error, ?DateTimeInterface $availableAt = null): void
    {
        $row->status = OutboundEmail::STATUS_PENDING;
        $row->attempts = max(0, $row->attempts - 1);
        $row->available_at = $availableAt ?? now()->addSeconds(self::HELD_SECONDS);
        $row->last_error = $this->clip($error);
        $row->save();
    }

    private function logHeldForConfiguration(GraphMailConfigurationException $e): void
    {
        Log::warning('Outbound e-mail held: Graph mail is not configured.', [
            'outbound_email_id' => $this->outboundEmailId,
            'setting' => $e->setting,
        ]);
    }

    private function clip(string $text): string
    {
        return mb_substr($text, 0, self::MAX_ERROR_LENGTH);
    }
}
