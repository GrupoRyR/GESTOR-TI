<?php

namespace App\Support\GestionIa;

use App\Models\AppRequest;
use App\Models\AppRequestMessage;
use App\Models\DeploymentCheck;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditRecorder;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * What people do with requests in the Tracker (G3): file one from the panel, answer the coordinator's questions, approve
 * or reject as the app's area approver, and authorize or reject a high-risk one as the owner (a signed-in Tracker Admin).
 * The bridge's actions are in App\Http\Controllers\Api\GestionIaBridgeController; every state change goes through
 * {@see RequestFlow}.
 *
 * - A request is reached through its app and its public ref only. The requester reaches only their own (same Microsoft
 *   account), the approver only the app's requests waiting for approval, the owner only requests waiting for
 *   authorization. Anything else is a 404: a request of another person or app is not told apart from one that does not exist.
 * - Texts are stored as written (data, never instructions) and always printed escaped.
 * - The optional screenshot goes through the corrections pipeline (CorrectionImageStore: PNG, JPEG or WebP up to 5 MB,
 *   private disk); the file is removed again when the request is not saved.
 * - Every change is audited: by the signed-in user, or by «<name> (Gestión IA)» for a member-only session.
 */
final class RequestDesk
{
    public const MESSAGE_NOT_NOW = 'Esa solicitud ya cambió de estado. Revisa cómo va.';

    public function __construct(private readonly CorrectionImageStore $images) {}

    /**
     * The person's own requests in this app, newest first.
     *
     * @return Builder<AppRequest>
     */
    public static function own(PanelViewer $viewer, TrackedApp $app): Builder
    {
        return AppRequest::query()
            ->where('app_id', $app->getKey())
            ->filedBy($viewer->tenantId, $viewer->objectId)
            ->orderByDesc('id');
    }

    public static function findOwn(PanelViewer $viewer, TrackedApp $app, string $ref): AppRequest
    {
        return self::own($viewer, $app)->where('ref', $ref)->firstOr(fn () => self::missing($ref));
    }

    /**
     * Files a request (`solicitud`) or, with a check, an improvement (`mejora`) linked to that check. The area approver's
     * own request starts approved (`en_estudio`); any other waits for the approver (`por_aprobar`).
     */
    public function file(PanelViewer $viewer, TrackedApp $app, ?int $checkId, string $title, string $need, string $purpose, ?UploadedFile $image): AppRequest
    {
        // The check is found before anything is written: one the person cannot reach never stores a file.
        $check = $checkId === null ? null : $this->reachableCheck($viewer, $app, $checkId);
        $picture = $image === null ? null : $this->images->put($image, (int) $app->getKey());

        try {
            $request = $this->as($viewer, $app, function () use ($viewer, $app, $check, $title, $need, $purpose, $picture): AppRequest {
                return DB::transaction(function () use ($viewer, $app, $check, $title, $need, $purpose, $picture): AppRequest {
                    $approver = $viewer->approverMembership($app);
                    $member = $approver ?? $viewer->memberships($app)->first();

                    $request = new AppRequest;
                    $request->forceFill([
                        'app_id' => $app->getKey(),
                        'ref' => AppRequest::newRef(),
                        'kind' => $check === null ? AppRequest::KIND_REQUEST : AppRequest::KIND_IMPROVEMENT,
                        'deployment_check_id' => $check?->getKey(),
                        'check_text' => $check?->text,
                        'requester_user_id' => $viewer->user?->getKey(),
                        'requester_member_id' => $member?->getKey(),
                        'requester_name' => mb_substr($viewer->displayName($app), 0, 80),
                        'requester_tenant_id' => $viewer->tenantId,
                        'requester_object_id' => $viewer->objectId,
                        'requester_role_id' => $member?->project_role_id,
                        'requester_role_key' => $member?->role?->key,
                        'title' => $title,
                        'need' => $need,
                        'purpose' => $purpose,
                        'image_path' => $picture['path'] ?? null,
                        'image_mime' => $picture['mime'] ?? null,
                        'status' => AppRequest::STATUS_NEW,
                    ]);

                    try {
                        $request->save();
                    } catch (UniqueConstraintViolationException) {
                        // 50 random bits collided: one more ref.
                        $request->ref = AppRequest::newRef();
                        $request->save();
                    }

                    AuditRecorder::record($request, (int) $app->getKey(), 'filed', [], array_filter([
                        'ref' => $request->ref,
                        'kind' => $request->kind,
                        'title' => $request->title,
                        'role' => $request->requester_role_key,
                    ]));

                    if ($approver !== null) {
                        RequestFlow::move($request, AppRequest::STATUS_STUDY, RequestFlow::APPROVER, [
                            'approved_by_name' => $request->requester_name,
                            'approved_at' => now(),
                        ], ['side' => AppRequest::SIDE_APPROVER]);
                    } else {
                        RequestFlow::move($request, AppRequest::STATUS_TO_APPROVE, RequestFlow::REQUESTER);
                    }

                    return $request;
                });
            });
        } catch (Throwable $e) {
            if ($picture !== null) {
                $this->images->forgetNow($picture['path']);
            }

            throw $e;
        }

        return $request;
    }

