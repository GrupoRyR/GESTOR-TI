<?php

namespace App\Mail\GestionIa;

use App\Mail\Outbox\Outbox;
use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reminds and escalates the checks still pending (run hourly by `gestion-ia:remind`).
 *
 * Each pending check is late from the moment Tracker received it or reopened it ({@see self::lateSince()}): the
 * delivery's `created_at`, or the time of the check's latest `reset` history entry when that is later. `deployed_at`,
 * which the caller sends, plays no part, so a backdated or future-dated delivery is late 24 h after its receipt. The marks
 * below apply per check: a check reset on an old delivery waits its own 24 h and 48 h. Only open deliveries of a good
 * deployment count: a closed or rolled-back one is never reminded.
 *
 * - 24 h, `reminded_at` empty → one e-mail per person per delivery and round (kind gia_reminder, dedupe
 *   `remind:{deploymentId}:{round}`) listing only that person's late checks: the members of the check's role, except a
 *   check made for a request, which reaches its requester only. `reminded_at` is set on those checks.
 * - 48 h, `escalated_at` empty → one e-mail per admin per delivery and round (kind gia_escalation, dedupe
 *   `escalate:{deploymentId}:{round}`) listing the late checks with their roles and hours. `escalated_at` is set. A
 *   check that reaches 48 h without ever being reminded (the cron was down) gets both, the reminder first.
 * - The stamps are set even when nobody can receive the e-mail (a role without members, no admins): a check is reminded
 *   or escalated once, never retried every hour.
 * - The round is the id of the latest `reset` history entry of the checks being sent (0 when none was ever reset). An
 *   admin's reset clears both stamps, so the check is reminded and escalated again under a new key; a retried run of
 *   the same round picks the same checks and the same key, and sends nothing twice.
 *
 * Each delivery runs in its own transaction with the delivery and its pending checks locked, so two runs at once never
 * double-send (the dedupe keys refuse a duplicate anyway). The outbox rows and the stamps commit or roll back together.
 * A failure (rendering or database) rolls that delivery back, is logged with its class only, and the next run retries it.
 */
final class LateChecksNotifier
{
    public const REMIND_HOURS = 24;

    public const ESCALATE_HOURS = 48;

    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @return array{reminder_emails: int, reminded_checks: int, escalation_emails: int, escalated_checks: int, failed: int}
     */
    public function run(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $totals = ['reminder_emails' => 0, 'reminded_checks' => 0, 'escalation_emails' => 0, 'escalated_checks' => 0, 'failed' => 0];

        foreach ($this->candidates($now) as $deploymentId) {
            try {
                $done = DB::transaction(fn (): array => $this->settle((int) $deploymentId, $now));
            } catch (Throwable $e) {
                Log::error('Gestión IA late checks not settled for a delivery; the next run retries it.', [
                    'deployment_id' => $deploymentId,
                    'exception' => $e::class,
                ]);
                $totals['failed']++;

                continue;
            }

            foreach ($done as $key => $count) {
                $totals[$key] += $count;
            }
        }

        return $totals;
    }

    /**
     * The open, good deliveries received at least 24 h ago with a pending check not yet reminded or escalated. A check
     * reset since then may still be too recent; {@see self::settle()} decides per check.
     *
     * @return Collection<int, int>
     */
    private function candidates(CarbonImmutable $now): Collection
    {
        $cutoff = $now->subHours(self::REMIND_HOURS);

        return Deployment::query()
            ->where('status', Deployment::STATUS_OPEN)
            ->where('result', Deployment::RESULT_OK)
            ->where('created_at', '<=', $cutoff)
            ->whereHas('checks', fn (Builder $query) => $query->where('status', DeploymentCheck::STATUS_PENDING)
                ->where(fn (Builder $query) => $query->whereNull('reminded_at')->orWhereNull('escalated_at')))
            ->orderBy('id')
            ->pluck('id');
    }

    /**
     * @return array{reminder_emails: int, reminded_checks: int, escalation_emails: int, escalated_checks: int}
     */
    private function settle(int $deploymentId, CarbonImmutable $now): array
    {
        $done = ['reminder_emails' => 0, 'reminded_checks' => 0, 'escalation_emails' => 0, 'escalated_checks' => 0];

        // Read again under the lock: the delivery may have closed since it was listed.
        $deployment = Deployment::query()
            ->whereKey($deploymentId)
            ->where('status', Deployment::STATUS_OPEN)
            ->where('result', Deployment::RESULT_OK)
            ->lockForUpdate()
            ->first();

        if ($deployment === null || $deployment->created_at === null) {
            return $done;
        }

        $pending = $deployment->checks()->where('status', DeploymentCheck::STATUS_PENDING)->with('role')->lockForUpdate()->get();
        $since = self::lateSince($deployment, $pending);
        $lateFor = fn (DeploymentCheck $check, int $hours): bool => $now->getTimestamp() - $since[$check->getKey()]->getTimestamp() >= $hours * 3600;

        $remind = $pending->filter(fn (DeploymentCheck $check) => $check->reminded_at === null && $lateFor($check, self::REMIND_HOURS))->values();
        $escalate = $pending->filter(fn (DeploymentCheck $check) => $check->escalated_at === null && $lateFor($check, self::ESCALATE_HOURS))->values();

        if ($remind->isEmpty() && $escalate->isEmpty()) {
            return $done;
        }

        $app = $deployment->app()->firstOrFail();
        $base = GiaMail::base();

        if ($remind->isNotEmpty()) {
            $done['reminder_emails'] = $this->remind($deployment, $app, $remind, $base);
            $done['reminded_checks'] = $this->stamp($remind, 'reminded_at', $now);
        }

        if ($escalate->isNotEmpty()) {
            $done['escalation_emails'] = $this->escalate($deployment, $app, $escalate, $since, $now, $base);
            $done['escalated_checks'] = $this->stamp($escalate, 'escalated_at', $now);
        }

        return $done;
    }

