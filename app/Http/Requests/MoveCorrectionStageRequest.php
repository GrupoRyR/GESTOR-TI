<?php

namespace App\Http\Requests;

use App\Models\Correction;
use App\Models\TrackedApp;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Moves one correction to a stage of the kanban (a card dropped on a column).
 *
 * Allowed to whoever may edit the app (ability `update`), like every other write on corrections. The ability is
 * checked first, then the correction is looked up inside the app (another app's id is a 404).
 *
 * `from` is the stage the card had on the page the person was looking at: when the correction has moved since, the
 * controller refuses the drop instead of silently overwriting someone else's move.
 */
class MoveCorrectionStageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $app = $this->route('app');

        if (! $app instanceof TrackedApp || ! ($this->user()?->can('update', $app) ?? false)) {
            return false;
        }

        $app->corrections()->findOrFail($this->route('correctionId'));

        return true;
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        $stages = array_keys(Correction::STAGES);

        return [
            'stage' => ['required', 'string', 'in:'.implode(',', $stages)],
            'from' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', $stages)],
            'vista' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /** Always back to this app's corrections. `back()` would follow the Referer header, which the client controls. */
    protected function getRedirectUrl(): string
    {
        return route('apps.show', $this->route('app')).'#correcciones';
    }
}
