{{--
    A ledger reason: its neutral Spanish label with the raw code as small secondary text. A code the app does not know
    (a new one, or an exception class name) is shown as the raw code, escaped. Needs: $reason (string|null).
--}}
@php($label = \App\Mail\Reply\ReplyReasons::label($reason))
@if ($reason === null)
    —
@elseif ($label === null)
    {{ $reason }}
@else
    {{ $label }}<small class="t-code" title="Código interno">{{ $reason }}</small>
@endif
