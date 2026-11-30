@use('App\Models\Comment')
@php
    $progress = max(0, min(100, (int) $app->progress));
    $tone = match ($app->statusCase()) {
        \App\Enums\AppStatus::Produccion => 'good',
        \App\Enums\AppStatus::EnDesarrollo, \App\Enums\AppStatus::EnPruebas => 'warn',
        default => '',
    };
    $owner = $app->ownerUser?->name ?: $app->owner_name;
    $areas = collect($app->areas)->filter(fn ($area) => is_string($area) && $area !== '')->values();
    $empty = 'Sin información';
    $detail = [
        'Descripción' => $app->description,
        'Siguiente paso' => $app->next_step,
        'Impacto esperado' => $app->expected_impact,
        'Riesgo y gobernanza' => $app->risk_governance,
    ];
    $flagged = $app->isFlaggedAsDuplicate();
    // Corrections: pending ones in the order they were added, done ones with the latest first.
    $pendingCorrections = $app->corrections->reject(fn ($correction) => $correction->isDone())->values();
    $doneCorrections = $app->corrections->filter(fn ($correction) => $correction->isDone())
        ->sortByDesc(fn ($correction) => [$correction->completed_at?->getTimestamp() ?? 0, $correction->id])->values();
    // The list of done items is folded, but a message about a correction, or a refused date of one, must not be hidden in it.
    $doneOpen = session('status_in') === 'correcciones'
        || collect($errors->getBags())->keys()->contains(fn ($bag) => str_starts_with((string) $bag, 'correction-'));
    // A section whose action was just answered opens by itself, so the message is seen.
    $modulesOpen = session('status_in') === 'modulos' || $errors->has('name') || collect($errors->getBags())->keys()->contains(fn ($bag) => str_starts_with((string) $bag, 'module-'));
