<x-layouts.app :title="'Editar '.$app->code" glass>
    <main id="contenido" class="mx-auto flex w-full max-w-[900px] grow flex-col gap-4 px-4 py-6 md:px-8">
        <section class="g-banner">
            <div class="flex min-w-0 flex-col gap-1">
                <p class="t-app__code">{{ $app->code }}</p>
                <h1 class="text-2xl font-bold">Editar aplicación</h1>
            </div>
        </section>
        <section class="g-sheet t-form-sheet">
            @include('tracker.form', ['editing' => true])
        </section>
    </main>
</x-layouts.app>
