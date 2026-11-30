<?php

namespace App\Http\Requests\GestionIa;

use App\Models\AppRequest;
use App\Models\TrackedApp;
use App\Support\GestionIa\PanelContext;
use App\Support\GestionIa\PanelViewer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * One required text from the panel (G3): the requester's answer (`body`, on «Mis solicitudes») or the approver's reason
 * to reject (`reason`, on «Por aprobar»). Only a person who can open this app's panel gets as far as the validation; who
 * may act on which request is decided by RequestDesk. Errors go back to the same request, never to the Referer.
 */
class PanelTextRequest extends FormRequest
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
        return $this->isReject()
            ? ['reason' => ['required', 'string', 'max:'.AppRequest::MAX_REASON]]
            : ['body' => ['required', 'string', 'max:'.AppRequest::MAX_TEXT]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'body.required' => 'Escribe tu respuesta.',
            'body.max' => 'La respuesta no puede superar '.AppRequest::MAX_TEXT.' caracteres.',
            'reason.required' => 'Escribe el motivo: lo verá quien la pidió.',
            'reason.max' => 'El motivo no puede superar '.AppRequest::MAX_REASON.' caracteres.',
        ];
    }

    public function text(): string
    {
        return (string) $this->validated($this->isReject() ? 'reason' : 'body');
    }

    protected function getRedirectUrl(): string
    {
        $app = $this->route('app');
        $ref = (string) $this->route('ref');
        $parameters = ['app' => $app instanceof TrackedApp ? $app : (string) $app] + PanelContext::fromRequest($this)->parameters();

        return $this->isReject()
            ? route('gestion-ia.panel.approvals.index', $parameters).'#solicitud-'.$ref
            : route('gestion-ia.panel.requests.show', $parameters + ['ref' => $ref]).'#respuesta';
    }

    private function isReject(): bool
    {
        return $this->routeIs('gestion-ia.panel.approvals.reject');
    }
}
