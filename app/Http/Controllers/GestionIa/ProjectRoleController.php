<?php

namespace App\Http\Controllers\GestionIa;

use App\Http\Controllers\Controller;
use App\Models\ProjectRole;
use App\Models\ProjectRoleMember;
use App\Models\TrackedApp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Gestión IA screen B4 (Admin only): the roles of one project and the people in each role.
 *
 * - The project is chosen by its app code in the query (`?app=APP-05`); the first app by name otherwise.
 * - Add a role (its key is derived from the name and must be new in the app), mark or unmark the approver (one per app,
 *   ProjectRole::makeApprover), delete a role (its checks keep their role key and show «sin rol»).
 * - Add a person (name and Microsoft e-mail, unique inside the role) and remove one. Every change is audited by the
 *   models, by name only.
 * - Ids are plain numbers looked up after the gate (403 before 404); a person is looked up inside its role.
 */
class ProjectRoleController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('manage-gestion-ia');

        $apps = TrackedApp::query()->orderBy('name')->get(['id', 'code', 'name']);
        $code = $request->query('app');
        $app = (is_string($code) ? $apps->firstWhere('code', strtoupper($code)) : null) ?? $apps->first();

        $roles = $app === null ? collect() : ProjectRole::query()
            ->where('app_id', $app->id)
            ->with('members')
            ->orderByDesc('is_approver')
            ->orderBy('name')
            ->get();

        return view('gestion-ia.roles', ['apps' => $apps, 'app' => $app, 'roles' => $roles]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage-gestion-ia');

        $data = $request->validateWithBag('rol', [
            'app' => ['required', 'string', Rule::exists('apps', 'code')],
            'name' => ['required', 'string', 'max:'.ProjectRole::MAX_NAME],
            'is_approver' => ['nullable', 'in:1'],
        ], [], ['app' => 'proyecto', 'name' => 'nombre del rol']);

        $app = TrackedApp::query()->where('code', $data['app'])->firstOrFail();
        $name = trim($data['name']);
        $key = ProjectRole::keyFromName($name);
        $back = redirect()->route('gestion-ia.roles.index', ['app' => $app->code]);

        if ($key === '') {
            return $back->withErrors(['name' => 'Escribe un nombre con letras o números.'], 'rol')->withInput();
        }
        if (ProjectRole::query()->where('app_id', $app->id)->count() >= ProjectRole::MAX_PER_APP) {
            return $back->withErrors(['name' => 'Este proyecto ya tiene '.ProjectRole::MAX_PER_APP.' roles.'], 'rol')->withInput();
        }

        try {
            $role = DB::transaction(function () use ($app, $name, $key, $data): ProjectRole {
                $role = new ProjectRole(['key' => $key, 'name' => $name]);
                $role->app_id = $app->id;
                $role->save();

                if (($data['is_approver'] ?? null) === '1') {
                    $role->makeApprover();
                }

                return $role;
            });
        } catch (UniqueConstraintViolationException) {
            return $back->withErrors(['name' => 'Ya existe un rol con ese nombre en este proyecto.'], 'rol')->withInput();
        }

        return $back->with('status', 'Rol «'.$role->name.'» añadido.');
    }

    public function approver(Request $request, int $roleId): RedirectResponse
    {
        Gate::authorize('manage-gestion-ia');

        $role = ProjectRole::query()->with('app:id,code')->findOrFail($roleId);
        $make = $request->input('approver') === '1';

        $make ? $role->makeApprover() : $role->clearApprover();

        return redirect()->route('gestion-ia.roles.index', ['app' => $role->app->code])
            ->with('status', $make ? '«'.$role->name.'» es ahora el aprobador del área.' : '«'.$role->name.'» ya no es el aprobador del área.');
    }

    public function destroy(int $roleId): RedirectResponse
    {
        Gate::authorize('manage-gestion-ia');

        $role = ProjectRole::query()->with('app:id,code')->findOrFail($roleId);
        $code = $role->app->code;
        $role->delete();

        return redirect()->route('gestion-ia.roles.index', ['app' => $code])->with('status', 'Rol «'.$role->name.'» eliminado.');
    }

    public function storeMember(Request $request, int $roleId): RedirectResponse
    {
        Gate::authorize('manage-gestion-ia');

        $role = ProjectRole::query()->with('app:id,code')->findOrFail($roleId);
        $back = redirect()->route('gestion-ia.roles.index', ['app' => $role->app->code]);
        $bag = 'persona'.$role->id;

        $data = $request->validateWithBag($bag, [
            'name' => ['required', 'string', 'max:'.ProjectRoleMember::MAX_NAME],
            'email' => ['required', 'string', 'max:'.ProjectRoleMember::MAX_EMAIL, 'email:rfc'],
        ], [], ['name' => 'nombre', 'email' => 'correo de Microsoft']);

        $email = ProjectRoleMember::normalizeEmail($data['email']);
        if ($role->members()->count() >= ProjectRoleMember::MAX_PER_ROLE) {
            return $back->withErrors(['email' => 'Este rol ya tiene '.ProjectRoleMember::MAX_PER_ROLE.' personas.'], $bag)->withInput();
        }

        try {
            $member = $role->members()->create(['name' => trim($data['name']), 'email' => $email]);
        } catch (UniqueConstraintViolationException) {
            return $back->withErrors(['email' => 'Esa persona ya está en este rol.'], $bag)->withInput();
        }

        return $back->with('status', $member->name.' añadido a «'.$role->name.'».');
    }

    public function destroyMember(int $roleId, int $memberId): RedirectResponse
    {
        Gate::authorize('manage-gestion-ia');

        $role = ProjectRole::query()->with('app:id,code')->findOrFail($roleId);
        $member = $role->members()->whereKey($memberId)->firstOrFail();
        $member->delete();

        return redirect()->route('gestion-ia.roles.index', ['app' => $role->app->code])
            ->with('status', $member->name.' ya no está en «'.$role->name.'».');
    }
}
