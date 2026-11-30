@php($context = \App\Support\GestionIa\PanelContext::fromRequest(request()))
{{--
    The end of the popup sign-in. It never talks to the page that opened it: the Tracker's Cross-Origin-Opener-Policy
    (same-origin) severs the popup from its opener (the host app), and the framed panel learns about the session by polling
    instead. gestion-ia-panel.js closes this window when it can; the text says what to do when it cannot.
--}}
<x-layouts.panel title="Sesión iniciada" :context="$context">
    <div class="t-pn" data-gestion-ia-done @if ($signedIn) data-signed-in @endif>
        <main class="t-pn__body" id="contenido">
            <section class="t-pn-card" aria-labelledby="listo-t">
                @if ($signedIn)
                    <h1 class="t-h2" id="listo-t">Listo, ya iniciaste sesión</h1>
                    <p class="t-sum">Vuelve a {{ $app->name }}: el panel de pruebas ya se actualizó. Puedes cerrar esta ventana.</p>
                @else
                    <h1 class="t-h2" id="listo-t">No se inició la sesión</h1>
                    <p class="t-sum">Cierra esta ventana y vuelve a intentarlo desde el panel de {{ $app->name }}.</p>
                @endif
            </section>
        </main>
    </div>
</x-layouts.panel>
