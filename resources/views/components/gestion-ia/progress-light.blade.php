@props(['light', 'business' => false])
{{--
    G6b: an office's traffic light. The three-lamp housing is decoration (aria-hidden); the state is told by the pill's
    word and icon (Avanza / Espera / Frenado, or the business words of the clean view), never by the colour alone.
--}}
@php
    $words = $business ? \App\Support\GestionIa\ProgressBoard::BUSINESS_WORDS : \App\Support\GestionIa\ProgressBoard::WORDS;
    $light = array_key_exists($light, $words) ? $light : \App\Support\GestionIa\ProgressBoard::GOOD;
@endphp
<span {{ $attributes->class('t-light') }}>
    <svg class="t-lamp" data-light="{{ $light }}" viewBox="0 0 52 20" aria-hidden="true" focusable="false">
        <rect class="t-lamp__box" x="0.5" y="0.5" width="51" height="19" rx="9.5"/>
        <circle class="t-lamp__crit" cx="10" cy="10" r="5.5"/>
        <circle class="t-lamp__warn" cx="26" cy="10" r="5.5"/>
        <circle class="t-lamp__good" cx="42" cy="10" r="5.5"/>
    </svg>
    <span class="g-pill {{ $light }}"><x-gestion-ia.progress-icon :name="$light" />{{ $words[$light] }}</span>
</span>
