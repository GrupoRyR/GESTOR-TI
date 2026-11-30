<?php

namespace App\Http\Controllers;

use App\Enums\AppStatus;
use App\Models\TrackedApp;
use App\Support\TrackerFilters;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Moves an app to another status from a board card.
 *
 * - Ability: `update`, the one that lets a person edit the app (Admin and Gerencia any app, Owner only theirs).
 *   Status is an ordinary field of the edit form (only priority and owner are restricted), so this changes nothing
 *   about who may do what.
 * - Only the `status` column is written, through the model: the TrackedAppObserver records the old and new value
 *   in the audit log (same mechanism as the edit form), which is what the history timeline and the digest read.
 * - Concurrency: the edit form carries the row's `updated_at` as a version. A card move would fail whenever anyone
 *   edited an unrelated field, so the card carries the status it was drawn with (`from`) and the move is a
 *   compare-and-set on that column inside a row lock: it is refused only when the status itself changed meanwhile.
 * - The target is posted as `to`, never `status`: the page's own `status` filter travels in the URL query and must
 *   never be read as the new status.
 */
class AppStatusController extends Controller
{
    /** Attempts of the write when the database reports a deadlock (same as the edit form). */
    private const DEADLOCK_ATTEMPTS = 3;

    public function update(Request $request, TrackedApp $app): RedirectResponse
    {
        Gate::authorize('update', $app);

        // The board with the same filters, always in board view; never the Referer header.
        $board = route('home', TrackerFilters::fromRequest($request)->toQuery(view: TrackerFilters::VIEW_BOARD));

        try {
            $data = $request->validate([
                'to' => ['required', Rule::enum(AppStatus::class)],
                'from' => ['required', 'string', 'max:40'],
            ], [
                'to.required' => 'Elige el estado al que quieres mover la aplicación.',
                'to.enum' => 'Ese estado no existe. Elige uno de la lista.',
            ]);
            $target = AppStatus::from($data['to']);

            $message = DB::transaction(function () use ($app, $target, $data): string {
                // Work on the locked stored row, not on the possibly stale bound model.
                $locked = TrackedApp::query()->lockForUpdate()->findOrFail($app->getKey());
                $stored = (string) $locked->getRawOriginal('status');

                if ($stored !== $data['from']) {
                    $now = AppStatus::tryFrom($stored)?->label() ?? $stored;

                    throw ValidationException::withMessages([
                        'to' => $locked->code.' cambió de estado mientras mirabas el tablero (ahora: '.$now.'). Revisa el tablero y vuelve a intentarlo.',
                    ]);
                }

                if ($stored === $target->value) {
                    return $locked->code.' ya estaba en '.$target->label().'.';
                }

                // Only the status: progress and every other field stay as they are, whatever the target.
                $locked->status = $target;
                $locked->save();

                return $locked->code.' pasó a '.$target->label().'.';
            }, self::DEADLOCK_ATTEMPTS);
        } catch (ValidationException $e) {
            // Invalid input or a stale card: back to the same board, with the message, never to the Referer.
            throw $e->redirectTo($board);
        }

        return redirect($board)->with('status', $message);
    }
}
