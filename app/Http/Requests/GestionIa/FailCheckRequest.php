<?php

namespace App\Http\Requests\GestionIa;

use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use App\Support\GestionIa\PanelContext;
use App\Support\GestionIa\PanelViewer;
use App\Support\GestionIa\VerifyCheck;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * «No funciona» from the panel: a reason (required, at most {@see VerifyCheck::MAX_REASON} characters) and a screenshot
 * (required; what a picture must be is decided by CorrectionImageStore, as for corrections). Only a person who can open
 * this app's panel gets as far as the validation (403 before 422); which check they may reach is decided by VerifyCheck.
 */
class FailCheckRequest extends FormRequest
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
        return ['reason' => ['required', 'string', 'max:'.VerifyCheck::MAX_REASON]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Cuéntanos qué pasó.',
            'reason.max' => 'El motivo no puede superar '.VerifyCheck::MAX_REASON.' caracteres.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $problem = app(CorrectionImageStore::class)->requestProblem($this, required: true);

            if ($problem !== null) {
                $validator->errors()->add('image', $problem === CorrectionImageStore::MESSAGE_MISSING ? 'Adjunta una captura de lo que pasó.' : $problem);
            }
        });
    }

    /** Back to the same panel and the same check, never the Referer header. */
    protected function getRedirectUrl(): string
    {
        $app = $this->route('app');
        $checkId = $this->route('checkId');

        return route('gestion-ia.panel.show', ['app' => $app instanceof TrackedApp ? $app : (string) $app] + PanelContext::fromRequest($this)->parameters())
            .'#prueba-'.(int) $checkId;
    }
}
