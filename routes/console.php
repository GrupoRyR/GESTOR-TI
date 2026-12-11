<?php

use App\Mail\Digest\DigestSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Safety net for the outbox: queues pending e-mails that are due (a lost queue job, a retry whose delayed job
// vanished, a backlog after Graph was enabled or its credentials fixed). Does nothing while Graph mail is
// disabled or misconfigured. The lock expires after 10 minutes so a crashed run cannot block it for a day.
Schedule::command('mail:flush-outbox')->everyFiveMinutes()->withoutOverlapping(10);

// The daily digest of changes. The time is editable by an admin (settings table, default DIGEST_TIME, 06:00), so the
// event runs every minute and the `when()` filter decides. The filter runs only when `schedule:run` evaluates the event,
// never while this file is loaded at boot (`artisan migrate` runs before the settings table exists, and a database
// outage must not break booting). Due = the Bogota clock is within 120 minutes after the configured HH:MM, today has
// not been attempted and no digest was queued today; it covers everything recorded since the previous digest and does
// nothing on a day without changes.
// See App\Mail\Digest\DigestSchedule and config/digest.php.
Schedule::command('digest:send')
    ->everyMinute()
    ->timezone(DigestSchedule::TIMEZONE)
    ->withoutOverlapping(10)
    // Read only: Laravel asks this BEFORE the overlap rejection, so it must not consume anything.
    ->when(fn () => DigestSchedule::dueNow())
    // Runs only when the event really starts: this is where today's attempt is recorded.
    ->before(fn () => DigestSchedule::markAttempt());

// Replies by e-mail: reads the service mailbox and turns valid replies into comments. It is cheap while
// GRAPH_INBOUND_ENABLED is false (no HTTP call at all), so it is always scheduled. The lock expires after 5
// minutes so a crashed run cannot block it for long. See App\Console\Commands\PollReplies.
Schedule::command('mail:poll-replies')->everyMinute()->withoutOverlapping(5);

// Gestión IA reminders: a check still pending 24 h after its delivery is reminded once to its role (a request's check to
// its requester only) and at 48 h escalated once to the owner (every admin). Hourly, so a check waits at most 1 h past
// each mark. Idempotent: `reminded_at` and `escalated_at` are set in the transaction that queues the e-mails, and the
// dedupe keys refuse a repeat. Bogota time, as the app. The lock expires after 30 minutes so a crashed run cannot block
// the next hours. See App\Mail\GestionIa\LateChecksNotifier.
Schedule::command('gestion-ia:remind')->hourly()->timezone('America/Bogota')->withoutOverlapping(30);

// Gestión IA owner digest (G4b): Mondays 08:00 Bogotá, one e-mail to the owner of «Mis pendientes» with the count of easy
// and total pending tasks and a link, never a task's text. Nothing without an owner who is still an Admin or when nothing
// is pending; the dedupe key `owner-tasks:{ISO year}-W{week}` keeps it to one per week. The lock expires after 30 minutes.
// See App\Mail\GestionIa\OwnerTasksNotifier.
Schedule::command('gestion-ia:owner-digest')->weeklyOn(1, '08:00')->timezone('America/Bogota')->withoutOverlapping(30);

// Gestión IA progress history (G6b): Fridays 18:00 Bogotá, the week's photo of the progress board (each active office's
// percent and light, each active milestone's progress and status), so the «Progreso» screens show the trend. Idempotent
// per ISO week: the first run of a week wins and a second one changes nothing. The lock expires after 30 minutes.
// See App\Support\GestionIa\ProgressHistory.
Schedule::command('gestion-ia:progress-snapshot')->weeklyOn(5, '18:00')->timezone('America/Bogota')->withoutOverlapping(30);

// Gestión IA bridge change events (contract 1.5): daily at 03:30 Bogotá, delete the events older than 30 days that
// `GET /api/v1/gestion-ia/bridge/changes` counts, always keeping the newest one so the hub's cursor never goes back.
// Idempotent. The lock expires after 30 minutes. See App\Support\GestionIa\BridgeEvents.
Schedule::command('gestion-ia:bridge-events-prune')->dailyAt('03:30')->timezone('America/Bogota')->withoutOverlapping(30);

// Gestión IA bridge heartbeat (contract 1.5): every 5 minutes, once the hub has called `GET /bridge/changes`, the owners
// (every admin) get one e-mail per outage when it stays silent for 15 minutes inside working hours (Monday to Friday,
// 08:00 to 18:00 Bogotá by default, config/gestion_ia.php). A new call re-arms it. The lock expires after 10 minutes.
// See App\Mail\GestionIa\BridgeSilenceNotifier.
Schedule::command('gestion-ia:bridge-heartbeat')->everyFiveMinutes()->withoutOverlapping(10);

// Housekeeping of the inbound ledger: rows older than 90 days.
Schedule::command('mail:prune-inbound')->weekly();
