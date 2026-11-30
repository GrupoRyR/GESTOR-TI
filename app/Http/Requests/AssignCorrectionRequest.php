<?php

namespace App\Http\Requests;

use App\Models\Person;
use App\Models\TrackedApp;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Changes the responsible of one correction (or clears it).
 *
 * Allowed to whoever may edit the app (ability `update`), like every other write on corrections. The ability is
 * checked first, then the correction id is looked up inside the app: another app's id, or a missing one, is a 404.
 *
 * The responsible is a person of the catalog, an empty value ("Sin responsable"), or the name the correction
 * already has (old data that is not in the catalog never blocks the form).
 */
class AssignCorrectionRequest extends FormRequest
{
    private ?string $stored = null;

    public function authorize(): bool
    {
        $app = $this->route('app');

        if (! $app instanceof TrackedApp || ! ($this->user()?->can('update', $app) ?? false)) {
            return false;
        }

        // 404 for an id that is not a correction of this app; the stored name is read here for the rule below.
        $stored = $app->corrections()->findOrFail($this->route('correctionId'))->getAttribute('assignee_name');
        $this->stored = is_string($stored) ? $stored : null;

        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('assignee_name');

        // "Sin responsable" sends an empty value. Any other shape than text is kept so the rule refuses it.
        $this->merge(['assignee_name' => $name === '' || $name === null ? null : (is_string($name) ? trim($name) : $name)]);
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return [
            'assignee_name' => [
                'nullable',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || mb_strlen($value) > Person::MAX_NAME || Person::resolve($value, $this->stored) === null) {
                        $fail('Elige un responsable de la lista o deja «Sin responsable».');
                    }
                },
            ],
        ];
    }

    /** The name to store: the catalog's spelling, the unchanged stored name, or null for nobody. */
    public function assignee(): ?string
    {
        $name = $this->validated('assignee_name');

        return is_string($name) ? Person::resolve($name, $this->stored) : null;
    }

    /** Always back to this app's corrections. `back()` would follow the Referer header, which the client controls. */
    protected function getRedirectUrl(): string
    {
        return route('apps.show', $this->route('app')).'#correcciones';
    }
}
