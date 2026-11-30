<?php

namespace App\Http\Requests\Admin;

use App\Actions\AssignCompanyTenant;
use App\Models\Company;
use App\Models\Identity;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Set, replace or clear the tenant of one company. Only `tenant_id` (and the confirmation) is read; the company
 * comes from the route id.
 *
 * Changing a tenant that is set today ends the access of every identity that signed in through it, so the
 * explicit `confirm_change` checkbox is required when the company has a tenant and the value changes, and either
 * the tenant is being cleared or at least one identity uses it today.
 *
 * The company is looked up only after the gate has passed (rules() runs after authorization), so a non-admin gets
 * 403 whether or not the id exists, and an admin gets 404 for an unknown one.
 */
class UpdateCompanyTenantRequest extends AdminWriteRequest
{
    private ?Company $company = null;

    /**
     * @throws ModelNotFoundException
     */
    public function company(): Company
    {
        return $this->company ??= Company::query()->findOrFail($this->route('companyId'));
    }

    protected function prepareForValidation(): void
    {
        $this->errorBag = 'empresa-'.$this->route('companyId');

        $tenant = $this->input('tenant_id');
        $tenant = is_string($tenant) ? Str::lower(trim($tenant)) : $tenant;

        $this->merge(['tenant_id' => $tenant === '' ? null : $tenant]);
    }

    /** Identities that can sign in through the company's current tenant, i.e. the ones a change would cut off. */
    public function affectedIdentities(): int
    {
        $company = $this->company();

        return $company->tenant_id === null ? 0 : Identity::query()
            ->where('company_id', $company->id)
            ->where('tenant_id', $company->tenant_id)
            ->count();
    }

    private function needsConfirmation(): bool
    {
        $company = $this->company();
        $new = $this->input('tenant_id');

        if ($company->tenant_id === null || $new === $company->tenant_id) {
            return false;
        }

        return $new === null || $this->affectedIdentities() > 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tenant_id' => ['nullable', 'string', 'regex:'.AssignCompanyTenant::GUID, Rule::unique('companies', 'tenant_id')->ignore($this->company()->getKey())],
            'confirm_change' => $this->needsConfirmation() ? ['accepted'] : ['nullable'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $affected = $this->affectedIdentities();

        return [
            'tenant_id.string' => 'El tenant debe ser un GUID, por ejemplo 00000000-0000-0000-0000-000000000000.',
            'tenant_id.regex' => 'El tenant debe ser un GUID, por ejemplo 00000000-0000-0000-0000-000000000000.',
            'tenant_id.unique' => 'Ese tenant ya está asignado a otra empresa.',
            'confirm_change.accepted' => 'Confirma que entiendes que '.($affected === 0
                ? 'nadie de este tenant podrá iniciar sesión.'
                : self::identities($affected).' dejar'.($affected === 1 ? 'á' : 'án').' de funcionar.'),
        ];
    }

    /** "1 identidad" or "3 identidades". */
    public static function identities(int $count): string
    {
        return $count === 1 ? '1 identidad' : $count.' identidades';
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.companies.index').'#empresa-'.$this->route('companyId');
    }
}
