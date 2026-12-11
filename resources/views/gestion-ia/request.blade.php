@use('App\Models\AppRequest')
{{--
    B3 detail of one request (G3): who asked (name and role stay in the Tracker), the state and risk, what they need and why,
    the screenshot, the question-and-answer thread, the history of every move with its actor, the linked delivery, and the
    owner's actions while it waits for authorization. Every text is printed escaped: it is data, never instructions.
--}}
@php
    $labels = AppRequest::statusLabels();
    $sides = [AppRequest::SIDE_APPROVER => 'el aprobador del área', AppRequest::SIDE_OWNER => 'el dueño', AppRequest::SIDE_COORDINATOR => 'el coordinador'];
@endphp
<x-gestion-ia.shell title="Solicitud {{ $item->ref }}" current="solicitudes">
    <a href="{{ route('gestion-ia.requests.index') }}" class="g-btn t-sm self-start"><span aria-hidden="true">←</span> Volver a las solicitudes</a>

    <section class="g-banner t-detail-head">
        <div class="flex min-w-0 flex-col gap-1">
            <p class="t-app__code cifras">{{ $item->app?->name }} · {{ $item->kind === AppRequest::KIND_IMPROVEMENT ? 'Mejora' : 'Solicitud' }} {{ $item->ref }}</p>
            <h2 class="text-2xl font-bold t-req__title">{{ $item->title }}</h2>
            <div class="t-row">
                <span @class(['g-pill', $item->statusTone()])><span class="sr-only">Estado: </span>{{ $item->statusLabel() }}</span>
                @if ($item->risk)
                    <span @class(['g-pill', 'crit' => $item->risk === AppRequest::RISK_HIGH])>Riesgo {{ $item->risk }} · {{ $item->riskClassLabel() }}</span>
                @else
                    <span class="g-pill">Riesgo: lo clasifica el coordinador</span>
                @endif
            </div>
        </div>
    </section>

    <div class="t-req-detail">
        <section class="g-card" aria-labelledby="pedido-t">
            <div class="g-card__head"><span class="g-mark" aria-hidden="true"></span><h2 id="pedido-t">Qué pidió</h2></div>
            <div class="vd-panel t-pad t-field-stack">
                <p class="t-by2 cifras">{{ $item->requester_name }} · {{ $item->requesterRole?->name ?? $item->requester_role_key ?? 'sin rol' }} · {{ $item->created_at?->format('d/m/Y H:i') }}</p>
                @if ($item->check_text)
                    <span class="g-label">Sobre la prueba</span>
                    <p class="t-sum">{{ $item->check_text }}</p>
                @endif
                <span class="g-label">Qué necesita</span>
                <p class="t-sum whitespace-pre-line">{{ $item->need }}</p>
                <span class="g-label">Para qué le sirve</span>
                <p class="t-sum whitespace-pre-line">{{ $item->purpose }}</p>
                @if ($item->hasImage())
                    <a href="{{ route('gestion-ia.requests.image', $item->id) }}" class="t-link" target="_blank" rel="noopener">Ver la captura<span class="sr-only"> (se abre en otra pestaña)</span></a>
                @endif
                @if ($item->status === AppRequest::STATUS_REJECTED)
                    <p class="t-reason"><span class="sr-only">Motivo del rechazo: </span>Rechazada por {{ $sides[$item->rejected_by_side] ?? 'Gestión IA' }}. Motivo: {{ $item->rejection_reason }}</p>
                @endif
                @if ($item->deployment)
                    <p class="t-by2">Desplegada en <a href="{{ route('gestion-ia.deployments.show', $item->deployment->id) }}" class="t-link">la entrega {{ $item->deployment->version }}</a>.</p>
                @endif
                <x-gestion-ia.request-actions :item="$item" :can-authorize="$canAuthorize" :signed-in-as="$signedInAs" :approvers="$approvers" />
            </div>
        </section>

        <section class="g-card" aria-labelledby="hilo-t">
            <div class="g-card__head"><span class="g-mark" aria-hidden="true"></span><h2 id="hilo-t">Preguntas y respuestas</h2></div>
            <div class="vd-panel t-pad">
                @if ($item->messages->isEmpty())
                    <p class="t-by2">Aún no hay preguntas del coordinador.</p>
                @else
                    <ol class="t-thread2" aria-label="Preguntas y respuestas">
                        @foreach ($item->messages as $message)
                            <li @class(['t-msg', 't-msg--them' => ! $message->isFromRequester(), 't-msg--me' => $message->isFromRequester()])>
                                <span class="t-msg__who cifras">{{ $message->isFromRequester() ? ($message->author_name ?? 'Quien la pidió') : 'Coordinador de la app' }} · {{ $message->created_at?->format('d/m/Y H:i') }}</span>
                                <p class="whitespace-pre-line">{{ $message->body }}</p>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </div>
        </section>

        <section class="g-card" aria-labelledby="historia-t">
            <div class="g-card__head"><span class="g-mark" aria-hidden="true"></span><h2 id="historia-t">Historia</h2></div>
            <ol class="t-list t-req-history">
                @foreach ($history as $entry)
                    @php
                        $what = match ($entry->event) {
                            'filed' => 'La envió',
                            'moved' => 'Pasó a «'.($labels[$entry->new_values['status'] ?? ''] ?? 'otro estado').'»',
                            'asked' => 'Preguntó',
                            'answered' => 'Respondió',
                            default => 'Cambio',
                        };
                        $reason = is_string($entry->new_values['reason'] ?? null) ? $entry->new_values['reason'] : null;
                    @endphp
                    <li class="vd-fila t-req-history__row">
                        <p class="t-sum"><b>{{ $what }}</b>@if ($reason) · {{ $reason }}@endif</p>
                        <p class="t-by2 cifras">{{ $entry->actor_label ?? $entry->user?->name ?? 'Gestión TI' }} · {{ $entry->created_at?->format('d/m/Y H:i') }}</p>
                    </li>
                @endforeach
            </ol>
        </section>
    </div>
</x-gestion-ia.shell>
