<?php

namespace App\Http\Requests;

use App\Models\Person;
use App\Models\TrackedApp;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Agregar responsable" from the create / edit form of an app.
 *
 * The button sits inside that form and posts all of it to this route (`formaction`), so what the person already
 * typed comes along and goes back to the form untouched (see PersonController). Only `new_person` is read here;
 * `return_to` says which form it came from: `nuevo` for the create form or the code of the app being edited.
 *
 * Allowed to whoever may use that form: who may create apps for the create form, who may update that app for
 * the edit form. An unknown app code is a 404, and the ability is checked before anything else is revealed.
 */
class StorePersonRequest extends FormRequest
{
    /** The value of `return_to` for the create form. */
    public const FROM_CREATE = 'nuevo';

    private ?TrackedApp $target = null;

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $app = $this->targetApp();

        return $app === null
            ? $user->can('create', TrackedApp::class)
            : $user->can('update', $app);
    }

    /** The app whose edit form sent the request, or null for the create form. 404 for a code that does not exist. */
    public function targetApp(): ?TrackedApp
    {
        $from = $this->input('return_to');

        if (! is_string($from) || $from === self::FROM_CREATE) {
            return null;
        }

        return $this->target ??= TrackedApp::query()->where('code', $from)->first() ?? abort(404);
    }

    /** Where the form lives, for the redirect after a success or a refusal. Never the Referer header. */
    public function formUrl(): string
    {
        $app = $this->targetApp();

        return $app === null ? route('apps.create') : route('apps.edit', $app);
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('new_person');

        // Only text is a name; tabs and line breaks become spaces and runs of spaces collapse into one.
        $this->merge(['new_person' => is_string($name)
            ? trim((string) preg_replace('/\s+/u', ' ', $name))
            : null]);
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return ['new_person' => [
            'required',
            'string',
            'max:'.Person::MAX_NAME,
            function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }

                if (! mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 1) {
                    $fail('El nombre contiene caracteres no válidos.');

                    return;
                }

                if (Person::canonical($value) !== null) {
                    $fail('Ya existe un responsable con ese nombre. Elígelo en la lista.');
                }
            },
        ]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'new_person.required' => 'Escribe el nombre del responsable que quieres agregar.',
            'new_person.string' => 'Escribe el nombre del responsable que quieres agregar.',
            'new_person.max' => 'El nombre no puede superar '.Person::MAX_NAME.' caracteres.',
        ];
    }

    /** Back to the form it came from; `back()` would follow the Referer header, which the client controls. */
    protected function getRedirectUrl(): string
    {
        return $this->formUrl().'#campo-new_person';
    }
}
