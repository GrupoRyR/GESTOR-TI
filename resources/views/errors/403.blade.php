{{-- The exception message is deliberately not printed: it is framework text in English. --}}
<x-layouts.app title="Acceso denegado" vitrina neutral>
    <main id="contenido" class="mx-auto flex w-full max-w-[1440px] grow items-center justify-center px-4 py-12">
        <section aria-labelledby="titulo" class="g-card g-vidrio flex w-full max-w-[560px] flex-col gap-3 px-8 py-9 text-center">
            <h1 id="titulo" class="text-[2rem] font-bold">Acceso denegado</h1>
            <p class="text-base text-(--g-ink-soft)">Tu cuenta no tiene permiso para ver esta página. Si crees que es un error, pide a un administrador que revise tu acceso.</p>
            @auth
                <form method="POST" action="{{ route('logout') }}" data-logout class="mt-2">
                    @csrf
                    <button type="submit" class="g-btn min-h-13 w-full text-base font-bold">Cerrar sesión</button>
                </form>
            @endauth
        </section>
    </main>
</x-layouts.app>
