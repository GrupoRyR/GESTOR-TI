@props(['app', 'correction', 'people', 'done' => false, 'editable' => false, 'view' => 'lista'])
{{--
    One correction or novelty of an app, pending or done.
    - Meta row: kind (a novelty is outlined, a correction filled), stage, module, the responsible and "Entrega vencida".
    - Dates: the delivery date (set by the item's assignee or an admin) and the deployment date (admins only, and only on
      a deployed item). Each is a small form for who may set it and plain text for everybody else.
    - Who may edit gets ONE primary button (complete / reopen) and a trash icon: deleting asks a second time, with the
      question naming the item. With JavaScript the confirmation is ONE dialog for the page (detail.js moves the form's
      question into it); without JavaScript the trash is the summary of a disclosure that shows the same form, with
      "Conservar" revealed by header.js. "Más" stays only for the picture actions of an item that has a picture.
    - A reader gets the text and the chip, no form.
    - The picture (T28): everyone sees it behind a collapsed "Ver imagen" button. Who may edit a PENDING item also gets
      "Cambiar imagen" and "Quitar imagen…" in "Más" (removing asks a second time, like deleting), or a compact
      "+ Agregar imagen" when it has none; a done item shows its picture read-only (reopen it to change it). The card of a
      pending item the user may edit is the target of a dragged file: the script of T29 finds it by the `.t-img-form` it holds.
    Plain text for {{ }} everywhere; the sr-only parts name the item for screen readers.
--}}
@php
    $moment = $done ? $correction->completed_at : $correction->created_at;
    $when = $moment?->toImmutable()->timezone('America/Bogota');
    $who = $done ? $correction->completer?->name : $correction->creator?->name;
    $about = \Illuminate\Support\Str::limit($correction->description, 60);
    $isNovelty = $correction->kind === \App\Models\Correction::KIND_NOVELTY;
    $noun = $isNovelty ? 'novedad' : 'corrección';
    $hasImage = $correction->hasImage();
    $imageEditable = $editable && ! $done;
    $viewer = auth()->user();
    $canDelivery = $correction->deliveryDateEditableBy($viewer);
    $canDeploy = $done && $correction->deploymentDateEditableBy($viewer);
    $datesUrl = route('apps.corrections.dates', [$app, $correction->id]);
    $deliveryError = $errors->getBag('correction-'.$correction->id)->first('delivery_date');
    $deployError = $errors->getBag('correction-'.$correction->id)->first('deployed_date');
