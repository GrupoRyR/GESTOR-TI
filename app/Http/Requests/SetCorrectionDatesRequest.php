<?php

namespace App\Http\Requests;

use App\Models\Correction;
use App\Models\TrackedApp;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * Sets (or clears) the delivery date and/or the deployment date of one correction.
 *
 * Who may is decided per date by the correction (see Correction::deliveryDateEditableBy and deploymentDateEditableBy):
 * the delivery date by the item's assignee or an admin, the deployment date by admins only. It is NOT the `update`
 * ability of the app, because the assignee may be a plain reader. A person who may not set a date that the request
 * carries gets 403; a correction of another app, or a missing one, is a 404 (looked up only for a person who may see
 * the app at all).
 *
 * A date is a plain `YYYY-MM-DD` day between 2000 and 2100; an empty value clears it.
 */
class SetCorrectionDatesRequest extends FormRequest
{
    public const FIELDS = ['delivery_date', 'deployed_date'];

    public function authorize(): bool
    {
        $app = $this->route('app');
        $user = $this->user();

        if (! $app instanceof TrackedApp || $user === null || ! $user->can('view', $app)) {
            return false;
        }

        $correction = $app->corrections()->findOrFail($this->route('correctionId'));

        foreach (self::FIELDS as $field) {
            if (! $this->has($field)) {
                continue;
            }

            $allowed = $field === 'delivery_date' ? $correction->deliveryDateEditableBy($user) : $correction->deploymentDateEditableBy($user);

            if (! $allowed) {
                return false;
            }
        }

        return true;
    }

    /** The name of the error bag of one correction, so a refused date shows under that correction only. */
    public static function errorBagFor(int $correctionId): string
    {
        return 'correction-'.$correctionId;
    }

    protected function prepareForValidation(): void
    {
        $this->errorBag = self::errorBagFor((int) $this->route('correctionId'));

        foreach (self::FIELDS as $field) {
            if ($this->has($field) && $this->input($field) === '') {
                $this->merge([$field => null]);
            }
        }
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        $day = ['sometimes', 'nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'];

        return [
            'delivery_date' => $day,
            'deployed_date' => $day,
            'vista' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /**
     * At least one of the two dates must be in the request (an empty one means "clear it").
     *
     * @return list<Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->has('delivery_date') && ! $this->has('deployed_date')) {
                    $validator->errors()->add('delivery_date', 'Indica una fecha.');
                }
            },
        ];
    }

    /**
     * The checked dates present in the request, as Y-m-d or null (clear it).
     *
     * @return array<string, ?string>
     */
    public function dates(): array
    {
        $dates = [];

        foreach (self::FIELDS as $field) {
            if ($this->has($field)) {
                $value = $this->validated($field);
                $dates[$field] = is_string($value) ? Carbon::createFromFormat('Y-m-d', $value)->format('Y-m-d') : null;
            }
        }

        return $dates;
    }

    /** Always back to this app's corrections. `back()` would follow the Referer header, which the client controls. */
    protected function getRedirectUrl(): string
    {
        return route('apps.show', $this->route('app')).'#correccion-'.(int) $this->route('correctionId');
    }
}
