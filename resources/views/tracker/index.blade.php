@use('App\Enums\AppStatus')
@use('App\Enums\CompanyScope')
@use('App\Support\TrackerFilters')
@php
    $isBoard = $filters->view === TrackerFilters::VIEW_BOARD;
    // Four tiles that filter: each one switches its filter on (or off, when it is already the current one).
    $kpis = [
        ['key' => 'pending', 'label' => 'Pendientes', 'value' => $stats->pending, 'filter' => 'status', 'to' => AppStatus::Pendiente->value, 'current' => $filters->status === AppStatus::Pendiente],
        ['key' => 'development', 'label' => 'En desarrollo', 'value' => $stats->development, 'filter' => 'status', 'to' => AppStatus::EnDesarrollo->value, 'current' => $filters->status === AppStatus::EnDesarrollo],
        ['key' => 'production', 'label' => 'En producción', 'value' => $stats->production, 'filter' => 'status', 'to' => AppStatus::Produccion->value, 'current' => $filters->status === AppStatus::Produccion],
        ['key' => 'unprioritized', 'label' => 'Sin priorizar', 'value' => $stats->unprioritized, 'filter' => 'priority', 'to' => TrackerFilters::PRIORITY_UNRANKED, 'current' => $filters->priority === TrackerFilters::PRIORITY_UNRANKED],
    ];
    $folded = $filters->foldedCount();
    // Shown by board.js, so it appears only where dragging works and only for who may move cards.
    $dragHint = $isBoard && $apps->isNotEmpty() && $apps->contains(fn ($app) => auth()->user()?->can('update', $app));
    $clearQuery = $filters->toQuery(['q', 'company', 'priority', 'status']);
    $entryQuery = $filters->toQuery();
