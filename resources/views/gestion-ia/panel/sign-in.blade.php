{{--
    The panel without a session. Microsoft's sign-in pages refuse to be framed, so inside the launcher «Iniciar sesión»
    opens the Tracker sign-in in a top-level popup (gestion-ia-panel.js); the panel then polls «estado» and reloads itself
    once the session exists. Without JavaScript the link opens the same sign-in in a new tab. In its own window (A6) the
    link signs in right there and comes back to the panel.
--}}
<x-layouts.panel :title="'Pruebas de '.$app->name" :context="$context">
    <div class="t-pn" data-gestion-ia-panel data-mode="{{ $context->mode }}" @if ($context->hostOrigin) data-host-origin="{{ $context->hostOrigin }}" @endif
         data-pending="0" data-status-url="{{ route('gestion-ia.panel.status', $app) }}">
        <x-gestion-ia.panel-head :subtitle="$app->name" />

        <main class="t-pn__body" id="contenido" tabindex="-1">
            <section class="t-pn-card" aria-labelledby="entrar-t">
                <h2 class="t-h2" id="entrar-t">Inicia sesión para ver tus pruebas</h2>
                <p class="t-sum">Entra con tu cuenta de Microsoft de la empresa. Verás las pruebas de tu rol en {{ $app->name }}.</p>
                @if ($context->isWindow())
                    <a href="{{ route('gestion-ia.panel.sign-in', ['app' => $app, 'volver' => 'panel']) }}" class="g-btn g-btn--primary self-start">Iniciar sesión</a>
                @else
                    <a href="{{ route('gestion-ia.panel.sign-in', ['app' => $app, 'volver' => 'listo']) }}" class="g-btn g-btn--primary self-start"
                       target="_blank" data-panel-sign-in>Iniciar sesión<span class="sr-only"> (se abre en una ventana aparte)</span></a>
                    <p class="t-by2" data-sign-in-wait hidden role="status">Termina de iniciar sesión en la ventana que se abrió. Este panel se actualiza solo.</p>
                @endif
            </section>
        </main>
    </div>
</x-layouts.panel>
