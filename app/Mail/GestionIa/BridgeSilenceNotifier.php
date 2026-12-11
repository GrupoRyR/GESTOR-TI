<?php

namespace App\Mail\GestionIa;

use App\Mail\Outbox\Outbox;
use App\Models\GestionIaToken;
use App\Models\OutboundEmail;
use App\Support\GestionIa\BridgeHeartbeat;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The hub's heartbeat (contract 1.5, run by `gestion-ia:bridge-heartbeat` every 5 minutes): when the active bridge token
 * has called `GET /bridge/changes` at least once and then stays silent for 15 minutes inside working hours, every owner
 * (every Tracker Admin, GiaAudience::owners()) gets one e-mail saying since when. One e-mail per outage; the next call
 * re-arms it.
 *
 * - Not armed until the hub's vigía has called the route once (`changes_seen_at`), so nothing is sent before it exists.
 *   Only active bridge tokens count: revoking the token silences the heartbeat.
 * - Silence counts inside working hours only (BridgeHeartbeat): it is measured from the later of the last call and the
 *   start of today's window, so a PC that was off overnight gets 15 minutes after the window opens.
 * - One per outage: `silence_alerted_at` is set in the transaction that queues the e-mails; an outage is new when the last
 *   call is later than it. The dedupe key `bridge-silent:{token id}:{last call}` refuses a repeat as well.
 * - Without an owner nothing is marked, so the next run tries again. A failure is logged with its class only.
 */
final class BridgeSilenceNotifier
{
    public const QUEUED = 'queued';

    public const NOT_ARMED = 'not_armed';

    public const OUT_OF_HOURS = 'out_of_hours';

    public const CALLING = 'calling';

    public const ALREADY_SENT = 'already_sent';

    public const NO_OWNER = 'no_owner';

    public const FAILED = 'failed';

    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @return array{result: string, emails: int}
     */
    public function run(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());

        $token = GestionIaToken::query()
            ->where('scope', GestionIaToken::SCOPE_BRIDGE)
            ->whereNull('revoked_at')
            ->whereNotNull('changes_seen_at')
            ->orderByDesc('changes_seen_at')
            ->first();

        if ($token === null) {
            return ['result' => self::NOT_ARMED, 'emails' => 0];
        }

        $windowStart = BridgeHeartbeat::windowStart($now);
        if ($windowStart === null) {
            return ['result' => self::OUT_OF_HOURS, 'emails' => 0];
        }

        $lastCall = CarbonImmutable::instance($token->changes_seen_at);
        $silentSince = $lastCall->max($windowStart);
        $minutes = BridgeHeartbeat::silentMinutes();

        if ($silentSince->gt($now->subMinutes($minutes))) {
            return ['result' => self::CALLING, 'emails' => 0];
        }

        if (self::alerted($token)) {
            return ['result' => self::ALREADY_SENT, 'emails' => 0];
        }

        $owners = GiaAudience::owners();
        if ($owners === []) {
            return ['result' => self::NO_OWNER, 'emails' => 0];
        }

        try {
            $queued = DB::transaction(function () use ($token, $lastCall, $minutes, $owners, $now): ?int {
                $locked = GestionIaToken::query()->whereKey($token->getKey())->lockForUpdate()->first();
                if ($locked === null || self::alerted($locked)) {
                    return null;
                }

                $mail = BridgeSilenceEmail::build($lastCall, $minutes, GiaMail::base());
                $key = 'bridge-silent:'.$locked->getKey().':'.$lastCall->getTimestamp();
                $queued = 0;

                foreach ($owners as $email) {
                    $row = $this->outbox->enqueue(OutboundEmail::KIND_GIA_BRIDGE_SILENT, $key, $email, $mail->subject, $mail->html, $mail->headers);
                    $queued += $row === null ? 0 : 1;
                }

                GestionIaToken::query()->whereKey($locked->getKey())->update(['silence_alerted_at' => $now]);

                return $queued;
            });
        } catch (Throwable $e) {
            Log::error('Gestión IA bridge heartbeat e-mail not queued; the next run retries it.', ['exception' => $e::class]);

            return ['result' => self::FAILED, 'emails' => 0];
        }

        return $queued === null
            ? ['result' => self::ALREADY_SENT, 'emails' => 0]
            : ['result' => self::QUEUED, 'emails' => $queued];
    }

    /** Whether the owners already heard about this outage: the last alert is not older than the last call. */
    private static function alerted(GestionIaToken $token): bool
    {
        return $token->silence_alerted_at !== null && $token->changes_seen_at !== null
            && $token->silence_alerted_at->gte($token->changes_seen_at);
    }
}
