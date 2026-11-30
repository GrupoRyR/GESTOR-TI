<?php

namespace App\Http\Requests\Admin;

use App\Actions\CreateUser;
use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Create a user: name, e-mail and role, nothing else. The role must be one of the UserRole values exactly; company,
 * password, verification and id are never read (the action assigns what a new user gets).
 */
class CreateUserRequest extends AdminWriteRequest
{
    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        $email = $this->input('email');

        $this->merge([
            'name' => is_string($name) ? trim($name) : $name,
            'email' => is_string($email) ? Str::lower(trim($email)) : $email,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $utf8 = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail('El campo contiene caracteres no válidos.');
            }
        };

        return [
            'name' => ['required', 'string', 'max:'.CreateUser::MAX_NAME, $utf8],
            'email' => [
                'required', 'string', 'max:'.CreateUser::MAX_EMAIL, $utf8,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                        $fail('Escribe un correo válido, por ejemplo nombre@empresa.com.');
                    }
                },
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && User::query()->whereRaw('lower(email) = ?', [$value])->exists()) {
                        $fail('Ya existe un usuario con ese correo.');
                    }
                },
            ],
            'role' => ['required', Rule::enum(UserRole::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Escribe el nombre.',
            'name.string' => 'Escribe el nombre.',
            'name.max' => 'El nombre no puede superar '.CreateUser::MAX_NAME.' caracteres.',
            'email.required' => 'Escribe el correo.',
            'email.string' => 'Escribe un correo válido, por ejemplo nombre@empresa.com.',
            'email.max' => 'El correo no puede superar '.CreateUser::MAX_EMAIL.' caracteres.',
            'role.required' => 'Elige un rol de la lista.',
            'role.enum' => 'Elige un rol de la lista.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.users.index').'#nuevo-usuario';
    }
}
