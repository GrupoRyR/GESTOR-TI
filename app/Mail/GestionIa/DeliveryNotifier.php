<?php

namespace App\Mail\GestionIa;

use App\Mail\Outbox\Outbox;
use App\Models\Deployment;
use App\Models\OutboundEmail;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues the "new delivery" e-mail (kind gia_delivery, dedupe `deployment:{id}`) for each person of each audience
 * (GiaAudience::delivery), once per person.
 *
 * Called by ReceiveDeployment inside the transaction that creates the delivery, only when it is created: the rows commit
 * or roll back with it, and a replayed record never gets here (the dedupe key would refuse it anyway). A failure while
 * rendering is logged with its class only and the delivery is still saved, without e-mails. Database errors propagate.
 */
final class DeliveryNotifier
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @return list<OutboundEmail> the rows created now
     */
    public function notify(Deployment $deployment): array
    {
        $recipients = GiaAudience::delivery($deployment);

        if ($recipients === []) {
            return [];
        }

        $app = $deployment->app()->firstOrFail();
        $checks = $deployment->checks()->with('role')->get();

        try {
            $base = GiaMail::base();
            $emails = [];
            foreach ($recipients as $recipient) {
                $variant = $recipient['audience'].':'.implode(',', $recipient['roles']);
                $emails[$variant] ??= DeliveryEmail::build(
                    $deployment,
                    $app,
                    $recipient['audience'],
                    $recipient['audience'] === GiaAudience::OWNER ? $checks : GiaAudience::checksFor($checks, $recipient['roles']),
                    $base,
                );
            }
        } catch (Throwable $e) {
            Log::error('Gestión IA delivery e-mail not built; the delivery was saved without notifying.', [
                'deployment_id' => $deployment->getKey(),
                'exception' => $e::class,
            ]);

            return [];
        }

        $created = [];
        foreach ($recipients as $email => $recipient) {
            $mail = $emails[$recipient['audience'].':'.implode(',', $recipient['roles'])];
            $row = $this->outbox->enqueue(OutboundEmail::KIND_GIA_DELIVERY, 'deployment:'.$deployment->getKey(), $email, $mail->subject, $mail->html, $mail->headers);

            if ($row !== null) {
                $created[] = $row;
            }
        }

        return $created;
    }
}
