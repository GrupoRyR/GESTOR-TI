@use('App\Models\AppRequest')
{{--
    «Por aprobar» (B3 for the app's area approver only, inside the panel): the app's requests waiting for approval, oldest
    first, with what each person asked and why. «Aprobar» sends it to the coordinator (`en_estudio`); «Rechazar» opens a
    reason field (required: the requester sees it). Without JavaScript the reject form is a <details>. Repeated row actions
    are secondary pills: no orange on this screen besides the reject confirmation's danger edge. Texts are escaped.
--}}
@php
    $errorRef = $errors->any() ? (string) old('ref_form') : '';
@endphp
<x-layouts.panel title="Por aprobar" :context="$context" :brand="$brand">
    <div class="t-pn" data-gestion-ia-panel data-mode="{{ $context->mode }}" @if ($context->hostOrigin) data-host-origin="{{ $context->hostOrigin }}" @endif data-pending="{{ $tabs['checks'] }}">
        <x-gestion-ia.panel-head :subtitle="$subtitle">
            <x-gestion-ia.panel-bar :app="$app" :context="$context" :tabs="$tabs" :current="$current" />
        </x-gestion-ia.panel-head>

        <main class="t-pn__body" id="contenido" tabindex="-1">
            @if (session('panel_status'))
                <p class="t-flash" role="status">{{ session('panel_status') }}</p>
            @endif

            <p class="t-note">Eres el aprobador del área en {{ $app->name }}: aprueba o rechaza lo que pide tu equipo. Lo aprobado pasa al coordinador de la app.</p>

            @forelse ($waiting as $item)
                <section class="t-pn-card t-req" id="solicitud-{{ $item->ref }}" aria-labelledby="solicitud-{{ $item->ref }}-t">
                    <div class="t-row">
                        <span class="g-pill warn"><span class="sr-only">Estado: </span>{{ $item->statusLabel() }}</span>
                        <span class="g-pill">{{ $item->kind === AppRequest::KIND_IMPROVEMENT ? 'Mejora' : 'Solicitud' }}</span>
                    </div>
                    <h2 class="t-req__title" id="solicitud-{{ $item->ref }}-t">{{ $item->title }}</h2>
                    <p class="t-req__who cifras">{{ $item->requester_name }} · {{ $item->requesterRole?->name ?? $item->requester_role_key ?? 'sin rol' }} · {{ $item->created_at?->format('d/m/Y') }} · {{ $item->ref }}</p>
                    @if ($item->check_text)
                        <div class="t-field-stack"><span class="g-label">Sobre la prueba</span><p class="t-quote">{{ $item->check_text }}</p></div>
                    @endif
                    <div class="t-field-stack">
                        <span class="g-label">Qué necesita</span>
                        <p class="t-sum whitespace-pre-line">{{ $item->need }}</p>
                        <span class="g-label">Para qué le sirve</span>
                        <p class="t-sum whitespace-pre-line">{{ $item->purpose }}</p>
                        @if ($item->hasImage())
                            <a href="{{ route('gestion-ia.panel.requests.image', ['app' => $app, 'ref' => $item->ref]) }}" class="t-link" target="_blank" rel="noopener">Ver la captura<span class="sr-only"> de «{{ $item->title }}» (se abre en otra pestaña)</span></a>
                        @endif
                    </div>
                    <div class="t-req__actions">
                        <form method="POST" action="{{ route('gestion-ia.panel.approvals.approve', ['app' => $app, 'ref' => $item->ref]) }}">
                            @csrf
                            <x-gestion-ia.panel-context :context="$context" />
                            <button type="submit" class="g-btn t-sm">Aprobar<span class="sr-only"> «{{ $item->title }}»</span></button>
                        </form>
                        <details class="t-req__reject" @if ($errorRef === $item->ref) open @endif>
                            <summary class="g-btn t-danger t-sm">Rechazar<span class="sr-only"> «{{ $item->title }}»</span></summary>
                            <form method="POST" action="{{ route('gestion-ia.panel.approvals.reject', ['app' => $app, 'ref' => $item->ref]) }}" class="t-comment-form">
                                @csrf
                                <x-gestion-ia.panel-context :context="$context" />
                                <input type="hidden" name="ref_form" value="{{ $item->ref }}">
                                <label for="motivo-{{ $item->ref }}" class="g-label">Motivo (lo verá quien la pidió)</label>
                                <textarea id="motivo-{{ $item->ref }}" name="reason" class="t-textarea" rows="3" maxlength="{{ AppRequest::MAX_REASON }}" required
                                          @if ($errorRef === $item->ref && $errors->has('reason')) aria-invalid="true" aria-describedby="motivo-{{ $item->ref }}-error" @endif>{{ $errorRef === $item->ref ? old('reason') : '' }}</textarea>
                                @if ($errorRef === $item->ref && $errors->has('reason'))
                                    <p class="t-error" id="motivo-{{ $item->ref }}-error">{{ $errors->first('reason') }}</p>
                                @endif
                                <button type="submit" class="g-btn t-danger t-sm self-start">Rechazar la solicitud</button>
                            </form>
                        </details>
                    </div>
                </section>
            @empty
                <section class="t-pn-card" aria-labelledby="sin-pendientes">
                    <h2 class="t-h2" id="sin-pendientes">No hay solicitudes por aprobar</h2>
                    <p class="t-sum">Cuando alguien de tu equipo pida algo para {{ $app->name }}, aparece aquí.</p>
                </section>
            @endforelse
        </main>
    </div>
</x-layouts.panel>
