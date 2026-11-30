<?php

namespace App\Console\Commands;

use App\Mail\Digest\DigestCommittedException;
use App\Mail\Digest\DigestEmail;
use App\Mail\Digest\DigestSender;
use App\Mail\Digest\DigestWindow;
use App\Mail\Outbox\Outbox;
use App\Models\DigestRun;
use App\Models\NotificationRecipient;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Queues the daily digest: one e-mail per active `daily_digest` recipient covering the audit_log
 * entries since the previous digest (see DigestWindow for the id watermark, the lag and the cap).
 *
 * With nothing to report, or nobody to send it to, it writes nothing and the watermark does not
 * move, so nothing is lost when a recipient is added later. Otherwise the outbox rows and the
 * digest_runs row are written in ONE transaction (DigestSender): if anything fails, nothing is kept
 * and the next run retries the same window.
 *
 * Only one real run at a time (a cache lock): a manual run during the scheduled one exits cleanly.
 * A dry run takes no lock, so it can be used while a real run is going on.
 */
#[Signature('digest:send {--dry-run : Print the HTML and the counts; write and send nothing} {--lag=60 : Seconds a row must be old before it is included}')]
#[Description('Queue the daily digest of changes since the previous digest')]
class SendDigest extends Command
{
    private const LOCK = 'digest:send';

    /** Seconds the lock lasts if a run dies without releasing it. */
    private const LOCK_SECONDS = 600;

    public function handle(DigestSender $sender): int
    {
        $lag = (string) $this->option('lag');

        if (preg_match('/^[0-9]+$/', $lag) !== 1) {
            $this->error('--lag must be a whole number of seconds (0 or more).');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            return $this->dryRun((int) $lag);
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->line('Another digest:send is already running: nothing was done.');
            Log::info('Digest skipped: another digest:send is already running.');

            return self::SUCCESS;
        }

        try {
            return $this->queueDigest($sender, (int) $lag);
        } finally {
            $lock->release();
        }
    }

    private function queueDigest(DigestSender $sender, int $lag): int
    {
        $window = DigestWindow::resolve($lag);

        if ($window === null) {
            $this->line('No new audit entries since the last digest.');
            Log::info('Digest skipped: no new audit entries since the last digest.');

            return self::SUCCESS;
        }

        $active = NotificationRecipient::activeFor(NotificationRecipient::KIND_DAILY_DIGEST)->pluck('email')->all();
        $recipients = array_values(array_filter($active, fn ($email) => is_string($email) && Outbox::isAcceptableRecipient($email)));
        $invalid = count($active) - count($recipients);

        if ($invalid > 0) {
            // Its own line: "nobody to send to" and "somebody has a typo" are different problems.
            Log::warning("Digest: {$invalid} active daily_digest recipient(s) have an invalid address and are skipped.", ['invalid' => $invalid]);
        }

        if ($recipients === []) {
            $this->line('There are no active daily_digest recipients: nothing was queued and the watermark did not move.');
            Log::info('Digest skipped: no active daily_digest recipients; the watermark did not move.');

            return self::SUCCESS;
        }

        try {
            $queued = $sender->send($window, $recipients);
        } catch (DigestCommittedException $e) {
            // The digest and its outbox rows are saved; only the post-commit queueing failed.
            Log::error('Digest committed, but queueing its jobs failed; mail:flush-outbox will deliver it.', $this->failureContext($e));
            $this->error('The digest was committed (audit ids '.$window->first.' to '.$window->upper.') but queueing its jobs failed. The e-mails are in the outbox: run mail:flush-outbox to deliver them. See the log.');

            return self::FAILURE;
        } catch (Throwable $e) {
            // Everything was rolled back: the watermark is where it was and the next run retries this window.
            Log::error('Digest not queued; the next run retries the same window.', $this->failureContext($e));
            $this->error('The digest was not queued ('.$e::class.'); nothing was kept. See the log.');

            return self::FAILURE;
        }

        if ($queued === null) {
            $this->line('Another digest already covers this window: nothing was queued.');
            Log::info('Digest skipped: another run already covered this window.');

            return self::SUCCESS;
        }

        $this->info("Digest queued for {$queued} recipient(s): audit ids {$window->first} to {$window->upper} ({$window->entries->count()} entries).");

        return self::SUCCESS;
    }

    /**
     * What an operator needs to alert on: the error, where it happened, and how many days it has been
     * since a digest was last queued (null when none ever was). No recipient, subject or body.
     *
     * @return array<string, mixed>
     */
    private function failureContext(Throwable $e): array
    {
        $last = DigestRun::query()->max('created_at');

        return [
            'exception' => $e::class,
            'message' => mb_substr($e->getMessage(), 0, 200),
            'at' => str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()).':'.$e->getLine(),
            'days_without_digest' => $last === null ? null : (int) Carbon::parse($last)->startOfDay()->diffInDays(now()->startOfDay(), true),
        ];
    }

    /**
     * Counts go to the error stream and the HTML to stdout, so `digest:send --dry-run > digest.html` is clean.
     */
    private function dryRun(int $lag): int
    {
        $window = DigestWindow::resolve($lag);

        if ($window === null) {
            $this->line('No new audit entries since the last digest.');

            return self::SUCCESS;
        }

        try {
            $email = DigestEmail::build($window, now());
        } catch (Throwable $e) {
            $this->error('The digest could not be built: '.mb_substr($e->getMessage(), 0, 200));

            return self::FAILURE;
        }

        $this->output->getErrorStyle()->writeln(sprintf(
            'Dry run: audit ids %d to %d, %d entries, %d new apps, %d apps with changes, %d comments, %d priority changes. Subject: %s',
            $window->first,
            $window->upper,
            $email->counts['entries'],
            $email->counts['new_apps'],
            $email->counts['apps_changed'],
            $email->counts['comments'],
            $email->counts['priority_changes'],
            $email->subject,
        ));
        // Raw on purpose: the console formatter would eat backslashes and anything that looks like a <tag>.
        $this->output->write($email->html, true, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
