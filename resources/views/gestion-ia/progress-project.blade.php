@use('App\Support\GestionIa\ProgressBoard')
@use('App\Models\Correction')
{{--
    G6b one project (approved mockup, view 2): the office's light, percent and trend; its milestones with their bars, and
    for each blocked one why, who blocks it and since when; the steps with their owner and state (a step linked to one of
    the owner's tasks shows done when that task is done, ProjectBoard::stepsOf); the kanban summary of its apps; the owner's
    open tasks for the office (titles only for the owner, the count for everyone else). Read only.
    Every text of the hub is printed with {{ }} (escaped): it is data, never markup.
--}}
@php
    $statusPills = [
        'done' => ['Hecho', 'good', 'done'],
        'in_progress' => ['En curso', '', null],
        'planned' => ['Planeado', '', null],
    ];
    $stepWords = ['pending' => 'Pendiente', 'in_progress' => 'En curso', 'done' => 'Hecho'];
    $kindWords = ['external' => 'Externo', 'user' => $isOwner ? 'Tú' : 'El usuario', 'office' => 'Otra oficina', 'decision' => 'Una decisión pendiente'];
@endphp
<x-gestion-ia.shell :title="$project->name.' · Progreso'" current="progreso">
    <section class="g-banner t-prog-proj" aria-labelledby="proyecto-titulo">
        <a href="{{ route('gestion-ia.progress.index') }}" class="g-btn t-sm w-fit"><x-gestion-ia.progress-icon name="back" />Progreso</a>
        <div class="vd-panel">
            <div class="t-prog-plate__head">
                <h2 id="proyecto-titulo">{{ $project->name }}</h2>
                <x-gestion-ia.progress-light :light="$light" />
            </div>
            <p class="t-sum">{{ $project->summary }}</p>
            <div class="t-prog-av">
                <span class="t-prog-pct cifras">{{ $percent }}<small>%</small></span>
                <div class="g-bar t-prog-bar" role="img" aria-label="Avance {{ $percent }} %"><i class="w-[{{ $percent }}%]"></i></div>
            </div>
            <p class="t-prog-trend cifras">
                @if ($trend !== null)
                    {{ ProgressBoard::trendLabel($trend) }} ·
                @endif
                Actualizado por la oficina el {{ ProgressBoard::date($project->updated_on) }}
            </p>
        </div>
    </section>

    <div class="t-prog-two">
        <div class="t-prog-col" aria-label="Hitos">
            @forelse ($milestones as $milestone)
                @php
                    $steps = $stepsByMilestone[$milestone->id] ?? [];
                    $done = count(array_filter($steps, fn (array $step) => $step['status'] === 'done'));
                    $tone = ProgressBoard::milestoneTone($milestone);
                    [$word, $pillTone, $icon] = $tone !== null
                        ? [ProgressBoard::WORDS[$tone], $tone, $tone]
                        : ($statusPills[$milestone->status] ?? [$milestone->status, '', null]);
                    $headingId = 'hito-'.$loop->iteration;
                @endphp
                <article class="g-card t-prog-card" aria-labelledby="{{ $headingId }}">
                    <div class="vd-panel t-prog-ms">
                        <div class="t-prog-ms__head">
                            <h3 id="{{ $headingId }}">{{ $milestone->title }}</h3>
                            <span class="g-pill t-prog-state {{ $pillTone }}">@if ($icon)<x-gestion-ia.progress-icon :name="$icon" />@endif{{ $word }}</span>
                        </div>
                        <p class="t-prog-meta cifras">
                            @if ($milestone->target !== null)
                                <span class="t-light"><x-gestion-ia.progress-icon name="date" />Meta: {{ ProgressBoard::date($milestone->target) }}</span>
                            @endif
                            <span>{{ $done }} de {{ count($steps) }} pasos hechos</span>
                        </p>
                        <div class="t-prog-av">
                            <span class="cifras t-h3">{{ $milestone->progress }} %</span>
                            <div class="g-bar t-prog-bar" role="img" aria-label="Avance del hito {{ $milestone->progress }} %"><i class="w-[{{ max(0, min(100, (int) $milestone->progress)) }}%]"></i></div>
                        </div>

                        @if ($tone !== null)
                            <div class="g-alert g-alert--{{ $tone }} t-prog-why">
                                <p><b>{{ $tone === 'crit' ? '¿Por qué está frenado?' : '¿Qué espera?' }}</b></p>
                                <p class="cifras"><strong>{{ $tone === 'crit' ? 'Frenado por' : 'Espera a' }}: {{ $milestone->blocked_who }}</strong> ({{ $kindWords[$milestone->blocked_kind] ?? $milestone->blocked_kind }})@if ($milestone->blocked_since !== null) · desde el {{ ProgressBoard::date($milestone->blocked_since) }} · {{ ProgressBoard::days(max(0, (int) $milestone->blocked_since->copy()->startOfDay()->diffInDays(today()))) }}@endif</p>
                                <p>{{ $milestone->blocked_reason }}</p>
                            </div>
                        @endif

                        @if ($steps !== [])
                            <ol class="t-prog-steps" aria-label="Pasos de {{ $milestone->title }}">
                                @foreach ($steps as $step)
                                    @php
                                        $owner = $step['owner'];
                                        [$ownerWord, $ownerIcon, $ownerClass] = match ($owner) {
                                            'user' => [$isOwner ? 'Tú' : 'El usuario', 'user', 't-prog-chip--you'],
                                            'coordinator' => ['Coordinador', 'coordinator', ''],
                                            'external' => ['Externo', 'external', 't-prog-chip--external'],
                                            default => ['Oficina '.($officeNames[$owner] ?? $owner), 'office', ''],
                                        };
                                        $status = array_key_exists($step['status'], $stepWords) ? $step['status'] : 'pending';
                                        $taskId = $step['pendiente'] !== null ? ($taskIds[$step['pendiente']] ?? null) : null;
                                    @endphp
                                    <li class="t-prog-step" data-step-status="{{ $status }}">
                                        <span class="t-prog-step__st"><x-gestion-ia.progress-icon :name="$status" />{{ $stepWords[$status] }}</span>
                                        <span class="t-prog-step__txt">
                                            <span>{{ $step['title'] }}</span>
                                            @if ($isOwner && $taskId !== null && $status !== 'done')
                                                <a class="t-link t-prog-linked" href="{{ route('gestion-ia.tasks.index') }}#tarea-{{ $taskId }}">En tus pendientes</a>
                                            @endif
                                        </span>
                                        <span class="t-prog-chip {{ $ownerClass }}"><x-gestion-ia.progress-icon :name="$ownerIcon" /><span class="sr-only">Responsable: </span>{{ $ownerWord }}</span>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </div>
                </article>
            @empty
                <section class="g-card" aria-label="Hitos">
                    <div class="vd-panel t-pad t-empty-note">
                        <p class="t-sum t-sum--strong">Esta oficina todavía no publicó sus hitos.</p>
                        <p class="t-by2">Cuando el centro de oficinas publique sus metas, aparecerán aquí con su avance y sus pasos.</p>
                    </div>
                </section>
            @endforelse
        </div>

        <aside class="t-prog-col" aria-label="Tablero y pendientes">
            <section class="g-card t-prog-card" aria-labelledby="tablero-titulo" @if ($kanban !== null) data-kanban="{{ $kanban['open'] }}" @endif>
                <div class="vd-panel t-prog-side">
                    @if ($kanban === null)
                        <h2 id="tablero-titulo">Tablero</h2>
                        <p class="t-prog-noapp">Sin app registrada todavía. Esta oficina muestra su avance y sus pendientes, sin tablero.</p>
                    @else
                        <h2 id="tablero-titulo">Tablero de la app</h2>
                        <p class="t-by2 cifras">{{ $kanban['open'] }} {{ $kanban['open'] === 1 ? 'abierta' : 'abiertas' }}</p>
                        @php $max = max(1, $kanban['deployed'], ...array_values($kanban['stages'])); @endphp
                        <ul class="t-prog-kan">
                            @foreach ($kanban['stages'] as $stage => $count)
                                <li data-stage-count="{{ $stage }}:{{ $count }}">
                                    <span>{{ Correction::stageLabel($stage) }}</span>
                                    <span class="g-bar t-prog-bar" role="img" aria-label="{{ Correction::stageLabel($stage) }}: {{ $count }}"><i class="w-[{{ (int) round($count * 100 / $max) }}%]"></i></span>
                                    <span class="cifras">{{ $count }}</span>
                                </li>
                            @endforeach
                            <li data-deployed="{{ $kanban['deployed'] }}">
                                <span>Desplegadas ({{ ProgressBoard::DEPLOYED_DAYS }} días)</span>
                                <span class="g-bar t-prog-bar" role="img" aria-label="Desplegadas en {{ ProgressBoard::DEPLOYED_DAYS }} días: {{ $kanban['deployed'] }}"><i class="w-[{{ (int) round($kanban['deployed'] * 100 / $max) }}%]"></i></span>
                                <span class="cifras">{{ $kanban['deployed'] }}</span>
                            </li>
                        </ul>
                        <p class="t-prog-kinds">
                            @foreach ($kanban['kinds'] as $kind => $count)
                                <span class="g-pill" data-kind-count="{{ $kind }}:{{ $count }}">{{ $kind === Correction::KIND_NOVELTY ? 'Novedades' : 'Correcciones' }} <span class="cifras">{{ $count }}</span></span>
                            @endforeach
                        </p>
                        <ul class="t-prog-list" aria-label="Aplicaciones">
                            @foreach ($kanban['apps'] as $row)
                                <li>
                                    <a class="t-link" href="{{ route('apps.show', ['app' => $row['app'], 'vista' => 'tablero']) }}">{{ $row['app']->name }}</a>
                                    <span class="t-by2 cifras">{{ $row['app']->code }} · {{ $row['open'] }} {{ $row['open'] === 1 ? 'abierta' : 'abiertas' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>

            <section class="g-card t-prog-card" aria-labelledby="pendientes-titulo" data-tasks="{{ $tasks->count() }}">
                <div class="vd-panel t-prog-side">
                    <h2 id="pendientes-titulo">{{ $isOwner ? 'Tus pendientes en esta oficina' : 'Pendientes del responsable' }}</h2>
                    <p class="t-by2 cifras">{{ $tasks->count() }} {{ $tasks->count() === 1 ? 'abierto' : 'abiertos' }}</p>
                    @if ($isOwner && $tasks->isNotEmpty())
                        <ul class="t-prog-list">
                            @foreach ($tasks as $task)
                                <li>
                                    <a class="t-link" href="{{ route('gestion-ia.tasks.index') }}#tarea-{{ $task->id }}">{{ $task->title }}</a>
                                    <span class="t-by2 cifras">Nivel {{ $task->level }} · {{ $task->minutes }} min</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        </aside>
    </div>
</x-gestion-ia.shell>
