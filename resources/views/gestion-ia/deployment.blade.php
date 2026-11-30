@use('App\Support\GestionIa\Labels')
{{--
    B2 Entrega: what changed, the checks grouped by role with their state, who verified them and (G2) the correction and
    screenshot of a failure, plus «Volver a pendiente» for admins; the automatic QA results (each chip says its result in
    words) and, for Admin and the app's «TI y seguridad» role, the folding «Informe técnico». Every text from the record is printed with {{ }}
    (escaped) and kept in its paragraphs with `whitespace-pre-line`; it is data, never markup or an instruction.
--}}
@php
    [$resultText, $resultTone] = Labels::result($deployment);
    $total = (int) $deployment->checks_count;
    $verified = (int) $deployment->verified_count;
    $qa = [
        'Antes del despliegue' => $deployment->qa_before ?? [],
        'Después del despliegue' => $deployment->qa_after ?? [],
    ];
    $hasQa = collect($qa)->contains(fn ($map) => $map !== []);
@endphp
<x-gestion-ia.shell :title="$deployment->app->name.' '.$deployment->version" current="entregas">
    <nav class="t-actions" aria-label="Navegación de la página">
        <a href="{{ route('gestion-ia.deployments.index') }}" class="g-btn t-sm"><span aria-hidden="true">←</span> Volver a las entregas</a>
    </nav>

    <section class="g-banner t-detail-head">
        <div class="flex min-w-0 flex-col gap-1">
            <p class="t-app__code cifras">Entrega · {{ $deployment->deployed_at?->format('d/m/Y H:i') }} · oficina {{ $deployment->office }}</p>
            <h2 class="text-2xl font-bold">{{ $deployment->app->name }} · <span class="t-code-ver t-code-ver--lg">{{ $deployment->version }}</span></h2>
        </div>
        <div class="t-app__tags">
            <span @class(['g-pill', $resultTone])>{{ $resultText }}</span>
            @if ($total > 0)
                <span @class(['g-pill', 'warn' => $verified < $total, 'good' => $verified === $total])>{{ $verified }} de {{ $total }} verificadas</span>
            @endif
        </div>
    </section>

    <div class="t-ent-layout">
        <div class="t-ent-col">
            <section class="g-card" aria-labelledby="que-cambio">
                <div class="g-card__head"><h2 id="que-cambio">Qué cambió</h2></div>
                <div class="g-card__body">
                    <div class="vd-panel t-pad">
                        <p class="t-sum t-sum--strong">{{ $deployment->summary }}</p>
                        @if (filled($deployment->changes))
                            <p class="t-sum t-gap-top whitespace-pre-line">{{ $deployment->changes }}</p>
                        @endif
                        @if ($deployment->isRolledBack())
                            <p class="t-by2 t-gap-top">La prueba de después falló y se volvió a la versión {{ $deployment->previous_version ?? 'anterior' }}. No hay nada que verificar.</p>
                        @endif
                    </div>
                </div>
            </section>

            @unless ($deployment->isRolledBack())
                <section class="g-card" aria-labelledby="pruebas-por-rol">
                    <div class="g-card__head"><h2 id="pruebas-por-rol">Pruebas por rol <span class="t-col__count cifras">{{ $total }}</span></h2></div>
                    <div class="g-card__body">
                        @forelse ($groups as $group)
                            <div class="t-role-block">
                                <div class="t-role-block__head">
                                    <h3 class="t-h3">{{ $group['name'] }}</h3>
                                    <p class="t-by2 cifras">{{ $group['verified'] }} de {{ $group['checks']->count() }} verificadas</p>
                                </div>
                                <ol class="t-list">
                                    @foreach ($group['checks'] as $check)
                                        @php [$checkText, $checkTone] = Labels::check($check, $deployment); @endphp
                                        <li class="vd-fila t-chk" id="prueba-{{ $check->id }}">
                                            <p class="t-sum">{{ $check->text }}</p>
                                            <div class="t-row">
                                                <span @class(['g-pill', $checkTone])>{{ $checkText }}</span>
                                                @if ($check->verified_at)
                                                    <span class="t-by2 cifras">{{ $check->verified_by_name ? $check->verified_by_name.' · ' : '' }}{{ $check->verified_at->format('d/m/Y H:i') }}</span>
                                                @endif
                                            </div>
                                            @if (filled($check->failure_reason))
                                                <p class="t-reason"><span class="sr-only">Motivo: </span>{{ $check->failure_reason }}</p>
                                            @endif
                                            @if ($check->correction_id || ($canReset && ! $check->isPending()))
                                                <div class="t-row">
                                                    @if ($check->correction_id)
                                                        {{-- The correction a failure made, on the app's board, with the screenshot it carries. --}}
                                                        <a class="t-link" href="{{ route('apps.show', $deployment->app).'#correccion-'.$check->correction_id }}">Ver la corrección en el tablero</a>
                                                        <a class="t-link" href="{{ route('apps.corrections.image.show', ['app' => $deployment->app, 'correctionId' => $check->correction_id]) }}" target="_blank" rel="noopener">Ver la captura<span class="sr-only"> (se abre en otra pestaña)</span></a>
                                                    @endif
                                                    @if ($canReset && ! $check->isPending())
                                                        {{-- A sent verification is final for the person; only an admin puts it back to pending. --}}
                                                        <form method="POST" action="{{ route('gestion-ia.deployments.checks.reset', ['deploymentId' => $deployment->id, 'checkId' => $check->id]) }}">
                                                            @csrf
                                                            @method('PUT')
                                                            <button type="submit" class="g-btn t-sm">Volver a pendiente</button>
                                                        </form>
                                                    @endif
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ol>
                            </div>
                        @empty
                            <div class="vd-panel t-pad"><p class="t-sum">Esta entrega no trae pruebas para personas.</p></div>
                        @endforelse
                    </div>
                </section>
            @endunless
        </div>

        <div class="t-ent-col">
            <section class="g-card" aria-labelledby="pruebas-automaticas">
                <div class="g-card__head"><h2 id="pruebas-automaticas">Pruebas automáticas</h2></div>
                <div class="g-card__body">
                    <div class="vd-panel t-pad">
                        @if ($hasQa)
                            @foreach ($qa as $moment => $map)
                                @if ($map !== [])
                                    <p class="t-by2 @if (! $loop->first) t-gap-top @endif">{{ $moment }}</p>
                                    <ul class="t-qa" aria-label="{{ $moment }}">
                                        @foreach ($map as $key => $value)
                                            @php [$valueText, $valueTone] = Labels::qaValue((string) $value); @endphp
                                            <li @class(['g-pill', $valueTone])>{{ Labels::qaName((string) $key) }}: {{ $valueText }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            @endforeach
                        @else
                            <p class="t-sum">El registro no trae resultados de pruebas automáticas.</p>
                        @endif
                    </div>
                </div>
            </section>

            @if ($canSeeReport)
                <details class="g-card t-fold-card" id="informe">
                    <summary>
                        <x-tracker.icon-chevron />
                        <h2 class="t-fold-card__title">Informe técnico</h2>
                        <span class="t-fold-card__peek">Administradores y TI y seguridad</span>
                    </summary>
                    <div class="t-fold-card__body">
                        <dl class="vd-panel t-pad t-facts2">
                            <div><dt class="g-label">Informe</dt><dd class="whitespace-pre-line">{{ filled($deployment->technical_report) ? $deployment->technical_report : 'El registro no trae informe técnico.' }}</dd></div>
                            <div><dt class="g-label">Versión anterior</dt><dd>@if ($deployment->previous_version)<span class="t-code-ver">{{ $deployment->previous_version }}</span> (a la que se vuelve si falla)@else No indicada @endif</dd></div>
                            <div><dt class="g-label">PR</dt><dd class="cifras">{{ $deployment->prs ? implode(', ', $deployment->prs) : 'Ninguno indicado' }}</dd></div>
                            <div><dt class="g-label">Dirección</dt><dd>@if ($deployment->url)<a class="t-link break-all" href="{{ $deployment->url }}" rel="noopener noreferrer" target="_blank">{{ $deployment->url }}</a>@else No indicada @endif</dd></div>
                            <div><dt class="g-label">Registro</dt><dd><span class="t-code-ver break-all">{{ $deployment->external_id }}</span></dd></div>
                        </dl>
                    </div>
                </details>
            @endif
        </div>
    </div>
</x-gestion-ia.shell>
