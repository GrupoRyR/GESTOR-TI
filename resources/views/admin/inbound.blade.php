@php
    $moment = fn ($at) => $at?->timezone('America/Bogota')->format('d/m/Y H:i');
@endphp
<x-admin.shell title="Respuestas" current="inbound" lead="Qué hizo la aplicación con los mensajes que llegaron al buzón de servicio. Solo lectura; el registro no guarda el cuerpo de los mensajes.">
    <div class="flex flex-col gap-8">
        <section aria-labelledby="lector-titulo" class="flex flex-col gap-3">
            <h2 id="lector-titulo" class="a-h2">Lector del buzón</h2>
            <dl class="t-facts a-facts">
                <div><dt>Lectura de respuestas (GRAPH_INBOUND_ENABLED)</dt><dd data-config="inbound-enabled">{{ $inboundEnabled ? 'Activado' : 'Desactivado' }}</dd></div>
                <div>
                    <dt>Última ejecución del lector</dt>
                    <dd data-heartbeat="{{ $heartbeat === null ? 'none' : ($heartbeat['ok'] ? 'ok' : 'error') }}">
                        @if ($heartbeat)
                            {{ $heartbeat['at']->locale('es')->diffForHumans() }} · {{ $moment($heartbeat['at']) }} (hora de Bogotá) ·
                            <span title="{{ $heartbeat['ok'] ? 'ok' : 'error' }}">{{ $heartbeat['ok'] ? 'Terminó bien' : 'Terminó con error' }}</span>@if ($heartbeat['error']) <small class="t-code" title="Clase del error">{{ $heartbeat['error'] }}</small>@endif
                        @else
                            Sin registro
                        @endif
                    </dd>
                </div>
                @if ($heartbeat)
                    <div><dt>Mensajes vistos en esa ejecución</dt><dd>{{ $heartbeat['seen'] }}</dd></div>
                @endif
                <div>
                    <dt>Posición del lector</dt>
                    <dd>
                        @if ($cursor)
                            Todo lo recibido antes de {{ $cursor->format('d/m/Y H:i') }} (hora de Bogotá) ya está procesado.
                        @else
                            Todavía no hay posición guardada.
                        @endif
                    </dd>
                </div>
                <div>
                    <dt>Mensaje más reciente en el registro</dt>
                    <dd>{{ $newest ? \Illuminate\Support\Carbon::parse($newest)->timezone('America/Bogota')->format('d/m/Y H:i') : 'Ninguno' }}</dd>
                </div>
            </dl>
            @if ($heartbeatStale)
                <p role="alert" class="t-error" data-heartbeat-warning>
                    @if ($heartbeat)
                        El lector se ejecutó por última vez {{ $heartbeat['at']->locale('es')->diffForHumans() }}, hace más de {{ $staleMinutes }} minutos, y la lectura de respuestas está activada. Revisa que la tarea programada (cron) siga corriendo.
                    @else
                        La lectura de respuestas está activada pero no hay ninguna ejecución registrada. Si la tarea programada (cron) ya está en marcha, debería aparecer en un minuto; si no, revísala.
                    @endif
                </p>
            @endif
            <p class="t-count">Este dato se guarda en la caché del servidor, no en la base de datos: al vaciar la caché (por ejemplo con `php artisan cache:clear`) vuelve a decir «Sin registro» hasta la siguiente ejecución. Si la caché falla, la página lo muestra igual y no se rompe nada. La posición del lector y el mensaje más reciente del registro sí son confiables aunque no haya latido.</p>
        </section>

        <section aria-labelledby="resumen-titulo" class="flex flex-col gap-3">
            <h2 id="resumen-titulo" class="a-h2">Últimos {{ $days }} días <span class="g-pill">{{ $weekTotal }}</span></h2>
            @if ($groups->isEmpty())
                <p class="a-empty">No llegó ningún mensaje en este periodo.</p>
            @else
                <div class="a-scroll">
                    <table class="a-table">
                        <caption class="sr-only">Mensajes por resultado y motivo</caption>
                        <thead>
                            <tr><th scope="col">Resultado</th><th scope="col">Motivo</th><th scope="col">Mensajes</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($groups as $group)
                                <tr>
                                    <th scope="row" title="{{ $group->outcome }}">{{ $outcomes[$group->outcome] ?? 'Otro' }}</th>
                                    <td>@include('admin.inbound-reason', ['reason' => $group->reason])</td>
                                    <td data-count="{{ $group->outcome }}:{{ $group->reason }}">{{ $group->total }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="t-count">Total: <strong data-count="total">{{ $weekTotal }}</strong></p>
            @endif
        </section>

        <section aria-labelledby="registro-titulo" class="flex flex-col gap-3">
            <h2 id="registro-titulo" class="a-h2">Registro reciente <span class="g-pill">{{ $total }}</span></h2>
            @if ($rows->isEmpty())
                <p class="a-empty">No hay mensajes en el registro.</p>
            @else
                <ul role="list" class="a-list">
                    @foreach ($rows as $row)
                        <li data-inbound-row="{{ $row->id }}" class="a-item">
                            <div class="a-item__main">
                                <p class="a-item__title break-all">
                                    {{ $row->sender ?? 'Sin remitente' }}
                                    <span title="{{ $row->outcome }}" class="g-pill {{ match ($row->outcome) { 'commented' => 'good', 'error' => 'crit', default => '' } }}">{{ $outcomes[$row->outcome] ?? 'Otro' }}</span>
                                </p>
                                <dl class="t-facts a-facts">
                                    <div><dt>Recibido</dt><dd>{{ $moment($row->received_at) }}</dd></div>
                                    <div><dt>Asunto</dt><dd class="break-all">{{ $subjects[$row->id] ?? '—' }}</dd></div>
                                    @if ($row->reason)
                                        <div><dt>Motivo</dt><dd>@include('admin.inbound-reason', ['reason' => $row->reason])</dd></div>
                                    @endif
                                    @if ($row->comment_id)
                                        <div>
                                            <dt>Comentario</dt>
                                            <dd>#{{ $row->comment_id }}@if (($appCodes[$row->comment_id] ?? null) !== null) en {{ $appCodes[$row->comment_id] }}@endif</dd>
                                        </div>
                                    @endif
                                </dl>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($total > $rows->count())
                    <p class="t-count">Se muestran los {{ $rows->count() }} más recientes de {{ $total }}.</p>
                @endif
            @endif
        </section>
    </div>
</x-admin.shell>
