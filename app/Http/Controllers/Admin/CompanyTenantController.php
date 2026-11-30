<?php

namespace App\Http\Controllers\Admin;

use App\Actions\AssignCompanyTenant;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateCompanyTenantRequest;
use App\Models\Company;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The tenant allow-list: which Microsoft Entra tenant may sign in for each company. The rules live in
 * AssignCompanyTenant, shared with `companies:set-tenant`.
 */
class CompanyTenantController extends Controller
{
    /** @var array<string, string> */
    private const REFUSALS = [
        AssignCompanyTenant::INVALID_TENANT => 'El tenant debe ser un GUID, por ejemplo 00000000-0000-0000-0000-000000000000.',
        AssignCompanyTenant::TENANT_TAKEN => 'Ese tenant ya está asignado a otra empresa.',
        AssignCompanyTenant::SESSION_COMPANY => 'No puedes cambiar ni quitar el tenant de la empresa con la que iniciaste sesión: te quedarías sin acceso. Pídelo a otra persona administradora o usa el comando companies:set-tenant.',
        AssignCompanyTenant::ADMIN_ACCESS => 'No se guardó: después del cambio ningún administrador podría iniciar sesión. Otra persona administradora cambió antes el acceso de otra empresa. Revisa la lista e inténtalo de nuevo, o usa el comando companies:set-tenant.',
        AssignCompanyTenant::COMPANY_GONE => 'Esa empresa ya no existe.',
    ];

    public function index(): View
    {
        Gate::authorize('administer');

        return view('admin.companies', [
            'companies' => Company::query()
                ->withCount('identities')
                // Identities that sign in through the company's current tenant: what a change would cut off.
                ->withCount(['identities as affected_identities_count' => fn ($identities) => $identities->whereColumn('identities.tenant_id', 'companies.tenant_id')])
                ->orderBy('name')->orderBy('id')->get(),
        ]);
    }

    public function update(UpdateCompanyTenantRequest $request, AssignCompanyTenant $assign): RedirectResponse
    {
        Gate::authorize('administer');

        $company = $request->company();

        $back = route('admin.companies.index').'#empresa-'.$company->getKey();
        $tenant = $request->validated('tenant_id');

        try {
            $assign->handle($company, $tenant, $request->sessionIdentityId());
        } catch (DomainException $refusal) {
            return redirect($back)->with('admin_error', self::REFUSALS[$refusal->getMessage()] ?? 'No se pudo completar la acción.');
        }

        return redirect($back)->with('status', $tenant === null
            ? "Se quitó el tenant de {$company->name}. Nadie de ese tenant puede iniciar sesión."
            : "Tenant de {$company->name} actualizado.");
    }
}
