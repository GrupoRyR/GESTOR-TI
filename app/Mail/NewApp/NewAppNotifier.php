<?php

namespace App\Mail\NewApp;

use App\Mail\Outbox\Outbox;
use App\Mail\Support\DeliverableBaseUrl;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues the "new app" e-mail for every active `new_app` recipient.
 *
 * Called from the model's "created" event, which runs inside the transaction that saves the
 * app: the outbox rows commit or roll back with the app, and the sender job is queued only
 * after the commit. It must never be the reason an app cannot be created:
 *  - an invalid recipient address is skipped by Outbox::enqueueForRecipients (one warning);
 *  - a failure while rendering the e-mail is logged (class name only) and skipped;
 *  - a failure while making a recipient's reply tag is logged once and the e-mail goes without it.
 * Database errors are NOT caught: after one the transaction cannot be trusted, so they propagate
 * and roll everything back, as for any other write of that transaction.
 */
final class NewAppNotifier
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @return list<OutboundEmail> the rows created now (none when there are no recipients or all already existed)
     */
    public function notify(TrackedApp $app): array
    {
        $recipients = NotificationRecipient::activeFor(NotificationRecipient::KIND_NEW_APP)->pluck('email')->all();

        if ($recipients === []) {
            return [];
        }

        $creator = $this->creatorName();

        try {
            DeliverableBaseUrl::assert();
            $email = NewAppEmail::build($app, $creator);
        } catch (Throwable $e) {
            // The message and the place are logged to make it fixable; neither holds personal data.
            Log::error('New-app e-mail not built; the app was created without notifying.', [
                'app_id' => $app->getKey(),
                'exception' => $e::class,
                'message' => mb_substr($e->getMessage(), 0, 200),
                'at' => str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()).':'.$e->getLine(),
            ]);

            return [];
        }

        // Each recipient's subject ends with their own reply tag (see ReplyToken). The e-mail is more
        // important than the tag: if the tag cannot be made (APP_KEY unusable) the common subject is
        // used, with one error in the log, and the app is still created.
        $tagFailed = false;
        $subjectFor = function (string $recipient) use ($email, $app, &$tagFailed): string {
            try {
                return $email->subjectFor($recipient);
            } catch (Throwable $e) {
                if (! $tagFailed) {
                    $tagFailed = true;
                    Log::error('Reply tag not added to the new-app e-mail; sent without it.', [
                        'app_id' => $app->getKey(),
                        'exception' => $e::class,
                    ]);
                }

                return $email->subject;
            }
        };

        return $this->outbox->enqueueForRecipients(
            OutboundEmail::KIND_NEW_APP,
            'app:'.$app->getKey(),
            $recipients,
            $subjectFor,
            $email->html,
            $email->headers,
        );
    }

    /**
     * The name (never the e-mail address) of whoever the audit log would blame; null for the system.
     */
    private function creatorName(): ?string
    {
        $id = AuditContext::actorId();

        return $id === null ? null : User::query()->whereKey($id)->value('name');
    }
}
