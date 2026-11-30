<?php

namespace App\Http\Requests;

use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The picture to add to a correction, or to put in place of the one it has. Only the file comes from the request: the
 * app and the correction are in the address, and whether the correction can change is decided by the controller.
 *
 * Allowed to whoever may edit the app (ability `update`), like every other change of a correction. What a file must be
 * (PNG, JPEG or WebP up to 5 MB, by its content) is decided by {@see CorrectionImageStore}.
 */
class CorrectionImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $app = $this->route('app');

        return $app instanceof TrackedApp && ($this->user()?->can('update', $app) ?? false);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        // Checked in withValidator(): the usual `required` rule reads a file the server refused (too big for PHP) as
        // "missing", which would give the wrong message.
        return [];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $problem = app(CorrectionImageStore::class)->requestProblem($this, required: true);

            if ($problem !== null) {
                $validator->errors()->add('image', $problem);
            }
        });
    }

    /**
     * Always back to this app's corrections. `back()` would follow the Referer header, which the client controls.
     */
    protected function getRedirectUrl(): string
    {
        return route('apps.show', $this->route('app')).'#correcciones';
    }
}
