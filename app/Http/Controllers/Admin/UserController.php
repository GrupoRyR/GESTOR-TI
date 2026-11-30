<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ChangeSetting;
use App\Actions\ChangeUserRole;
use App\Actions\CreateUser;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminWriteRequest;
use App\Http\Requests\Admin\ChangeUserRoleRequest;
use App\Http\Requests\Admin\CreateUserRequest;
use App\Models\Identity;
use App\Models\NotificationRecipient;
use App\Models\User;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Users: list and search, create, change role. The rules live in the actions, shared with `users:create-admin`; this
 * class only maps a refusal to a message. The company of a user is shown but never edited: IdentityResolver sets it
 * from the identity used on every sign-in. Access is removed by unlinking identities (the identities screen).
 */
class UserController extends Controller
{
    /** Most rows shown; a search narrows the list. */
    private const LIMIT = 200;

    private const MAX_SEARCH = 100;

    /** @var array<string, string> */
    private const REFUSALS = [
        CreateUser::EMAIL_TAKEN => 'Ya existe un usuario con ese correo. Revisa la lista e inténtalo de nuevo.',
        CreateUser::INVALID_NAME => 'El nombre no es válido.',
        CreateUser::INVALID_EMAIL => 'El correo no es válido.',
        ChangeUserRole::USER_GONE => 'Ese usuario ya no existe.',
        ChangeSetting::CONFLICT => 'Otra persona estaba cambiando la configuración al mismo tiempo. No se cambió nada: inténtalo de nuevo.',
        ChangeUserRole::SELF_ROLE => 'No puedes cambiar tu propio rol. Pídelo a otra persona administradora.',
        ChangeUserRole::ADMIN_ACCESS => 'No se cambió el rol: después del cambio ningún administrador podría iniciar sesión. Vincula antes una identidad válida a otro administrador.',
    ];

    public function index(AdminWriteRequest $request): View
    {
        Gate::authorize('administer');

        $term = $request->query('q');
        $term = is_string($term) ? trim(mb_substr($term, 0, self::MAX_SEARCH)) : '';

        $query = User::query();
        if ($term !== '') {
            // "!" is the escape character so a typed % or _ is a plain character (portable, unlike backslash).
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::lower($term)).'%';
            $query->where(fn ($match) => $match
                ->whereRaw("lower(name) like ? escape '!'", [$like])
                ->orWhereRaw("lower(email) like ? escape '!'", [$like]));
        }

        $total = (clone $query)->count();
        $users = $query->with('company:id,name')->withCount('identities')->orderBy('name')->orderBy('id')->limit(self::LIMIT)->get();

        return view('admin.users', [
            'users' => $users,
            'total' => $total,
            'term' => $term,
            'roles' => UserRole::cases(),
            'signable' => Identity::query()->valid()->whereIn('identities.user_id', $users->modelKeys())
                ->distinct()->pluck('identities.user_id')->flip()->all(),
            // Addresses linked to a user: whoever controls them can comment as that user by e-mail reply.
            'linkedRecipients' => NotificationRecipient::query()->whereIn('user_id', $users->modelKeys())
                ->orderBy('email')->orderBy('id')->get(['id', 'user_id', 'kind', 'email', 'active'])->groupBy('user_id'),
            'kindLabels' => RecipientController::KINDS,
            'currentUserId' => $request->user()->getKey(),
        ]);
    }

    public function store(CreateUserRequest $request, CreateUser $create): RedirectResponse
    {
        Gate::authorize('administer');

        try {
            $user = $create->handle($request->validated('name'), $request->validated('email'), UserRole::from($request->validated('role')));
        } catch (DomainException $refusal) {
            return $this->refused($refusal);
        }

        return redirect()->route('admin.users.index')
            ->with('status', "Usuario {$user->name} creado como {$user->role->label()}. Vincula su cuenta de Microsoft en Identidades para que pueda entrar.");
    }

    public function updateRole(ChangeUserRoleRequest $request, ChangeUserRole $changeRole, string $userId): RedirectResponse
    {
        Gate::authorize('administer');

        $user = User::query()->find($userId);

        if ($user === null) {
            return $this->refused(new DomainException(ChangeUserRole::USER_GONE));
        }

        $role = UserRole::from($request->validated('role'));

        try {
            $changeRole->handle($user, $role, $request->user());
        } catch (DomainException $refusal) {
            return $this->refused($refusal, '#usuario-'.$user->getKey());
        }

        return redirect(route('admin.users.index').'#usuario-'.$user->getKey())
            ->with('status', "Rol de {$user->name}: {$role->label()}.");
    }

    private function refused(DomainException $refusal, string $anchor = ''): RedirectResponse
    {
        return redirect(route('admin.users.index').$anchor)
            ->with('admin_error', self::REFUSALS[$refusal->getMessage()] ?? 'No se pudo completar la acción.');
    }
}
