{{-- Shown (HTTP 403, no session) when a Microsoft identity is not linked to a user yet. --}}
<x-layouts.app title="Acceso pendiente" vitrina>
    <main id="contenido" class="mx-auto flex w-full max-w-[1440px] grow items-center justify-center px-4 py-12">
        <section aria-labelledby="titulo" class="g-card g-vidrio flex w-full max-w-[520px] flex-col items-center gap-4 px-10 py-10 text-center">
            <h1 id="titulo" class="text-[1.75rem] font-bold">Tu acceso está pendiente de aprobación</h1>
            <p class="text-base text-(--g-ink-soft)">Iniciaste sesión con <strong>{{ $email }}</strong>, pero esa cuenta todavía no está vinculada a un usuario de la aplicación.</p>
            <p class="text-base text-(--g-ink-soft)">Un administrador revisará tu solicitud. Cuando la apruebe podrás ingresar.</p>
            <a href="{{ route('login') }}" class="g-btn g-btn--ink w-full font-bold">Volver al inicio de sesión</a>
        </section>
    </main>
</x-layouts.app>
