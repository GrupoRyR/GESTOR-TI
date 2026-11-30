<?php

namespace App\Http\Requests;

use App\Actions\SetAppPriority;
use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Models\Person;
use App\Models\TrackedApp;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Create (POST /apps) and update (PUT /apps/{code}) of one app.
 *
 * Only the fields the actor may write are validated, so anything else that
 * is submitted never reaches `validated()`: priority needs `setPriority`,
 * the owner needs `assignOwner`, the code is accepted on create only. The
 * controller assigns every value explicitly.
 */
class SaveAppRequest extends FormRequest
{
    public const MAX_AREAS = 10;

    public const MAX_AREA_LENGTH = 60;

    private const TEXT_LIMIT = 5000;

    private const SHORT_TEXT_LIMIT = 255;

    private const NAME_LIMIT = 150;

    public const AREAS_RAW_LIMIT = 800;

    /** Spanish names of the fields, used inside the error messages. */
    private const ATTRIBUTES = [
        'code' => 'código',
        'name' => 'nombre',
        'company_scope' => 'empresa',
        'origin' => 'origen',
        'status' => 'estado',
        'progress' => 'avance',
        'owner_name' => 'nombre del responsable',
        'target_date' => 'fecha objetivo',
        'areas' => 'áreas',
        'description' => 'descripción',
        'next_step' => 'siguiente paso',
        'expected_impact' => 'impacto esperado',
        'risk_governance' => 'riesgo y gobernanza',
        'possible_duplicate' => 'posible duplicado',
        'priority_rank' => 'prioridad',
        'priority_tier' => 'plazo de la prioridad',
        'owner_user_id' => 'responsable',
        'version' => 'versión',
    ];

    public function isCreate(): bool
    {
        return ! $this->route('app') instanceof TrackedApp;
    }

    public function targetApp(): TrackedApp
    {
        $app = $this->route('app');

        return $app instanceof TrackedApp ? $app : new TrackedApp;
    }

    public function canSetPriority(): bool
    {
        return $this->user() !== null && Gate::forUser($this->user())->allows('setPriority', $this->targetApp());
    }

    public function canAssignOwner(): bool
    {
        return $this->user() !== null && Gate::forUser($this->user())->allows('assignOwner', $this->targetApp());
    }

    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        return $this->isCreate()
            ? $user->can('create', TrackedApp::class)
            : $user->can('update', $this->targetApp());
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        if ($this->isCreate() && is_string($code)) {
            // strtoupper only maps ASCII letters. mb_strtoupper would turn "ßß-1" into "SSSS-1".
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $text = fn (int $max): array => ['bail', 'nullable', 'string', 'max:'.$max, $this->utf8()];

        $rules = [
            'name' => ['bail', 'required', 'string', 'max:'.self::NAME_LIMIT, $this->utf8()],
            'company_scope' => ['bail', 'nullable', Rule::in($this->allowed('company_scope', CompanyScope::class))],
            'origin' => ['bail', 'required', Rule::in($this->allowed('origin', AppOrigin::class))],
            'status' => ['bail', 'required', Rule::in($this->allowed('status', AppStatus::class))],
            'progress' => ['bail', 'required', 'integer', 'between:0,100'],
            'owner_name' => [...$text(self::NAME_LIMIT), $this->responsibleRule()],
            'target_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d'],
            // The raw cap only guards the size: areasRule() enforces 10 areas of 60 characters.
            'areas' => [...$text(self::AREAS_RAW_LIMIT), $this->areasRule()],
            'description' => $text(self::TEXT_LIMIT),
            'next_step' => $text(self::TEXT_LIMIT),
            'expected_impact' => $text(self::SHORT_TEXT_LIMIT),
            'risk_governance' => $text(self::SHORT_TEXT_LIMIT),
            'possible_duplicate' => ['bail', 'nullable', 'boolean'],
        ];

        if ($this->isCreate()) {
            $rules['code'] = ['bail', 'required', 'string', 'regex:/^[A-Z]{2,4}-\d{1,3}$/D', 'unique:apps,code'];
        } else {
            // Lost-update guard: the updated_at the form was loaded with.
            $rules['version'] = ['bail', 'required', 'integer', 'min:0'];
        }

        if ($this->canSetPriority()) {
            $rules['priority_rank'] = [
                'bail', 'nullable', 'integer',
                'between:'.SetAppPriority::MIN_RANK.','.SetAppPriority::MAX_RANK,
            ];
            $rules['priority_tier'] = ['bail', 'nullable', Rule::in($this->allowed('priority_tier', PriorityTier::class))];
        }

