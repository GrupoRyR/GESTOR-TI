<?php

namespace App\Support\GestionIa;

use App\Http\Controllers\CorrectionController;
use App\Mail\GestionIa\CheckFailedNotifier;
use App\Models\AppRequest;
use App\Models\Correction;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditRecorder;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Verifying a check from the panel (G2), and an admin putting it back to pending (B2).
 *
 * - A check is reachable only through its app, only while its delivery is open after a good deployment, and only for the
 *   roles of the person (an admin reaches every check of the app). Anything else is a 404: a check of another role or
 *   another app is not told apart from one that does not exist.
 * - «Funciona» and «No funciona» are final: once a check is verified the panel refuses to change it. Only an admin can,
 *   by putting it back to pending from B2 ({@see self::reset()}); the correction a failure made stays on the board.
 * - «No funciona» stores the screenshot through the corrections pipeline (CorrectionImageStore: PNG, JPEG or WebP up to
 *   5 MB, private disk) and creates a Correction of kind `correccion` in stage `sin_empezar`, linked in `correction_id`.
 *   The picture belongs to the correction; the check keeps the reason.
 * - The delivery closes in the same transaction as its last verification.
 * - G4: a failure e-mails the owner (CheckFailedNotifier) inside its transaction.
 * - Contract 1.5: a failure and a reset each write a `checks` change event for the hub, in the same transaction.
 * - Every change is audited in the app history: by the signed-in user, or by the label «<name> (Gestión IA)» when the
 *   person verified in a member-only session.
 */
final class VerifyCheck
{
    public const MAX_REASON = 1000;

    public const MESSAGE_ALREADY = 'Esa prueba ya fue verificada. Solo un administrador puede cambiarla.';

    public function __construct(
        private readonly CorrectionImageStore $images,
        private readonly CheckFailedNotifier $failedNotifier,
    ) {}

    /** @return string the message for the person */
    public function pass(PanelViewer $viewer, TrackedApp $app, int $checkId): string
    {
        return $this->as($viewer, $app, fn (): string => DB::transaction(function () use ($viewer, $app, $checkId): string {
            [$check, $deployment] = $this->lock($viewer, $app, $checkId);

            if (! $check->isPending()) {
                return self::MESSAGE_ALREADY;
            }

            $this->mark($check, $viewer, $app, DeploymentCheck::STATUS_PASSED);
            AuditRecorder::record($check, (int) $app->getKey(), 'passed', [], $this->auditValues($check));
            $this->settleRequest($check, AppRequest::STATUS_VERIFIED);

            return $this->closeIfDone($deployment, $app) ? 'Gracias. Con esta prueba la entrega quedó verificada.' : 'Prueba marcada: funciona. Gracias.';
        }));
    }

    /** @return string the message for the person */
    public function fail(PanelViewer $viewer, TrackedApp $app, int $checkId, string $reason, UploadedFile $image): string
    {
        // Found before anything is written: a check the person cannot reach never stores a file.
        DB::transaction(fn () => $this->lock($viewer, $app, $checkId));

        $picture = $this->images->put($image, (int) $app->getKey());
        $kept = false;

        try {
            // A plain closure, not an arrow function: an arrow function would capture `$kept` by value.
            $message = $this->as($viewer, $app, function () use ($viewer, $app, $checkId, $reason, $picture, &$kept): string {
                return DB::transaction(function () use ($viewer, $app, $checkId, $reason, $picture, &$kept): string {
                    [$check, $deployment] = $this->lock($viewer, $app, $checkId);

                    if (! $check->isPending()) {
                        return self::MESSAGE_ALREADY;
                    }

                    if ($app->corrections()->count() >= CorrectionController::MAX_PER_APP) {
                        throw ValidationException::withMessages([
                            'reason' => 'Esta aplicación ya tiene '.CorrectionController::MAX_PER_APP.' correcciones y no admite otra. Avisa a un administrador.',
                        ]);
                    }

                    $correction = new Correction(['description' => $this->description($check, $reason)]);
                    // Assigned by trusted code, never from input.
                    $correction->app_id = $app->getKey();
                    $correction->status = Correction::STATUS_PENDING;
                    $correction->stage = Correction::STAGE_NOT_STARTED;
                    $correction->kind = Correction::KIND_CORRECTION;
                    $correction->created_by_user_id = $viewer->user?->getKey();
                    $correction->image_path = $picture['path'];
                    $correction->image_mime = $picture['mime'];
                    $correction->save();

                    $check->failure_reason = $reason;
                    $check->correction_id = $correction->getKey();
                    $this->mark($check, $viewer, $app, DeploymentCheck::STATUS_FAILED);
                    $entry = AuditRecorder::record($check, (int) $app->getKey(), 'failed', [], $this->auditValues($check) + ['correction' => (int) $correction->getKey()]);
                    // G4: the owner hears about it in this transaction (a rollback queues nothing); never the screenshot.
                    // The history entry's id makes each failure its own notice, even after a reset in the same second.
                    $this->failedNotifier->notify($check, (int) $entry->getKey());
                    BridgeEvents::record(BridgeEvents::CHECKS);
                    $this->settleRequest($check, AppRequest::STATUS_DEVELOPMENT);
                    $kept = true;

                    return $this->closeIfDone($deployment, $app)
                        ? 'Reporte enviado y entrega verificada. Se creó una corrección en el tablero de la app.'
                        : 'Reporte enviado. Se creó una corrección en el tablero de la app.';
                });
            });
        } catch (Throwable $e) {
            $this->images->forgetNow($picture['path']);

            throw $e;
        }

        if (! $kept) {
            $this->images->forgetNow($picture['path']);
        }

        return $message;
    }

