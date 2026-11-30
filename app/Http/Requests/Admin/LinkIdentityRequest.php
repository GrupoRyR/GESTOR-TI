<?php

namespace App\Http\Requests\Admin;

/**
 * Approve one pending identity request: the only input is the user the admin picked. Role, company, tenant,
 * object id and e-mail come from the stored request (LinkIdentity), never from the form.
 */
class LinkIdentityRequest extends AdminWriteRequest
{
    /** Errors are kept per request, so a page with many forms flags only the one that failed. */
    protected function prepareForValidation(): void
    {
        $this->errorBag = 'solicitud-'.$this->route('requestId');
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['user_id' => ['required', 'integer', 'exists:users,id']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_id.required' => 'Elige un usuario de la lista.',
            'user_id.integer' => 'Elige un usuario de la lista.',
            'user_id.exists' => 'Elige un usuario de la lista.',
        ];
    }

    /** Back to the queue, at the request that failed; never the client-controlled Referer. */
    protected function getRedirectUrl(): string
    {
        return route('admin.identities.index').'#solicitud-'.$this->route('requestId');
    }
}
