@use('App\Enums\AppStatus')
@props(['app', 'level' => 3, 'query' => [], 'board' => false])
@php
    // The bar width is a clamped integer, never raw stored text.
    $progress = max(0, min(100, (int) $app->progress));
    $tone = match ($app->statusCase()) {
        AppStatus::Produccion => 'good',
        AppStatus::EnDesarrollo, AppStatus::EnPruebas => 'warn',
        default => '',
    };
    $owner = $app->ownerUser?->name ?: $app->owner_name;
    $overlapCodes = $app->overlaps->pluck('code')->implode(', ');
    $heading = 'h'.$level;
    // A board card can be moved (by dragging) only by whoever may edit the app; `data-move` is what board.js looks for.
    $movable = $board && auth()->user()?->can('update', $app);
@endphp
<li @class(['t-app', 'vd-fila' => ! $board]) data-app-code="{{ $app->code }}" @if ($movable) data-move @endif>
    <div class="t-app__main">
        {{--
            $query carries the list's own filters so the detail page can offer a back link that restores them.
            The whole card or row opens the detail: the name link stretches over it (.t-app__link::after in tracker.css),
            so there is still exactly one link per card and the tab order is unchanged.
        --}}
        <p class="t-app__code">{{ $app->code }}</p>
        <{{ $heading }} class="t-app__name"><a href="{{ route('apps.show', ['app' => $app] + $query) }}" class="t-app__link">{{ $app->name }}</a></{{ $heading }}>
        @if ($owner)
            <p class="t-app__owner">Responsable: {{ $owner }}</p>
        @endif
    </div>

    <div class="t-app__tags">
        <span class="g-pill {{ $tone }}">{{ $app->statusLabel() }}</span>
        @if ($app->companyLabel() !== null)
            <span class="t-tag">{{ $app->companyLabel() }}</span>
        @endif
        @if ($app->isFlaggedAsDuplicate())
            <span class="g-pill warn">Posible duplicado</span>
        @endif
    </div>

    <div class="t-app__progress">
        <div class="g-bar" role="progressbar" aria-label="Avance de {{ $app->name }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}"><i class="w-[{{ $progress }}%]"></i></div>
        <span class="t-app__pct">{{ $progress }}%</span>
    </div>

    <p class="t-app__priority">
        @if ($app->priority_rank !== null)
            <strong>#{{ $app->priority_rank }}</strong>
            @if ($app->tierLabel() !== null)
                <span>· {{ $app->tierLabel() }}</span>
            @endif
        @else
            <span>Sin priorizar</span>
        @endif
    </p>

    @if ($overlapCodes !== '')
        <p class="t-app__note">Se solapa con {{ $overlapCodes }}</p>
    @endif

    {{--
        Moving a board card is done by dragging it (resources/js/board.js); there is no visible control for it. Only for
        whoever may edit this app (same ability as the edit form) the card carries its move forms, one per other
        status, inside a `hidden` container: not drawn, not in the tab order, not announced. board.js looks for
        `form input[name="to"]` in the card and submits the form of the column the card was dropped on. `to` is the
        target; `from` is the status this card was drawn with, so a move over a stale board is refused. The query keeps
        the page's filters. Without JavaScript a card cannot be moved from the board: the status field of the edit
        form is the way (and the non-drag alternative of WCAG 2.5.7).
    --}}
    @if ($movable)
        @php($current = $app->statusCase())
        <div class="t-move-forms" hidden>
            @foreach (AppStatus::cases() as $target)
                @continue($target === $current)
                <form method="POST" action="{{ route('apps.status.update', ['app' => $app] + $query) }}">
                    @csrf
                    <input type="hidden" name="to" value="{{ $target->value }}">
                    <input type="hidden" name="from" value="{{ $app->getRawOriginal('status') }}">
                </form>
            @endforeach
        </div>
    @endif
</li>
