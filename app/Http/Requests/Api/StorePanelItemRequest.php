<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\StoreCorrectionRequest;
use App\Models\Correction;
use App\Support\Corrections\CorrectionImageStore;
use Closure;
use Illuminate\Contracts\Validation\Validator;

/**
 * Create an item: reference, kind, title, optional details and optional picture. The title and the details are stored
 * together as the correction's `description` (title, blank line, details), within the same limit as the web form.
 */
class StorePanelItemRequest extends PanelRequest
{
    public const REF_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/';

    public const MAX_TITLE = 150;

    protected function prepareForValidation(): void
    {
        $ref = $this->input('ref');
        $kind = $this->input('kind');
        $details = $this->text('details');

        $this->merge([
            'ref' => is_string($ref) ? strtoupper(trim($ref)) : null,
            'kind' => $kind === null || $kind === '' ? Correction::KIND_CORRECTION : $kind,
            'title' => $this->text('title'),
            'details' => $details === '' ? null : $details,
        ]);
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return [
            'ref' => ['required', 'string', 'regex:'.self::REF_PATTERN],
            'kind' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! array_key_exists($value, Correction::KINDS)) {
                    $fail('The kind must be one of: '.implode(', ', array_keys(Correction::KINDS)).'.');
                }
            }],
            'title' => ['required', 'string', 'max:'.self::MAX_TITLE, $this->utf8(), function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && str_contains($value, "\n")) {
                    $fail('The title must be one line.');
                }
            }],
            'details' => ['nullable', 'string', 'max:'.StoreCorrectionRequest::MAX_LENGTH, $this->utf8()],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && mb_strlen($this->description()) > StoreCorrectionRequest::MAX_LENGTH) {
                $validator->errors()->add('details', 'The title and the details together cannot exceed '.StoreCorrectionRequest::MAX_LENGTH.' characters.');
            }

            // Same rules and limits as the web screen (type read from the content, 5 MB); the one picture is optional.
            $problem = app(CorrectionImageStore::class)->requestProblem($this, required: false);

            if ($problem !== null) {
                $validator->errors()->add('image', $problem);
            }
        });
    }

    /** The text stored in the correction: the title, then the details after a blank line. */
    public function description(): string
    {
        $details = $this->input('details');

        return (string) $this->input('title').(is_string($details) && $details !== '' ? "\n\n".$details : '');
    }

    private function utf8(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail('The text contains characters that are not valid.');
            }
        };
    }
}
