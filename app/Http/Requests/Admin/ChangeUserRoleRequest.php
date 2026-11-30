<?php

namespace App\Http\Requests\Admin;

use App\Enums\UserRole;
use Illuminate\Validation\Rule;

/**
 * Change the role of one user. The only input is the new role, validated against the UserRole values exactly; the
 * user comes from the route id, and company, name and e-mail are never read.
 */
class ChangeUserRoleRequest extends AdminWriteRequest
{
    /** Errors are kept per user, so a page with many forms flags only the one that failed. */
    protected function prepareForValidation(): void
    {
        $this->errorBag = 'usuario-'.$this->route('userId');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['role' => ['required', Rule::enum(UserRole::class)]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'role.required' => 'Elige un rol de la lista.',
            'role.enum' => 'Elige un rol de la lista.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.users.index').'#usuario-'.$this->route('userId');
    }
}