@endphp
<li @class(['t-correction', 't-item', 't-correction--done' => $done]) id="correccion-{{ $correction->id }}">
    <p class="t-prose">{{ $correction->description }}</p>
    @if ($hasImage)
        <x-tracker.image-view :app="$app" :correction="$correction" :about="$about" />
    @endif
    <div class="t-meta">
        @if ($done)
            <span class="g-pill good">Completada</span>
        @endif
        <span class="g-pill"><span class="sr-only">Etapa: </span>{{ \App\Models\Correction::stageLabel($correction->stage) }}</span>
        <span @class(['g-pill', 't-kind-tag', 't-kind-tag--new' => $isNovelty])><span class="sr-only">Tipo: </span>{{ \App\Models\Correction::kindLabel($correction->kind) }}</span>
        @if ($correction->module)
            <span class="g-pill t-module-tag"><span class="sr-only">Módulo: </span>{{ $correction->module->name }}</span>
        @endif
        @if ($correction->isOverdue())
            <span class="g-pill warn">Entrega vencida</span>
        @endif
        <x-tracker.responsible-control :app="$app" :correction="$correction" :people="$people" :pick="$editable && ! $done" />
    </div>
    <div class="t-dates">
        <div class="t-date">
            <span class="t-date__label" id="entrega-{{ $correction->id }}">Fecha de entrega</span>
            @if ($canDelivery)
                <form method="POST" action="{{ $datesUrl }}" class="t-date__form" data-keep-scroll>
                    @csrf
                    @method('PUT')
                    <input type="date" name="delivery_date" value="{{ $correction->delivery_date?->format('Y-m-d') }}" min="2000-01-01" max="2100-12-31" class="g-input" aria-labelledby="entrega-{{ $correction->id }}" @if ($deliveryError !== '') aria-invalid="true" aria-describedby="entrega-{{ $correction->id }}-error" @endif>
                    <button type="submit" class="g-btn">Guardar<span class="sr-only"> la fecha de entrega de: {{ $about }}</span></button>
                </form>
                @if ($deliveryError !== '')
                    <p id="entrega-{{ $correction->id }}-error" role="alert" class="t-error">{{ $deliveryError }}</p>
                @endif
            @else
                <span class="t-date__value">{{ $correction->delivery_date?->format('d/m/Y') ?? 'Sin fecha' }}</span>
            @endif
        </div>
        <div class="t-date">
            <span class="t-date__label" id="despliegue-{{ $correction->id }}">Fecha de despliegue</span>
            @if ($canDeploy)
                <form method="POST" action="{{ $datesUrl }}" class="t-date__form" data-keep-scroll>
                    @csrf
                    @method('PUT')
                    <input type="date" name="deployed_date" value="{{ $correction->deployed_date?->format('Y-m-d') }}" min="2000-01-01" max="2100-12-31" class="g-input" aria-labelledby="despliegue-{{ $correction->id }}" @if ($deployError !== '') aria-invalid="true" aria-describedby="despliegue-{{ $correction->id }}-error" @endif>
                    <button type="submit" class="g-btn">Guardar<span class="sr-only"> la fecha de despliegue de: {{ $about }}</span></button>
                </form>
                @if ($deployError !== '')
                    <p id="despliegue-{{ $correction->id }}-error" role="alert" class="t-error">{{ $deployError }}</p>
                @endif
            @else
                <span class="t-date__value">{{ $correction->deployed_date?->format('d/m/Y') ?? ($done ? 'Sin fecha' : 'Aún no desplegada') }}</span>
            @endif
        </div>
    </div>
    @if ($editable)
        <div class="t-correction__actions">
            @if ($done)
                <form method="POST" action="{{ route('apps.corrections.reopen', [$app, $correction->id]) }}">
                    @csrf
                    <button type="submit" class="g-btn">Reabrir<span class="sr-only">: {{ $about }}</span></button>
                </form>
            @else
                <form method="POST" action="{{ route('apps.corrections.complete', [$app, $correction->id]) }}">
                    @csrf
                    <button type="submit" class="g-btn g-btn--primary">Marcar completada<span class="sr-only">: {{ $about }}</span></button>
                </form>
            @endif
            @if ($imageEditable && $hasImage)
                <details class="t-more">
                    <summary class="g-btn list-none [&::-webkit-details-marker]:hidden">Imagen<span class="sr-only"> acciones de: {{ $about }}</span></summary>
                    <div class="t-more__body">
                        <details class="t-confirm-wrap">
                            <summary class="g-btn list-none [&::-webkit-details-marker]:hidden">Cambiar imagen<span class="sr-only">: {{ $about }}</span></summary>
                            <x-tracker.image-form :app="$app" :correction="$correction" :about="$about" />
                        </details>
                        <details class="t-confirm-wrap">
                            <summary class="g-btn t-danger list-none [&::-webkit-details-marker]:hidden">Quitar imagen…<span class="sr-only">: {{ $about }}</span></summary>
                            <form method="POST" action="{{ route('apps.corrections.image.destroy', [$app, $correction->id]) }}" class="t-confirm">
                                @csrf
                                @method('DELETE')
                                <p>¿Quitar la imagen de «{{ $about }}»? No se puede deshacer.</p>
                                <div class="t-confirm__row">
                                    <button type="submit" class="g-btn t-danger">Quitar imagen</button>
                                    <button type="button" class="g-btn" data-cancel hidden>Conservar</button>
                                </div>
                            </form>
                        </details>
                    </div>
                </details>
            @endif
            @if ($imageEditable && ! $hasImage)
                <details class="t-img-add">
                    <summary class="t-link list-none [&::-webkit-details-marker]:hidden"><span aria-hidden="true">+&nbsp;</span>Agregar imagen<span class="sr-only"> a: {{ $about }}</span></summary>
                    <x-tracker.image-form :app="$app" :correction="$correction" :about="$about" />
                </details>
            @endif
            {{-- Destructive, so it sits apart from the other actions, at the end of the row. --}}
            <details class="t-confirm-wrap t-trash-wrap">
                <summary class="g-btn t-trash list-none [&::-webkit-details-marker]:hidden" title="Eliminar">
                    <x-tracker.icon-trash />
                    <span class="sr-only">Eliminar: {{ $about }}</span>
                </summary>
                <form method="POST" action="{{ route('apps.corrections.destroy', [$app, $correction->id]) }}" class="t-confirm" data-keep-scroll
                    data-confirm-title="¿Eliminar {{ $isNovelty ? 'esta novedad' : 'esta corrección' }}?" data-confirm-quote="{{ $about }}" data-confirm-label="Eliminar {{ $noun }}">
                    @csrf
                    @method('DELETE')
                    @if ($view === 'tablero')
                        <input type="hidden" name="vista" value="tablero">
                    @endif
                    <p>¿Eliminar «{{ $about }}»? No se puede deshacer.</p>
                    <div class="t-confirm__row">
                        <button type="submit" class="g-btn t-danger">Eliminar {{ $noun }}</button>
                        <button type="button" class="g-btn" data-cancel hidden>Conservar</button>
                    </div>
                </form>
            </details>
        </div>
    @endif
    <p class="t-by">
        {{ $done ? 'Completada' : 'Agregada' }} por <strong>{{ $who ?? 'Sistema' }}</strong>
        @if ($when)
            · <time datetime="{{ $when->toIso8601String() }}">{{ $when->format('d/m/Y H:i') }}</time>
        @endif
    </p>
</li>
