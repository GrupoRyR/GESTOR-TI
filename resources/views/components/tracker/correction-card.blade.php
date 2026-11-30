@props(['app', 'correction', 'movable' => false])
{{--
    One correction or novelty as a card of the four-stage kanban. Dragging is the only way to move it (board.js, the
    same script as the apps board): a card that may be moved carries `data-move` and, hidden, one small form per OTHER
    stage. The script submits the form whose `to` matches the column the card was dropped on; `stage` carries the same
    value for the endpoint and `from` the stage the page showed (a card that moved meanwhile is refused).
    A reader gets the card without `data-move`. The link opens the same item in the list view, which has every control.
    Plain text for {{ }}; the sr-only parts name the item.
--}}
@php
    $isNovelty = $correction->kind === \App\Models\Correction::KIND_NOVELTY;
    $about = \Illuminate\Support\Str::limit($correction->description, 60);
    $name = is_string($correction->assignee_name) && $correction->assignee_name !== '' ? $correction->assignee_name : null;
@endphp
<li @class(['t-kcard', 't-item']) id="correccion-{{ $correction->id }}" @if ($movable) data-move @endif>
    <p class="t-prose">{{ \Illuminate\Support\Str::limit($correction->description, 220) }}</p>
    <div class="t-meta">
        <span @class(['g-pill', 't-kind-tag', 't-kind-tag--new' => $isNovelty])><span class="sr-only">Tipo: </span>{{ \App\Models\Correction::kindLabel($correction->kind) }}</span>
        @if ($correction->module)
            <span class="g-pill t-module-tag"><span class="sr-only">Módulo: </span>{{ $correction->module->name }}</span>
        @endif
        @if ($correction->isOverdue())
            <span class="g-pill warn">Entrega vencida</span>
        @endif
        <span class="t-who"><span class="sr-only">Responsable: </span>{{ $name ?? 'Sin asignar' }}</span>
    </div>
    @if ($correction->delivery_date || $correction->deployed_date)
        <p class="t-by">
            @if ($correction->delivery_date)
                Entrega {{ $correction->delivery_date->format('d/m/Y') }}
            @endif
            @if ($correction->delivery_date && $correction->deployed_date)
                ·
            @endif
            @if ($correction->deployed_date)
                Despliegue {{ $correction->deployed_date->format('d/m/Y') }}
            @endif
        </p>
    @endif
    <a href="{{ route('apps.show', $app).'#correccion-'.$correction->id }}" class="t-link">Ver en la lista<span class="sr-only">: {{ $about }}</span></a>
    @if ($movable)
        <div class="t-move-forms" hidden>
            @foreach (\App\Models\Correction::STAGES as $stageKey => $stageLabel)
                @continue($stageKey === $correction->stage)
                <form method="POST" action="{{ route('apps.corrections.stage', [$app, $correction->id]) }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="to" value="{{ $stageKey }}">
                    <input type="hidden" name="stage" value="{{ $stageKey }}">
                    <input type="hidden" name="from" value="{{ $correction->stage }}">
                    <input type="hidden" name="vista" value="tablero">
                </form>
            @endforeach
        </div>
    @endif
</li>