    /** The requester answers the coordinator's questions; the request goes back to `en_estudio`. */
    public function answer(PanelViewer $viewer, TrackedApp $app, string $ref, string $body): string
    {
        return $this->as($viewer, $app, fn (): string => DB::transaction(function () use ($viewer, $app, $ref, $body): string {
            $request = self::own($viewer, $app)->where('ref', $ref)->lockForUpdate()->firstOr(fn () => self::missing($ref));

            if ($request->status !== AppRequest::STATUS_QUESTIONS) {
                return self::MESSAGE_NOT_NOW;
            }

            $this->message($request, AppRequestMessage::SIDE_REQUESTER, $body, $request->requester_name);
            AuditRecorder::record($request, (int) $app->getKey(), 'answered', [], ['ref' => $request->ref, 'title' => $request->title]);
            RequestFlow::move($request, AppRequest::STATUS_STUDY, RequestFlow::REQUESTER);

            return 'Respuesta enviada. La solicitud volvió a «En estudio».';
        }));
    }

    /** The app's area approver approves a request waiting for them; it goes to the coordinator (`en_estudio`). */
    public function approve(PanelViewer $viewer, TrackedApp $app, string $ref): string
    {
        return $this->asApprover($viewer, $app, $ref, function (AppRequest $request) use ($viewer, $app): string {
            RequestFlow::move($request, AppRequest::STATUS_STUDY, RequestFlow::APPROVER, [
                'approved_by_name' => mb_substr($viewer->displayName($app), 0, 80),
                'approved_at' => now(),
            ], ['side' => AppRequest::SIDE_APPROVER]);

            return 'Aprobada: «'.Str::limit((string) $request->title, 80).'». Pasa a «En estudio» con el coordinador.';
        });
    }

    /** The app's area approver rejects a request waiting for them, with a reason the requester sees. */
    public function rejectAsApprover(PanelViewer $viewer, TrackedApp $app, string $ref, string $reason): string
    {
        return $this->asApprover($viewer, $app, $ref, function (AppRequest $request) use ($reason): string {
            $this->reject($request, RequestFlow::APPROVER, AppRequest::SIDE_APPROVER, $reason);

            return 'Rechazada: «'.Str::limit((string) $request->title, 80).'». Quien la pidió verá el motivo.';
        });
    }

    /**
     * The owner authorizes a high-risk request (B3). Only a signed-in Tracker Admin reaches this (the route's gate); a
     * link, a token or a member-only session never does.
     */
    public function authorize(User $admin, int $id): string
    {
        return $this->asOwner($admin, $id, function (AppRequest $request) use ($admin): string {
            RequestFlow::move($request, AppRequest::STATUS_DEVELOPMENT, RequestFlow::OWNER, [
                'authorized_by' => $admin->getKey(),
                'authorized_at' => now(),
            ], ['side' => AppRequest::SIDE_OWNER]);

            return 'Autorizada: «'.Str::limit((string) $request->title, 80).'». Pasa a «En desarrollo».';
        });
    }