    /** An admin puts a verified check back to pending (B2). The delivery reopens if it had closed. */
    public function reset(User $admin, int $deploymentId, int $checkId): string
    {
        return AuditContext::using(AuditContext::WEB, $admin, fn (): string => DB::transaction(function () use ($deploymentId, $checkId): string {
            $deployment = Deployment::query()->lockForUpdate()->findOrFail($deploymentId);
            $check = $deployment->checks()->lockForUpdate()->findOrFail($checkId);

            if ($check->isPending()) {
                return 'Esa prueba ya estaba pendiente.';
            }

            $old = $this->auditValues($check);
            $check->forceFill([
                'status' => DeploymentCheck::STATUS_PENDING,
                'verified_at' => null,
                'verified_by' => null,
                'verified_by_member_id' => null,
                'verified_by_name' => null,
                'failure_reason' => null,
                'correction_id' => null,
                // Pending again means late again: the reminder and the escalation start over (G4).
                'reminded_at' => null,
                'escalated_at' => null,
            ])->save();
            AuditRecorder::record($check, (int) $deployment->app_id, 'reset', $old, ['check' => $old['check']]);
            BridgeEvents::record(BridgeEvents::CHECKS);

            if ($deployment->isClosed()) {
                $deployment->forceFill(['status' => Deployment::STATUS_OPEN, 'closed_at' => null])->save();
                AuditRecorder::record($deployment, (int) $deployment->app_id, 'reopened', [], ['version' => $deployment->version]);
            }

            return 'La prueba volvió a pendiente. Su corrección, si la tenía, sigue en el tablero.';
        }));
    }

    /**
     * The check (and its delivery) under a lock, or a 404 when the person cannot reach it.
     *
     * @return array{0: DeploymentCheck, 1: Deployment}
     */
    private function lock(PanelViewer $viewer, TrackedApp $app, int $checkId): array
    {
        $deployment = Deployment::query()
            ->where('app_id', $app->getKey())
            ->where('status', Deployment::STATUS_OPEN)
            ->where('result', Deployment::RESULT_OK)
            ->whereHas('checks', fn ($query) => $query->whereKey($checkId))
            ->lockForUpdate()
            ->first();

        // The same rule as the panel's list (G3: a check made for a request is its requester's only).
        $query = PanelChecks::visible(DeploymentCheck::query()->whereKey($checkId)->where('deployment_id', $deployment?->getKey() ?? 0), $viewer, $app);

        $check = $deployment === null ? null : $query->lockForUpdate()->first();

        if ($check === null) {
            throw (new ModelNotFoundException)->setModel(DeploymentCheck::class, [$checkId]);
        }

        return [$check, $deployment];
    }

    /**
     * G3: the check of a delivered request is its requester's verdict. «Funciona» makes the request `verificada`, «No
     * funciona» sends it back to `en_desarrollo`; a request no longer `desplegada` is left as it is.
     */
    private function settleRequest(DeploymentCheck $check, string $to): void
    {
        if ($check->app_request_id === null) {
            return;
        }

        $request = AppRequest::query()->whereKey($check->app_request_id)->lockForUpdate()->first();

        if ($request !== null && RequestFlow::refusal($request, $to, RequestFlow::REQUESTER) === null) {
            RequestFlow::move($request, $to, RequestFlow::REQUESTER);
        }
    }

    private function mark(DeploymentCheck $check, PanelViewer $viewer, TrackedApp $app, string $status): void
    {
        $member = $viewer->memberships($app)->firstWhere('project_role_id', $check->project_role_id);

        $check->forceFill([
            'status' => $status,
            'verified_at' => now(),
            'verified_by' => $viewer->user?->getKey(),
            'verified_by_member_id' => $member?->getKey(),
            'verified_by_name' => mb_substr($viewer->displayName($app), 0, 80),
        ])->save();
    }

    private function closeIfDone(Deployment $deployment, TrackedApp $app): bool
    {
        if ($deployment->checks()->where('status', DeploymentCheck::STATUS_PENDING)->exists()) {
            return false;
        }

        $deployment->forceFill(['status' => Deployment::STATUS_CLOSED, 'closed_at' => now()])->save();
        AuditRecorder::record($deployment, (int) $app->getKey(), 'closed', [], ['version' => $deployment->version]);

        return true;
    }

    /** «No funciona: <check>» and the reason. Texts are data: stored as written, always printed escaped. */
    private function description(DeploymentCheck $check, string $reason): string
    {
        return 'No funciona: '.Str::limit((string) $check->text, 200)."\n\nQué pasó: ".$reason;
    }

    /** @return array<string, mixed> */
    private function auditValues(DeploymentCheck $check): array
    {
        return array_filter([
            'check' => Str::limit((string) $check->text, 120),
            'reason' => $check->failure_reason === null ? null : Str::limit((string) $check->failure_reason, 200),
        ], fn ($value) => $value !== null);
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
}
