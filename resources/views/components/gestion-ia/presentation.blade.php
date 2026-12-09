@props(['title'])
{{--
    G6b clean view frame: a page to present the progress on a screen, read only, with the Segurex brand whatever the
    viewer's company (the board is Segurex's). Same document as layouts.app (anti-flash with the CSP nonce, the Ventana
    canvas, header.js for the sun/moon button) but its top bar carries only the logos, a «Solo lectura» island, the way
    back and the theme button: no sections, no account menu, no action. No print or PDF version.
--}}
<!DOCTYPE html>
<html lang="es" data-brand="segurex">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- Anti-flash: must run before ANY stylesheet. Accepts only light/dark. Inline, so it carries the CSP nonce. --}}
    <script @nonce>(function(){try{var t=localStorage.getItem('g-theme');if(t==='light'||t==='dark')document.documentElement.setAttribute('data-theme',t)}catch(e){}})()</script>
    <meta name="theme-color" content="#F5F5F2" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#121315" media="(prefers-color-scheme: dark)">
    <title>{{ $title }} · {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
    <link rel="icon" href="{{ asset('images/brand/one-favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/header.js'])
</head>
<body class="g-canvas flex min-h-dvh flex-col font-sans">
    <a href="#contenido" class="sr-only focus:not-sr-only focus:absolute focus:left-3 focus:top-3 focus:z-50 g-btn">Saltar al contenido</a>

    <header class="g-topbar">
        <div class="mx-auto max-w-[1440px] px-4 py-2 md:px-8">
            <div class="t-topnav">
                <span class="vd-isla t-isla t-isla-logo min-h-touch">
                    <picture>
                        <source srcset="{{ asset('images/brand/one-cristal.png') }}" media="(prefers-color-scheme: dark)">
                        <img src="{{ asset('images/brand/one-color.png') }}" width="77" height="36" alt="One" class="h-9 w-auto">
                    </picture>
                    <span class="vd-placa">
                        <img src="{{ asset('images/brand/segurex-blanco.png') }}" width="137" height="22" alt="Segurex" class="h-[22px] w-auto">
                    </span>
                    <span class="t-topnav__app hidden xl:inline">{{ config('app.name') }}</span>
                </span>
                <div class="vd-isla t-isla t-topnav__right">
                    <span class="t-pres-ro">Solo lectura</span>
                    <a href="{{ route('gestion-ia.progress.index') }}" class="g-btn t-sm"><x-gestion-ia.progress-icon name="back" />Volver<span class="sr-only"> a Progreso</span></a>
                    <button type="button" class="g-btn g-theme-btn" data-theme-toggle hidden aria-pressed="false" aria-label="Cambiar tema">
                        <span data-theme-icon="sun" hidden><svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg></span>
                        <span data-theme-icon="moon"><svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg></span>
                    </button>
                </div>
            </div>
        </div>
    </header>

    <main id="contenido" class="t-pres-main mx-auto flex w-full max-w-[1440px] grow flex-col gap-4 px-4 py-6 md:px-8">
        {{ $slot }}
    </main>

    <div class="mx-auto w-full max-w-[1440px] px-4 pb-4 md:px-8">
        <footer class="g-foot">© {{ now()->year }} Segurex LATAM S.A.S.</footer>
    </div>
</body>
</html>
