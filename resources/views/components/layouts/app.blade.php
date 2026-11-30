{{-- `vitrina` (sign-in, access pages and errors): Ventana's still neutral scene (one photo under the app's veil, no carousel) instead of
     g-canvas, so the frosted card is glass from the first frame (glass-segurex ventana.md «Sign-in and error pages»). --}}
@props(['title' => null, 'glass' => false, 'plain' => false, 'vitrina' => false, 'neutral' => false])
@php
    // Only a signed-in account's company brands the page; guests (and users
    // without a company yet) are neutral: 'segurex' | 'derivados' | 'neutral'.
    // `plain` (the 5xx pages) never touches the session or the database: they render when those may be what failed.
    // `neutral` (the 4xx error pages) keeps the session, so the account menu works, but never takes a company brand:
    // errors belong to no company (marca-ryr catalog), so no company photo, logo or color, even for a signed-in user.
    $brand = ($plain || $neutral) ? 'neutral' : (auth()->user()?->company?->slug ?: 'neutral');
    $pageTitle = $title ? $title.' · '.config('app.name') : config('app.name');
@endphp
<!DOCTYPE html>
<html lang="es" data-brand="{{ $brand }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- Anti-flash: must run before ANY stylesheet. Accepts only light/dark. Inline, so it carries the CSP nonce. --}}
    <script @nonce>(function(){try{var t=localStorage.getItem('g-theme');if(t==='light'||t==='dark')document.documentElement.setAttribute('data-theme',t)}catch(e){}})()</script>
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#F5F5F2" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#121315" media="(prefers-color-scheme: dark)">
    <title>{{ $pageTitle }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
    <link rel="icon" href="{{ asset('images/brand/one-favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/header.js'])
</head>
<body {{ $attributes->class(['flex min-h-dvh flex-col font-sans', 'g-canvas' => $glass && ! $vitrina, 'vitrina vitrina--quieta' => $vitrina]) }}>
    <a href="#contenido" class="sr-only focus:not-sr-only focus:absolute focus:left-3 focus:top-3 focus:z-50 g-btn">Saltar al contenido</a>
    @if ($vitrina)
        {{-- The still photo and the veil: decoration only, never under text (every text sits on the frosted card). --}}
        <div class="vitrina-slides" aria-hidden="true"></div>
        <div class="vitrina-veil" aria-hidden="true"></div>
    @endif

    <header class="g-topbar">
        {{--
            Ventana top bar (glass-segurex ventana.md «Top bar»): the bar itself is transparent and NOT pinned; its content sits
            in frosted islands (.vd-isla): the logos on the left, the account and theme menus on the right.
        --}}
        <div class="mx-auto max-w-[1440px] px-4 py-2 md:px-8">
            <div class="t-topnav">
                {{--
                    Identity: the One logo on every page, plus the company logo ONLY on its own company's screens
                    (catalogo.md of the brand skill). $brand is neutral for guests, users without a company and the plain
                    5xx pages, so none of them ever shows a company logo. The app name is text beside the logos, hidden below
                    xl: it never replaces a logo. No style attributes (CSP); the logo sizes are fixed heights, width auto, with
                    the real width/height attributes so nothing shifts while they load. <source media> follows the theme
                    switch (resources/js/theme.js rewrites it). Segurex: the white logo on the #58595B plate (.vd-placa) in
                    light, straight on the glass in dark (white on the plate 7.01:1, on dark clear glass 8.66:1, ventana.md).
                    SDC's SVG is transparent: in dark it sits on the white brand plate (SDC logo on #FFFFFF is 9.8:1).
                --}}
                <a href="{{ url('/') }}" aria-label="Ir al inicio" class="vd-isla t-isla t-isla-logo min-h-touch">
                    <picture>
                        <source srcset="{{ asset('images/brand/one-cristal.png') }}" media="(prefers-color-scheme: dark)">
                        <img src="{{ asset('images/brand/one-color.png') }}" width="77" height="36" alt="One" class="h-9 w-auto">
                    </picture>
                    @if ($brand === 'segurex')
                        <span class="vd-placa">
                            <img src="{{ asset('images/brand/segurex-blanco.png') }}" width="137" height="22" alt="Segurex" class="h-[22px] w-auto">
                        </span>
                    @elseif ($brand === 'derivados')
                        <span class="t-plate">
                            <img src="{{ asset('images/brand/sdc-color.svg') }}" width="143" height="26" alt="Soluciones y Derivados" class="h-[26px] w-auto">
                        </span>
                    @endif
                    <span class="t-topnav__app hidden xl:inline">{{ config('app.name') }}</span>
                </a>
                {{--
                    Sections of the tracker, only for who can open more than one (Admin and Gerencia see Gestión IA). The
                    current section has aria-current. «Gestión IA» takes the orange pill (.vd-nav-activa) only on screens
                    without another primary action (B1, B2); elsewhere the current entry has the 2 px ink edge. «Mis
                    pendientes» (G4b) only for the one owner account (gate `own-gestion-ia-tasks`, read on every request).
                --}}
                @if (! $plain && ! $neutral && auth()->user()?->can('view-gestion-ia'))
                    @php
                        $inTasks = request()->routeIs('gestion-ia.tasks.*');
                        $inGestionIa = request()->routeIs('gestion-ia.*') && ! $inTasks;
                        $inApps = request()->routeIs('home', 'apps.*');
                        $navOrange = request()->routeIs('gestion-ia.deployments.*');
                    @endphp
                    <nav class="vd-isla t-isla t-isla-nav" aria-label="Secciones">
                        <a href="{{ route('home') }}" class="t-navlink" @if ($inApps) aria-current="page" @endif>Aplicaciones</a>
                        <a href="{{ route('gestion-ia.deployments.index') }}" @class(['t-navlink', 'vd-nav-activa' => $navOrange]) @if ($inGestionIa) aria-current="page" @endif>Gestión IA</a>
                        @can('own-gestion-ia-tasks')
                            <a href="{{ route('gestion-ia.tasks.index') }}" class="t-navlink" @if ($inTasks) aria-current="page" @endif>Mis pendientes</a>
                        @endcan
                    </nav>
                @endif
                <div class="vd-isla t-isla t-topnav__right">
                    @if (! $plain && auth()->check())
                        @php
                            $account = auth()->user();
                            $initials = collect(preg_split('/\s+/u', trim($account->name)))->filter()->take(2)
                                ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('') ?: '?';
                            $row = 'flex min-h-touch items-center gap-3 rounded-[14px] px-3 text-sm font-semibold hover:bg-(--g-hover-row)';
                        @endphp
                        <details class="relative" data-menu>
                            <summary class="g-btn list-none p-1 [&::-webkit-details-marker]:hidden">
                                <span aria-hidden="true" class="grid size-9 place-items-center rounded-full bg-(--g-accent-tint) font-bold text-(--g-accent-ink)">{{ $initials }}</span>
                                <span class="sr-only">Cuenta de {{ $account->name }}</span>
                            </summary>
                            <div class="g-pop right-0">
                                <div class="px-3 py-2">
                                    <p class="text-sm font-bold">{{ $account->name }}</p>
                                    <p class="text-xs break-all text-(--g-ink-soft)">{{ $account->email }}</p>
                                </div>
                                @can('administer')
                                    <a href="{{ route('admin.index') }}" class="{{ $row }} border-t border-(--g-line)">Administración</a>
                                @endcan
                                <form method="POST" action="{{ route('logout') }}" class="border-t border-(--g-line) pt-1" data-logout>
                                    @csrf
                                    <button type="submit" class="{{ $row }} w-full text-left">Cerrar sesión</button>
                                </form>
                            </div>
                        </details>
                    @endif
                    {{--
                        The sun/moon button, the only theme control (glass-segurex layout-snippets.md §1 B). Hidden without
                        JavaScript (the page then follows the system); resources/js/header.js shows it, shows the icon of the
                        theme a press switches to (sun in dark, moon in light) and keeps aria-pressed and aria-label current.
                    --}}
                    <button type="button" class="g-btn g-theme-btn" data-theme-toggle hidden aria-pressed="false" aria-label="Cambiar tema">
                        <span data-theme-icon="sun" hidden><svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg></span>
                        <span data-theme-icon="moon"><svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg></span>
                    </button>
                </div>
            </div>
        </div>
    </header>

    {{ $slot }}

    {{-- Same width and side padding as the top bar, so the footer lines up with the content above it. --}}
    <div class="mx-auto w-full max-w-[1440px] px-4 pb-4 md:px-8">
        <footer @class(['g-foot', 'g-vidrio' => $vitrina])>© {{ now()->year }} Segurex LATAM S.A.S. · Soluciones y Derivados de Colombia S.A.S.</footer>
    </div>
</body>
</html>
