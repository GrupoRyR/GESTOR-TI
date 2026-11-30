<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Base of the Panel API requests: the token middleware already authenticated the caller, so authorization is
 * not asked again here. Failed validation is rendered in the API error shape (see bootstrap/app.php).
 */
abstract class PanelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Text only: arrays and other shapes become null so they fail the rules instead of being echoed. */
    protected function text(string $key): ?string
    {
        $value = $this->input($key);

        return is_string($value) ? trim(str_replace(["\r\n", "\r"], "\n", $value)) : null;
    }
}
