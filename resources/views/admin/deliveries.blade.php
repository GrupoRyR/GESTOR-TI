@php
    $enabled = fn (bool $on) => $on ? 'Activado' : 'Desactivado';
    $moment = fn ($at) => $at?->timezone('America/Bogota')->format('d/m/Y H:i');
@endphp
<x-admin.shell title="Envíos" current="deliveries" lead="Estado de los correos que envía la aplicación, la configuración en vigor y la hora del resumen diario. Solo se puede reintentar un correo fallido.">
    <div class="flex flex-col gap-8">
        <section id="hora-resumen" aria-labelledby="hora-resumen-titulo" class="flex flex-col gap-3">
            <h2 id="hora-resumen-titulo" class="a-h2">Hora del resumen</h2>
            <dl class="t-facts a-facts">
                <div><dt>Hora en vigor</dt><dd><strong data-config="digest-time">{{ $digestTime }}</strong> (hora de Bogotá)</dd></div>
                <div><dt>Origen</dt><dd>{{ $digestStored ? 'ajustado aquí' : 'valor por defecto (variable DIGEST_TIME o 06:00)' }}</dd></div>
                <div><dt>Próxima ejecución</dt><dd>{{ $nextRun->format('d/m/Y H:i') }} (hora de Bogotá)</dd></div>
                <div>
                    <dt>Último resumen</dt>
                    <dd>
                        @if ($lastDigest)
                            {{ $moment($lastDigest->created_at) }} · {{ $lastDigest->entries_count === 1 ? '1 cambio' : $lastDigest->entries_count.' cambios' }} · {{ $lastDigest->recipients_count === 1 ? '1 destinatario' : $lastDigest->recipients_count.' destinatarios' }}
                        @else
                            Todavía no se ha enviado ninguno.
                        @endif
                    </dd>
                </div>
            </dl>
            <p class="t-count">El resumen se envía una vez al día, a esta hora o, si el programador se retrasó, hasta 2 horas después; pasado ese margen se omite ese día y rige el siguiente. Un día sin cambios no envía nada. Si hoy ya se intentó, un cambio de hora rige desde mañana.</p>

            <form method="POST" action="{{ route('admin.deliveries.digest-time.update') }}" class="a-form a-form--wide" novalidate>
                @csrf
                @method('PUT')
                @php
                    $typed = $errors->has('digest_time') && is_string(old('digest_time')) ? old('digest_time') : $digestTime;
                @endphp
                <div class="t-field">
                    <label for="hora-resumen-valor" class="g-label">Nueva hora (HH:MM, 24 horas)</label>
                    <input id="hora-resumen-valor" name="digest_time" type="text" value="{{ $typed }}" maxlength="5" inputmode="numeric" autocomplete="off"
                           placeholder="06:00" class="g-input" aria-required="true"
                           aria-describedby="hora-resumen-ayuda{{ $errors->has('digest_time') ? ' hora-resumen-error' : '' }}"
                           @if ($errors->has('digest_time')) aria-invalid="true" @endif>
                    <p id="hora-resumen-ayuda" class="t-count">Ejemplos: 06:00, 18:30.</p>
                    @if ($errors->has('digest_time'))
                        <p id="hora-resumen-error" role="alert" class="t-error">{{ $errors->first('digest_time') }}</p>
                    @endif
                </div>
                <button type="submit" class="g-btn g-btn--primary">Guardar hora</button>
            </form>

            @if ($digestStored)
                <x-tracker.confirm-action :action="route('admin.deliveries.digest-time.restore')" summary="Restaurar el valor por defecto…" confirm="Restaurar valor por defecto"
                    :question="'¿Restaurar la hora por defecto? Se descarta la hora ajustada aquí ('.$digestTime.') y vuelve a regir el valor por defecto.'" />
            @endif
        </section>

        <section aria-labelledby="config-titulo" class="flex flex-col gap-3">
            <h2 id="config-titulo" class="a-h2">Configuración en vigor</h2>
            <dl class="t-facts a-facts">
                <div><dt>Envío por Microsoft (GRAPH_MAIL_ENABLED)</dt><dd data-config="mail-enabled">{{ $enabled($config['mail']) }}</dd></div>
                <div><dt>Respuestas por correo (GRAPH_INBOUND_ENABLED)</dt><dd data-config="inbound-enabled">{{ $enabled($config['inbound']) }}</dd></div>
                <div><dt>Conexión de la cola</dt><dd data-config="queue">{{ $config['queue'] }}</dd></div>
                <div><dt>Credenciales y buzón de Microsoft configurados</dt><dd data-config="graph-configured">{{ $config['graph'] ? 'Sí' : 'No' }}</dd></div>
            </dl>
            <p class="t-count">Solo se indica si están definidos, no se valida contra Microsoft y nunca se muestra su valor. Con el envío desactivado, los correos quedan pendientes.</p>
        </section>

        <section aria-labelledby="bandeja-titulo" class="flex flex-col gap-3">
            <h2 id="bandeja-titulo" class="a-h2">Bandeja de salida <span class="g-pill">{{ $total }}</span></h2>

            @if ($stuck > 0)
                <p role="alert" class="t-error">{{ $stuck === 1 ? '1 correo lleva' : $stuck.' correos llevan' }} más de {{ $stuckMinutes }} minutos en «enviando» (un proceso probablemente se detuvo). No se reintentan solos: revisa si el mensaje llegó antes de decidir.</p>
            @endif

            @if ($total === 0)
                <p class="a-empty">No hay correos en la bandeja de salida.</p>
            @else
                <div class="a-scroll">
                    <table class="a-table">
                        <caption class="sr-only">Correos por estado y tipo</caption>
                        <thead>
                            <tr>
                                <th scope="col">Estado</th>
                                @foreach ($kinds as $kindLabel)
                                    <th scope="col">{{ $kindLabel }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($statuses as $status => $statusLabel)
                                <tr>
                                    <th scope="row">{{ $statusLabel }}</th>
                                    @foreach ($kinds as $kind => $kindLabel)
                                        <td data-count="{{ $status }}:{{ $kind }}">{{ $matrix[$status][$kind] ?? 0 }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="t-count">Pendientes que esperan por un error (reintento programado o credenciales rechazadas): <strong data-count="held">{{ $held }}</strong>.</p>

                <ul role="list" class="a-list">
                    @foreach ($rows as $row)
                        <li data-delivery-row="{{ $row->id }}" class="a-item">
                            <div class="a-item__main">
                                <p class="a-item__title break-all">
                                    {{ $row->recipient }}
                                    <span class="g-pill {{ match ($row->status) { 'sent' => 'good', 'failed' => 'crit', 'sending' => 'warn', default => '' } }}">{{ $statuses[$row->status] ?? 'Desconocido' }}</span>
                                </p>
                                <dl class="t-facts a-facts">
                                    <div><dt>Tipo</dt><dd>{{ $kinds[$row->kind] ?? 'Otro' }}</dd></div>
                                    <div><dt>Asunto</dt><dd>{{ $subjects[$row->id] }}</dd></div>
                                    <div><dt>Intentos</dt><dd>{{ $row->attempts }}</dd></div>
                                    @if ($row->available_at)
                                        <div><dt>Disponible desde</dt><dd>{{ $moment($row->available_at) }}</dd></div>
                                    @endif
                                    @if ($row->sent_at)
                                        <div><dt>Enviado</dt><dd>{{ $moment($row->sent_at) }}</dd></div>
                                    @endif
                                    @if ($rowErrors[$row->id] !== null)
                                        <div><dt>Último error</dt><dd class="break-all">{{ $rowErrors[$row->id] }}</dd></div>
                                    @endif
                                </dl>
                            </div>
                            @if ($row->status === 'failed')
                                <div class="a-item__actions">
                                    <form method="POST" action="{{ route('admin.deliveries.retry', $row->id) }}">
                                        @csrf
                                        <button type="submit" class="g-btn" aria-describedby="reintento-ayuda-{{ $row->id }}">Reintentar<span class="sr-only"> el correo para {{ $row->recipient }}</span></button>
                                    </form>
                                    <p id="reintento-ayuda-{{ $row->id }}" class="t-count">{{ $duplicateHint }}</p>
                                </div>
                            @endif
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
