@use('App\Support\GestionIa\ProgressBoard')
{{--
    G6b «Progreso»: one card per active office the hub published (approved mockup, view 1). Each card: name and known apps,
    the traffic light (lamps, icon and word), the percent with its bar and the trend from the weekly history, the summary,
    the main blocker in one sentence (who and since when), the open kanban items of its apps (none for an office without
    app) and the owner's open tasks for that office, then «Ver proyecto». Red first, then amber, then green.
    Read only. Every text of the hub is printed with {{ }} (escaped): it is data, never markup.
--}}
<x-gestion-ia.shell title="Progreso" current="progreso">
    @if ($cards->isEmpty())
        <section class="g-card" aria-label="Progreso">
            <div class="vd-panel t-pad t-empty-note">
                <p class="t-sum t-sum--strong">Todavía no hay proyectos publicados.</p>
                <p class="t-by2">El centro de oficinas publica aquí el avance de cada oficina: sus hitos, qué los frena y los pasos que faltan. Cuando llegue la primera publicación, cada oficina tendrá su tarjeta.</p>
            </div>
        </section>
    @else
        <section class="g-banner t-prog-head" aria-labelledby="progreso-titulo">
            <div class="vd-panel t-pad">
                <h2 id="progreso-titulo" class="t-h3">Progreso de los proyectos</h2>
                <p class="t-by2 cifras">{{ $cards->count() }} {{ $cards->count() === 1 ? 'oficina activa' : 'oficinas activas' }}. Datos del centro de oficinas.</p>
            </div>
            <dl class="vd-panel t-prog-tally" aria-label="Resumen por estado">
                @foreach (['crit' => ['frenado', 'frenados'], 'warn' => ['en espera', 'en espera'], 'good' => ['avanza', 'avanzan']] as $light => [$one, $many])
                    @php $count = $tally[$light] ?? 0; @endphp
                    <div>
                        <svg class="t-lamp" data-light="{{ $light }}" viewBox="0 0 52 20" aria-hidden="true" focusable="false"><rect class="t-lamp__box" x="0.5" y="0.5" width="51" height="19" rx="9.5"/><circle class="t-lamp__crit" cx="10" cy="10" r="5.5"/><circle class="t-lamp__warn" cx="26" cy="10" r="5.5"/><circle class="t-lamp__good" cx="42" cy="10" r="5.5"/></svg>
                        <dt>{{ $count === 1 ? $one : $many }}</dt>
                        <dd class="cifras">{{ $count }}</dd>
                    </div>
                @endforeach
            </dl>
            <a href="{{ route('gestion-ia.progress.present') }}" class="g-btn t-sm">Vista para presentar</a>
        </section>

        <div class="t-prog-grid">
            @foreach ($cards as $card)
                @php
                    $project = $card['project'];
                    $blocker = $card['blocker'];
                    $headingId = 'oficina-'.$loop->iteration;
                @endphp
                <article data-office="{{ $project->office }}" data-light="{{ $card['light'] }}" data-percent="{{ $card['percent'] }}" data-tasks="{{ $card['tasks'] }}"
                         @if ($card['kanban'] !== null) data-kanban="{{ $card['kanban'] }}" @endif
                         class="g-card t-prog-card" aria-labelledby="{{ $headingId }}">
                    <div class="vd-panel t-prog-plate">
                        <div class="t-prog-plate__head">
                            <div>
                                <h2 id="{{ $headingId }}">{{ $project->name }}</h2>
                                @if ($card['apps']->isNotEmpty())
                                    <p class="t-by2">{{ $card['apps']->count() === 1 ? '1 app' : $card['apps']->count().' apps' }}: {{ $card['apps']->pluck('name')->implode(', ') }}</p>
                                @endif
                            </div>
                            <x-gestion-ia.progress-light :light="$card['light']" />
                        </div>

                        <div class="t-prog-av">
                            <span class="t-prog-pct cifras">{{ $card['percent'] }}<small>%</small></span>
                            <div class="g-bar t-prog-bar" role="img" aria-label="Avance {{ $card['percent'] }} %"><i class="w-[{{ $card['percent'] }}%]"></i></div>
                        </div>
                        @if ($card['trend'] !== null)
                            <p class="t-prog-trend cifras">{{ ProgressBoard::trendLabel($card['trend']) }}</p>
                        @endif

                        <p class="t-sum">{{ $project->summary }}</p>

                        <div @class(['g-alert', 't-prog-why', 'g-alert--'.$blocker['tone']])>
                            <p>
                                <b>{{ $blocker['lead'] }}</b>
                                @if ($blocker['text'] !== null)
                                    {{ $blocker['text'] }}
                                @else
                                    {{ $blocker['milestone'] }}@if ($blocker['target'] !== null)<span class="cifras">, meta {{ ProgressBoard::date($blocker['target']) }}</span>@endif
                                @endif
                            </p>
                            @if ($blocker['who'] !== null)
                                <p class="t-by2 cifras">{{ $blocker['who'] }}@if ($blocker['since'] !== null) · desde el {{ ProgressBoard::date($blocker['since']) }} · {{ ProgressBoard::days($blocker['days']) }}@endif</p>
                            @endif
                        </div>

                        <div class="t-prog-counts">
                            <dl>
                                @if ($card['kanban'] === null)
                                    <div><dt class="t-prog-noapp">Sin app registrada todavía</dt></div>
                                @else
                                    <div><dt>Tablero abiertas</dt><dd class="cifras">{{ $card['kanban'] }}</dd></div>
                                @endif
                                <div><dt>{{ $isOwner ? 'Tus pendientes' : 'Pendientes del responsable' }}</dt><dd class="cifras">{{ $card['tasks'] }}</dd></div>
                            </dl>
                            <a href="{{ route('gestion-ia.progress.show', $project->office) }}" class="g-btn t-sm">Ver proyecto<span class="sr-only"> {{ $project->name }}</span></a>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>

        <p class="g-sheet t-prog-rule">Cómo se elige la luz: rojo «Frenado» si un hito está bloqueado por un tercero; ámbar «Espera» si espera tu decisión, a otra oficina o una decisión pendiente; verde «Avanza» si nada lo bloquea. El avance es el promedio de los hitos de la oficina.</p>
    @endif
</x-gestion-ia.shell>
