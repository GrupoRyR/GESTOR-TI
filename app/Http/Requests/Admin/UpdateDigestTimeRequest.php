<?php

namespace App\Http\Requests\Admin;

use App\Support\Settings;

/**
 * Set the time of the daily digest. The only input is `digest_time`, strictly HH:MM in 24 hours; the setting key is
 * fixed by the controller, never read from the form. (The framework trims the field before validation; the action
 * validates the exact text again.)
 */
class UpdateDigestTimeRequest extends AdminWriteRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['digest_time' => ['required', 'string', 'regex:'.Settings::timePattern()]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = 'Escribe la hora como HH:MM en formato de 24 horas, por ejemplo 06:00 o 18:30.';

        return ['digest_time.required' => $message, 'digest_time.string' => $message, 'digest_time.regex' => $message];
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.deliveries.index').'#hora-resumen';
    }
}
