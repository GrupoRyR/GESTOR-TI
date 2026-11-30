<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveModuleRequest;
use App\Models\AppModule;
use App\Models\TrackedApp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The module catalog of an app: add, rename and remove a module.
 *
 * - Ability: `update` on the app, the one that lets a person edit it. Readers see the list and change nothing.
 * - Every change goes through the model, so App\Observers\AppModuleObserver records it in the audit log and the
 *   app's history shows it.
 * - A module is addressed by a plain numeric id inside its app (`$app->modules()`): the id of a module of another
 *   app is a 404, and the ability is checked before the id is looked up, so a person who may not edit gets 403
 *   whatever the id.
 * - Removing a module keeps its corrections: the database sets their module to null (they then belong to the app
 *   as a whole).
 */
class ModuleController extends Controller
{
    public function store(SaveModuleRequest $request, TrackedApp $app): RedirectResponse
    {
        $name = (string) $request->validated('name');

        try {
            DB::transaction(function () use ($app, $name): void {
                if ($app->modules()->count() >= AppModule::MAX_PER_APP) {
                    throw ValidationException::withMessages([
                        'name' => 'Esta aplicación ya tiene '.AppModule::MAX_PER_APP.' módulos. Elimina alguno que ya no haga falta antes de agregar otro.',
                    ])->redirectTo(route('apps.show', $app).'#modulos');
                }

                $module = new AppModule(['name' => $name]);
                // Assigned explicitly, never from input.
                $module->app_id = $app->getKey();
                $module->save();
            });
        } catch (UniqueConstraintViolationException) {
            // Two people added the same name at once: the index decides, the message is the usual one.
            throw ValidationException::withMessages(['name' => 'Esta aplicación ya tiene un módulo con ese nombre.'])
                ->redirectTo(route('apps.show', $app).'#modulos');
        }

        return $this->back($app, 'Módulo agregado.');
    }

    public function update(SaveModuleRequest $request, TrackedApp $app, int $moduleId): RedirectResponse
    {
        $name = (string) $request->validated('name');

        try {
            $message = DB::transaction(function () use ($app, $moduleId, $name): string {
                $module = $app->modules()->lockForUpdate()->findOrFail($moduleId);

                if ($module->name === $name) {
                    return 'El módulo ya se llamaba así.';
                }

                $module->name = $name;
                $module->save();

                return 'Módulo renombrado.';
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Esta aplicación ya tiene un módulo con ese nombre.'])
                ->errorBag('module-'.$moduleId)
                ->redirectTo(route('apps.show', $app).'#modulos');
        }

        return $this->back($app, $message);
    }

    public function destroy(Request $request, TrackedApp $app, int $moduleId): RedirectResponse
    {
        Gate::authorize('update', $app);

        DB::transaction(function () use ($app, $moduleId): void {
            $app->modules()->lockForUpdate()->findOrFail($moduleId)->delete();
        });

        return $this->back($app, 'Módulo eliminado. Sus correcciones se conservaron, ahora sin módulo.');
    }

    /** The modules of the same app, never the Referer header. The message is shown inside the modules card. */
    private function back(TrackedApp $app, string $message): RedirectResponse
    {
        return redirect(route('apps.show', $app).'#modulos')->with(['status' => $message, 'status_in' => 'modulos']);
    }
}
