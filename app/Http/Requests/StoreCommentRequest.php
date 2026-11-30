<?php

namespace App\Http\Requests;

use App\Models\TrackedApp;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A web comment on an app. Only the text comes from the request: the author,
 * the app and the kind are set by the controller.
 */
class StoreCommentRequest extends FormRequest
{
    public const MAX_LENGTH = 5000;

    public function authorize(): bool
    {
        $app = $this->route('app');

        return $app instanceof TrackedApp && ($this->user()?->can('comment', $app) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $body = $this->input('body');

        // Only text is a comment: arrays and other shapes are dropped so they fail
        // `required` instead of being flashed back into the form.
        $this->merge(['body' => is_string($body)
            // Browsers send CRLF; count and store one character per line break.
            ? trim(str_replace(["\r\n", "\r"], "\n", $body))
            : null]);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['body' => [
            'required',
            'string',
            'max:'.self::MAX_LENGTH,
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                    $fail('El comentario contiene caracteres no válidos.');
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
            'body.required' => 'Escribe un comentario.',
            'body.string' => 'Escribe un comentario.',
            'body.max' => 'El comentario no puede superar '.self::MAX_LENGTH.' caracteres.',
        ];
    }

    /**
     * Always back to this app's comment form. `back()` would follow the
     * Referer header, which the client controls.
     */
    protected function getRedirectUrl(): string
    {
        return route('apps.show', $this->route('app')).'#comentar';
    }
}
