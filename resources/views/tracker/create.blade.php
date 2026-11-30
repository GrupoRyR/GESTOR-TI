<x-layouts.app title="Nueva aplicación" glass>
    <main id="contenido" class="mx-auto flex w-full max-w-[900px] grow flex-col gap-4 px-4 py-6 md:px-8">
        <section class="g-banner">
            <div class="flex flex-col gap-1">
                <h1 class="text-2xl font-bold">Nueva aplicación</h1>
                <p class="text-sm text-(--g-ink-soft)">Registra una aplicación en el portafolio. El código no se puede cambiar después.</p>
            </div>
        </section>
        <section class="g-sheet t-form-sheet">
            @include('tracker.form', ['editing' => false])
        </section>
    </main>
</x-layouts.app>
