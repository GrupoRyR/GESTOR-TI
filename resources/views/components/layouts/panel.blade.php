@props(['title', 'context', 'brand' => 'neutral'])
{{--
    The page of the verification panel (G2, approved mockup A1, A2, A6). Two ways it is shown:
    - framed (`modo=marco`, the default): inside the launcher's iframe over the host app. `html[data-embed]` makes the
      document transparent (glass-segurex assistant-panel.md: an iframe cannot blur its host; the launcher's container
      paints the clear glass) and every backing in here solid (gestion-ia-panel.css, ratios there). `color-scheme: light dark`
      is the same value the launcher gives the iframe, or the browser would paint an opaque canvas behind the page.
    - its own window (`modo=ventana`, A6, another site): the Tracker's still canvas (photo and veil) behind the same panel.
    The anti-flash theme snippet is the layout's (only light/dark, nonce). resources/js/gestion-ia-panel.js (loaded by
    header.js where `[data-gestion-ia-panel]` exists) adds the close button, Esc, the badge message and the sign-in popup.
--}}
<!DOCTYPE html>
<html lang="es" data-brand="{{ in_array($brand, ['segurex', 'derivados'], true) ? $brand : 'neutral' }}" @unless ($context->isWindow()) data-embed @endunless>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="light dark">
    <script @nonce>(function(){try{var t=localStorage.getItem('g-theme');if(t==='light'||t==='dark')document.documentElement.setAttribute('data-theme',t)}catch(e){}})()</script>
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} · {{ config('app.name') }}</title>
    <link rel="icon" href="{{ asset('images/brand/one-favicon.svg') }}" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/header.js'])
</head>
<body @class(['font-sans', 'g-canvas t-pn-window' => $context->isWindow()])>
    {{ $slot }}
</body>
</html>
