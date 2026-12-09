@props(['title', 'current' => 'entregas'])
{{--
    The frame of every Gestión IA screen (approved mockup v2, B1-B4): the module head with its parts as tabs, the status
    line of the last action, then the screen. «Solicitudes» (B3, G3) and «Progreso» (G6b) for Admin and Gerencia; «Roles del proyecto» for Admin only;
    «Mis pendientes» (G4b) for the one owner account only.
    The current tab has a 2 px ink edge (aria-current), never orange: the bar's «Gestión IA» entry or the screen's primary
    action is the one orange.
--}}
@php
    $tabs = [
        'entregas' => ['Entregas', route('gestion-ia.deployments.index'), true],
        'solicitudes' => ['Solicitudes', route('gestion-ia.requests.index'), true],
        // G6b: the progress board, same gate as the module (Admin and Gerencia).
        'progreso' => ['Progreso', route('gestion-ia.progress.index'), true],
        'roles' => ['Roles del proyecto', route('gestion-ia.roles.index'), auth()->user()?->can('manage-gestion-ia') ?? false],
        // G4b: only the one owner account (gate read on every request); for everyone else the screen does not exist.
        'pendientes' => ['Mis pendientes', route('gestion-ia.tasks.index'), auth()->user()?->can('own-gestion-ia-tasks') ?? false],
    ];
    $notes = [
        'solicitudes' => 'Solicitudes y mejoras que piden las personas desde cada aplicación.',
        'pendientes' => 'Lo que te toca hacer a mano en cada proyecto, según el centro de oficinas.',
        'progreso' => 'El avance de cada proyecto, qué lo frena y lo que falta, según el centro de oficinas.',
    ];
@endphp
<x-layouts.app :title="$title.' · Gestión IA'" glass>
    <main id="contenido" {{ $attributes->class("t-ia-main mx-auto flex w-full max-w-[1440px] grow flex-col gap-4 px-4 py-6 md:px-8") }}>
        <section class="g-banner t-ia-head">
            <div class="t-ia-head__title">
                <h1>Gestión IA</h1>
                <p class="t-note">{{ $notes[$current] ?? 'Entregas por verificar de todas las aplicaciones.' }}</p>
            </div>
            <nav class="t-tabs" aria-label="Partes de Gestión IA">
                @foreach ($tabs as $key => [$label, $url, $visible])
                    @if ($visible)
                        <a href="{{ $url }}" class="g-btn t-sm" @if ($current === $key) aria-current="page" @endif>{{ $label }}</a>
                    @endif
                @endforeach
            </nav>
        </section>

        @if (session('status'))
            <p role="status" class="t-flash">{{ session('status') }}</p>
        @endif

        {{ $slot }}
    </main>
</x-layouts.app>
