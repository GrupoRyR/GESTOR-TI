@props(['app', 'module', 'pending' => 0, 'editable' => false])
{{--
    One module of an app: its name as text and, when there are any, how many corrections are pending in it.
    Who may edit gets two icon buttons on the row: a pencil (a disclosure with the rename form; it opens by itself when
    the rename was refused, so the error is not hidden) and a trash (the same two-step confirmation as a correction:
    one dialog with JavaScript, the disclosure without it). Deleting a module keeps its corrections, now without module.
--}}
@php
    $renameBag = $errors->getBag('module-'.$module->id);
@endphp
<li class="t-module">
    <span class="t-module__name">{{ $module->name }}</span>
    @if ($pending > 0)
        <span class="t-count t-module__count">{{ $pending === 1 ? '1 corrección pendiente' : $pending.' correcciones pendientes' }}</span>
    @endif
    @if ($editable)
        <details class="t-module__edit"{{ $renameBag->has('name') ? ' open' : '' }}>
            <summary class="g-btn t-icon-btn list-none [&::-webkit-details-marker]:hidden" title="Renombrar">
                <svg class="t-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
                <span class="sr-only">Renombrar el módulo {{ $module->name }}</span>
            </summary>
            <form method="POST" action="{{ route('apps.modules.update', [$app, $module->id]) }}" class="t-pick t-module__form">
                @csrf
                @method('PUT')
                <label for="modulo-{{ $module->id }}" class="sr-only">Nombre del módulo {{ $module->name }}</label>
                <input id="modulo-{{ $module->id }}" name="name" type="text" maxlength="{{ \App\Models\AppModule::MAX_NAME }}" required class="g-input"
                    value="{{ $renameBag->has('name') && is_string(old('name')) ? old('name') : $module->name }}"
                    @if ($renameBag->has('name')) aria-invalid="true" aria-describedby="modulo-{{ $module->id }}-error" @endif>
                <button type="submit" class="g-btn">Guardar<span class="sr-only"> el nombre de {{ $module->name }}</span></button>
            </form>
            @if ($renameBag->has('name'))
                <p id="modulo-{{ $module->id }}-error" role="alert" class="t-error t-module__error">{{ $renameBag->first('name') }}</p>
            @endif
        </details>
        <details class="t-confirm-wrap t-trash-wrap">
            <summary class="g-btn t-trash list-none [&::-webkit-details-marker]:hidden" title="Eliminar">
                <x-tracker.icon-trash />
                <span class="sr-only">Eliminar el módulo {{ $module->name }}</span>
            </summary>
            <form method="POST" action="{{ route('apps.modules.destroy', [$app, $module->id]) }}" class="t-confirm" data-keep-scroll
                data-confirm-title="¿Eliminar este módulo?" data-confirm-quote="{{ $module->name }}" data-confirm-label="Eliminar módulo"
                data-confirm-text="Sus correcciones se conservan, ahora sin módulo.">
                @csrf
                @method('DELETE')
                <p>¿Eliminar el módulo «{{ $module->name }}»? Sus correcciones se conservan, ahora sin módulo.</p>
                <div class="t-confirm__row">
                    <button type="submit" class="g-btn t-danger">Eliminar módulo</button>
                    <button type="button" class="g-btn" data-cancel hidden>Conservar</button>
                </div>
            </form>
        </details>
    @endif
</li>
