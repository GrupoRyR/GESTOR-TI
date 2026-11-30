<?php

namespace App\Http\Requests\Admin;

use App\Actions\AddNotificationRecipient;
use App\Mail\Outbox\Outbox;
use App\Models\NotificationRecipient;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Add a notification recipient: kind, address and an optional linked user. Nothing else is read; `active` always
 * starts true.
 */
class StoreRecipientRequest extends AdminWriteRequest
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        $this->merge(['email' => is_string($email) ? Str::lower(trim($email)) : $email]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', Rule::in(AddNotificationRecipient::KINDS)],
            'email' => [
                'required', 'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && ! Outbox::isAcceptableRecipient($value)) {
                        $fail('Escribe un correo válido, por ejemplo nombre@empresa.com.');
                    }
                },
                function (string $attribute, mixed $value, Closure $fail): void {
                    $kind = $this->input('kind');
                    if (is_string($value) && is_string($kind) && NotificationRecipient::query()->where('kind', $kind)->whereRaw('lower(email) = ?', [$value])->exists()) {
                        $fail('Ese correo ya recibe este aviso.');
                    }
                },
            ],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            // Ticked only to link a user to an address that is not theirs (see AddNotificationRecipient).
            'confirm_link' => ['nullable', 'string', 'in:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'kind.required' => 'Elige el aviso.',
            'kind.string' => 'Elige el aviso.',
            'kind.in' => 'Elige el aviso.',
            'email.required' => 'Escribe el correo.',
            'email.string' => 'Escribe un correo válido, por ejemplo nombre@empresa.com.',
            'user_id.integer' => 'Elige un usuario de la lista.',
            'user_id.exists' => 'Elige un usuario de la lista.',
            'confirm_link.string' => 'Marca la confirmación solo si la necesitas.',
            'confirm_link.in' => 'Marca la confirmación solo si la necesitas.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.recipients.index').'#nuevo-destinatario';
    }
}