@endphp
<x-layouts.app title="Aplicaciones" glass>
    <main id="contenido" class="mx-auto flex w-full max-w-[1440px] grow flex-col gap-4 px-4 py-6 md:px-8">
        <section class="g-banner t-detail-head">
            <div class="flex flex-col gap-1">
                <h1 class="text-2xl font-bold">Portafolio de aplicaciones</h1>
                <p class="text-sm text-(--g-ink-soft)">Seguimiento del avance de las aplicaciones de Segurex y Soluciones y Derivados.</p>
            </div>
            @can('create', \App\Models\TrackedApp::class)
                <a href="{{ route('apps.create') }}" class="g-btn g-btn--primary">Nueva aplicación</a>
            @endcan
        </section>

        {{-- Result of moving a card to another status: a message, or the reason it was refused. --}}
        @if (session('status'))
            <p role="status" class="g-banner text-sm font-semibold">{{ session('status') }}</p>
        @endif
        @error('to')
            <p role="alert" class="g-banner text-sm font-semibold text-(--g-crit)">{{ $message }}</p>
        @enderror

        <section aria-labelledby="kpis-titulo">
            <h2 id="kpis-titulo" class="sr-only">Indicadores del portafolio completo. Cada uno filtra la lista.</h2>
            <div class="t-kpis">
                @foreach ($kpis as $kpi)
                    <a href="{{ route('home', $filters->toggledQuery($kpi['filter'], $kpi['to'])) }}" class="g-tile t-kpi" data-kpi="{{ $kpi['key'] }}"@if ($kpi['current']) aria-current="true"@endif>
                        <span class="g-label">{{ $kpi['label'] }}</span>
                        <span class="t-kpi__value">{{ $kpi['value'] }}</span>
                        <span class="sr-only">{{ $kpi['current'] ? 'Pulsa para quitar el filtro aplicado.' : 'Pulsa para filtrar la lista.' }}</span>
                    </a>
                @endforeach
            </div>
        </section>

        <section aria-labelledby="filtros-titulo" class="g-sheet t-controls">
            <h2 id="filtros-titulo" class="sr-only">Buscar y filtrar</h2>

            <form method="GET" action="{{ route('home') }}" role="search" aria-label="Buscar y filtrar aplicaciones" class="t-search">
                <div class="t-field t-search__q">
                    <label for="buscar" class="sr-only">Buscar</label>
                    <input id="buscar" name="q" type="search" value="{{ $filters->search }}" maxlength="100" autocomplete="off" placeholder="Buscar aplicaciones" class="g-input">
                </div>
                <button type="submit" class="g-btn g-btn--primary">Buscar</button>

                @if ($isBoard)
                    <input type="hidden" name="view" value="board">
                @endif

                {{-- Closed by default: what is applied stays visible as chips below, so nothing is hidden. --}}
                <details class="t-filters-fold">
                    <summary class="g-btn">Filtros @if ($folded > 0)<span class="t-badge">{{ $folded }}<span class="sr-only"> {{ $folded === 1 ? 'aplicado' : 'aplicados' }}</span></span>@endif</summary>

                    <div class="t-filters">
                        <div class="t-field">
                            <label for="filtro-empresa" class="g-label">Empresa</label>
                            <select id="filtro-empresa" name="company" class="g-select">
                                <option value="" @selected($filters->company === null)>Todas las empresas</option>
                                @foreach (CompanyScope::cases() as $scope)
                                    <option value="{{ $scope->value }}" @selected($filters->company === $scope)>{{ $scope->label() }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="t-field">
                            <label for="filtro-prioridad" class="g-label">Prioridad</label>
                            <select id="filtro-prioridad" name="priority" class="g-select">
                                @foreach (TrackerFilters::priorityOptions() as $value => $label)
                                    <option value="{{ $value }}" @selected($filters->priority === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="t-field">
                            <label for="filtro-estado" class="g-label">Estado</label>
                            <select id="filtro-estado" name="status" class="g-select">
                                <option value="" @selected($filters->status === null)>Todos los estados</option>
                                @foreach (AppStatus::cases() as $status)
                                    <option value="{{ $status->value }}" @selected($filters->status === $status)>{{ $status->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="t-actions">
                        <button type="submit" class="g-btn g-btn--primary">Aplicar</button>
                        @if ($filters->isActive())
                            <a href="{{ route('home', $clearQuery) }}" class="g-btn">Limpiar filtros</a>
                        @endif
                    </div>
                </details>
            </form>

            <div class="t-bar">
                @if ($filters->isActive())
                    <ul role="list" aria-label="Filtros activos" class="t-chips">
                        @foreach ($filters->chips() as $chip)
                            <li class="g-chip">
                                <span class="t-chip-label">{{ $chip['label'] }}</span>
                                <a href="{{ route('home', $chip['query']) }}" class="t-chip-x">
                                    <span aria-hidden="true">×</span>
                                    <span class="sr-only">Quitar filtro {{ $chip['label'] }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <nav aria-label="Vista del portafolio" class="t-bar__view">
                    <div class="g-seg t-seg">
                        <a href="{{ route('home', $filters->toQuery(view: TrackerFilters::VIEW_LIST)) }}" @if (! $isBoard) aria-current="page" @endif>Lista</a>
                        <a href="{{ route('home', $filters->toQuery(view: TrackerFilters::VIEW_BOARD)) }}" @if ($isBoard) aria-current="page" @endif>Tablero</a>
                    </div>
                </nav>
            </div>

            @if ($stats->total > 0)
                <p class="t-count">Mostrando {{ $apps->count() }} de {{ $stats->total }} {{ $stats->total === 1 ? 'aplicación' : 'aplicaciones' }} · Avance promedio {{ $stats->averageProgress }}%</p>
            @endif
            @if ($dragHint)
                <p class="t-count" data-drag-hint hidden>Arrastra una tarjeta a otra columna para cambiar su estado.</p>
            @endif
        </section>

        @if ($stats->total === 0)
            <section class="g-card t-empty" aria-labelledby="vacio-titulo">
                <div class="g-card__body">
                    <h2 id="vacio-titulo" class="text-lg font-bold">Aún no hay aplicaciones registradas</h2>
                    <p class="text-(--g-ink-soft)">Cuando se registre la primera aplicación del portafolio aparecerá aquí.</p>
                    {{-- The next step, next to the message (a secondary pill: the header keeps the screen's one orange). --}}
                    @can('create', \App\Models\TrackedApp::class)
                        <a href="{{ route('apps.create') }}" class="g-btn mt-3">Registrar la primera aplicación</a>
                    @endcan
                </div>
            </section>
        @elseif ($apps->isEmpty())
            <section class="g-card t-empty" aria-labelledby="sin-resultados-titulo">
                <div class="g-card__body">
                    <h2 id="sin-resultados-titulo" class="text-lg font-bold">Ninguna aplicación coincide con los filtros</h2>
                    <p class="text-(--g-ink-soft)">Prueba con otra búsqueda o quita algún filtro.</p>
                    <a href="{{ route('home', $clearQuery) }}" class="g-btn mt-3">Limpiar filtros</a>
                </div>
            </section>
        @elseif ($isBoard)
            <section aria-labelledby="tablero-titulo" data-view="board">
                <h2 id="tablero-titulo" class="sr-only">Tablero de aplicaciones por estado</h2>
                <div class="t-board">
                    @foreach ($columns as $column)
                        <section class="g-sheet t-col" data-column="{{ $column['key'] }}" aria-labelledby="col-{{ $column['key'] }}">
                            <h3 id="col-{{ $column['key'] }}" class="t-col__title">
                                <span>{{ $column['label'] }}</span>
                                <span class="t-col__count">{{ $column['apps']->count() }}</span>
                            </h3>
                            @if ($column['apps']->isEmpty())
                                <p class="t-col__empty">Sin aplicaciones</p>
                            @else
                                <ul role="list" class="t-col__list">
                                    @foreach ($column['apps'] as $app)
                                        <x-tracker.app-entry :app="$app" :level="4" :query="$entryQuery" :board="true" />
                                    @endforeach
                                </ul>
                            @endif
                        </section>
                    @endforeach
                </div>
            </section>
        @else
            <section aria-labelledby="lista-titulo" class="g-card" data-view="list">
                <h2 id="lista-titulo" class="sr-only">Lista de aplicaciones</h2>
                <ul role="list" class="t-list">
                    @foreach ($apps as $app)
                        <x-tracker.app-entry :app="$app" :level="3" :query="$entryQuery" />
                    @endforeach
                </ul>
            </section>
        @endif
    </main>
</x-layouts.app>
