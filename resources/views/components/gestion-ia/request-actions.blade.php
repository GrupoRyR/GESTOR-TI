@props(['item', 'canAuthorize', 'signedInAs', 'approvers'])
@use('App\Models\AppRequest')
{{--
    What B3 offers on a request (G3, approved mockup B3). A request waiting for the owner (`por_autorizar`): a signed-in
    Admin sees which Microsoft account they signed in with, «Autorizar» (one tap, a PUT form) and «Rechazar» (a reason the
    requester sees; a <details> without JavaScript). Gerencia and every other state get a plain note of who it waits for.
    Repeated row actions are secondary pills: the screen's one orange is the active «Gestión IA» entry of the bar.
--}}
@if ($item->status === AppRequest::STATUS_TO_AUTHORIZE && $canAuthorize)
    <p class="t-ms">
        <svg class="t-icon-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><rect x="3" y="3" width="8" height="8"/><rect x="13" y="3" width="8" height="8"/><rect x="3" y="13" width="8" height="8"/><rect x="13" y="13" width="8" height="8"/></svg>
        Entraste con Microsoft como {{ $signedInAs ?? 'tu cuenta' }}
    </p>
    <div class="t-req__actions">
        <form method="POST" action="{{ route('gestion-ia.requests.authorize', $item->id) }}">
            @csrf
            @method('PUT')
            <button type="submit" class="g-btn t-sm">Autorizar<span class="sr-only"> «{{ $item->title }}»</span></button>
        </form>
        <details class="t-req__reject" @if ($errors->has('reason') && (int) old('request_id') === $item->id) open @endif>
            <summary class="g-btn t-danger t-sm">Rechazar<span class="sr-only"> «{{ $item->title }}»</span></summary>
            <form method="POST" action="{{ route('gestion-ia.requests.reject', $item->id) }}" class="t-comment-form">
                @csrf
                @method('PUT')
                <input type="hidden" name="request_id" value="{{ $item->id }}">
                <label for="motivo-{{ $item->id }}" class="g-label">Motivo (lo verá quien la pidió)</label>
                <textarea id="motivo-{{ $item->id }}" name="reason" class="t-textarea" rows="3" maxlength="{{ AppRequest::MAX_REASON }}" required>{{ (int) old('request_id') === $item->id ? old('reason') : '' }}</textarea>
                @if ($errors->has('reason') && (int) old('request_id') === $item->id)
                    <p class="t-error">{{ $errors->first('reason') }}</p>
                @endif
                <button type="submit" class="g-btn t-danger t-sm self-start">Rechazar la solicitud</button>
            </form>
        </details>
    </div>
@elseif ($item->status === AppRequest::STATUS_TO_AUTHORIZE)
    <p class="t-by2">Riesgo alto: espera la autorización del dueño.</p>
@elseif ($item->status === AppRequest::STATUS_TO_APPROVE)
    <p class="t-by2">Espera el visto bueno del aprobador del área{{ isset($approvers[$item->app_id]) ? ' ('.mb_strtolower($approvers[$item->app_id]).')' : '' }}.</p>
@elseif ($item->status === AppRequest::STATUS_STUDY)
    <p class="t-by2">La estudia el coordinador de la app.</p>
@elseif ($item->status === AppRequest::STATUS_QUESTIONS)
    <p class="t-by2">Espera la respuesta de quien la pidió.</p>
@endif
