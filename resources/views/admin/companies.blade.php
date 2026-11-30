<x-admin.shell title="Empresas y tenants" current="companies" lead="Un tenant de Microsoft puede iniciar sesión solo si está asignado a una empresa. Cada tenant pertenece a una sola empresa.">
    <ul role="list" class="a-list">
        @foreach ($companies as $company)
            @php
                $bag = $errors->getBag('empresa-'.$company->id);
                $submitted = $bag->isNotEmpty();
                // After a failed save the form keeps what was typed; otherwise it shows the stored tenant.
                $typed = $submitted ? old('tenant_id', '') : (string) $company->tenant_id;
                $typed = is_scalar($typed) ? (string) $typed : '';
            @endphp
            <li id="empresa-{{ $company->id }}" class="a-item a-item--stack">
                <div class="a-item__main">
                    <p class="a-item__title">{{ $company->name }} <span class="g-pill">{{ $company->slug }}</span></p>
                    <p class="t-count">
                        {{ $company->identities_count === 1 ? '1 identidad vinculada' : $company->identities_count.' identidades vinculadas' }}
                    </p>
                    <p class="a-states">
                        @if ($company->tenant_id)
                            <span class="g-pill good">Autorizado</span>
                            <span class="a-code">{{ $company->tenant_id }}</span>
                        @else
                            <span class="g-pill warn">Sin tenant</span>
                            <span>Sin tenant: nadie puede iniciar sesión con esta empresa.</span>
                        @endif
                    </p>
                </div>
                <form method="POST" action="{{ route('admin.companies.tenant.update', $company->id) }}" class="a-form a-form--tenant" novalidate>
                    @csrf
                    @method('PUT')
                    <div class="t-field">
                        <label for="tenant-{{ $company->id }}" class="g-label">ID del tenant (GUID)</label>
                        <input id="tenant-{{ $company->id }}" name="tenant_id" type="text" value="{{ $typed }}" class="g-input a-code"
                               maxlength="36" autocomplete="off" spellcheck="false" placeholder="00000000-0000-0000-0000-000000000000"
                               aria-describedby="tenant-{{ $company->id }}-ayuda{{ $bag->has('tenant_id') ? ' tenant-'.$company->id.'-error' : '' }}"
                               @if ($bag->has('tenant_id')) aria-invalid="true" @endif>
                        <p id="tenant-{{ $company->id }}-ayuda" class="t-count">Si lo cambias o lo dejas vacío, nadie del tenant anterior podrá iniciar sesión y las sesiones abiertas de sus identidades se cerrarán. Si lo dejas vacío, nadie de ese tenant podrá iniciar sesión.</p>
                        @if ($bag->has('tenant_id'))
                            <p id="tenant-{{ $company->id }}-error" role="alert" class="t-error">{{ $bag->first('tenant_id') }}</p>
                        @endif
                    </div>
                    @if ($company->tenant_id)
                        @php
                            $affected = $company->affected_identities_count;
                            $effect = $affected === 0
                                ? 'nadie de este tenant podrá iniciar sesión'
                                : ($affected === 1 ? '1 identidad dejará de funcionar' : $affected.' identidades dejarán de funcionar');
                        @endphp
                        <div class="t-field">
                            <div class="t-check__row">
                                <input id="confirmar-{{ $company->id }}" name="confirm_change" type="checkbox" value="1"
                                       @if ($bag->has('confirm_change')) aria-invalid="true" aria-describedby="confirmar-{{ $company->id }}-error" @endif>
                                <label for="confirmar-{{ $company->id }}">Para cambiar o quitar el tenant: entiendo que {{ $effect }}</label>
                            </div>
                            @if ($bag->has('confirm_change'))
                                <p id="confirmar-{{ $company->id }}-error" role="alert" class="t-error">{{ $bag->first('confirm_change') }}</p>
                            @endif
                        </div>
                    @endif
                    <button type="submit" class="g-btn g-btn--primary">Guardar tenant<span class="sr-only"> de {{ $company->name }}</span></button>
                </form>
            </li>
        @endforeach
    </ul>
</x-admin.shell>