@endphp
<x-layouts.app :title="$app->code.' · '.$app->name" glass>
    <main id="contenido" data-detail class="mx-auto flex w-full max-w-[1440px] grow flex-col gap-4 px-4 py-6 md:px-8">
        <nav aria-label="Navegación de la página" class="t-actions">
            <a href="{{ $backUrl }}" class="g-btn"><span aria-hidden="true">←</span> Volver a la lista</a>
        </nav>

        {{-- A message of a corrections or modules action is shown inside its card; any other one stays here. --}}
        @if (session('status') && ! in_array(session('status_in'), ['correcciones', 'modulos'], true))
            <p role="status" class="g-banner text-sm font-semibold">{{ session('status') }}</p>
        @endif

        <section class="g-banner t-detail-head">
            <div class="flex min-w-0 flex-col gap-1">
                <p class="t-app__code">{{ $app->code }}</p>
                <h1 class="text-2xl font-bold [overflow-wrap:anywhere]">{{ $app->name }}</h1>
            </div>
            <div class="t-app__tags">
                <span class="g-pill {{ $tone }}">{{ $app->statusLabel() }}</span>
                @if ($flagged)
                    <span class="g-pill warn">Posible duplicado</span>
                @endif
                {{-- The screen's one primary action sits in the header of what it edits, next to the status. --}}
                @can('update', $app)
                    <a href="{{ route('apps.edit', $app) }}" class="g-btn g-btn--primary">Editar</a>
                @endcan
            </div>
        </section>

        {{-- One column below lg: quick links to the cards that sit far down the page (plain anchors, no JavaScript). --}}
        <nav aria-label="Ir a una sección" class="t-jump lg:hidden">
            <a href="#correcciones" class="g-btn">Correcciones</a>
            <a href="#modulos" class="g-btn">Módulos</a>
            <a href="#comentarios" class="g-btn">Comentarios</a>
            <a href="#historial" class="g-btn">Historial</a>
        </nav>

        <div @class(['t-detail-layout', 't-detail-layout--board' => $view === 'tablero'])>
            {{-- Resumen, Detalle and Módulos fold (native <details>, no JavaScript): closed, the head keeps one line of preview. --}}
            <details id="resumen" class="g-card t-fold-card t-detail-resumen">
                <summary>
                    <x-tracker.icon-chevron />
                    <h2 id="resumen-titulo" class="t-fold-card__title">Resumen</h2>
                    <span class="t-fold-card__peek">{{ $progress }}% · {{ $app->priority_rank !== null ? 'Prioridad #'.$app->priority_rank : 'Sin priorizar' }}</span>
                </summary>
                <dl class="t-fold-card__body t-facts t-facts--cols">
                    <div>
                        <dt class="g-label">Avance</dt>
                        <dd class="t-app__progress">
                            <div class="g-bar" role="progressbar" aria-label="Avance de {{ $app->name }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}"><i class="w-[{{ $progress }}%]"></i></div>
                            <span class="t-app__pct">{{ $progress }}%</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="g-label">Prioridad</dt>
                        <dd>
                            @if ($app->priority_rank !== null)
                                <strong>#{{ $app->priority_rank }}</strong>@if ($app->tierLabel() !== null) · {{ $app->tierLabel() }}@endif
                            @else
                                Sin priorizar
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="g-label">Empresa</dt>
                        <dd>{{ $app->companyLabel() ?? $empty }}</dd>
                    </div>
                    <div>
                        <dt class="g-label">Origen</dt>
                        <dd>{{ $app->originLabel() }}</dd>
                    </div>
                    <div>
                        <dt class="g-label">Responsable</dt>
                        <dd>{{ $owner ?: $empty }}</dd>
                    </div>
                    <div>
                        <dt class="g-label">Fecha objetivo</dt>
                        <dd>{{ $app->target_date?->format('d/m/Y') ?? $empty }}</dd>
                    </div>
                    <div>
                        <dt class="g-label">Áreas</dt>
                        <dd>
                            @if ($areas->isEmpty())
                                {{ $empty }}
                            @else
                                <ul role="list" class="t-areas">
                                    @foreach ($areas as $area)
                                        <li class="t-tag">{{ $area }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </dd>
                    </div>
                </dl>
            </details>

            <div class="t-detail-side">
                <section id="correcciones" aria-labelledby="correcciones-titulo" class="g-card">
                    <div class="g-card__head">
                        <span class="g-mark" aria-hidden="true"></span>
                        <h2 id="correcciones-titulo">Correcciones <span class="t-col__count">{{ $pendingCorrections->count() }}</span><span class="sr-only"> pendientes</span></h2>
                        {{-- Two views of the same items: plain links, so the choice is in the address and works without JavaScript. --}}
                        <nav aria-label="Vista de las correcciones" class="t-view-switch g-seg t-seg">
                            <a href="{{ route('apps.show', ['app' => $app] + $filters).'#correcciones' }}"@if ($view === 'lista') aria-current="page"@endif>Lista</a>
                            <a href="{{ route('apps.show', ['app' => $app] + $filters + ['vista' => 'tablero']).'#correcciones' }}"@if ($view === 'tablero') aria-current="page"@endif>Tablero</a>
                        </nav>
                    </div>
                    <div class="g-card__body t-comments">
                        {{--
                            The result of an action on a correction is shown here, next to the action, not at the top of the
                            page (the controller flashes `status_in`). `status_undo` is flashed by the server only (never read
                            from the request) and makes a small form that posts to the same endpoints, which check the ability
                            and the app again.
                        --}}
                        @if (session('status') && session('status_in') === 'correcciones')
                            @php($undo = session('status_undo'))
                            <div class="t-flash" role="status">
                                <span>{{ session('status') }}</span>
                                @can('update', $app)
                                    @if (is_array($undo) && is_int($undo['id'] ?? null) && ($undo['action'] ?? null) === 'assign')
                                        <form method="POST" action="{{ route('apps.corrections.assign', [$app, $undo['id']]) }}" class="t-flash__undo">
                                            @csrf
                                            @method('PUT')
                                            <input type="hidden" name="assignee_name" value="{{ is_string($undo['assignee'] ?? null) ? $undo['assignee'] : '' }}">
                                            <button type="submit" class="t-link">Deshacer</button>
                                        </form>
                                    @elseif (is_array($undo) && is_int($undo['id'] ?? null) && ($undo['action'] ?? null) === 'reopen')
                                        <form method="POST" action="{{ route('apps.corrections.reopen', [$app, $undo['id']]) }}" class="t-flash__undo">
                                            @csrf
                                            <button type="submit" class="t-link">Deshacer</button>
                                        </form>
                                    @endif
                                @endcan
                            </div>
                        @endif
                        {{-- A refused change of responsible (its own form, no add-form field sent) has no field to sit under. --}}
                        @if ($errors->has('assignee_name') && old('kind') === null)
                            <p role="alert" class="t-error">{{ $errors->first('assignee_name') }}</p>
                        @endif
                        {{-- Same for a refused picture of an existing item: its small form is folded, so the message sits here. --}}
                        @if ($errors->has('image') && old('kind') === null)
                            <p role="alert" class="t-error">{{ $errors->first('image') }}</p>
                        @endif

                        @can('update', $app)
                            {{-- The add control comes first. Folded; it opens by itself when the add form was refused. --}}
                            <details id="agregar-correccion" class="t-add"{{ $errors->hasAny(['description', 'kind', 'module_id']) || (($errors->has('assignee_name') || $errors->has('image')) && old('kind') !== null) ? ' open' : '' }}>
                                <summary class="g-btn g-btn--primary list-none [&::-webkit-details-marker]:hidden"><span aria-hidden="true">+&nbsp;</span>Agregar corrección o novedad</summary>
                                <form method="POST" action="{{ route('apps.corrections.store', $app) }}" class="t-comment-form" enctype="multipart/form-data">
                                    @csrf
                                    @if ($view === 'tablero')
                                        <input type="hidden" name="vista" value="tablero">
                                    @endif
                                    <label for="correccion" class="g-label">¿Qué hay que hacer?</label>
                                    <textarea id="correccion" name="description" rows="3" maxlength="{{ \App\Http\Requests\StoreCorrectionRequest::MAX_LENGTH }}" required class="t-textarea" @error('description') aria-invalid="true" aria-describedby="correccion-error" @enderror>{{ is_string(old('description')) ? old('description') : '' }}</textarea>
                                    @error('description')
                                        <p id="correccion-error" role="alert" class="t-error">{{ $message }}</p>
                                    @enderror
                                    <p class="t-count">Una por vez, hasta {{ \App\Http\Requests\StoreCorrectionRequest::MAX_LENGTH }} caracteres. Cuando se haga, márcala como completada.</p>
                                    <fieldset class="t-radios" @error('kind') aria-invalid="true" aria-describedby="correccion-tipo-error" @enderror>
                                        <legend class="g-label">Tipo</legend>
                                        @foreach (\App\Models\Correction::KINDS as $kindValue => $kindLabel)
                                            <label class="t-radio">
                                                <input type="radio" name="kind" value="{{ $kindValue }}" id="correccion-tipo-{{ $kindValue }}" @checked((old('kind') ?: \App\Models\Correction::KIND_CORRECTION) === $kindValue)>
                                                <span>{{ $kindLabel }}</span>
                                            </label>
                                        @endforeach
                                    </fieldset>
                                    @error('kind')
                                        <p id="correccion-tipo-error" role="alert" class="t-error">{{ $message }}</p>
                                    @enderror
                                    <div class="t-grid2">
                                        <div class="t-field-stack">
                                            <label for="correccion-responsable" class="g-label">Responsable</label>
                                            <select id="correccion-responsable" name="assignee_name" class="g-select" @error('assignee_name') aria-invalid="true" aria-describedby="correccion-responsable-error" @enderror>
                                                <option value="">Sin responsable</option>
                                                @foreach ($people as $person)
                                                    <option value="{{ $person }}" @selected(is_string(old('assignee_name')) && old('assignee_name') === $person)>{{ $person }}</option>
                                                @endforeach
                                            </select>
                                            @error('assignee_name')
                                                <p id="correccion-responsable-error" role="alert" class="t-error">{{ $message }}</p>
                                            @enderror
                                        </div>
                                        @if ($app->modules->isNotEmpty())
                                            <div class="t-field-stack">
                                                <label for="correccion-modulo" class="g-label">Módulo</label>
                                                <select id="correccion-modulo" name="module_id" class="g-select" @error('module_id') aria-invalid="true" aria-describedby="correccion-modulo-error" @enderror>
                                                    <option value="">Sin módulo</option>
                                                    @foreach ($app->modules as $module)
                                                        <option value="{{ $module->id }}" @selected((string) old('module_id') === (string) $module->id)>{{ $module->name }}</option>
                                                    @endforeach
                                                </select>
                                                @error('module_id')
                                                    <p id="correccion-modulo-error" role="alert" class="t-error">{{ $message }}</p>
                                                @enderror
                                            </div>
                                        @endif
                                    </div>
                                    @if ($app->modules->isEmpty())
                                        <p class="t-count">Para decir de qué parte de la aplicación es una corrección, agrega primero sus módulos en la sección Módulos.</p>
                                    @endif
                                    <div class="t-field-stack">
                                        <span class="g-label" id="correccion-imagen-etiqueta">Imagen (opcional)</span>
                                        <x-tracker.image-zone about="la nueva corrección" labelledby="correccion-imagen-etiqueta" :error="$errors->has('image') && old('kind') !== null ? $errors->first('image') : null" />
                                    </div>
                                    <button type="submit" class="g-btn g-btn--primary self-start">Agregar</button>
                                </form>
                            </details>
                        @endcan

                        @if ($view === 'tablero')
                            {{-- Four stages; only desplegada is status "done". Cards move by dragging (board.js), only for who may update. --}}
                            @php($movable = auth()->user()?->can('update', $app) ?? false)
                            <section aria-labelledby="tablero-correcciones-titulo" data-view="board">
                                <h3 id="tablero-correcciones-titulo" class="sr-only">Tablero de correcciones y novedades por etapa</h3>
                                @if ($movable)
                                    <p class="t-count" data-drag-hint hidden>Arrastra una tarjeta a otra columna para moverla. Sin arrastrar, usa la vista Lista.</p>
                                @endif
                                @if ($app->corrections->isEmpty())
                                    <p class="text-(--g-ink-soft)">Aún no hay correcciones ni novedades.</p>
                                @endif
                                <div class="t-board t-board--corrections">
                                    @foreach (\App\Models\Correction::STAGES as $stageKey => $stageLabel)
                                        @php($stageItems = $app->corrections->where('stage', $stageKey)->sortBy('id')->values())
                                        <section class="g-sheet t-col" data-column="{{ $stageKey }}" aria-labelledby="etapa-{{ $stageKey }}">
                                            <h3 id="etapa-{{ $stageKey }}" class="t-col__title">
                                                <span>{{ $stageLabel }}</span>
                                                <span class="t-col__count">{{ $stageItems->count() }}</span>
                                            </h3>
                                            <p class="t-col__state">Estado: {{ $stageKey === \App\Models\Correction::STAGE_DEPLOYED ? 'hecha' : 'pendiente' }}</p>
                                            @if ($stageItems->isEmpty())
                                                <p class="t-col__empty">Sin elementos</p>
                                            @else
                                                <ul role="list" class="t-col__list">
                                                    @foreach ($stageItems as $correction)
                                                        <x-tracker.correction-card :app="$app" :correction="$correction" :movable="$movable" />
                                                    @endforeach
                                                </ul>
                                            @endif
                                        </section>
                                    @endforeach
                                </div>
                            </section>
                        @else
                            <div class="t-corrections">
                                <h3 class="g-label">Pendientes</h3>
                                @if ($pendingCorrections->isEmpty())
                                    <p class="text-(--g-ink-soft)">No hay correcciones pendientes.</p>
                                @else
                                    <ol role="list" class="t-thread">
                                        @foreach ($pendingCorrections as $correction)
                                            <x-tracker.correction-item :app="$app" :correction="$correction" :people="$people" :editable="auth()->user()?->can('update', $app) ?? false" />
                                        @endforeach
                                    </ol>
                                @endif
                            </div>

                            @if ($doneCorrections->isNotEmpty())
                                <details class="t-fold t-done"{{ $doneOpen ? ' open' : '' }}>
                                    <summary class="g-btn list-none [&::-webkit-details-marker]:hidden">Completadas <span class="t-col__count">{{ $doneCorrections->count() }}</span></summary>
                                    <ol role="list" class="t-thread t-fold__list">
                                        @foreach ($doneCorrections as $correction)
                                            <x-tracker.correction-item :app="$app" :correction="$correction" :people="$people" done :editable="auth()->user()?->can('update', $app) ?? false" />
                                        @endforeach
                                    </ol>
                                </details>
                            @endif
                        @endif
                    </div>
                </section>
            </div>

            <div class="t-detail-rest">
                <details id="modulos" class="g-card t-fold-card"{{ $modulesOpen ? ' open' : '' }}>
                    <summary>
                        <x-tracker.icon-chevron />
                        <h2 id="modulos-titulo" class="t-fold-card__title">Módulos <span class="t-col__count">{{ $app->modules->count() }}</span></h2>
                        <span class="t-fold-card__peek">{{ $app->modules->isEmpty() ? 'Sin módulos' : \Illuminate\Support\Str::limit($app->modules->pluck('name')->implode(', '), 48) }}</span>
                    </summary>
                    <div class="t-fold-card__body t-comments">
                        @if (session('status') && session('status_in') === 'modulos')
                            <div class="t-flash" role="status"><span>{{ session('status') }}</span></div>
                        @endif

                        @if ($app->modules->isEmpty())
                            <p class="text-(--g-ink-soft)">Esta aplicación aún no tiene módulos.@can('update', $app) Agrégalos para poder decir de qué parte es cada corrección.@endcan</p>
                        @else
                            <ul role="list" class="t-modules">
                                @foreach ($app->modules as $module)
                                    {{-- One-line PHP statements only: a multi-line PHP block here would pair with the one-line statements of the corrections above it. --}}
                                    @php($pendingHere = $pendingCorrections->where('module_id', $module->id)->count())
                                    <x-tracker.module-item :app="$app" :module="$module" :pending="$pendingHere" :editable="auth()->user()?->can('update', $app) ?? false" />
                                @endforeach
                            </ul>
                        @endif

                        @can('update', $app)
                            <details id="agregar-modulo" class="t-add"{{ $errors->has('name') ? ' open' : '' }}>
                                <summary class="g-btn g-btn--primary list-none [&::-webkit-details-marker]:hidden"><span aria-hidden="true">+&nbsp;</span>Añadir módulo</summary>
                                <form method="POST" action="{{ route('apps.modules.store', $app) }}" class="t-comment-form">
                                    @csrf
                                    <label for="modulo-nuevo" class="g-label">Nombre del módulo</label>
                                    <input id="modulo-nuevo" name="name" type="text" maxlength="{{ \App\Models\AppModule::MAX_NAME }}" required class="g-input"
                                        value="{{ $errors->has('name') && is_string(old('name')) ? old('name') : '' }}"
                                        @error('name') aria-invalid="true" aria-describedby="modulo-nuevo-error" @enderror>
                                    @error('name')
                                        <p id="modulo-nuevo-error" role="alert" class="t-error">{{ $message }}</p>
                                    @enderror
                                    <p class="t-count">Un nombre corto por módulo (por ejemplo Ventas), hasta {{ \App\Models\AppModule::MAX_NAME }} caracteres. Si lo eliminas, sus correcciones se conservan sin módulo.</p>
                                    <button type="submit" class="g-btn g-btn--primary self-start">Añadir módulo</button>
                                </form>
                            </details>
                        @endcan
                    </div>
                </details>

                <details id="detalle" class="g-card t-fold-card">
                    <summary>
                        <x-tracker.icon-chevron />
                        <h2 id="detalle-titulo" class="t-fold-card__title">Detalle</h2>
                        <span class="t-fold-card__peek">{{ collect($detail)->filter(fn ($value) => filled($value))->count() }} de {{ count($detail) }} campos</span>
                    </summary>
                    <dl class="t-fold-card__body t-facts">
                        @foreach ($detail as $label => $value)
                            <div>
                                <dt class="g-label">{{ $label }}</dt>
                                @if (filled($value))
                                    <dd class="t-prose">{{ $value }}</dd>
                                @else
                                    <dd>{{ $empty }}</dd>
                                @endif
                            </div>
                        @endforeach
                    </dl>
                </details>

                @if ($flagged)
                    <section aria-labelledby="duplicados-titulo" class="g-card">
                        <div class="g-card__head"><span class="g-mark" aria-hidden="true"></span><h2 id="duplicados-titulo">Posibles duplicados</h2></div>
                        <div class="g-card__body">
                            @if ($app->overlaps->isEmpty())
                                <p class="text-(--g-ink-soft)">El inventario marca esta aplicación como posible duplicado, sin indicar con cuál.</p>
                            @else
                                <ul role="list" class="t-overlaps">
                                    @foreach ($app->overlaps as $other)
                                        <li><a href="{{ route('apps.show', $other) }}" class="t-app__link"><span class="t-app__code">{{ $other->code }}</span> {{ $other->name }}</a></li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    </section>
                @endif

                <section id="comentarios" aria-labelledby="comentarios-titulo" class="g-card">
                    <div class="g-card__head">
                        <span class="g-mark" aria-hidden="true"></span>
                        <h2 id="comentarios-titulo">Comentarios <span class="t-col__count">{{ $app->comments->count() }}</span></h2>
                    </div>
                    <div class="g-card__body t-comments">
                        @if ($app->comments->isEmpty())
                            <p class="text-(--g-ink-soft)">Aún no hay comentarios en esta aplicación.</p>
                        @else
                            <ol role="list" class="t-thread">
                                @foreach ($app->comments as $comment)
                                    @php($at = $comment->created_at?->toImmutable()->timezone('America/Bogota'))
                                    <li class="t-comment">
                                        <p class="t-comment__meta">
                                            <strong>{{ $comment->user?->name ?? ($comment->kind === Comment::KIND_EMAIL ? 'Correo recibido' : 'Sistema') }}</strong>
                                            @if ($comment->kind === Comment::KIND_EMAIL)
                                                <span class="t-tag">Por correo</span>
                                            @endif
                                            @if ($at)
                                                <time datetime="{{ $at->toIso8601String() }}">{{ $at->format('d/m/Y H:i') }}</time>
                                            @endif
                                        </p>
                                        <p class="t-prose">{{ $comment->body }}</p>
                                    </li>
                                @endforeach
                            </ol>
                        @endif

                        @can('comment', $app)
                            <form id="comentar" method="POST" action="{{ route('apps.comments.store', $app) }}" class="t-comment-form">
                                @csrf
                                <label for="comentario" class="g-label">Agregar un comentario</label>
                                <textarea id="comentario" name="body" rows="4" maxlength="5000" required class="t-textarea" @error('body') aria-invalid="true" aria-describedby="comentario-error" @enderror>{{ is_string(old('body')) ? old('body') : '' }}</textarea>
                                @error('body')
                                    <p id="comentario-error" role="alert" class="t-error">{{ $message }}</p>
                                @enderror
                                <p class="t-count">Texto sin formato, hasta 5000 caracteres. Los comentarios no se pueden editar ni borrar.</p>
                                <button type="submit" class="g-btn g-btn--primary self-start">Publicar comentario</button>
                            </form>
                        @endcan
                    </div>
                </section>
            </div>
        </div>

        <section id="historial" aria-labelledby="historial-titulo" class="g-card">
            <div class="g-card__head"><span class="g-mark" aria-hidden="true"></span><h2 id="historial-titulo">Historial de cambios @if ($timeline['total'] > 0)<span class="t-col__count">{{ $timeline['total'] }}</span><span class="sr-only"> en total</span>@endif</h2></div>
            <div class="g-card__body t-comments">
                {{-- One-line PHP statements only: a multi-line PHP block here would pair with the one-line statements above it. --}}
                @php($recent = array_slice($timeline['entries'], 0, \App\Support\Audit\AuditTimeline::VISIBLE))
                @php($older = array_slice($timeline['entries'], \App\Support\Audit\AuditTimeline::VISIBLE))
                @if ($timeline['entries'] === [])
                    <p class="text-(--g-ink-soft)">Aún no hay cambios registrados.</p>
                @else
                    <ol role="list" class="t-thread">
                        @foreach ($recent as $event)
                            <x-tracker.history-event :event="$event" />
                        @endforeach
                    </ol>
                    @if ($older !== [])
                        <details class="t-fold">
                            <summary class="g-btn list-none [&::-webkit-details-marker]:hidden">{{ count($older) === 1 ? 'Ver el cambio anterior' : 'Ver los '.count($older).' cambios anteriores' }}</summary>
                            <ol role="list" class="t-thread t-fold__list">
                                @foreach ($older as $event)
                                    <x-tracker.history-event :event="$event" />
                                @endforeach
                            </ol>
                        </details>
                    @endif
                    @if ($timeline['pages'] > 1)
                        <nav aria-label="Páginas del historial" class="t-pager">
                            <p class="t-count">Página {{ $timeline['page'] }} de {{ $timeline['pages'] }} · {{ $timeline['total'] }} cambios, {{ \App\Support\Audit\AuditTimeline::LIMIT }} por página.</p>
                            @if ($timeline['page'] > 1)
                                <a class="g-btn" href="{{ route('apps.show', ['app' => $app] + $filters + ($timeline['page'] > 2 ? ['historial' => $timeline['page'] - 1] : [])) }}#historial">Cambios más recientes</a>
                            @endif
                            @if ($timeline['truncated'])
                                <a class="g-btn" href="{{ route('apps.show', ['app' => $app] + $filters + ['historial' => $timeline['page'] + 1]) }}#historial">Cambios anteriores</a>
                            @endif
                        </nav>
                    @endif
                @endif
            </div>
        </section>
        {{-- The full-screen viewer of a correction's picture: once per page, only when there is a picture to show. --}}
        @if ($app->corrections->contains(fn ($correction) => $correction->hasImage()))
            <x-tracker.image-lightbox />
        @endif
        {{-- The one confirmation dialog of the page, for who may delete (detail.js fills and opens it). --}}
        @can('update', $app)
            <x-tracker.confirm-dialog />
        @endcan
    </main>
</x-layouts.app>
