<?php

namespace App\Http\Requests;

use App\Models\AppModule;
use App\Models\TrackedApp;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The name of a module of an app, for adding one or renaming one. Only the name comes from the request: the
 * app is the one in the URL and the controller assigns it.
 *
 * Allowed to whoever may edit the app (ability `update`). For a rename, a module id that is not one of this
 * app's modules is a 404, as in the controller's other routes (the ability is checked first, so a person who
 * may not edit gets 403 whatever the id).
 *
 * The name is one line of up to 80 characters, with runs of spaces collapsed, and unique inside the app
 * whatever the case. Errors of a rename go to a bag of their own (`module-<id>`) so they show next to that
 * module's row and not on the others.
 */
class SaveModuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $app = $this->route('app');

        if (! $app instanceof TrackedApp || ! ($this->user()?->can('update', $app) ?? false)) {
            return false;
        }

        if ($this->moduleId() !== null) {
            // 404 for an id that is not a module of this app.
            $app->modules()->findOrFail($this->moduleId());
            $this->errorBag = 'module-'.$this->moduleId();
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        // Only text is a name: arrays and other shapes are dropped so they fail `required`.
        // Tabs and line breaks become spaces, and runs of spaces collapse into one.
        $this->merge(['name' => is_string($name)
            ? trim((string) preg_replace('/\s+/u', ' ', $name))
            : null]);
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        return ['name' => [
            'required',
            'string',
            'max:'.AppModule::MAX_NAME,
            function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }

                if (! mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 1) {
                    $fail('El nombre contiene caracteres no válidos.');

                    return;
                }

                $app = $this->route('app');
                if ($app instanceof TrackedApp && self::nameTaken($app, $value, $this->moduleId())) {
                    $fail('Esta aplicación ya tiene un módulo con ese nombre.');
                }
            },
        ]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Escribe el nombre del módulo.',
            'name.string' => 'Escribe el nombre del módulo.',
            'name.max' => 'El nombre no puede superar '.AppModule::MAX_NAME.' caracteres.',
        ];
    }

    /**
     * Whether the app already has another module with this name, in any case.
     */
    public static function nameTaken(TrackedApp $app, string $name, ?int $exceptId = null): bool
    {
        return $app->modules()
            ->where('name_key', AppModule::keyFor($name))
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    private function moduleId(): ?int
    {
        $id = $this->route('moduleId');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Always back to this app's modules. `back()` would follow the Referer header, which the client controls.
     */
    protected function getRedirectUrl(): string
    {
        return route('apps.show', $this->route('app')).'#modulos';
    }
}
