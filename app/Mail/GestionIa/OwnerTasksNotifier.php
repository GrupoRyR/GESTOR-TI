<?php

namespace App\Mail\GestionIa;

use App\Mail\Outbox\Outbox;
use App\Models\GestionIaTask;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Support\GestionIa\Owner;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The owner's weekly count (run by `gestion-ia:owner-digest`, Mondays 08:00 Bogotá): one e-mail of kind gia_owner_tasks
 * to the owner of «Mis pendientes» with the easy (level 1) and total pending counts and a link to the screen.
 *
 * - Nothing without an owner, when the stored owner is gone or no longer an Admin, or when their address is not
 *   acceptable to the outbox: the same rule as the screen ({@see Owner::is()}).
 * - Nothing when nothing is pending.
 * - One per ISO week in Bogotá time: dedupe `owner-tasks:{ISO year}-W{week}`, so a second run that week adds nothing.
 * - Only two numbers reach the renderer, never a task. The enqueue runs in a transaction; a failure is logged with its
 *   class only and the next run retries it.
 */
final class OwnerTasksNotifier
{
    public const QUEUED = 'queued';

    public const DUPLICATE = 'duplicate';

    public const NO_OWNER = 'no_owner';

    public const NOTHING_PENDING = 'nothing_pending';

    public const FAILED = 'failed';

    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @return array{result: string, easy: int, pending: int}
     */
    public function run(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());

        $email = $this->ownerAddress();
        if ($email === null) {
            return ['result' => self::NO_OWNER, 'easy' => 0, 'pending' => 0];
        }

        $pending = GestionIaTask::query()->pending()->count();
        $easy = GestionIaTask::query()->pending()->where('level', 1)->count();
        if ($pending === 0) {
            return ['result' => self::NOTHING_PENDING, 'easy' => 0, 'pending' => 0];
        }

        try {
            $row = DB::transaction(function () use ($easy, $pending, $email, $now): ?OutboundEmail {
                $mail = OwnerTasksEmail::build($easy, $pending, GiaMail::base());

                return $this->outbox->enqueue(OutboundEmail::KIND_GIA_OWNER_TASKS, self::dedupeKey($now), $email, $mail->subject, $mail->html, $mail->headers);
            });
        } catch (Throwable $e) {
            Log::error('Gestión IA owner digest not queued; the next run retries it.', ['exception' => $e::class]);

            return ['result' => self::FAILED, 'easy' => $easy, 'pending' => $pending];
        }

        return ['result' => $row === null ? self::DUPLICATE : self::QUEUED, 'easy' => $easy, 'pending' => $pending];
    }

    /** `owner-tasks:2026-W49`: the ISO week of this moment in Bogotá. */
    public static function dedupeKey(CarbonInterface $now): string
    {
        return 'owner-tasks:'.$now->copy()->setTimezone(GiaMail::TIMEZONE)->format('o-\WW');
    }

    /** The owner's address while they are still an Admin and the address is acceptable; null otherwise. */
    private function ownerAddress(): ?string
    {
        $id = Owner::id();
        $user = $id === null ? null : User::query()->find($id);

        if ($user === null || ! Owner::is($user)) {
            return null;
        }

        $email = mb_strtolower(trim((string) $user->email));

        return Outbox::isAcceptableRecipient($email) ? $email : null;
    }
}