    /**
     * @param  Collection<int, DeploymentCheck>  $checks
     */
    private function remind(Deployment $deployment, TrackedApp $app, Collection $checks, string $base): int
    {
        $byPerson = [];
        $roleMembers = [];

        foreach ($checks as $check) {
            if ($check->app_request_id !== null) {
                // A requester's check is that person's: never the rest of the role.
                $request = AppRequest::query()->find($check->app_request_id);
                $addresses = $request === null ? [] : array_slice(GiaAudience::requesterAddresses($request), 0, 1);
            } elseif ($check->project_role_id !== null) {
                $roleId = (int) $check->project_role_id;
                $addresses = $roleMembers[$roleId] ??= array_keys(GiaAudience::membersOf([$roleId]));
            } else {
                $addresses = [];
            }

            foreach ($addresses as $email) {
                $byPerson[$email][] = $check;
            }
        }

        ksort($byPerson);
        $key = 'remind:'.$deployment->getKey().':'.self::round($checks);
        $sent = 0;
        foreach ($byPerson as $email => $own) {
            $mail = ReminderEmail::build($deployment, $app, collect($own), $base);
            $row = $this->outbox->enqueue(OutboundEmail::KIND_GIA_REMINDER, $key, $email, $mail->subject, $mail->html, $mail->headers);
            $sent += $row === null ? 0 : 1;
        }

        return $sent;
    }

    /**
     * @param  Collection<int, DeploymentCheck>  $checks
     * @param  array<int, CarbonInterface>  $since  when each check started being late, by check id
     */
    private function escalate(Deployment $deployment, TrackedApp $app, Collection $checks, array $since, CarbonImmutable $now, string $base): int
    {
        $owners = GiaAudience::owners();
        if ($owners === []) {
            return 0;
        }

        $mail = EscalationEmail::build($deployment, $app, $checks, $since, $now, $base);
        $key = 'escalate:'.$deployment->getKey().':'.self::round($checks);
        $sent = 0;
        foreach ($owners as $email) {
            $row = $this->outbox->enqueue(OutboundEmail::KIND_GIA_ESCALATION, $key, $email, $mail->subject, $mail->html, $mail->headers);
            $sent += $row === null ? 0 : 1;
        }

        return $sent;
    }

    /**
     * When each check starts being late: the delivery's receipt (`created_at`), or the check's latest `reset` history
     * entry when that is later. One query for all the checks. Never `deployed_at`, which the caller sends.
     *
     * @param  Collection<int, DeploymentCheck>  $checks  checks of this delivery
     * @return array<int, CarbonInterface> by check id
     */
    public static function lateSince(Deployment $deployment, Collection $checks): array
    {
        $received = CarbonImmutable::instance($deployment->created_at);
        $type = (new DeploymentCheck)->getMorphClass();

        $resets = $checks->isEmpty() ? collect() : AuditEntry::query()
            ->whereIn('id', AuditEntry::query()
                ->selectRaw('max(id)')
                ->where('auditable_type', $type)
                ->whereIn('auditable_id', $checks->modelKeys())
                ->where('event', 'reset')
                ->groupBy('auditable_id'))
            ->get(['id', 'auditable_id', 'created_at'])
            ->keyBy('auditable_id');

        $since = [];
        foreach ($checks as $check) {
            $reset = $resets->get($check->getKey())?->created_at;
            $since[$check->getKey()] = $reset !== null && $reset->greaterThan($received) ? CarbonImmutable::instance($reset) : $received;
        }

        return $since;
    }

    /**
     * The round of a reminder or an escalation: the id of the latest `reset` history entry of these checks, 0 when none
     * was ever reset. Deterministic, so a retried run of the same round gets the same dedupe key.
     *
     * @param  Collection<int, DeploymentCheck>  $checks
     */
    private static function round(Collection $checks): int
    {
        return (int) AuditEntry::query()
            ->where('auditable_type', (new DeploymentCheck)->getMorphClass())
            ->whereIn('auditable_id', $checks->modelKeys())
            ->where('event', 'reset')
            ->max('id');
    }

    /**
     * Stamps the checks without touching `updated_at`: a reminder is not a change of the check.
     *
     * @param  Collection<int, DeploymentCheck>  $checks
     */
    private function stamp(Collection $checks, string $column, CarbonImmutable $now): int
    {
        foreach ($checks as $check) {
            $check->timestamps = false;
            $check->forceFill([$column => $now])->save();
        }

        return $checks->count();
    }
}
