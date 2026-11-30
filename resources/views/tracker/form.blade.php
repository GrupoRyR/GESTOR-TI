{{--
    Shared by create and edit. Expects: $values (strings), $canSetPriority,
    $canAssignOwner, $users, $editing, and $app (the TrackedApp, edit only). Typed values come back
    through old(); anything that is not a scalar is dropped (arrays are
    flashed as they were submitted).
--}}
@use('App\Actions\SetAppPriority')
@use('App\Enums\AppOrigin')
@use('App\Enums\AppStatus')
@use('App\Enums\CompanyScope')
@use('App\Enums\PriorityTier')
@use('App\Http\Requests\SaveAppRequest')
@php
    // Not isset($app): views always receive the framework's own $app (the Application).
    $isEdit = $editing ?? false;
    $val = function (string $key) use ($values): string {
        $value = old($key, $values[$key] ?? '');

        return is_scalar($value) ? (string) $value : '';
    };
    $chosen = fn (string $key, string $option): bool => $val($key) === $option;
    // Field name => label, for the links of the error summary (only fields this form renders).
    $fieldLabels = array_filter([
        'code' => $isEdit ? null : 'Código', 'name' => 'Nombre', 'company_scope' => 'Empresa', 'origin' => 'Origen',
        'status' => 'Estado', 'progress' => 'Avance', 'target_date' => 'Fecha objetivo', 'owner_name' => 'Responsable', 'new_person' => 'Agregar responsable',
        'areas' => 'Áreas', 'possible_duplicate' => 'Posible duplicado', 'description' => 'Descripción',
        'next_step' => 'Siguiente paso', 'expected_impact' => 'Impacto esperado', 'risk_governance' => 'Riesgo y gobernanza',
        'priority_rank' => $canSetPriority ? 'Puesto en la prioridad' : null, 'priority_tier' => $canSetPriority ? 'Plazo' : null,
        'owner_user_id' => $canAssignOwner ? 'Usuario dueño en el sistema' : null,
    ]);
    $legacy = $legacy ?? [];
    $people = $people ?? [];
    // A stored responsible that is not in the catalog (old data) stays selectable, so a plain save does not drop it.
    $legacyOwner = $legacyOwner ?? null;
    $personError = $errors->has('new_person');
    $personDescribed = 'campo-new_person-ayuda'.($personError ? ' campo-new_person-error' : '');
    // The "Agregar persona" fold opens by itself when the last attempt was refused (an error, and what was typed comes back).
    $personOpen = $personError || (is_scalar(old('new_person')) && trim((string) old('new_person')) !== '');
    $duplicate = old('possible_duplicate', $values['possible_duplicate'] ? '1' : '0') === '1';
    // The two folded sections open by themselves when one of their fields was refused, so the link of the error summary
    // lands on a visible field. Only errors open them: a stored or typed value does not.
    $detailOpen = $errors->hasAny(['description', 'next_step', 'expected_impact', 'risk_governance']);
    $priorityOpen = $errors->hasAny(['priority_rank', 'priority_tier', 'owner_user_id']);
    // One line of what the priority fold holds, from the current values. Plain text (Blade escapes it); a rank is shown
    // only when it is a plain number, so a refused hostile value is never echoed in the summary.
    $rank = $val('priority_rank');
    $chosenTier = PriorityTier::tryFrom($val('priority_tier'));
    $ownerUser = $canAssignOwner ? collect($users)->first(fn ($user) => (string) $user->id === $val('owner_user_id')) : null;
    $prioritySummary = implode(' · ', array_filter([
        $canSetPriority ? (preg_match('/^\d{1,3}$/', $rank) === 1 && (int) $rank >= SetAppPriority::MIN_RANK && (int) $rank <= SetAppPriority::MAX_RANK ? 'Puesto #'.(int) $rank : 'Sin priorizar') : null,
        $canSetPriority ? $chosenTier?->label() : null,
        $canAssignOwner ? ($ownerUser ? 'Dueño: '.$ownerUser->name : 'Sin dueño') : null,
    ]));