        if ($this->canAssignOwner()) {
            $rules['owner_user_id'] = ['bail', 'nullable', 'integer', 'exists:users,id'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return self::ATTRIBUTES;
    }

    /**
     * One message per field and rule, so no English or raw key is ever shown.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $generic = [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser texto.',
            'max' => 'El campo :attribute no puede superar :max caracteres.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'between' => 'El campo :attribute debe estar entre :min y :max.',
            'min' => 'El campo :attribute no es válido.',
            'date_format' => 'El campo :attribute debe ser una fecha válida (AAAA-MM-DD).',
            'enum' => 'El valor elegido para :attribute no es válido.',
            'in' => 'El valor elegido para :attribute no es válido.',
            'boolean' => 'El campo :attribute no es válido.',
            'exists' => 'El responsable elegido no existe.',
        ];

        $messages = [];
        foreach (array_keys(self::ATTRIBUTES) as $field) {
            foreach ($generic as $rule => $message) {
                $messages["$field.$rule"] = $message;
            }
        }

        return $messages + [
            'code.regex' => 'El código debe tener el formato APP-01: de 2 a 4 letras mayúsculas, un guion y de 1 a 3 dígitos.',
            'code.unique' => 'Ya existe una aplicación con ese código.',
        ];
    }

    /**
     * The values to assign to the app: every writable column except the
     * code, the priority and the owner, which the controller handles apart.
     *
     * @return array<string, mixed>
     */
    public function appAttributes(): array
    {
        $data = $this->safe()->except(['code', 'version', 'priority_rank', 'priority_tier', 'owner_user_id']);

        // A legacy value left as it was is not written back: the enum cast could not hold it.
        foreach (['status', 'origin', 'company_scope'] as $column) {
            if (array_key_exists($column, $data) && $data[$column] !== null && $data[$column] === $this->legacyStored($column)) {
                unset($data[$column]);
            }
        }

        // The catalog's spelling of the chosen person ("jorge cano" is stored as "Jorge Cano"); the unchanged
        // stored name (which may not be in the catalog) is kept as it is.
        if (isset($data['owner_name']) && is_string($data['owner_name'])) {
            $data['owner_name'] = Person::canonical($data['owner_name']) ?? $data['owner_name'];
        }

        if (array_key_exists('areas', $data)) {
            $data['areas'] = self::parseAreas($data['areas']);
        }
        if (array_key_exists('progress', $data)) {
            $data['progress'] = (int) $data['progress'];
        }
        if (array_key_exists('possible_duplicate', $data)) {
            $data['possible_duplicate'] = filter_var($data['possible_duplicate'], FILTER_VALIDATE_BOOLEAN);
        }

        return $data;
    }

    /** True when the form sent the field at all (an empty value counts: it clears). */
    public function submitted(string $field): bool
    {
        return $this->safe()->has($field);
    }

    /** The submitted tier text as the form sent it (may be an unchanged legacy value), or null. */
    public function submittedTier(): ?string
    {
        $tier = $this->safe()->input('priority_tier');

        return is_string($tier) && $tier !== '' ? $tier : null;
    }

    /** The requested rank, or null (also when the field was not submitted). */
    public function requestedRank(): ?int
    {
        $rank = $this->safe()->input('priority_rank');

        return $rank === null ? null : (int) $rank;
    }

    public function requestedTier(): ?PriorityTier
    {
        $tier = $this->safe()->input('priority_tier');

        return is_string($tier) ? PriorityTier::tryFrom($tier) : null;
    }

    public function requestedOwnerId(): ?int
    {
        $id = $this->safe()->input('owner_user_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Free text "Ventas, Cartera" (commas or line breaks) to a clean list.
     *
     * @return list<string>|null
     */
    public static function parseAreas(mixed $raw): ?array
    {
        if (! is_string($raw)) {
            return null;
        }

        $areas = [];
        foreach (preg_split('/[,\r\n]+/', $raw) ?: [] as $item) {
            $item = trim($item);
            if ($item !== '' && ! in_array(mb_strtolower($item), array_map('mb_strtolower', $areas), true)) {
                $areas[] = $item;
            }
        }

        return $areas === [] ? null : $areas;
    }

    /**
     * Always back to this form. `back()` would follow the Referer header,
     * which the client controls.
     */
    public function failureUrl(): string
    {
        return $this->isCreate()
            ? route('apps.create')
            : route('apps.edit', $this->targetApp());
    }

    protected function getRedirectUrl(): string
    {
        return $this->failureUrl();
    }

    /** Stored text of an enum column that is not a valid case; only on update. */
    private function legacyStored(string $column): ?string
    {
        return $this->isCreate() ? null : $this->targetApp()->legacyValue($column);
    }

    /**
     * The values a select accepts: the enum cases, plus the value the app
     * already has stored if that one is no longer a case. Only the unchanged
     * legacy value passes; any other invalid value is still rejected.
     *
     * @param  class-string<\BackedEnum>  $enum
     * @return list<string>
     */
    private function allowed(string $column, string $enum): array
    {
        $values = array_map(fn ($case) => $case->value, $enum::cases());
        $legacy = $this->legacyStored($column);

        return $legacy === null ? $values : [...$values, $legacy];
    }

    /**
     * The responsible is chosen from the catalog of people. The name already stored on the app is also accepted
     * (old data that is not in the catalog never blocks a save), and an empty value means no responsible.
     */
    private function responsibleRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || $value === '') {
                return;
            }

            $stored = $this->isCreate() ? null : $this->targetApp()->getRawOriginal('owner_name');

            if (Person::canonical($value) === null && ! (is_string($stored) && $stored === $value)) {
                $fail('Elige un responsable de la lista o agrégalo con «Agregar responsable».');
            }
        };
    }

    private function utf8(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail('El campo '.(self::ATTRIBUTES[$attribute] ?? $attribute).' contiene caracteres no válidos.');
            }
        };
    }

    private function areasRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
                return;
            }

            $areas = self::parseAreas($value) ?? [];

            if (count($areas) > self::MAX_AREAS) {
                $fail('Indica como máximo '.self::MAX_AREAS.' áreas.');
            }
            foreach ($areas as $area) {
                if (mb_strlen($area) > self::MAX_AREA_LENGTH) {
                    $fail('Cada área puede tener como máximo '.self::MAX_AREA_LENGTH.' caracteres.');

                    return;
                }
            }
        };
    }
}