    public function rejectAsOwner(User $admin, int $id, string $reason): string
    {
        return $this->asOwner($admin, $id, function (AppRequest $request) use ($reason): string {
            $this->reject($request, RequestFlow::OWNER, AppRequest::SIDE_OWNER, $reason);

            return 'Rechazada: «'.Str::limit((string) $request->title, 80).'». Quien la pidió verá el motivo.';
        });
    }

    /**
     * Writes a message of the thread. A requester's message is an `answers` change event for the hub (contract 1.5), in
     * the caller's transaction; the coordinator's (the bridge's question) is not.
     */
    public function message(AppRequest $request, string $side, string $body, ?string $author = null): AppRequestMessage
    {
        $message = new AppRequestMessage;
        $message->forceFill([
            'app_request_id' => $request->getKey(),
            'side' => $side,
            'author_name' => $author === null ? null : mb_substr($author, 0, 80),
            'body' => $body,
        ])->save();

        if ($side === AppRequestMessage::SIDE_REQUESTER) {
            BridgeEvents::record(BridgeEvents::ANSWERS);
        }

        return $message;
    }

    /** Rejects through the flow: the reason is required by the forms and the API, and the requester sees it. */
    public static function reject(AppRequest $request, string $actor, string $side, string $reason): void
    {
        RequestFlow::move($request, AppRequest::STATUS_REJECTED, $actor, [
            'rejected_by_side' => $side,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ], ['side' => $side, 'reason' => Str::limit($reason, 200)]);
    }

    /** A check of this app that the person may see: an improvement can only be about one of them. */
    private function reachableCheck(PanelViewer $viewer, TrackedApp $app, int $checkId): DeploymentCheck
    {
        $query = DeploymentCheck::query()
            ->whereKey($checkId)
            ->whereHas('deployment', fn ($deployment) => $deployment->where('app_id', $app->getKey()));

        return PanelChecks::visible($query, $viewer, $app)->firstOr(
            fn () => throw (new ModelNotFoundException)->setModel(DeploymentCheck::class, [$checkId]),
        );
    }

    /**
     * @param  callable(AppRequest): string  $change
     */
    private function asApprover(PanelViewer $viewer, TrackedApp $app, string $ref, callable $change): string
    {
        abort_unless($viewer->isApprover($app), 403);

        return $this->as($viewer, $app, fn (): string => DB::transaction(function () use ($app, $ref, $change): string {
            $request = AppRequest::query()
                ->where('app_id', $app->getKey())
                ->where('ref', $ref)
                ->lockForUpdate()
                ->firstOr(fn () => self::missing($ref));

            return $request->status === AppRequest::STATUS_TO_APPROVE ? $change($request) : self::MESSAGE_NOT_NOW;
        }));
    }

    /**
     * @param  callable(AppRequest): string  $change
     */
    private function asOwner(User $admin, int $id, callable $change): string
    {
        abort_unless($admin->isAdmin(), 403);

        return AuditContext::using(AuditContext::WEB, $admin, fn (): string => DB::transaction(function () use ($id, $change): string {
            $request = AppRequest::query()->lockForUpdate()->findOrFail($id);

            return $request->status === AppRequest::STATUS_TO_AUTHORIZE ? $change($request) : self::MESSAGE_NOT_NOW;
        }));
    }

    /**
     * Runs a change with the right audit actor: the user, or the member's label when there is none.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function as(PanelViewer $viewer, TrackedApp $app, callable $callback): mixed
    {
        return AuditContext::using(AuditContext::WEB, $viewer->user, $callback, $viewer->auditLabel($app));
    }

    private static function missing(string $ref): never
    {
        throw (new ModelNotFoundException)->setModel(AppRequest::class, [$ref]);
    }
}
