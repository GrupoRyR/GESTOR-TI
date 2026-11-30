{{-- The exception message is deliberately not printed: it is framework text in English. --}}
<x-layouts.app title="Página no encontrada" vitrina neutral>
    <main id="contenido" class="mx-auto flex w-full max-w-[1440px] grow items-center justify-center px-4 py-12">
        <section aria-labelledby="titulo" class="g-card g-vidrio flex w-full max-w-[560px] flex-col gap-3 px-8 py-9 text-center">
            <h1 id="titulo" class="text-[2rem] font-bold">Página no encontrada</h1>
            <p class="text-base text-(--g-ink-soft)">La página o la aplicación que buscas no existe o ya no está disponible.</p>
            @auth
                <a href="{{ url('/') }}" class="g-btn g-btn--ink mt-2 min-h-13 text-base font-bold">Volver al portafolio</a>
            @endauth
        </section>
    </main>
</x-layouts.app>
