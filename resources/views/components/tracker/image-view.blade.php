@props(['app', 'correction', 'about'])
{{--
    The picture of a correction, COLLAPSED by default: a native disclosure whose summary is a compact text button
    ("Ver imagen" / "Ocultar imagen"). The <img> is lazy, so a closed one is never downloaded. Everyone who can open the
    app sees it (the route needs only the `view` ability); this component carries no control.
    The thumbnail is a plain link to the authenticated route, opened in a new tab: that is the whole behavior without
    JavaScript. The script of T29 finds it by `data-lightbox` and opens the in-page viewer (the one <dialog> of the
    page) instead. Neither the file name nor its private path is ever printed: only the route.
--}}
@php($url = route('apps.corrections.image.show', [$app, $correction->id]))
<details class="t-img-view">
    <summary class="t-link t-img-view__sum list-none [&::-webkit-details-marker]:hidden"><svg class="t-img-view__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="1.6"/><path d="M4 18l5-5 4 4 3-3 4 4"/></svg><span class="t-img-view__show">Ver imagen</span><span class="t-img-view__hide">Ocultar imagen</span><span class="sr-only"> de: {{ $about }}</span></summary>
    <figure class="t-thumb"><a class="t-thumb__link" href="{{ $url }}" target="_blank" rel="noopener" data-lightbox title="Ver la imagen a pantalla completa" aria-label="Ver la imagen a pantalla completa: {{ $about }}"><img class="t-thumb__img" loading="lazy" src="{{ $url }}" alt="Imagen adjunta a: {{ $about }}"></a></figure>
</details>
