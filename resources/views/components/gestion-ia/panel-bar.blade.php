@props(['app', 'context', 'tabs', 'current'])
{{--
    The tab bar of the panel (G3, approved mockup A1-A5): «Pruebas (N)», «Mis solicitudes» and, for the app's area approver,
    «Por aprobar (N)», then «+ Nueva solicitud para esta app». Plain links (core behaviour without JavaScript), each keeping
    the panel's context (`modo`, `origen`). The current tab has the 2 px ink edge (aria-current), never orange: the
    screen's one orange is its primary action.
--}}
@php
    $parameters = ['app' => $app] + $context->parameters();
    $links = [
        'pruebas' => ['Pruebas', route('gestion-ia.panel.show', $parameters), $tabs['checks']],
        'mias' => ['Mis solicitudes', route('gestion-ia.panel.requests.index', $parameters), $tabs['questions']],
    ];
    if ($tabs['approver']) {
        $links['aprobar'] = ['Por aprobar', route('gestion-ia.panel.approvals.index', $parameters), $tabs['approvals']];
    }
@endphp
<div class="t-pn__bar">
    <nav class="t-pn__tabs" aria-label="Secciones del panel">
        @foreach ($links as $key => [$label, $url, $count])
            <a href="{{ $url }}" class="g-btn" @if ($current === $key) aria-current="page" @endif>{{ $label }}@if ($count > 0)&nbsp;<span class="cifras">({{ $count }})</span>@endif @if ($key === 'mias' && $count > 0)<span class="sr-only">: {{ $count }} con preguntas para ti</span>@endif</a>
        @endforeach
    </nav>
    <a href="{{ route('gestion-ia.panel.requests.create', $parameters) }}" class="g-btn t-sm" @if ($current === 'nueva') aria-current="page" @endif><span aria-hidden="true">+&nbsp;</span>Nueva solicitud para esta app</a>
</div>
