<?php

namespace App\Http\Requests;

use App\Models\Correction;
use App\Models\Person;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A new correction on an app. Only the text comes from the request: the app, the status and the author
 * are set by the controller.
 *
 * Allowed to whoever may edit the app (ability `update`): the same people who move it between statuses.
 */
class StoreCorrectionRequest extends FormRequest
{
    public const MAX_LENGTH = 1000;

    public function authorize(): bool
    {
        $app = $this->route('app');

        return $app instanceof TrackedApp && ($this->user()?->can('update', $app) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $text = $this->input('description');

        // Only text is a correction: arrays and other shapes are dropped so they fail `required`
        // instead of being flashed back into the form. Browsers send CRLF; store one character per break.
        $this->merge(['description' => is_string($text)
            ? trim(str_replace(["\r\n", "\r"], "\n", $text))
            : null]);

        // The module is a plain number or nothing ("Sin módulo" sends an empty value). Any other shape
        // (an array, text) is kept as it came so the rule below refuses it instead of ignoring it.
        $module = $this->input('module_id');
        $this->merge(['module_id' => $module === '' || $module === null ? null : $module]);

        // The kind defaults to a correction; the responsible is a name of the catalog or nobody ("Sin responsable"
        // sends an empty value). Any other shape is kept as it came so the rules below refuse it.
        $kind = $this->input('kind');
        $assignee = $this->input('assignee_name');
        $this->merge([
            'kind' => $kind === '' || $kind === null ? Correction::KIND_CORRECTION : $kind,
            'assignee_name' => $assignee === '' || $assignee === null ? null : (is_string($assignee) ? trim($assignee) : $assignee),
        ]);
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return [
            'description' => [
                'required',
                'string',
                'max:'.self::MAX_LENGTH,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                        $fail('La corrección contiene caracteres no válidos.');
                    }
                },
            ],
            // A correction (something to fix) or a novelty (something new to add).
            'kind' => [
                'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! array_key_exists($value, Correction::KINDS)) {
                        $fail('Elige si es una corrección o una novedad.');
                    }
                },
            ],
            // Optional; when given it must be a person of the catalog.
            'assignee_name' => [
                'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || mb_strlen($value) > Person::MAX_NAME || Person::canonical($value) === null) {
                        $fail('Elige un responsable de la lista o deja «Sin responsable».');
                    }
                },
            ],
            // Optional; when given it must be one of THIS app's modules (never another app's).
            'module_id' => [
                'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $app = $this->route('app');
                    $isId = (is_int($value) || (is_string($value) && ctype_digit($value))) && strlen((string) $value) <= 18;

                    if (! $isId || ! $app instanceof TrackedApp || ! $app->modules()->whereKey((int) $value)->exists()) {
                        $fail('Elige un módulo de esta aplicación o deja «Sin módulo».');
                    }
                },
            ],
        ];
    }

    /**
     * The picture is optional; when one comes it must be an accepted picture (see CorrectionImageStore). Checked here
     * and not with a rule, so a file the server refused for its size gets its own message.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $problem = app(CorrectionImageStore::class)->requestProblem($this, required: false);

            if ($problem !== null) {
                $validator->errors()->add('image', $problem);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'description.required' => 'Escribe qué hay que corregir.',
            'description.string' => 'Escribe qué hay que corregir.',
            'description.max' => 'La corrección no puede superar '.self::MAX_LENGTH.' caracteres.',
            'kind.required' => 'Elige si es una corrección o una novedad.',
        ];
    }

    /**
     * Always back to this app's corrections. `back()` would follow the Referer header, which the client controls.
     */
    protected function getRedirectUrl(): string
    {
        return route('apps.show', $this->route('app')).'#correcciones';
    }
}
