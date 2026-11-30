@use('App\Models\AppRequest')
{{--
    B3 Solicitudes (G3): every request of every app, newest first. Filters are links (state, with its count) and a GET form
    (app): no JavaScript. One card; one frosted backing per row from 1024 px, a card per row below. Who asked is shown by
    role here (names are in the detail). Every text is printed with {{ }} (escaped): it is data, never markup.
--}}
<x-gestion-ia.shell title="Solicitudes" current="solicitudes">
    <nav class="g-banner t-req-filters" aria-label="Mostrar solicitudes">
        <div class="t-filter">
            @php $total = $counts->sum(); @endphp
            <a href="{{ route('gestion-ia.requests.index', $app ? ['app' => $app->code] : []) }}" class="g-btn" @if ($state === null) aria-current="page" @endif>Todas <span class="t-col__count cifras">{{ $total }}</span></a>
            @foreach ($states as $key => $label)
                <a href="{{ route('gestion-ia.requests.index', ['estado' => $key] + ($app ? ['app' => $app->code] : [])) }}" class="g-btn"
                   @if ($state === $key) aria-current="page" @endif>{{ $label }} <span class="t-col__count cifras">{{ $counts[$key] ?? 0 }}</span></a>
            @endforeach
        </div>
        @if ($apps->count() > 1)
            <form method="GET" action="{{ route('gestion-ia.requests.index') }}" class="t-req-app">
                @if ($state)<input type="hidden" name="estado" value="{{ $state }}">@endif
                <label for="b3-app" class="g-label">Aplicación</label>
                <select id="b3-app" name="app" class="g-input">
                    <option value="">Todas las aplicaciones</option>
                    @foreach ($apps as $option)
                        <option value="{{ $option->code }}" @selected($app?->is($option))>{{ $option->name }}</option>
                    @endforeach
                </select>
                <button type="submit" class="g-btn t-sm">Filtrar</button>
            </form>
        @endif
    </nav>

    <section class="g-card" aria-label="Solicitudes">
        @if ($requests->isEmpty())
            <div class="vd-panel t-pad t-empty-note">
                @if ($total === 0)
                    <p class="t-sum">Aún no ha llegado ninguna solicitud.</p>
                    <p class="t-by2">Las personas de cada rol las envían desde el panel «Pruebas y solicitudes» de su aplicación.</p>
                @else
                    <p class="t-sum">No hay solicitudes en este estado.</p>
                    <p class="t-by2"><a href="{{ route('gestion-ia.requests.index') }}" class="t-link">Ver todas las solicitudes</a></p>
                @endif
            </div>
        @else
            <ul class="t-list" role="list">
                @foreach ($requests as $item)
                    <li class="vd-fila t-req t-req--b3" id="solicitud-{{ $item->id }}">
                        <div class="t-row">
                            <span @class(['g-pill', $item->statusTone()])><span class="sr-only">Estado: </span>{{ $item->statusLabel() }}</span>
                            @if ($item->risk)
                                <span @class(['g-pill', 'crit' => $item->risk === AppRequest::RISK_HIGH])>Riesgo {{ $item->risk }} · {{ $item->riskClassLabel() }}</span>
                            @else
                                <span class="g-pill">Riesgo: lo clasifica el coordinador</span>
                            @endif
                        </div>
                        <h3 class="t-req__title"><a href="{{ route('gestion-ia.requests.show', $item->id) }}" class="t-link">{{ $item->title }}</a></h3>
                        <p class="t-req__who cifras">{{ $item->app?->name }} · pidió: {{ $item->requesterRole?->name ?? $item->requester_role_key ?? 'sin rol' }} · {{ $item->created_at?->format('d/m/Y') }} · {{ $item->ref }}</p>
                        @if ($item->status === AppRequest::STATUS_REJECTED && filled($item->rejection_reason))
                            <p class="t-reason"><span class="sr-only">Motivo del rechazo: </span>Motivo: {{ $item->rejection_reason }}</p>
                        @endif
                        <x-gestion-ia.request-actions :item="$item" :can-authorize="$canAuthorize" :signed-in-as="$signedInAs" :approvers="$approvers" />
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($requests->hasPages())
        <div class="g-sheet">{{ $requests->links() }}</div>
    @endif
</x-gestion-ia.shell>
