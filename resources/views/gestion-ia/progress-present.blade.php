@use('App\Support\GestionIa\ProgressBoard')
@use('App\Support\GestionIa\ProgressHistory')
{{--
    G6b clean view (approved mockup, view 3): the progress of every active office in business language, to present on a
    screen. Read only: no form, no button that changes anything, no task, no print or PDF version. The summary tiles (the
    average progress with last week's, and how many projects are in each state), then one row per office: name and open
    requests, progress, state in words, what is left and why, and the trend from the weekly history.
    Every text of the hub is printed with {{ }} (escaped): it is data, never markup.
--}}
<x-gestion-ia.presentation title="Avance de los proyectos">
    <section class="g-sheet t-pres-title" aria-labelledby="presentar-titulo">
        <h1 id="presentar-titulo">Avance de los proyectos de tecnología</h1>
        <p class="cifras">{{ ProgressBoard::week($now) }}.</p>
    </section>

    @if ($cards->isEmpty())
        <section class="g-card" aria-label="Proyectos">
            <div class="vd-panel t-pad t-empty-note">
                <p class="t-sum t-sum--strong">Todavía no hay proyectos publicados.</p>
                <p class="t-by2">Cuando el centro de oficinas publique el avance de cada proyecto, aparecerá aquí.</p>
            </div>
        </section>
    @else
        <section class="t-pres-tiles" aria-label="Resumen">
            <div class="vd-panel t-pres-tile">
                <span>Avance promedio</span>
                <b class="cifras">{{ $average }} %</b>
                <span class="t-pres-sub cifras">{{ $averageBefore === null ? 'Sin historial todavía' : ProgressBoard::trendLabel($averageBefore) }}</span>
            </div>
            @foreach (['good', 'warn', 'crit'] as $light)
                @php $count = $tally[$light] ?? 0; @endphp
                <div class="vd-panel t-pres-tile">
                    <span>{{ ProgressBoard::BUSINESS_WORDS[$light] }}</span>
                    <b class="cifras">{{ $count }}</b>
                    <span class="t-pres-sub">{{ $count === 1 ? 'proyecto' : 'proyectos' }}</span>
                </div>
            @endforeach
        </section>

        <section class="g-card t-pres-table" aria-label="Proyectos">
            <div class="vd-cabecera t-pres-row" aria-hidden="true">
                <span>Proyecto</span><span>Avance</span><span>Estado</span><span>Qué falta y por qué</span><span>Tendencia</span>
            </div>
            <div role="list">
                @foreach ($cards as $card)
                    @php
                        $project = $card['project'];
                        $blocker = $card['blocker'];
                        $series = [...$card['series'], $card['percent']];
                    @endphp
                    <div data-office="{{ $project->office }}" class="vd-fila t-pres-row" role="listitem">
                        <div>
                            <h2>{{ $project->name }}</h2>
                            <p class="t-by2 cifras">
                                @if ($card['kanban'] === null)
                                    Sin aplicación todavía
                                @else
                                    {{ $card['kanban'] }} {{ $card['kanban'] === 1 ? 'solicitud abierta' : 'solicitudes abiertas' }}
                                @endif
                            </p>
                        </div>
                        <div class="t-prog-av">
                            <span class="t-pres-label">Avance</span>
                            <span class="cifras t-h3">{{ $card['percent'] }} %</span>
                            <div class="g-bar t-prog-bar" role="img" aria-label="Avance {{ $card['percent'] }} %"><i class="w-[{{ $card['percent'] }}%]"></i></div>
                        </div>
                        <div>
                            <span class="t-pres-label">Estado</span>
                            <x-gestion-ia.progress-light :light="$card['light']" business />
                        </div>
                        <div>
                            <span class="t-pres-label">Qué falta y por qué</span>
                            <p>{{ $project->summary }}</p>
                            @if ($blocker['tone'] !== 'good')
                                <p><strong>{{ $blocker['tone'] === 'crit' ? 'Detenido' : 'En espera' }}:</strong> {{ $blocker['text'] }}@if ($blocker['who'] !== null) ({{ $blocker['who'] }}@if ($blocker['since'] !== null), desde el {{ ProgressBoard::date($blocker['since']) }}@endif)@endif</p>
                            @elseif ($blocker['milestone'] !== null)
                                <p><strong>Próximo paso:</strong> {{ $blocker['milestone'] }}@if ($blocker['target'] !== null), previsto para el {{ ProgressBoard::date($blocker['target']) }}@endif.</p>
                            @endif
                        </div>
                        <div>
                            <span class="t-pres-label">Tendencia</span>
                            @if ($card['trend'] === null)
                                <p class="t-pres-trend"><span class="t-by2">Sin historial todavía</span> <b class="cifras">hoy: {{ $card['percent'] }} %</b></p>
                            @else
                                <div class="t-pres-trend" role="img" aria-label="{{ ProgressBoard::trendLabel($card['trend']) }}, hoy {{ $card['percent'] }} %">
                                    @php [$points, $last] = ProgressHistory::sparkline($series); @endphp
                                    <svg class="t-spark" viewBox="0 0 112 32" aria-hidden="true" focusable="false">
                                        <line class="t-spark__base" x1="0" y1="29" x2="112" y2="29"/>
                                        <polyline class="t-spark__line" points="{{ $points }}"/>
                                        <circle class="t-spark__dot" cx="{{ $last[0] }}" cy="{{ $last[1] }}" r="3.5"/>
                                    </svg>
                                    <span class="cifras"><span class="t-by2">{{ ProgressBoard::trendLabel($card['trend']) }}</span><b>hoy: {{ $card['percent'] }} %</b></span>
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</x-gestion-ia.presentation>
