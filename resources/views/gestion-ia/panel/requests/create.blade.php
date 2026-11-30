@use('App\Models\AppRequest')
{{--
    A3 «Proponer mejora» (with a check: the improvement is about that check) and A4 «Nueva solicitud para esta app». A title,
    what the person needs and what it is for (all required) and an optional screenshot (pasted, dropped or attached, the
    corrections' rules). The note says who reviews it: the area approver, or nobody when the approver files it (it starts
    approved). One orange: the send button. Every text is printed escaped.
--}}
@php
    $isImprovement = $check !== null;
    $heading = $isImprovement ? 'Proponer mejora' : 'Nueva solicitud para '.$app->name;
@endphp
<x-layouts.panel :title="$heading" :context="$context" :brand="$brand">
    <div class="t-pn" data-gestion-ia-panel data-mode="{{ $context->mode }}" @if ($context->hostOrigin) data-host-origin="{{ $context->hostOrigin }}" @endif data-pending="{{ $tabs['checks'] }}">
        <x-gestion-ia.panel-head :subtitle="$subtitle">
            <x-gestion-ia.panel-bar :app="$app" :context="$context" :tabs="$tabs" :current="$current" />
        </x-gestion-ia.panel-head>

        <main class="t-pn__body" id="contenido" tabindex="-1">
            @if ($isImprovement)
                <a href="{{ route('gestion-ia.panel.show', ['app' => $app] + $context->parameters()) }}#prueba-{{ $check->id }}" class="g-btn t-sm t-back"><span aria-hidden="true">←</span> Volver a las pruebas</a>
            @endif

            <section class="t-pn-card" aria-labelledby="solicitud-t">
                <h2 class="t-h2" id="solicitud-t">{{ $heading }}</h2>

                @if ($isImprovement)
                    <div class="t-field-stack"><span class="g-label">Sobre la prueba</span><p class="t-quote">{{ $check->text }}</p></div>
                @endif

                <form method="POST" action="{{ route('gestion-ia.panel.requests.store', $app) }}" enctype="multipart/form-data" class="t-comment-form" novalidate>
                    @csrf
                    <x-gestion-ia.panel-context :context="$context" />
                    @if ($isImprovement)
                        <input type="hidden" name="check_id" value="{{ $check->id }}">
                    @endif

                    <label for="sol-titulo" class="g-label">Título</label>
                    <input id="sol-titulo" name="title" class="g-input" type="text" maxlength="{{ AppRequest::MAX_TITLE }}" required value="{{ old('title') }}"
                           @error('title') aria-invalid="true" aria-describedby="sol-titulo-error" @enderror>
                    @error('title')<p class="t-error" id="sol-titulo-error">{{ $message }}</p>@enderror

                    <label for="sol-que" class="g-label">{{ $isImprovement ? '¿Qué mejorarías?' : '¿Qué necesitas?' }}</label>
                    <textarea id="sol-que" name="need" class="t-textarea" rows="3" maxlength="{{ AppRequest::MAX_TEXT }}" required
                              @error('need') aria-invalid="true" aria-describedby="sol-que-error" @enderror>{{ old('need') }}</textarea>
                    @error('need')<p class="t-error" id="sol-que-error">{{ $message }}</p>@enderror

                    <label for="sol-para" class="g-label">¿Para qué te sirve?</label>
                    <textarea id="sol-para" name="purpose" class="t-textarea" rows="3" maxlength="{{ AppRequest::MAX_TEXT }}" required
                              @error('purpose') aria-invalid="true" aria-describedby="sol-para-error" @enderror>{{ old('purpose') }}</textarea>
                    @error('purpose')<p class="t-error" id="sol-para-error">{{ $message }}</p>@enderror

                    <span class="g-label" id="sol-cap">Captura (opcional)</span>
                    <x-tracker.image-zone about="la captura de la solicitud" labelledby="sol-cap" hint="una imagen por solicitud" :error="$errors->first('image')" />

                    @if ($isApprover)
                        <p class="t-callout t-callout--good">Eres el aprobador de esta app: tu solicitud va aprobada y pasa directo a estudio.</p>
                    @elseif ($approverRole)
                        <p class="t-callout">La revisa tu aprobador: {{ mb_strtolower($approverRole) }}. Luego la estudia el coordinador de la app. Verás su avance en «Mis solicitudes».</p>
                    @else
                        <p class="t-callout">La revisa el aprobador del área. Luego la estudia el coordinador de la app. Verás su avance en «Mis solicitudes».</p>
                    @endif

                    <button type="submit" class="g-btn g-btn--primary self-start">{{ $isImprovement ? 'Enviar mejora' : 'Enviar solicitud' }}</button>
                </form>
            </section>
        </main>
    </div>
</x-layouts.panel>
