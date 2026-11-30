@props(['subtitle'])
{{--
    The head of the panel (mockup A1): the One logo, «Pruebas y solicitudes» and who is looking (or the app), and the close
    button. The button does nothing without JavaScript (the host owns the launcher), so it starts hidden and
    gestion-ia-panel.js shows it: inside the launcher it asks the host to close the panel, in its own window it closes it.
    The slot (G3) holds the tab bar of a signed-in page (x-gestion-ia.panel-bar), under the head on the same backing.
--}}
<div class="t-pn__top">
    <header class="t-pn__head">
        <picture>
            <source srcset="{{ asset('images/brand/one-cristal.png') }}" media="(prefers-color-scheme: dark)">
            <img src="{{ asset('images/brand/one-color.png') }}" width="77" height="36" alt="One" class="t-pn__logo">
        </picture>
        <div class="t-pn__title">
            <h1><b>Pruebas y solicitudes</b></h1>
            <span>{{ $subtitle }}</span>
        </div>
        <button type="button" class="t-pn__x" data-panel-close hidden aria-label="Cerrar el panel">
            <svg class="t-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6 6 18"/></svg>
        </button>
    </header>
    {{ $slot }}
</div>
