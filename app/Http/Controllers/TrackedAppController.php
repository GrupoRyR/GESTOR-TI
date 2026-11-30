<?php

namespace App\Http\Controllers;

use App\Actions\SetAppPriority;
use App\Enums\PriorityTier;
use App\Http\Requests\SaveAppRequest;
use App\Models\Person;
use App\Models\TrackedApp;
use App\Models\User;
use App\Support\Audit\AuditTimeline;
use App\Support\TrackerFilters;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class TrackedAppController extends Controller
{
    /** Attempts of the save unit when the database reports a deadlock. */
    private const DEADLOCK_ATTEMPTS = 3;

    public function show(Request $request, TrackedApp $app): View
    {
        Gate::authorize('view', $app);

        // Eager loading keeps the query count flat however many comments there are.
        $app->load([
            'ownerUser:id,name',
            'overlaps:apps.id,apps.code,apps.name',
            'comments' => fn ($comments) => $comments->oldest()->oldest('id'),
            'comments.user:id,name',
            'modules',
            'corrections.module:id,name',
            'corrections.creator:id,name',
            'corrections.completer:id,name',
        ]);

        // Only the whitelisted filters of the list, rebuilt from scratch:
        // never the Referer header or a free "back" parameter.
        $filters = TrackerFilters::fromRequest($request)->toQuery();

        return view('tracker.show', [
            'app' => $app,
            // One page (50 entries) of the audit history, already worded in Spanish; three queries whatever their number.
            // `historial` is the page number; a missing or invalid value is page 1.
            // The catalog of people, for the responsible of each correction.
            'people' => Person::names(),
            'timeline' => AuditTimeline::forApp($app, AuditTimeline::pageFrom($request->query('historial')), $request->user()?->can('view-gestion-ia') ?? false),
            'backUrl' => route('home', $filters),
            'filters' => $filters,
            // The corrections card as a list (default) or as the four-stage kanban (`?vista=tablero`); anything else is the list.
            'view' => $request->query('vista') === 'tablero' ? 'tablero' : 'lista',
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', TrackedApp::class);

        return view('tracker.create', $this->formData(new TrackedApp));
    }

    public function edit(TrackedApp $app): View
    {
        Gate::authorize('update', $app);

        return view('tracker.edit', ['app' => $app] + $this->formData($app));
    }

    public function store(SaveAppRequest $request, SetAppPriority $setPriority): RedirectResponse
    {
        // The whole unit may run again after a deadlock: it builds a fresh model every time.
        $app = $this->saveUnit($request, function () use ($request, $setPriority): TrackedApp {
            $app = new TrackedApp;
            $app->fill($request->appAttributes());
            // Not fillable: assigned explicitly, and only for the roles that may.
            $app->code = $request->validated('code');
            if ($request->canAssignOwner() && $request->submitted('owner_user_id')) {
                $app->owner_user_id = $request->requestedOwnerId();
            }
            $app->save();

            if ($request->canSetPriority() && ($request->requestedRank() !== null || $request->requestedTier() !== null)) {
                $setPriority->handle($request->user(), $app, $request->requestedRank(), $request->requestedTier());
            }

            return $app;
        }, creating: true);

        return redirect()->route('apps.show', $app)->with('status', 'Aplicación creada.');
    }

    public function update(SaveAppRequest $request, TrackedApp $app, SetAppPriority $setPriority): RedirectResponse
    {
        $this->saveUnit($request, function () use ($request, $setPriority, $app): TrackedApp {
            // Work on the locked stored row, not on the possibly stale bound model.
            $locked = TrackedApp::query()->lockForUpdate()->findOrFail($app->getKey());

            // A row without updated_at counts as version 0, same as the form shows.
            if ((int) ($locked->updated_at?->getTimestamp() ?? 0) !== (int) $request->validated('version')) {
                throw ValidationException::withMessages([
                    'version' => 'Esta aplicación cambió mientras la editabas. Recarga la página para ver la versión actual y vuelve a aplicar tus cambios.',
                ]);
            }

            $locked->fill($request->appAttributes());
            // An absent key is not a cleared field: only what the form sent is touched.
            if ($request->canAssignOwner() && $request->submitted('owner_user_id')) {
                $locked->owner_user_id = $request->requestedOwnerId();
            }
            $locked->save();

            if ($request->canSetPriority()) {
                $this->applyPriority($locked, $request, $setPriority);
            }

            return $locked;
        }, creating: false);

        return redirect()->route('apps.show', $app)->with('status', 'Cambios guardados.');
    }

    /**
     * Runs the save as one transaction that is retried after a deadlock (only
     * the outermost transaction can be retried) and turns the failures a user
     * can fix, or retry, into inline form errors on the pinned redirect.
     *
     * @param  callable(): TrackedApp  $unit
     */
    private function saveUnit(SaveAppRequest $request, callable $unit, bool $creating): TrackedApp
    {
        try {
            return DB::transaction($unit, self::DEADLOCK_ATTEMPTS);
        } catch (ValidationException $e) {
            // Rolled back as a whole: nothing half-saved. Pin the redirect.
            throw $e->redirectTo($request->failureUrl());
        } catch (UniqueConstraintViolationException $e) {
            // Somebody else took the code, or the rank, between validation and the write.
            $onRank = ! $creating || str_contains($e->getMessage(), 'priority_rank');

            throw ValidationException::withMessages($onRank
                ? ['priority_rank' => 'Ese puesto de prioridad acaba de ocuparse. Inténtalo de nuevo.']
                : ['code' => 'Ya existe una aplicación con ese código.'])->redirectTo($request->failureUrl());
        } catch (Throwable $e) {
            if (! $this->isConcurrencyFailure($e)) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'form' => 'No se pudo guardar por un conflicto temporal con otro cambio. Inténtalo de nuevo.',
            ])->redirectTo($request->failureUrl());
        }
    }

    /**
     * Changes rank and tier only through the action, and only the parts the form sent
     * and that differ from what is stored (compared as raw text, so a legacy tier
     * outside the enum cannot throw).
     */
    private function applyPriority(TrackedApp $stored, SaveAppRequest $request, SetAppPriority $setPriority): void
    {
        $storedRank = ($rank = $stored->getRawOriginal('priority_rank')) === null ? null : (int) $rank;
        $storedTier = ($tier = $stored->getRawOriginal('priority_tier')) === null ? null : (string) $tier;

        $rank = $request->submitted('priority_rank') ? $request->requestedRank() : $storedRank;
        $tierText = $request->submitted('priority_tier') ? $request->submittedTier() : $storedTier;

        if ($rank === $storedRank && $tierText === $storedTier) {
            return;
        }

        $tier = $tierText === null ? null : PriorityTier::tryFrom($tierText);
        if ($tierText !== null && $tier === null) {
            // The stored tier is outside the enum and the action would clear it: ask for a valid one.
            throw ValidationException::withMessages([
                'priority_tier' => 'El plazo guardado ya no es válido: elige uno de la lista para cambiar el puesto.',
            ]);
        }

        $setPriority->handle($request->user(), $stored, $rank, $tier);
    }

    private function isConcurrencyFailure(Throwable $e): bool
    {
        return $e instanceof DeadlockException
            || ($e instanceof QueryException && Str::contains($e->getMessage(), ['Deadlock found', 'deadlock detected', 'Lock wait timeout']));
    }

    /**
     * The responsible stored on the app when the catalog does not have that name (any case), or null.
     *
     * @param  list<string>  $people
     */
    private function legacyOwner(TrackedApp $app, array $people): ?string
    {
        $stored = $app->getRawOriginal('owner_name');

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        return in_array(Person::keyFor($stored), array_map(Person::keyFor(...), $people), true) ? null : $stored;
    }

    /**
     * Raw values for the form (strings, so a legacy value outside an enum does
     * not throw) plus what the actor may edit.
     *
     * @return array<string, mixed>
     */
    private function formData(TrackedApp $app): array
    {
        $exists = $app->exists;
        $raw = fn (string $column): ?string => ($v = $app->getRawOriginal($column)) === null ? null : (string) $v;

        $user = request()->user();
        $canOwner = Gate::forUser($user)->allows('assignOwner', $app);

        return [
            'values' => [
                'code' => $raw('code') ?? '',
                'name' => $raw('name') ?? '',
                'company_scope' => $raw('company_scope') ?? '',
                'origin' => $raw('origin') ?? 'ti',
                'status' => $raw('status') ?? 'pendiente',
                'progress' => $raw('progress') ?? '0',
                'owner_name' => $raw('owner_name') ?? '',
                'target_date' => $exists ? ($app->target_date?->format('Y-m-d') ?? '') : '',
                'areas' => $exists ? implode(', ', is_array($app->areas) ? array_filter($app->areas, 'is_string') : []) : '',
                'description' => $raw('description') ?? '',
                'next_step' => $raw('next_step') ?? '',
                'expected_impact' => $raw('expected_impact') ?? '',
                'risk_governance' => $raw('risk_governance') ?? '',
                'possible_duplicate' => (bool) $raw('possible_duplicate'),
                'priority_rank' => $raw('priority_rank') ?? '',
                'priority_tier' => $raw('priority_tier') ?? '',
                'owner_user_id' => $raw('owner_user_id') ?? '',
                // Seconds since the epoch; 0 for a row without updated_at.
                'version' => $exists ? (string) ($app->updated_at?->getTimestamp() ?? 0) : '',
            ],
            // Stored enum text that is no longer a valid case, offered as the current option.
            'legacy' => $exists ? array_filter([
                'status' => $app->legacyValue('status'),
                'origin' => $app->legacyValue('origin'),
                'company_scope' => $app->legacyValue('company_scope'),
                'priority_tier' => $app->legacyValue('priority_tier'),
            ], fn ($v) => $v !== null) : [],
            // The catalog of responsibles, and the stored one when it is not in it (old data).
            'people' => $people = Person::names(),
            'legacyOwner' => $this->legacyOwner($app, $people),
            'canSetPriority' => Gate::forUser($user)->allows('setPriority', $app),
            'canAssignOwner' => $canOwner,
            'users' => $canOwner ? User::query()->orderBy('name')->get(['id', 'name']) : collect(),
        ];
    }
}
