@use('App\Models\DeploymentCheck')
{{--
    A1 / A2: the open deliveries of this app with checks for the person's roles (every check for an admin), and those
    checks. Each pending check has «Funciona» (one POST form) and «No funciona», which opens the failure form (reason and
    screenshot, both required). Without JavaScript «No funciona» is a link to that form (`:target` shows it); the script
    turns it into a toggle. A verified check shows its result and who sent it, and has no buttons: a verification is final
    (only an admin puts it back to pending, from B2). Every text from the record is printed escaped; it is data.
--}}
@php
    $contextFields = $context->parameters();
    $flashCheck = (int) session('panel_check');
    $errorCheck = $errors->any() ? (int) old('check_id') : 0;
    $roleLine = $roleNames->isEmpty() ? ($viewer->isAdmin() ? 'administrador' : null) : mb_strtolower($roleNames->implode(', '));
@endphp
<x-layouts.panel :title="'Pruebas de '.$app->name" :context="$context" :brand="$brand">
    <div class="t-pn" data-gestion-ia-panel data-mode="{{ $context->mode }}" @if ($context->hostOrigin) data-host-origin="{{ $context->hostOrigin }}" @endif data-pending="{{ $pending }}">
        <x-gestion-ia.panel-head :subtitle="collect([$viewerName, $roleLine, $app->name])->filter()->implode(' · ')">
            <x-gestion-ia.panel-bar :app="$app" :context="$context" :tabs="$tabs" current="pruebas" />
        </x-gestion-ia.panel-head>

        <main class="t-pn__body" id="contenido" tabindex="-1">
            @if (session('panel_status'))
                <p class="t-flash" role="status">{{ session('panel_status') }}</p>
            @endif

            <p class="t-note">
                @if ($viewer->isAdmin() && $roleNames->isEmpty())
                    Ves todas las pruebas de esta app porque eres administrador.
                @else
                    Estas pruebas son de tu rol. Marca cada una cuando la hayas revisado en la app.
                @endif
            </p>

            @forelse ($deployments as $deployment)
                @php
                    $open = $deployment->checks->where('status', DeploymentCheck::STATUS_PENDING)->count();
                    $holdsFocus = $deployment->checks->contains(fn ($check) => in_array($check->id, [$flashCheck, $errorCheck], true));
                @endphp
                <details class="t-pent" id="entrega-{{ $deployment->id }}" @if ($holdsFocus || $deployments->count() === 1 && $errorCheck) open @endif>
                    <summary>
                        <x-tracker.icon-chevron />
                        <span class="t-pent__sum">
                            <span class="t-row"><b class="t-h3">{{ $app->name }}</b><span class="t-code-ver"><span class="sr-only">versión </span>{{ $deployment->version }}</span></span>
                            <span class="t-by2 cifras">Desplegada el {{ $deployment->deployed_at?->format('d/m/Y') }} a las {{ $deployment->deployed_at?->format('H:i') }}</span>
                            <span class="t-row">
                                @if ($open > 0)
                                    <span class="g-pill warn cifras">{{ $open }} por verificar</span>
                                @else
                                    <span class="g-pill good">Tus pruebas están verificadas</span>
                                @endif
                            </span>
                        </span>
                    </summary>
                    <div class="t-pent__body">
                        <div class="t-field-stack">
                            <span class="g-label">Qué cambió</span>
                            <p class="t-sum">{{ $deployment->summary }}</p>
                            @if (filled($deployment->changes))
                                <p class="t-sum whitespace-pre-line">{{ $deployment->changes }}</p>
                            @endif
                        </div>

                        <ol class="t-rows-pn" aria-label="Pruebas de {{ $viewer->isAdmin() && $roleNames->isEmpty() ? 'esta entrega' : 'tu rol' }}">
                            @foreach ($deployment->checks as $check)
                                @php
                                    $failId = 'fallo-'.$check->id;
                                    $reasonError = $errorCheck === $check->id ? $errors->first('reason') : null;
                                    $imageError = $errorCheck === $check->id ? $errors->first('image') : null;
                                @endphp
                                <li class="t-pcheck" id="prueba-{{ $check->id }}">
                                    <p class="t-sum">{{ $check->text }}</p>
                                    @if ($viewer->isAdmin() && $roleNames->isEmpty())
                                        <p class="t-by2">Rol: {{ $check->role?->name ?? $check->role_key }}</p>
                                    @endif

                                    @if ($check->isPending())
                                        <div class="t-pcheck__btns" role="group" aria-label="Resultado de la prueba">
                                            <form method="POST" action="{{ route('gestion-ia.panel.checks.pass', ['app' => $app, 'checkId' => $check->id]) }}" class="t-pcheck__form">
                                                @csrf
                                                @foreach ($contextFields as $name => $value)
                                                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                                @endforeach
                                                <button type="submit" class="g-btn t-sm t-toggle t-toggle--ok">Funciona</button>
                                            </form>
                                            <a href="#{{ $failId }}" class="g-btn t-sm t-toggle t-toggle--bad" data-fail-toggle aria-controls="{{ $failId }}">No funciona</a>
                                        </div>

                                        <form method="POST" enctype="multipart/form-data" id="{{ $failId }}"
                                              action="{{ route('gestion-ia.panel.checks.fail', ['app' => $app, 'checkId' => $check->id]) }}"
                                              @class(['t-pcheck__fail', 'is-open' => $errorCheck === $check->id])>
                                            @csrf
                                            <input type="hidden" name="check_id" value="{{ $check->id }}">
                                            @foreach ($contextFields as $name => $value)
                                                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                            @endforeach
                                            <label for="motivo-{{ $check->id }}" class="g-label">¿Qué pasó?</label>
                                            <textarea id="motivo-{{ $check->id }}" name="reason" class="t-textarea" rows="3" maxlength="{{ \App\Support\GestionIa\VerifyCheck::MAX_REASON }}" required
                                                      @if ($reasonError) aria-invalid="true" aria-describedby="motivo-{{ $check->id }}-error" @endif>{{ $errorCheck === $check->id ? old('reason') : '' }}</textarea>
                                            @if ($reasonError)
                                                <p class="t-error" id="motivo-{{ $check->id }}-error">{{ $reasonError }}</p>
                                            @endif
                                            <span class="g-label" id="captura-{{ $check->id }}">Captura</span>
                                            <x-tracker.image-zone about="la captura de esta prueba" labelledby="captura-{{ $check->id }}" :error="$imageError" />
                                            <p class="t-callout">Al enviar, se crea una corrección en el tablero de la app y el coordinador la ve.</p>
                                            <button type="submit" class="g-btn g-btn--primary self-start">Enviar reporte</button>
                                        </form>
                                    @else
                                        @php [$resultText, $resultTone] = $check->status === DeploymentCheck::STATUS_PASSED ? ['Funciona', 'good'] : ['No funciona', 'crit']; @endphp
                                        <div class="t-row">
                                            <span @class(['g-pill', $resultTone])>{{ $resultText }}</span>
                                            <span class="t-by2 cifras">{{ $check->verified_by_name ?? 'Verificada' }} · {{ $check->verified_at?->format('d/m/Y H:i') }}</span>
                                        </div>
                                        @if ($check->status === DeploymentCheck::STATUS_FAILED)
                                            @if (filled($check->failure_reason))
                                                <p class="t-reason"><span class="sr-only">Motivo: </span>{{ $check->failure_reason }}</p>
                                            @endif
                                            @if ($check->correction_id)
                                                <p class="t-by2">Se creó una corrección en el tablero de la app.</p>
                                            @endif
                                        @endif
                                    @endif
                                    <a href="{{ route('gestion-ia.panel.requests.create', ['app' => $app, 'prueba' => $check->id] + $contextFields) }}" class="t-link t-pcheck__more">Proponer mejora<span class="sr-only"> sobre esta prueba</span></a>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                </details>
            @empty
                <section class="t-pn-card" aria-labelledby="sin-pruebas">
                    <h2 class="t-h2" id="sin-pruebas">No tienes pruebas por verificar</h2>
                    <p class="t-sum">Cuando el coordinador despliegue un cambio de {{ $app->name }} con pruebas para tu rol, aparecen aquí.</p>
                </section>
            @endforelse

            @if ($viewer->isMemberOnly())
                {{-- A member-only session cannot use the Tracker's own «Cerrar sesión» (it is not a login): it ends here. --}}
                <form method="POST" action="{{ route('gestion-ia.panel.sign-out', $app) }}" class="t-pn__out">
                    @csrf
                    @foreach ($contextFields as $name => $value)
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endforeach
                    <button type="submit" class="t-link">Salir de esta cuenta</button>
                </form>
            @endif
        </main>
    </div>
</x-layouts.panel>
