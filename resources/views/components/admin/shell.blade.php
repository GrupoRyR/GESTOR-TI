@props(['title', 'current' => null, 'lead' => null])
@php
    $sections = [
        'home' => ['Resumen', route('admin.index')],
        'users' => ['Usuarios', route('admin.users.index')],
        'identities' => ['Identidades', route('admin.identities.index')],
        'companies' => ['Empresas y tenants', route('admin.companies.index')],
        'recipients' => ['Destinatarios', route('admin.recipients.index')],
        'deliveries' => ['Envíos', route('admin.deliveries.index')],
        'inbound' => ['Respuestas', route('admin.inbound.index')],
        'activity' => ['Actividad', route('admin.activity.index')],
    ];
@endphp
<x-layouts.app :title="$title" glass>
    <main id="contenido" class="mx-auto flex w-full max-w-[1100px] grow flex-col gap-4 px-4 py-6 md:px-8">
        <section class="g-banner">
            <div class="flex flex-col gap-1">
                <p class="g-label">Administración</p>
                <h1 class="text-2xl font-bold">{{ $title }}</h1>
                @if ($lead)
                    <p class="max-w-[75ch] text-sm text-(--g-ink-soft)">{{ $lead }}</p>
                @endif
            </div>
        </section>

        <nav aria-label="Administración" class="g-sheet a-nav">
            <ul role="list" class="a-nav__list">
                @foreach ($sections as $key => [$label, $url])
                    <li>
                        <a href="{{ $url }}" @if ($current === $key) aria-current="page" @endif>{{ $label }}</a>
                    </li>
                @endforeach
            </ul>
        </nav>

        @if (session('status'))
            <p role="status" class="g-banner text-sm font-semibold">{{ session('status') }}</p>
        @endif
        @if (session('admin_error'))
            <p role="alert" class="g-banner a-alert">{{ session('admin_error') }}</p>
        @endif

        <div class="g-sheet a-panel">
            {{ $slot }}
        </div>
    </main>
</x-layouts.app>
