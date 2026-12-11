<?php

namespace App\Support\GestionIa;

use App\Mail\GestionIa\RequestNotifier;
use App\Models\AppRequest;
use App\Support\Audit\AuditRecorder;

/**
 * The one server-side transition table of a request (design §9.2) and the only code that changes `app_requests.status`.
 *
 * Actors: `requester` (the person who filed it, from the panel), `approver` (the app's area approver), `owner` (a
 * signed-in Tracker Admin, on B3), `bridge` (the hub's bridge token) and `deployment` (a deployment record that cites it).
 *
 * - `nueva` is where every request starts; it never stays there: the filing moves it to `por_aprobar`, or to
 *   `en_estudio` when the area approver filed it.
 * - Only the owner takes a request out of `por_autorizar`. The bridge can never authorize, and never reaches
 *   `en_desarrollo` for a high-risk request that was not authorized: see {@see self::refusal()}.
 * - `verificada` and `rechazada` are final.
 * - A question on a high-risk request withdraws the owner's authorization (security review M1).
 * - Every move is written to the app history, with the actor of the surrounding AuditContext.
 * - G4: every move hands the request to RequestNotifier, which e-mails the people that state concerns (or nobody).
 * - Contract 1.5: every move not made by the bridge writes a `requests` change event in the same transaction, so the
 *   hub's `GET /bridge/changes` sees it. The bridge's own moves write none (the hub already knows; no self-loop).
 */
final class RequestFlow
{
    public const REQUESTER = 'requester';

    public const APPROVER = 'approver';

    public const OWNER = 'owner';

    public const BRIDGE = 'bridge';

    public const DEPLOYMENT = 'deployment';

    /** @var list<string> */
    public const ACTORS = [self::REQUESTER, self::APPROVER, self::OWNER, self::BRIDGE, self::DEPLOYMENT];

    /** @var list<string> */
    public const STATES = [
        AppRequest::STATUS_NEW,
        AppRequest::STATUS_TO_APPROVE,
        AppRequest::STATUS_STUDY,
        AppRequest::STATUS_QUESTIONS,
        AppRequest::STATUS_TO_AUTHORIZE,
        AppRequest::STATUS_DEVELOPMENT,
        AppRequest::STATUS_DEPLOYED,
        AppRequest::STATUS_VERIFIED,
        AppRequest::STATUS_REJECTED,
    ];

    /**
     * from => [to => actors allowed].
     *
     * @var array<string, array<string, list<string>>>
     */
    public const TRANSITIONS = [
        AppRequest::STATUS_NEW => [
            AppRequest::STATUS_TO_APPROVE => [self::REQUESTER],
            AppRequest::STATUS_STUDY => [self::APPROVER],
        ],
        AppRequest::STATUS_TO_APPROVE => [
            AppRequest::STATUS_STUDY => [self::APPROVER],
            AppRequest::STATUS_REJECTED => [self::APPROVER],
        ],
        AppRequest::STATUS_STUDY => [
            AppRequest::STATUS_QUESTIONS => [self::BRIDGE],
            AppRequest::STATUS_TO_AUTHORIZE => [self::BRIDGE],
            AppRequest::STATUS_DEVELOPMENT => [self::BRIDGE],
            AppRequest::STATUS_REJECTED => [self::BRIDGE],
        ],
        AppRequest::STATUS_QUESTIONS => [
            AppRequest::STATUS_QUESTIONS => [self::BRIDGE],
            AppRequest::STATUS_STUDY => [self::REQUESTER],
            AppRequest::STATUS_REJECTED => [self::BRIDGE],
        ],
        AppRequest::STATUS_TO_AUTHORIZE => [
            AppRequest::STATUS_DEVELOPMENT => [self::OWNER],
            AppRequest::STATUS_REJECTED => [self::OWNER],
        ],
        AppRequest::STATUS_DEVELOPMENT => [
            AppRequest::STATUS_QUESTIONS => [self::BRIDGE],
            AppRequest::STATUS_DEPLOYED => [self::DEPLOYMENT],
            AppRequest::STATUS_REJECTED => [self::BRIDGE],
        ],
        AppRequest::STATUS_DEPLOYED => [
            AppRequest::STATUS_VERIFIED => [self::REQUESTER],
            AppRequest::STATUS_DEVELOPMENT => [self::REQUESTER],
        ],
        AppRequest::STATUS_VERIFIED => [],
        AppRequest::STATUS_REJECTED => [],
    ];

    public static function allows(string $from, string $to, string $actor): bool
    {
        return in_array($actor, self::TRANSITIONS[$from][$to] ?? [], true);
    }

    /**
     * Why this move is refused for this request, or null when it is allowed. Beyond the table: the bridge moves a request
     * to `en_desarrollo` only when its risk is low or the owner authorized it.
     */
    public static function refusal(AppRequest $request, string $to, string $actor): ?string
    {
        $from = (string) $request->status;

        if (! self::allows($from, $to, $actor)) {
            return "A request in {$from} cannot move to {$to}.";
        }

        if ($actor === self::BRIDGE && $to === AppRequest::STATUS_DEVELOPMENT
            && $request->risk !== AppRequest::RISK_LOW && $request->authorized_at === null) {
            return 'Only a low-risk or authorized request goes to development.';
        }

        return null;
    }

    /**
     * Moves the request (already locked by the caller, inside its transaction) and writes the move to the app history.
     * Extra columns (risk, approval, rejection) are saved in the same write.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $audit  extra values for the history entry (never names or e-mails)
     *
     * @throws TransitionNotAllowed
     */
    public static function move(AppRequest $request, string $to, string $actor, array $columns = [], array $audit = []): void
    {
        $refusal = self::refusal($request, $to, $actor);
        if ($refusal !== null) {
            throw new TransitionNotAllowed($refusal);
        }

        $from = (string) $request->status;

        // Security review M1: the owner authorized the request as it was. A new question can change what it asks for, so
        // a high-risk request that gets one needs the owner again: after the answer the bridge must classify it again to
        // reach development. A low-risk request is not forced to be classified again; that judgement is the coordinator's.
        if ($to === AppRequest::STATUS_QUESTIONS && $request->risk === AppRequest::RISK_HIGH) {
            $columns += ['authorized_by' => null, 'authorized_at' => null];
        }

        $request->forceFill(['status' => $to] + $columns)->save();

        $entry = AuditRecorder::record($request, (int) $request->app_id, 'moved', ['status' => $from], array_filter([
            'status' => $to,
            'ref' => $request->ref,
            'title' => $request->title,
        ] + $audit, fn ($value) => $value !== null));

        // G4: who must hear about this state, in the caller's transaction; the history entry makes each move one notice.
        app(RequestNotifier::class)->notify($request, (int) $entry->getKey());

        if ($actor !== self::BRIDGE) {
            BridgeEvents::record(BridgeEvents::REQUESTS);
        }
    }
}
