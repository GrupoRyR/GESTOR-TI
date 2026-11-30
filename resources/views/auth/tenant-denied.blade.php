{{-- Shown (HTTP 403, no session) when the sign-in comes from a tenant that is not on the allow-list. --}}
<x-layouts.app title="Acceso no disponible" vitrina>
    <main id="contenido" class="mx-auto flex w-full max-w-[1440px] grow items-center justify-center px-4 py-12">
        <section aria-labelledby="titulo" class="g-card g-vidrio flex w-full max-w-[520px] flex-col items-center gap-4 px-10 py-10 text-center">
            <h1 id="titulo" class="text-[1.75rem] font-bold">Acceso no disponible</h1>
            <p class="text-base text-(--g-ink-soft)">Tu organización no tiene acceso a esta aplicación. Si crees que es un error, contacta a TI.</p>
            <a href="{{ route('login') }}" class="g-btn g-btn--ink w-full font-bold">Volver al inicio de sesión</a>
        </section>
    </main>
</x-layouts.app>
