<?php

namespace App\Mail\GestionIa;

use App\Mail\Outbox\Outbox;
use App\Models\DeploymentCheck;
use App\Models\OutboundEmail;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues the "check failed" e-mail (kind gia_check_failed) for the owner (every admin), once per failure: the dedupe key
 * `check:{id}:{event}` takes the id of the «failed» history entry of that failure, so a check put back to pending and failed
 * again notifies again (even within the same second), never twice for one failure.
 *
 * Called by VerifyCheck::fail inside the transaction that creates the correction, so the rows commit or roll back with it.
 * A failure while rendering is logged with its class only and the verification is still saved. Database errors propagate.
 */
final class CheckFailedNotifier
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @param  int  $event  the id of the «failed» history entry written for this failure
     * @return list<OutboundEmail> the rows created now
     */
    public function notify(DeploymentCheck $check, int $event): array
    {
        if ($check->status !== DeploymentCheck::STATUS_FAILED || $check->verified_at === null) {
            return [];
        }

        $owners = GiaAudience::owners();
        if ($owners === []) {
            return [];
        }

        $deployment = $check->deployment()->firstOrFail();
        $app = $deployment->app()->firstOrFail();

        try {
            $mail = CheckFailedEmail::build($check->loadMissing('role'), $deployment, $app, GiaMail::base());
        } catch (Throwable $e) {
            Log::error('Gestión IA check-failed e-mail not built; the verification was saved without notifying.', [
                'check_id' => $check->getKey(),
                'exception' => $e::class,
            ]);

            return [];
        }

        $key = 'check:'.$check->getKey().':'.$event;
        $created = [];
        foreach ($owners as $email) {
            $row = $this->outbox->enqueue(OutboundEmail::KIND_GIA_CHECK_FAILED, $key, $email, $mail->subject, $mail->html, $mail->headers);

            if ($row !== null) {
                $created[] = $row;
            }
        }

        return $created;
    }
}
