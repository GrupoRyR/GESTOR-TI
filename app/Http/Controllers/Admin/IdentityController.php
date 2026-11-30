<?php

namespace App\Http\Controllers\Admin;

use App\Actions\LinkIdentity;
use App\Actions\RejectIdentityRequest;
use App\Actions\UnlinkIdentity;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminWriteRequest;
use App\Http\Requests\Admin\LinkIdentityRequest;
use App\Models\Identity;
use App\Models\IdentityRequest;
use App\Models\User;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The identity queue: pending requests (approve to a chosen user, or reject) and the linked identities
 * (unlink). The rules live in the actions, shared with the artisan commands; this class only maps a refusal
 * to a message. Every write returns to the queue with a status or an error, never a 500 for a lost race.
 */
class IdentityController extends Controller
{
    /** Most rows shown per section; the queue is expected to stay small. */
    private const LIMIT = 200;

    /** @var array<string, string> */
    private const REFUSALS = [
        LinkIdentity::REQUEST_GONE => 'Esa solicitud ya no existe: otra persona la aprobó o la rechazó.',
        LinkIdentity::OWNED_BY_OTHER => 'Esa identidad de Microsoft ya pertenece a otro usuario. No se vinculó.',
        LinkIdentity::STALE_TENANT => 'El tenant de esa solicitud ya no está asignado a su empresa, así que la identidad no podría iniciar sesión. Recházala: la persona creará otra solicitud la próxima vez que entre.',
        LinkIdentity::CONFLICT => 'Esa identidad se vinculó al mismo tiempo desde otro lugar. Revisa la lista e inténtalo de nuevo.',
        UnlinkIdentity::IDENTITY_GONE => 'Esa identidad ya no existe: otra persona la desvinculó.',
        UnlinkIdentity::SESSION_IDENTITY => 'No puedes desvincular la identidad con la que iniciaste sesión si es la única que te da acceso.',
        UnlinkIdentity::LAST_ADMIN_IDENTITY => 'No se puede quitar la última identidad con acceso de un administrador.',
    ];

    public function index(AdminWriteRequest $request): View
    {
        Gate::authorize('administer');

        $users = User::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'email', 'role']);

        return view('admin.identities', [
            'requests' => IdentityRequest::query()->with('company:id,name')->latest('last_seen_at')->latest('id')->limit(self::LIMIT)->get(),
            'pendingTotal' => IdentityRequest::query()->count(),
            'users' => $users,
            'linked' => User::query()
                ->has('identities')
                ->with(['identities' => fn ($identities) => $identities->with('company:id,name,tenant_id')->orderBy('id')])
                ->orderBy('name')->orderBy('id')
                ->limit(self::LIMIT)
                ->get(['id', 'name', 'email', 'role']),
            'sessionIdentityId' => $request->sessionIdentityId(),
        ]);
    }

    public function approve(LinkIdentityRequest $request, LinkIdentity $link, string $requestId): RedirectResponse
    {
        Gate::authorize('administer');

        $user = User::query()->findOrFail($request->validated('user_id'));

        try {
            $consumed = $link->handle($requestId, $user);
        } catch (DomainException $refusal) {
            return $this->refused($refusal);
        }

        return $this->done("Identidad de {$consumed->email} vinculada a {$user->name}.");
    }

    public function reject(AdminWriteRequest $request, RejectIdentityRequest $reject, string $requestId): RedirectResponse
    {
        Gate::authorize('administer');

        try {
            $rejected = $reject->handle($requestId);
        } catch (DomainException $refusal) {
            return $this->refused($refusal);
        }

        return $this->done("Solicitud de {$rejected->email} rechazada.");
    }

    public function unlink(AdminWriteRequest $request, UnlinkIdentity $unlink, string $identityId): RedirectResponse
    {
        Gate::authorize('administer');

        try {
            $removed = $unlink->handle($request->user(), $identityId, $request->sessionIdentityId());
        } catch (DomainException $refusal) {
            return $this->refused($refusal);
        }

        return $this->done("Identidad {$removed->email} desvinculada.");
    }

    private function done(string $message): RedirectResponse
    {
        return redirect()->route('admin.identities.index')->with('status', $message);
    }

    private function refused(DomainException $refusal): RedirectResponse
    {
        return redirect()->route('admin.identities.index')
            ->with('admin_error', self::REFUSALS[$refusal->getMessage()] ?? 'No se pudo completar la acción.');
    }
}
