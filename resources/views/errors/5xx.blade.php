{{-- The exception message is deliberately not printed: it is framework text in English. --}}
<x-layouts.app title="Error del servidor" vitrina plain>
    <main id="contenido" class="mx-auto flex w-full max-w-[1440px] grow items-center justify-center px-4 py-12">
        <section aria-labelledby="titulo" class="g-card g-vidrio flex w-full max-w-[560px] flex-col gap-3 px-8 py-9 text-center">
            <h1 id="titulo" class="text-[2rem] font-bold">Error del servidor</h1>
            <p class="text-base text-(--g-ink-soft)">Algo salió mal de nuestro lado. Inténtalo de nuevo en unos minutos; si el problema continúa, avisa a un administrador.</p>
        </section>
    </main>
</x-layouts.app>
