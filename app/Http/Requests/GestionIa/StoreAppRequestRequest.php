<?php

namespace App\Http\Requests\GestionIa;

use App\Models\AppRequest;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use App\Support\GestionIa\PanelContext;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * «Nueva solicitud» (A4) or «Proponer mejora» (A3, with `check_id`) from the panel: a title, what the person needs and
 * what for, all required, and an optional screenshot (what a picture must be is decided by CorrectionImageStore, as for
 * corrections). Only a person who can open this app's panel gets as far as the validation (403 before 422); which check
 * an improvement may name is decided by RequestDesk (404 otherwise).
 */
class StoreAppRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        $app = $this->route('app');
        $viewer = PanelViewer::fromRequest($this);

        return $app instanceof TrackedApp && $viewer !== null && $viewer->canOpen($app);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:'.AppRequest::MAX_TITLE],
            'need' => ['required', 'string', 'max:'.AppRequest::MAX_TEXT],
            'purpose' => ['required', 'string', 'max:'.AppRequest::MAX_TEXT],
            'check_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Escribe un título.',
            'title.max' => 'El título no puede superar '.AppRequest::MAX_TITLE.' caracteres.',
            'need.required' => 'Cuéntanos qué necesitas.',
            'need.max' => 'Este texto no puede superar '.AppRequest::MAX_TEXT.' caracteres.',
            'purpose.required' => 'Cuéntanos para qué te sirve.',
            'purpose.max' => 'Este texto no puede superar '.AppRequest::MAX_TEXT.' caracteres.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $problem = app(CorrectionImageStore::class)->requestProblem($this, required: false);

            if ($problem !== null) {
                $validator->errors()->add('image', $problem);
            }
        });
    }

    public function checkId(): ?int
    {
        $id = $this->validated('check_id');

        return $id === null ? null : (int) $id;
    }

    /** Back to the same form (and the same check), never the Referer header. */
    protected function getRedirectUrl(): string
    {
        $app = $this->route('app');
        $check = $this->input('check_id');

        return route('gestion-ia.panel.requests.create', ['app' => $app instanceof TrackedApp ? $app : (string) $app]
            + (is_numeric($check) ? ['prueba' => (int) $check] : [])
            + PanelContext::fromRequest($this)->parameters());
    }
}
