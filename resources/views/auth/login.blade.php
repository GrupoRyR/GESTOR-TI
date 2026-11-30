{{--
    Sign-in page: Ventana's still «Vitrina» (one photo, the app's veil; the layout prints them). Signed-out pages are neutral:
    no company color and no --brand-* token, so the button is .g-btn--ink (never
    --primary). The photo only decorates (aria-hidden, never under text: the card
    is one frosted .g-vidrio with no cells inside). The logo is this project's own mark, drawn with currentColor
    so it follows the theme; company logos are not used on a neutral page.
--}}
<x-layouts.app title="Iniciar sesión" glass vitrina>
    <main id="contenido" class="mx-auto flex w-full max-w-[1440px] grow items-center justify-center px-4 py-12">
        <section aria-labelledby="titulo" class="g-card g-vidrio flex w-full max-w-[460px] flex-col items-center gap-5 px-10 pt-11 pb-9 text-center">
            <div class="flex items-center gap-3 text-(--g-ink)">
                {{-- Four app tiles, one of them checked: the portfolio tracker. --}}
                <svg data-app-logo role="img" aria-label="{{ config('app.name') }}" viewBox="0 0 48 48" width="48" height="48" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" class="size-12 shrink-0">
                    <rect x="4" y="4" width="17" height="17" rx="5" fill="currentColor"/>
                    <rect x="27" y="4" width="17" height="17" rx="5" fill="currentColor"/>
                    <rect x="4" y="27" width="17" height="17" rx="5" fill="currentColor"/>
                    <rect x="27" y="27" width="17" height="17" rx="5"/>
                    <path d="M31.5 35.5l3.5 3.5 6-7"/>
                </svg>
                <span aria-hidden="true" class="text-left text-sm leading-tight font-bold">Implementación<br>de Apps</span>
            </div>
            <h1 id="titulo" class="text-[2.125rem] font-bold">Bienvenido</h1>
            <p class="text-base text-(--g-ink-soft)">Ingresa con tu cuenta de trabajo de Segurex o de Soluciones y Derivados.</p>
            @error('login')
                <p role="alert" class="rounded-(--g-r-md) bg-(--g-crit-bg) px-4 py-3 text-sm font-semibold text-(--g-crit)">{{ $message }}</p>
            @enderror
            <a href="{{ route('auth.microsoft.redirect') }}" class="g-btn g-btn--ink min-h-13 w-full text-base font-bold">Iniciar sesión con Microsoft</a>
        </section>
    </main>
</x-layouts.app>
