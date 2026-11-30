<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignCorrectionRequest;
use App\Http\Requests\MoveCorrectionStageRequest;
use App\Http\Requests\SetCorrectionDatesRequest;
use App\Http\Requests\StoreCorrectionRequest;
use App\Models\Correction;
use App\Models\Person;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Corrections of an app: add (with an optional picture), change the responsible, mark as done, reopen and delete. The
 * picture of an existing correction is handled by CorrectionImageController.
 *
 * - Ability: `update` on the app, the one that lets a person edit it (Admin and Gerencia any app, Owner only theirs).
 *   Readers see the corrections and change nothing.
 * - Every change goes through the model, so App\Observers\CorrectionObserver records it in the audit log and the
 *   app's history shows it.
 * - A correction is addressed by a plain numeric id inside its app (`$app->corrections()`): the id of a correction
 *   of another app is a 404, and the ability is checked before the id is looked up, so a person who may not edit
 *   gets 403 whatever the id.
 * - Completing and reopening lock the row and are idempotent: a second click (or a second person) finds the
 *   correction already in that state and gets a neutral message instead of an error.
 * - The message of every action is flashed with `status_in = correcciones`, so the page shows it inside the
 *   corrections card, next to the action. Changing the responsible and completing are reversible: their flash also
 *   carries `status_undo`, a plain description of the opposite action that the page turns into a "Deshacer" form.
 *   It lives in the session only (never read from the request) and the form it makes posts to the same endpoints,
 *   which check the ability and the app again.
 */
class CorrectionController extends Controller
{
    /** The most corrections one app can hold (done ones included), so a page and its history stay small. */
    public const MAX_PER_APP = 200;

    public function store(StoreCorrectionRequest $request, TrackedApp $app, CorrectionImageStore $images): RedirectResponse
    {
        // The optional picture was already checked by the request. It is written first and removed again if the
        // correction cannot be saved, so a refused correction never leaves a file behind.
        $file = $request->file('image');
        $picture = $file instanceof UploadedFile ? $images->put($file, (int) $app->getKey()) : null;

        try {
            $this->create($request, $app, $picture);
        } catch (Throwable $e) {
            if ($picture !== null) {
                $images->forgetNow($picture['path']);
            }

            throw $e;
        }

        return $this->back($app, 'Corrección agregada.', view: $this->view($request));
    }

    /**
     * @param  array{path: string, mime: string}|null  $picture
     */
    private function create(StoreCorrectionRequest $request, TrackedApp $app, ?array $picture): void
    {
        DB::transaction(function () use ($request, $app, $picture): void {
            if ($app->corrections()->count() >= self::MAX_PER_APP) {
                throw ValidationException::withMessages([
                    'description' => 'Esta aplicación ya tiene '.self::MAX_PER_APP.' correcciones. Elimina alguna que ya no haga falta antes de agregar otra.',
                ])->redirectTo(route('apps.show', $app).'#correcciones');
            }

            $correction = new Correction(['description' => $request->validated('description')]);
            // Assigned explicitly, never from input.
            $correction->app_id = $app->getKey();
            $correction->status = Correction::STATUS_PENDING;
            // Validated as one of this app's modules (or null) by the request.
            $moduleId = $request->validated('module_id');
            $moduleId = $moduleId === null ? null : (int) $moduleId;

            // The module could have been removed between the validation and this write: look again under a lock.
            if ($moduleId !== null && ! $app->modules()->lockForUpdate()->whereKey($moduleId)->exists()) {
                throw ValidationException::withMessages([
                    'module_id' => 'Ese módulo ya no existe. Elige otro o deja «Sin módulo».',
                ])->redirectTo(route('apps.show', $app).'#correcciones');
            }

            $correction->module_id = $moduleId;
            // Validated by the request: a kind from the list and a person of the catalog (or nobody).
            $correction->kind = (string) $request->validated('kind');
            $assignee = $request->validated('assignee_name');
            $correction->assignee_name = is_string($assignee) ? Person::canonical($assignee) : null;
            $correction->created_by_user_id = $request->user()->getKey();

            if ($picture !== null) {
                // Set by trusted code from the file this request just stored, never from input.
                $correction->image_path = $picture['path'];
                $correction->image_mime = $picture['mime'];
            }

            $correction->save();
        });
    }

    public function assign(AssignCorrectionRequest $request, TrackedApp $app, int $correctionId): RedirectResponse
    {
        $assignee = $request->assignee();

        [$message, $undo] = DB::transaction(function () use ($app, $correctionId, $assignee): array {
            $correction = $app->corrections()->lockForUpdate()->findOrFail($correctionId);
            $current = $correction->getAttribute('assignee_name');
            $previous = is_string($current) && $current !== '' ? $current : null;

            if ($previous === $assignee) {
                return ['Esa corrección ya tenía ese responsable.', null];
            }

            $correction->assignTo($assignee);

            // Undo puts the previous responsible back. A name that is not in the catalog (old data) could not be
            // chosen again from the list, so it is not offered.
            $undo = $previous === null || Person::canonical($previous) !== null
                ? ['action' => 'assign', 'id' => $correction->getKey(), 'assignee' => $previous ?? '']
                : null;

            return [$assignee === null ? 'Responsable quitado.' : 'Responsable actualizado.', $undo];
        });

        return $this->back($app, $message, $undo);
    }

