{{--
    G4b «Mis pendientes» (owner only): the hub's manual to-dos for the owner, one card per project (office), easiest first
    (level, then minutes, then id; projects by their easiest task, then name). Each task is one frosted row: title, level,
    minutes, «Desbloquea», its steps and «Por qué» in a disclosure (one open at a time: the disclosures share a `name`), and
    «Hecho». Without JavaScript «Hecho» is a disclosure with its own confirmation; with it, the page's single dialog
    (detail.js, `data-detail`) confirms instead, and its button is the screen's one orange. Every text is the hub's data,
    printed with {{ }} (escaped); a step keeps its line breaks (CSS pre-wrap), nothing is parsed.
--}}
@php
    $levels = [1 => 'fácil', 2 => 'media', 3 => 'difícil'];
@endphp
<x-gestion-ia.shell title="Mis pendientes" current="pendientes" data-detail>
    @if ($groups->isEmpty())
        <section class="g-card" aria-label="Mis pendientes">
            <div class="vd-panel t-pad t-empty-note">
                <p class="t-sum t-sum--strong">No tienes pendientes.</p>
                <p class="t-by2">Cuando el centro de oficinas necesite algo que solo tú puedes hacer, como dar un alias o aprobar un paso, aparecerá aquí con sus pasos.</p>
            </div>
        </section>
    @else
        @foreach ($groups as $group)
            <section class="g-card t-task-group" aria-labelledby="proyecto-{{ $loop->iteration }}">
                <div class="g-card__head">
                    <h2 id="proyecto-{{ $loop->iteration }}">{{ $group['office'] }} <span class="t-col__count cifras"><span class="sr-only">tareas: </span>{{ $group['tasks']->count() }}</span></h2>
                </div>
                <ul class="t-list" role="list">
                    @foreach ($group['tasks'] as $task)
                        @php
                            $steps = array_values(array_filter(is_array($task->steps) ? $task->steps : [], 'is_string'));
                        @endphp
                        <li class="vd-fila t-task" id="tarea-{{ $task->id }}">
                            <div class="t-task__main">
                                <h3 class="t-task__title">{{ $task->title }}</h3>
                                <p class="t-task__meta">
                                    <span class="g-pill"><span class="sr-only">Dificultad: </span>Nivel {{ $task->level }} · {{ $levels[$task->level] ?? '' }}</span>
                                    <span class="t-task__min cifras"><span class="sr-only">Tiempo estimado: </span>{{ $task->minutes }} min</span>
                                </p>
                                @if (filled($task->unblocks))
                                    <p class="t-by2 t-task__unblocks">Desbloquea: {{ $task->unblocks }}</p>
                                @endif
                            </div>

                            @if ($steps !== [] || filled($task->why))
                                <details class="t-task__steps" name="pendientes-pasos">
                                    <summary class="t-task__toggle">
                                        <svg class="t-task__chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="m9 6 6 6-6 6"/></svg>
                                        {{ $steps === [] ? 'Por qué' : 'Pasos ('.count($steps).')' }}<span class="sr-only"> de «{{ $task->title }}»</span>
                                    </summary>
                                    <div class="t-task__body">
                                        @if ($steps !== [])
                                            <ol class="t-task__list">
                                                @foreach ($steps as $step)
                                                    <li class="t-task__step">{{ $step }}</li>
                                                @endforeach
                                            </ol>
                                        @endif
                                        @if (filled($task->why))
                                            <p class="t-task__why"><strong>Por qué:</strong> {{ $task->why }}</p>
                                        @endif
                                    </div>
                                </details>
                            @endif

                            <details class="t-confirm-wrap t-trash-wrap t-task__done">
                                <summary class="g-btn t-sm list-none [&::-webkit-details-marker]:hidden">
                                    <svg class="t-task__check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="m5 12 5 5 9-10"/></svg>
                                    Hecho<span class="sr-only"> «{{ $task->title }}»</span>
                                </summary>
                                <form method="POST" action="{{ route('gestion-ia.tasks.done', $task->id) }}" class="t-confirm"
                                      data-confirm-title="¿Marcar esta tarea como hecha?" data-confirm-quote="{{ $task->title }}" data-confirm-label="Marcar como hecha"
                                      data-confirm-text="No se puede deshacer desde el Tracker. El centro de oficinas la recogerá y quedará registrado en el historial.">
                                    @csrf
                                    @method('PUT')
                                    <p>¿Marcar «{{ $task->title }}» como hecha? No se puede deshacer desde el Tracker.</p>
                                    <div class="t-confirm__row">
                                        <button type="submit" class="g-btn">Marcar como hecha</button>
                                        <button type="button" class="g-btn" data-cancel hidden>Conservar</button>
                                    </div>
                                </form>
                            </details>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    @endif

    <x-tracker.confirm-dialog tone="primary" />
</x-gestion-ia.shell>
