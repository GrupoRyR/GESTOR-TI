<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePersonRequest;
use App\Models\Person;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The catalog of people that can be chosen as "responsable": adding one from the create / edit form of an app.
 *
 * - Works without JavaScript: the form's "Agregar responsable" button posts the whole form here (`formaction`),
 *   the person is created, and the form is shown again with everything the user had typed, now with the new
 *   person chosen as the responsible. The app itself is not saved.
 * - The form sends its method override too (`_method=PUT` on the edit form), so the route accepts POST and PUT.
 * - Abilities: see StorePersonRequest. The catalog is shared by every app and is only a list of choices; the
 *   responsible of an app stays stored by name.
 */
class PersonController extends Controller
{
    public function store(StorePersonRequest $request): RedirectResponse
    {
        $name = (string) $request->validated('new_person');
        $back = $request->formUrl();

        try {
            DB::transaction(function () use ($name, $back): void {
                if (Person::query()->count() >= Person::MAX) {
                    throw ValidationException::withMessages([
                        'new_person' => 'Ya hay '.Person::MAX.' responsables en la lista. Usa uno de los que ya existen.',
                    ])->redirectTo($back.'#campo-new_person');
                }

                Person::query()->create(['name' => $name]);
            });
        } catch (UniqueConstraintViolationException) {
            // Two people added the same name at once: the unique index decides.
            throw ValidationException::withMessages([
                'new_person' => 'Ya existe un responsable con ese nombre. Elígelo en la lista.',
            ])->redirectTo($back.'#campo-new_person');
        }

        // The form comes back exactly as it was sent (the field values, the version it was loaded with), with the new
        // person chosen. The tokens and the helper fields of this request are not part of the form's data.
        $input = $request->except(['_token', '_method', 'new_person', 'return_to']);
        $input['owner_name'] = $name;

        return redirect($back.'#campo-owner_name')
            ->withInput($input)
            ->with('status', 'Responsable agregado y elegido. Falta guardar la aplicación para que quede asignado.');
    }
}