    public function complete(Request $request, TrackedApp $app, int $correctionId): RedirectResponse
    {
        Gate::authorize('update', $app);

        [$message, $undo] = DB::transaction(function () use ($request, $app, $correctionId): array {
            $correction = $app->corrections()->lockForUpdate()->findOrFail($correctionId);

            if ($correction->isDone()) {
                return ['Esa corrección ya estaba completada.', null];
            }

            $correction->complete($request->user());

            return ['Corrección marcada como completada.', ['action' => 'reopen', 'id' => $correction->getKey()]];
        });

        return $this->back($app, $message, $undo);
    }

    public function reopen(Request $request, TrackedApp $app, int $correctionId): RedirectResponse
    {
        Gate::authorize('update', $app);

        $message = DB::transaction(function () use ($app, $correctionId): string {
            $correction = $app->corrections()->lockForUpdate()->findOrFail($correctionId);

            if (! $correction->isDone()) {
                return 'Esa corrección ya estaba pendiente.';
            }

            $correction->reopen();

            return 'Corrección reabierta.';
        });

        return $this->back($app, $message);
    }

    /**
     * A card dropped on a column of the kanban. Into desplegada it completes the correction (and fills the deployment
     * date with today), out of it reopens it into that stage; `from` is the stage the page showed, so a card that moved
     * meanwhile is refused instead of overwritten.
     */
    public function stage(MoveCorrectionStageRequest $request, TrackedApp $app, int $correctionId): RedirectResponse
    {
        $stage = (string) $request->validated('stage');
        $from = $request->validated('from');

        $message = DB::transaction(function () use ($request, $app, $correctionId, $stage, $from): string {
            $correction = $app->corrections()->lockForUpdate()->findOrFail($correctionId);
            $current = (string) $correction->getAttribute('stage');

            if (is_string($from) && $from !== '' && $from !== $current) {
                return 'Esa tarjeta ya cambió de etapa. Revisa el tablero e inténtalo de nuevo.';
            }

            if ($current === $stage) {
                return 'Esa corrección ya estaba en esa etapa.';
            }

            $correction->moveToStage($stage, $request->user());

            return 'Movida a «'.Correction::stageLabel($stage).'».';
        });

        return $this->back($app, $message, anchor: '#correccion-'.$correctionId, view: $this->view($request));
    }

    /** Sets or clears the delivery date and/or the deployment date. Who may, per date, is decided by the correction. */
    public function dates(SetCorrectionDatesRequest $request, TrackedApp $app, int $correctionId): RedirectResponse
    {
        $dates = $request->dates();

        $message = DB::transaction(function () use ($app, $correctionId, $dates): string {
            $correction = $app->corrections()->lockForUpdate()->findOrFail($correctionId);

            if (array_key_exists('deployed_date', $dates) && ! $correction->isDone()) {
                throw ValidationException::withMessages([
                    'deployed_date' => 'La fecha de despliegue solo se puede poner en una corrección desplegada.',
                ])->errorBag(SetCorrectionDatesRequest::errorBagFor($correctionId))->redirectTo(route('apps.show', $app).'#correccion-'.$correctionId);
            }

            foreach ($dates as $field => $value) {
                $correction->setAttribute($field, $value);
            }

            if (! $correction->isDirty()) {
                return count($dates) > 1 ? 'Esas fechas ya estaban así.' : 'Esa fecha ya estaba así.';
            }

            $correction->save();

            return match (true) {
                count($dates) > 1 => 'Fechas guardadas.',
                array_key_exists('delivery_date', $dates) => 'Fecha de entrega guardada.',
                default => 'Fecha de despliegue guardada.',
            };
        });

        return $this->back($app, $message, anchor: '#correccion-'.$correctionId, view: $this->view($request));
    }

    public function destroy(Request $request, TrackedApp $app, int $correctionId): RedirectResponse
    {
        Gate::authorize('update', $app);

        $neighbour = DB::transaction(function () use ($app, $correctionId): ?int {
            $correction = $app->corrections()->lockForUpdate()->findOrFail($correctionId);
            // Where the person was looking: the next item with the same status, else the previous one.
            $near = $app->corrections()->where('status', $correction->getRawOriginal('status'));
            $next = (clone $near)->where('id', '>', $correctionId)->min('id');
            $previous = (clone $near)->where('id', '<', $correctionId)->max('id');

            $correction->delete();

            return $next !== null ? (int) $next : ($previous !== null ? (int) $previous : null);
        });

        return $this->back(
            $app,
            'Corrección eliminada.',
            anchor: $neighbour === null ? '#correcciones' : '#correccion-'.$neighbour,
            view: $this->view($request),
        );
    }

    /** The view of the corrections card the person was in. Only a known value is kept: the redirect never follows input. */
    private function view(Request $request): ?string
    {
        return $request->input('vista') === 'tablero' ? 'tablero' : null;
    }

    /**
     * The corrections of the same app, never the Referer header. The message is shown inside the corrections card;
     * `$undo` (action, correction id and, for a responsible, the name to put back) makes a "Deshacer" form there.
     *
     * @param  array{action: string, id: int, assignee?: string}|null  $undo
     */
    private function back(TrackedApp $app, string $message, ?array $undo = null, string $anchor = '#correcciones', ?string $view = null): RedirectResponse
    {
        $flash = ['status' => $message, 'status_in' => 'correcciones'];

        if ($undo !== null) {
            $flash['status_undo'] = $undo;
        }

        return redirect(route('apps.show', ['app' => $app] + ($view === null ? [] : ['vista' => $view])).$anchor)->with($flash);
    }
}
