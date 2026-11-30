@use('App\Support\GestionIa\Labels')
{{--
    B1 Entregas: every delivery of every app, newest first. Filters are links (no JavaScript): Todas, Por verificar,
    Cerradas, Vuelta atrás, each with its count. One card; one frosted backing per row from 1024 px, a card per row below.
    Every text from a record is printed with {{ }} (escaped): it is data, never markup.
--}}
<x-gestion-ia.shell title="Entregas" current="entregas">
    <nav class="g-banner" aria-label="Mostrar entregas">
        <div class="t-filter">
            @foreach ($filters as $key => $label)
                <a href="{{ route('gestion-ia.deployments.index', $key === 'todas' ? [] : ['ver' => $key]) }}" class="g-btn"
                   @if ($filter === $key) aria-current="page" @endif>{{ $label }} <span class="t-col__count cifras">{{ $counts[$key] }}</span></a>
            @endforeach
        </div>
    </nav>

    <section class="g-card" aria-label="Entregas">
        @if ($deployments->isEmpty())
            <div class="vd-panel t-pad t-empty-note">
                @if ($counts['todas'] === 0)
                    <p class="t-sum">Aún no ha llegado ninguna entrega.</p>
                    <p class="t-by2">Cada despliegue llega solo: el coordinador de la oficina envía su registro a la API de Gestión IA con el token de su aplicación (<span class="t-code-ver">php artisan gestion-ia:token</span>). Ver <span class="t-code-ver">docs/gestion-ia-api.md</span>.</p>
                @else
                    <p class="t-sum">No hay entregas con este filtro.</p>
                    <p class="t-by2"><a href="{{ route('gestion-ia.deployments.index') }}" class="t-link">Ver todas las entregas</a></p>
                @endif
            </div>
        @else
            <div class="t-list" role="list">
                <div class="vd-cabecera t-ent" aria-hidden="true"><span>Entrega</span><span>Qué cambió</span><span>Pruebas</span><span>Resultado</span><span class="sr-only">Acción</span></div>
                @foreach ($deployments as $deployment)
                    @php
                        [$resultText, $resultTone] = Labels::result($deployment);
                        $total = (int) $deployment->checks_count;
                        $verified = (int) $deployment->verified_count;
                        $percent = $total === 0 ? 0 : (int) round($verified * 100 / $total);
                        $prs = count($deployment->prs ?? []);
                        $who = $deployment->app->name.' '.$deployment->version;
                    @endphp
                    <div class="vd-fila t-ent" role="listitem">
                        <div class="t-ent__cell">
                            <p class="t-ent__proj">{{ $deployment->app->name }}</p>
                            <p class="t-code-ver"><span class="sr-only">versión </span>{{ $deployment->version }}</p>
                            <p class="t-by2 cifras">
                                {{ $deployment->deployed_at?->format('d/m/Y H:i') }}
                                @if ($deployment->isRolledBack() && $deployment->previous_version)
                                    · se volvió a {{ $deployment->previous_version }}
                                @elseif ($deployment->isClosed() && ! $deployment->isRolledBack() && $deployment->closed_at)
                                    · cerrada el {{ $deployment->closed_at->format('d/m') }}
                                @elseif ($prs > 0)
                                    · {{ $prs }} PR
                                @endif
                            </p>
                        </div>
                        <p class="t-sum">{{ $deployment->summary }}</p>
                        @if ($deployment->isRolledBack())
                            <p class="t-by2">Sin pruebas para personas: no quedó desplegada</p>
                        @elseif ($total === 0)
                            <p class="t-by2">Sin pruebas para personas</p>
                        @else
                            <div class="t-ent__cell">
                                <p class="t-by2 cifras"><b>{{ $verified }} de {{ $total }}</b> pruebas verificadas</p>
                                <div class="g-bar" role="progressbar" aria-label="Pruebas verificadas de {{ $who }}" aria-valuemin="0" aria-valuemax="{{ $total }}" aria-valuenow="{{ $verified }}"><i class="w-[{{ $percent }}%]"></i></div>
                            </div>
                        @endif
                        <div class="t-row">
                            <span @class(['g-pill', $resultTone])>{{ $resultText }}</span>
                            @if ($deployment->stale_count > 0)
                                <span class="g-pill warn">{{ $deployment->stale_count }} sin verificar hace más de 24 h</span>
                            @endif
                            @if ($deployment->failed_count > 0)
                                <span class="g-pill crit">{{ $deployment->failed_count }} {{ $deployment->failed_count === 1 ? 'falla' : 'fallas' }}</span>
                            @endif
                        </div>
                        <a href="{{ route('gestion-ia.deployments.show', $deployment->id) }}" class="g-btn t-sm">Ver entrega<span class="sr-only"> de {{ $who }}</span></a>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    @if ($deployments->hasPages())
        <div class="g-sheet">{{ $deployments->links() }}</div>
    @endif
</x-gestion-ia.shell>