@endphp
<form method="POST" action="{{ $isEdit ? route('apps.update', $app) : route('apps.store') }}" class="t-form" novalidate>
    @csrf
    {{-- First submit button of the form, so Enter in any field saves it (the "Agregar responsable" button, further
         down, posts the same form to another route). Out of the tab order and hidden from screen readers: the real
         "Guardar" button is at the end. --}}
    <button type="submit" class="sr-only" tabindex="-1" aria-hidden="true">{{ $isEdit ? 'Guardar cambios' : 'Crear aplicación' }}</button>
    @if (session('status'))
        <p role="status" class="g-banner text-sm font-semibold">{{ session('status') }}</p>
    @endif
    @if ($isEdit)
        <input type="hidden" name="_method" value="PUT">
        {{-- From old(), not the database: after a failed save the form must keep the version it was loaded with. --}}
        <input type="hidden" name="version" value="{{ $val('version') }}">
    @endif

    @if ($errors->any())
        {{-- tabindex and autofocus (valid on any element) move the focus here when the page loads, no JavaScript. --}}
        <div id="formulario-error" role="alert" class="t-error" tabindex="-1" autofocus>
            <p>Revisa los campos marcados e inténtalo de nuevo.</p>
            @error('version')
                <p>{{ $message }}</p>
                @if ($isEdit)
                    <p><a href="{{ route('apps.edit', $app) }}" class="t-app__link">Cargar la versión actual</a></p>
                @endif
            @enderror
            @error('form')
                <p>{{ $message }}</p>
            @enderror
            @if (collect($errors->keys())->intersect(array_keys($fieldLabels))->isNotEmpty())
                <ul role="list" class="t-error__list">
                    @foreach ($fieldLabels as $field => $label)
                        @if ($errors->has($field))
                            <li><a href="#campo-{{ $field }}" class="t-app__link">{{ $label }}: {{ $errors->first($field) }}</a></li>
                        @endif
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    <fieldset class="t-form__group">
        <legend class="t-form__legend">Identificación</legend>
        @if ($isEdit)
            <p class="t-field t-readonly"><span class="g-label">Código (no se puede cambiar)</span> <strong>{{ $app->code }}</strong></p>
        @else
            <x-tracker.field name="code" label="Código" :value="$val('code')" required maxlength="8" hint="Letras mayúsculas, guion y número, por ejemplo APP-24 o CLD-07." autocapitalize="characters" />
        @endif
        <x-tracker.field name="name" label="Nombre" :value="$val('name')" required maxlength="150" wide />
        <x-tracker.field name="company_scope" label="Empresa" type="select">
            <option value="" @selected($chosen('company_scope', ''))>Sin definir</option>
            @include('tracker.legacy-option', ['key' => 'company_scope'])
            @foreach (CompanyScope::cases() as $scope)
                <option value="{{ $scope->value }}" @selected($chosen('company_scope', $scope->value))>{{ $scope->label() }}</option>
            @endforeach
        </x-tracker.field>
        <x-tracker.field name="origin" label="Origen" type="select" required>
            @include('tracker.legacy-option', ['key' => 'origin'])
            @foreach (AppOrigin::cases() as $origin)
                <option value="{{ $origin->value }}" @selected($chosen('origin', $origin->value))>{{ $origin->label() }}</option>
            @endforeach
        </x-tracker.field>
    </fieldset>

    <fieldset class="t-form__group">
        <legend class="t-form__legend">Avance y responsable</legend>
        <x-tracker.field name="status" label="Estado" type="select" required>
            @include('tracker.legacy-option', ['key' => 'status'])
            @foreach (AppStatus::cases() as $status)
                <option value="{{ $status->value }}" @selected($chosen('status', $status->value))>{{ $status->label() }}</option>
            @endforeach
        </x-tracker.field>
        <x-tracker.field name="progress" label="Avance (%)" type="number" :value="$val('progress')" required min="0" max="100" step="1" inputmode="numeric" />
        <x-tracker.field name="target_date" label="Fecha objetivo" type="date" :value="$val('target_date')" />
        <div class="t-stack">
            <x-tracker.field name="owner_name" label="Responsable" type="select">
                <option value="" @selected($chosen('owner_name', ''))>Sin responsable</option>
                @if ($legacyOwner !== null)
                    <option value="{{ $legacyOwner }}" @selected($chosen('owner_name', $legacyOwner))>{{ $legacyOwner }} (actual, fuera de la lista)</option>
                @endif
                @foreach ($people as $person)
                    <option value="{{ $person }}" @selected($chosen('owner_name', $person))>{{ $person }}</option>
                @endforeach
            </x-tracker.field>
            {{-- Folded under the select. The input and its button work without JavaScript (the button posts this whole form to
                 the catalog route); with JavaScript, Enter in the input adds the person too (resources/js/form.js). --}}
            <details id="agregar-persona" class="t-addperson" {{ $personOpen ? 'open' : '' }}>
                <summary class="t-link">¿No está en la lista? Agregar persona</summary>
                <div class="t-addperson__body">
                    <label for="campo-new_person" class="g-label">Nombre de la persona nueva</label>
                    <div class="t-addperson__row">
                        <input id="campo-new_person" name="new_person" type="text" value="{{ is_scalar(old('new_person')) ? old('new_person') : '' }}" maxlength="150" autocomplete="off" class="g-input" aria-describedby="{{ $personDescribed }}" @if ($personError) aria-invalid="true" @endif>
                        {{-- Posts this whole form to the catalog route: what you typed is kept and the new person comes back chosen. --}}
                        <button type="submit" formaction="{{ route('people.store') }}" formnovalidate name="return_to" value="{{ $isEdit ? $app->code : 'nuevo' }}" class="g-btn">Agregar responsable</button>
                    </div>
                    <p id="campo-new_person-ayuda" class="t-count">Escribe el nombre y pulsa el botón. No se guarda la aplicación todavía. Sin JavaScript, Enter guarda la aplicación.</p>
                    @error('new_person')
                        <p id="campo-new_person-error" role="alert" class="t-error">{{ $message }}</p>
                    @enderror
                </div>
            </details>
        </div>
        <x-tracker.field name="areas" label="Áreas" :value="$val('areas')" :maxlength="SaveAppRequest::AREAS_RAW_LIMIT" :hint="'Separadas por comas. Máximo '.SaveAppRequest::MAX_AREAS.' áreas.'" wide />
        <div class="t-field t-field--wide t-check">
            <input type="hidden" name="possible_duplicate" value="0">
            <div class="t-check__row">
                <input id="campo-possible_duplicate" name="possible_duplicate" type="checkbox" value="1" @checked($duplicate) @if ($errors->has('possible_duplicate')) aria-invalid="true" aria-describedby="campo-possible_duplicate-error" @endif>
                <label for="campo-possible_duplicate">Posible duplicado de otra aplicación</label>
            </div>
            @error('possible_duplicate')
                <p id="campo-possible_duplicate-error" role="alert" class="t-error">{{ $message }}</p>
            @enderror
        </div>
    </fieldset>

    <details id="seccion-detalle" class="t-sec" {{ $detailOpen ? 'open' : '' }}>
        <summary class="t-sec__sum">
            <span class="t-sec__title">Detalle</span>
            <span class="t-sec__hint">Descripción, siguiente paso, impacto y riesgo</span>
        </summary>
        <fieldset class="t-form__group t-sec__body">
            <legend class="sr-only">Detalle</legend>
            <x-tracker.field name="description" label="Descripción" type="textarea" :value="$val('description')" rows="4" maxlength="5000" wide />
            <x-tracker.field name="next_step" label="Siguiente paso" type="textarea" :value="$val('next_step')" rows="3" maxlength="5000" wide />
            <x-tracker.field name="expected_impact" label="Impacto esperado" :value="$val('expected_impact')" maxlength="255" wide />
            <x-tracker.field name="risk_governance" label="Riesgo y gobernanza" :value="$val('risk_governance')" maxlength="255" wide />
        </fieldset>
    </details>

    @if ($canSetPriority || $canAssignOwner)
        <details id="seccion-priorizacion" class="t-sec" {{ $priorityOpen ? 'open' : '' }}>
            <summary class="t-sec__sum">
                <span class="t-sec__title">Priorización</span>
                <span class="t-sec__hint">{{ $prioritySummary }}</span>
            </summary>
            <fieldset class="t-form__group t-sec__body">
                <legend class="sr-only">Priorización</legend>
                @if ($canSetPriority)
                    <x-tracker.field name="priority_rank" label="Puesto en la prioridad" type="number" :value="$val('priority_rank')" :min="SetAppPriority::MIN_RANK" :max="SetAppPriority::MAX_RANK" step="1" inputmode="numeric" :hint="'De '.SetAppPriority::MIN_RANK.' a '.SetAppPriority::MAX_RANK.'. Vacío significa sin priorizar. Si el puesto está ocupado, las demás aplicaciones se recorren.'" />
                    <x-tracker.field name="priority_tier" label="Plazo" type="select">
                        <option value="" @selected($chosen('priority_tier', ''))>Sin definir</option>
                        @include('tracker.legacy-option', ['key' => 'priority_tier'])
                        @foreach (PriorityTier::cases() as $tier)
                            <option value="{{ $tier->value }}" @selected($chosen('priority_tier', $tier->value))>{{ $tier->label() }}</option>
                        @endforeach
                    </x-tracker.field>
                @endif
                @if ($canAssignOwner)
                    <x-tracker.field name="owner_user_id" label="Usuario dueño en el sistema" type="select" wide hint="Quién puede editar esta aplicación aunque no sea administrador. No es lo mismo que el responsable.">
                        <option value="" @selected($chosen('owner_user_id', ''))>Sin responsable</option>
                        @foreach ($users as $user)
                            <option value="{{ $user->id }}" @selected($chosen('owner_user_id', (string) $user->id))>{{ $user->name }}</option>
                        @endforeach
                    </x-tracker.field>
                @endif
            </fieldset>
        </details>
    @endif

    {{-- The save bar: sticks to the bottom of the screen below 1024 px (the form is long), a plain row from there. The visible
         save button comes after the hidden first one and after the "Agregar responsable" button, so Enter still saves. --}}
    <div class="t-formbar">
        <button type="submit" class="g-btn g-btn--primary">{{ $isEdit ? 'Guardar cambios' : 'Crear aplicación' }}</button>
        <a href="{{ $isEdit ? route('apps.show', $app) : route('home') }}" class="g-btn">Cancelar</a>
        <p class="t-formbar__hint">{{ $isEdit ? 'Editando '.$app->code : 'Aplicación nueva' }}</p>
    </div>
</form>
