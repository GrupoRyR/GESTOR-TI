<?php

namespace App\Http\Requests\Admin;

/**
 * Switch one recipient on or off: the only input is the state wanted, "1" or "0". The recipient comes from the
 * route id; address, kind and user are never read.
 */
class SetRecipientActiveRequest extends AdminWriteRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['active' => ['required', 'string', 'in:0,1']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = 'Indica si el destinatario queda activo o inactivo.';

        return ['active.required' => $message, 'active.string' => $message, 'active.in' => $message];
    }

    public function wantsActive(): bool
    {
        return $this->validated('active') === '1';
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.recipients.index');
    }
}
