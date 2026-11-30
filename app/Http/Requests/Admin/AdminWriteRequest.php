<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Base of every administration write: only the `administer` gate (Admin role) may pass, checked here as well
 * as in the route middleware. Forms without fields (reject, unlink) use it as it is.
 */
class AdminWriteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && Gate::forUser($this->user())->allows('administer');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * The identity the actor signed in with, as stored by the Microsoft callback; null when there is none.
     */
    public function sessionIdentityId(): ?int
    {
        $id = $this->session()->get('identity_id');

        return ctype_digit((string) $id) ? (int) $id : null;
    }
}
