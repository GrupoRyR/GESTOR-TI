<?php

namespace App\Http\Requests\Api;

use Closure;

/** Complete an item with a short evidence note (for example the release and the commit). */
class CompletePanelItemRequest extends PanelRequest
{
    public const MAX_NOTE = 500;

    protected function prepareForValidation(): void
    {
        $this->merge(['note' => $this->text('note')]);
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:'.self::MAX_NOTE, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                    $fail('The note contains characters that are not valid.');
                }
            }],
        ];
    }
}
