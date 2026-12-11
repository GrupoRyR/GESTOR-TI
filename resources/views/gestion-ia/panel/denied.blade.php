{{-- The panel for a signed-in person who is in no project role of this app (and is not an admin): 403, nothing listed. --}}
<x-layouts.panel :title="'Pruebas de '.$app->name" :context="$context">
    <div class="t-pn" data-gestion-ia-panel data-mode="{{ $context->mode }}" @if ($context->hostOrigin) data-host-origin="{{ $context->hostOrigin }}" @endif data-pending="0">
        <x-gestion-ia.panel-head :subtitle="$app->name" />

        <main class="t-pn__body" id="contenido" tabindex="-1">
            <section class="t-pn-card" aria-labelledby="sin-rol-t">
                <h2 class="t-h2" id="sin-rol-t">No tienes pruebas en esta app</h2>
                <p class="t-sum">Tu cuenta no está en ningún rol de {{ $app->name }}. Si debes verificar sus cambios, pide a un administrador de Gestión TI que te agregue.</p>
            </section>
        </main>
    </div>
</x-layouts.panel>
