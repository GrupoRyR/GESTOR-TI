<?php

namespace App\Http\Controllers;

use App\Http\Requests\CorrectionImageRequest;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The picture of a correction: add or replace it, remove it and see it.
 *
 * - Add, replace and remove need the `update` ability on the app (Admin and Gerencia any app, Owner only theirs). The
 *   ability is checked before the correction is looked up, so a person who may not edit gets 403 whatever the id, and
 *   the id of a correction of another app is a 404 (it is only looked up through `$app->corrections()`).
 * - Seeing it needs only the `view` ability, which every signed-in role has. The file lives on the private disk and is
 *   never reachable from a public URL: this is the only way to read it.
 * - A completed correction keeps its picture as it is: to change it, reopen the correction.
 * - Every change goes through the model, so App\Observers\CorrectionObserver records it (`image_added`, `image_replaced`,
 *   `image_removed`) without the file name. The message is flashed inside the corrections card like the other actions,
 *   with no "Deshacer": a deleted file cannot be put back.
 */
class CorrectionImageController extends Controller
{
    private const MESSAGE_DONE = 'Esa corrección ya está completada. Reábrela para cambiar su imagen.';

    public function store(CorrectionImageRequest $request, TrackedApp $app, int $correctionId, CorrectionImageStore $images): RedirectResponse
    {
        $file = $request->file('image');
        if (! $file instanceof UploadedFile) {
            abort(422);
        }

        $newPath = null;

        try {
            $message = DB::transaction(function () use ($app, $correctionId, $images, $file, &$newPath): string {
                $correction = $app->corrections()->lockForUpdate()->findOrFail($correctionId);

                if ($correction->isDone()) {
                    return self::MESSAGE_DONE;
                }

                return $images->attach($correction, $file, $newPath) ? 'Imagen cambiada.' : 'Imagen agregada.';
            });
        } catch (Throwable $e) {
            // The change did not commit: the file written for it must not stay behind.
            if ($newPath !== null) {
                $images->forgetNow($newPath);
            }

            throw $e;
        }

        return $this->back($app, $message);
    }

    public function destroy(Request $request, TrackedApp $app, int $correctionId, CorrectionImageStore $images): RedirectResponse
    {
        Gate::authorize('update', $app);

        $message = DB::transaction(function () use ($app, $correctionId, $images): string {
            $correction = $app->corrections()->lockForUpdate()->findOrFail($correctionId);

            if ($correction->isDone()) {
                return self::MESSAGE_DONE;
            }

            if (! $correction->hasImage()) {
                return 'Esa corrección no tiene imagen.';
            }

            $images->detach($correction);

            return 'Imagen quitada.';
        });

        return $this->back($app, $message);
    }

    public function show(Request $request, TrackedApp $app, int $correctionId, CorrectionImageStore $images): StreamedResponse
    {
        Gate::authorize('view', $app);

        $correction = $app->corrections()->findOrFail($correctionId);

        return $images->response($correction) ?? abort(404);
    }

    /** The corrections of the same app, never the Referer header. */
    private function back(TrackedApp $app, string $message): RedirectResponse
    {
        return redirect(route('apps.show', $app).'#correcciones')->with(['status' => $message, 'status_in' => 'correcciones']);
    }
}
