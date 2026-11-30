<?php

namespace App\Mail\GestionIa;

use App\Mail\Outbox\Outbox;
use App\Models\AppRequest;
use App\Models\AppRequestMessage;
use App\Models\OutboundEmail;
use App\Models\ProjectRole;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues the request notice (kind gia_request) for the state a request just reached. Called by RequestFlow::move, the
 * only code that changes a request's state, inside the caller's transaction and with the request locked: the rows commit
 * or roll back with the move.
 *
 * - `por_aprobar` → the members of the app's approver roles, without the requester's own address.
 * - `por_autorizar` → the owner (every admin).
 * - `con_preguntas`, `rechazada`, `desplegada`, `verificada` → the requester: the member's e-mail (requester_member_id),
 *   else the requester user's e-mail.
 * - Any other state e-mails nobody.
 *
 * The dedupe key `request:{id}:{status}:{event}` takes the id of the history entry of that move: a second round of
 * questions is a new notice, a retried producer (which makes no new move) is not. A failure while rendering is logged with
 * its class only and the move is still saved. Database errors propagate.
 */
final class RequestNotifier
{
    public function __construct(private readonly Outbox $outbox) {}

    /**
     * @param  int  $event  the id of the history entry written for this move
     * @return list<OutboundEmail> the rows created now
     */
    public function notify(AppRequest $request, int $event): array
    {
        $recipients = $this->recipients($request);

        if ($recipients === []) {
            return [];
        }

        try {
            $app = $request->app()->firstOrFail();
            $mail = RequestEmail::build($request, $app, GiaMail::base(), $this->question($request), $this->version($request));
        } catch (Throwable $e) {
            Log::error('Gestión IA request e-mail not built; the request moved without notifying.', [
                'request_id' => $request->getKey(),
                'exception' => $e::class,
            ]);

            return [];
        }

        $key = 'request:'.$request->getKey().':'.$request->status.':'.$event;
        $created = [];
        foreach ($recipients as $email) {
            $row = $this->outbox->enqueue(OutboundEmail::KIND_GIA_REQUEST, $key, $email, $mail->subject, $mail->html, $mail->headers);

            if ($row !== null) {
                $created[] = $row;
            }
        }

        return $created;
    }

    /** The coordinator's latest question: the move to `con_preguntas` happens right after it is written. */
    private function question(AppRequest $request): ?string
    {
        if ($request->status !== AppRequest::STATUS_QUESTIONS) {
            return null;
        }

        return AppRequestMessage::query()
            ->where('app_request_id', $request->getKey())
            ->where('side', AppRequestMessage::SIDE_COORDINATOR)
            ->orderByDesc('id')
            ->value('body');
    }

    /** The version of the delivery that shipped the request. */
    private function version(AppRequest $request): ?string
    {
        if ($request->status !== AppRequest::STATUS_DEPLOYED || $request->deployment_id === null) {
            return null;
        }

        return $request->deployment()->value('version');
    }

    /** @return list<string> */
    private function recipients(AppRequest $request): array
    {
        $status = (string) $request->status;

        if (in_array($status, RequestEmail::OWNER, true)) {
            return GiaAudience::owners();
        }

        if (in_array($status, RequestEmail::REQUESTER, true)) {
            $email = GiaAudience::requesterAddresses($request)[0] ?? null;

            return $email === null ? [] : [$email];
        }

        if (in_array($status, RequestEmail::APPROVERS, true)) {
            $roles = ProjectRole::query()->where('app_id', $request->app_id)->where('is_approver', true)->pluck('id')
                ->map(fn ($id) => (int) $id)->all();
            $own = GiaAudience::requesterAddresses($request);

            return array_values(array_diff(array_keys(GiaAudience::membersOf($roles)), $own));
        }

        return [];
    }
}
