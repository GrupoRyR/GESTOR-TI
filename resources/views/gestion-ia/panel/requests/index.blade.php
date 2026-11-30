@use('App\Models\AppRequest')
{{--
    A5 «Mis solicitudes»: the person's own requests of this app with their state, newest first, each a link to its detail
    (no JavaScript needed). The detail has the state, the risk once the coordinator classified it, the steps of the flow,
    the rejection reason, the question-and-answer thread and, while it has questions, the answer form. Every text is
    printed escaped: it is data.
--}}
@php
    $steps = [
        AppRequest::STATUS_NEW, AppRequest::STATUS_TO_APPROVE, AppRequest::STATUS_STUDY, AppRequest::STATUS_QUESTIONS,
        AppRequest::STATUS_TO_AUTHORIZE, AppRequest::STATUS_DEVELOPMENT, AppRequest::STATUS_DEPLOYED, AppRequest::STATUS_VERIFIED,
    ];
    $labels = AppRequest::statusLabels();
    $parameters = ['app' => $app] + $context->parameters();
@endphp
<x-layouts.panel title="Mis solicitudes" :context="$context" :brand="$brand">
    <div class="t-pn" data-gestion-ia-panel data-mode="{{ $context->mode }}" @if ($context->hostOrigin) data-host-origin="{{ $context->hostOrigin }}" @endif data-pending="{{ $tabs['checks'] }}">
        <x-gestion-ia.panel-head :subtitle="$subtitle">
            <x-gestion-ia.panel-bar :app="$app" :context="$context" :tabs="$tabs" :current="$current" />
        </x-gestion-ia.panel-head>

        <main class="t-pn__body" id="contenido" tabindex="-1">
            @if (session('panel_status'))
                <p class="t-flash" role="status">{{ session('panel_status') }}</p>
            @endif

            @if ($requests->isEmpty())
                <section class="t-pn-card" aria-labelledby="sin-solicitudes">
                    <h2 class="t-h2" id="sin-solicitudes">Aún no has enviado solicitudes</h2>
                    <p class="t-sum">Con «Nueva solicitud para esta app» pides algo nuevo para {{ $app->name }}. Desde cada prueba puedes proponer una mejora.</p>
                </section>
            @else
                <ul class="t-rows-pn" aria-label="Mis solicitudes">
                    @foreach ($requests as $item)
                        <li>
                            <a href="{{ route('gestion-ia.panel.requests.show', $parameters + ['ref' => $item->ref]) }}#detalle" class="t-myreq"
                               @if ($selected?->is($item)) aria-current="true" @endif>
                                <b>{{ $item->title }}</b>
                                <span class="t-row">
                                    <span @class(['g-pill', $item->statusTone()])><span class="sr-only">Estado: </span>{{ $item->statusLabel() }}</span>
                                    @if ($item->status === AppRequest::STATUS_REJECTED && filled($item->rejection_reason))
                                        <span class="t-by2">Motivo: {{ \Illuminate\Support\Str::limit($item->rejection_reason, 90) }}</span>
                                    @else
                                        <span class="t-by2 cifras">Enviada el {{ $item->created_at?->format('d/m/Y') }}</span>
                                    @endif
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($selected)
                @php
                    $flow = array_values(array_filter($steps, fn ($step) => $step !== AppRequest::STATUS_TO_AUTHORIZE || $selected->risk === AppRequest::RISK_HIGH));
                    $at = array_search($selected->status, $flow, true);
                @endphp
                <section class="t-pent" id="detalle" aria-labelledby="detalle-t">
                    <div class="t-pent__body">
                        <h2 class="t-h2" id="detalle-t">{{ $selected->title }}</h2>
                        <div class="t-row">
                            <span @class(['g-pill', $selected->statusTone()])><span class="sr-only">Estado: </span>{{ $selected->statusLabel() }}</span>
                            @if ($selected->risk)
                                <span @class(['g-pill', 'crit' => $selected->risk === AppRequest::RISK_HIGH])>Riesgo {{ $selected->risk }} · {{ $selected->riskClassLabel() }}</span>
                            @endif
                            <span class="t-by2 cifras">{{ $selected->kind === AppRequest::KIND_IMPROVEMENT ? 'Mejora' : 'Solicitud' }} {{ $selected->ref }}</span>
                        </div>

                        @if ($selected->status === AppRequest::STATUS_REJECTED)
                            <p class="t-reason"><span class="sr-only">Motivo del rechazo: </span>Motivo: {{ $selected->rejection_reason }}</p>
                        @elseif ($at !== false)
                            <ol class="t-steps" aria-label="Avance de la solicitud">
                                @foreach ($flow as $index => $step)
                                    <li @class(['is-done' => $index < $at, 'is-now' => $index === $at]) @if ($index === $at) aria-current="step" @endif>{{ $labels[$step] }}</li>
                                @endforeach
                            </ol>
                        @endif

                        @if ($selected->risk === AppRequest::RISK_LOW)
                            <p class="t-by2">Riesgo bajo: no necesita la autorización del dueño. Lo clasificó el coordinador.</p>
                        @elseif ($selected->risk === AppRequest::RISK_HIGH)
                            <p class="t-by2">Riesgo alto: necesita la autorización del dueño. Lo clasificó el coordinador.</p>
                        @endif

                        @if ($selected->check_text)
                            <div class="t-field-stack"><span class="g-label">Sobre la prueba</span><p class="t-quote">{{ $selected->check_text }}</p></div>
                        @endif
                        <div class="t-field-stack">
                            <span class="g-label">{{ $selected->kind === AppRequest::KIND_IMPROVEMENT ? 'Qué mejorarías' : 'Qué necesitas' }}</span>
                            <p class="t-sum whitespace-pre-line">{{ $selected->need }}</p>
                            <span class="g-label">Para qué te sirve</span>
                            <p class="t-sum whitespace-pre-line">{{ $selected->purpose }}</p>
                            @if ($selected->hasImage())
                                <a href="{{ route('gestion-ia.panel.requests.image', ['app' => $app, 'ref' => $selected->ref]) }}" class="t-link" target="_blank" rel="noopener">Ver tu captura<span class="sr-only"> (se abre en otra pestaña)</span></a>
                            @endif
                        </div>

                        @if ($selected->messages->isNotEmpty())
                            <ol class="t-thread2" aria-label="Preguntas y respuestas">
                                @foreach ($selected->messages as $message)
                                    <li @class(['t-msg', 't-msg--me' => $message->isFromRequester(), 't-msg--them' => ! $message->isFromRequester()])>
                                        <span class="t-msg__who cifras">{{ $message->isFromRequester() ? 'Tú' : 'Coordinador de la app' }} · {{ $message->created_at?->format('d/m/Y H:i') }}</span>
                                        <p class="whitespace-pre-line">{{ $message->body }}</p>
                                    </li>
                                @endforeach
                            </ol>
                        @endif

                        @if ($selected->status === AppRequest::STATUS_QUESTIONS)
                            <form method="POST" action="{{ route('gestion-ia.panel.requests.answer', ['app' => $app, 'ref' => $selected->ref]) }}" class="t-comment-form" id="respuesta">
                                @csrf
                                <x-gestion-ia.panel-context :context="$context" />
                                <label for="resp" class="g-label">Tu respuesta</label>
                                <textarea id="resp" name="body" class="t-textarea" rows="3" maxlength="{{ AppRequest::MAX_TEXT }}" required
                                          @error('body') aria-invalid="true" aria-describedby="resp-error" @enderror>{{ old('body') }}</textarea>
                                @error('body')<p class="t-error" id="resp-error">{{ $message }}</p>@enderror
                                <p class="t-note">Al responder, la solicitud vuelve a «En estudio».</p>
                                <button type="submit" class="g-btn g-btn--primary self-start">Enviar respuesta</button>
                            </form>
                        @endif
                    </div>
                </section>
            @endif
        </main>
    </div>
</x-layouts.panel>
