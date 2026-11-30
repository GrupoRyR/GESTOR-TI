<x-admin.shell title="Destinatarios" current="recipients" lead="Quién recibe cada aviso por correo. Los cambios valen para los correos que se preparen desde ahora.">
    <div class="flex flex-col gap-8">
        @foreach ($kinds as $kind => $label)
            @php
                $list = $recipients->get($kind, collect());
                $activeCount = $list->where('active', true)->count();
            @endphp
            <section aria-labelledby="aviso-{{ $kind }}-titulo" class="flex flex-col gap-3">
                <h2 id="aviso-{{ $kind }}-titulo" class="a-h2">
                    {{ $label }}
                    <span class="g-pill">{{ $activeCount }} {{ $activeCount === 1 ? 'activo' : 'activos' }}</span>
                </h2>

                @if ($activeCount === 0)
                    <p role="alert" class="t-error">Nadie recibirá este correo: no hay destinatarios activos.</p>
                @endif

                @if ($list->isEmpty())
                    <p class="a-empty">No hay destinatarios para este aviso.</p>
                @else
                    <ul role="list" class="a-list">
                        @foreach ($list as $recipient)
                            <li class="a-item">
                                <div class="a-item__main">
                                    <p class="a-item__title break-all">
                                        {{ $recipient->email }}
                                        <span class="g-pill {{ $recipient->active ? 'good' : 'warn' }}">{{ $recipient->active ? 'Activo' : 'Inactivo' }}</span>
                                    </p>
                                    <p class="t-count">
                                        @if ($recipient->user)
                                            Vinculado a {{ $recipient->user->name }} ({{ $recipient->user->email }})
                                        @else
                                            Sin usuario
                                        @endif
                                    </p>
                                </div>
                                <div class="a-item__actions a-item__actions--row">
                                    <form method="POST" action="{{ route('admin.recipients.active.update', $recipient->id) }}">
                                        @csrf
                                        @method('PUT')
                                        <input type="hidden" name="active" value="{{ $recipient->active ? '0' : '1' }}">
                                        <button type="submit" class="g-btn">{{ $recipient->active ? 'Desactivar' : 'Activar' }}<span class="sr-only"> a {{ $recipient->email }} en {{ $label }}</span></button>
                                    </form>
                                    <x-tracker.confirm-action :action="route('admin.recipients.destroy', $recipient->id)" summary="Quitar…" confirm="Quitar destinatario"
                                        :about="'a '.$recipient->email.' de '.$label"
                                        :question="'¿Quitar a '.$recipient->email.' de «'.$label.'»? Dejará de recibir ese correo; los que ya están en cola se envían igual.'" />
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach

        <section id="nuevo-destinatario" aria-labelledby="nuevo-destinatario-titulo" class="flex flex-col gap-3">
            <h2 id="nuevo-destinatario-titulo" class="a-h2">Agregar destinatario</h2>
            <p class="t-count">Un correo puede recibir los dos avisos, pero solo una vez cada uno. Quitar o desactivar a alguien no cancela los correos que ya están en cola.</p>

            <form method="POST" action="{{ route('admin.recipients.store') }}" class="a-form a-form--wide" novalidate>
                @csrf
                <div class="t-field">
                    <label for="nuevo-aviso" class="g-label">Aviso <span class="t-req">(obligatorio)</span></label>
                    <select id="nuevo-aviso" name="kind" class="g-select" aria-required="true"
                            @if ($errors->has('kind')) aria-invalid="true" aria-describedby="nuevo-aviso-error" @endif>
                        <option value="">Elige un aviso…</option>
                        @foreach ($kinds as $kind => $label)
                            <option value="{{ $kind }}" @selected(old('kind') === $kind)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @if ($errors->has('kind'))
                        <p id="nuevo-aviso-error" role="alert" class="t-error">{{ $errors->first('kind') }}</p>
                    @endif
                </div>
                <div class="t-field">
                    <label for="nuevo-destinatario-correo" class="g-label">Correo <span class="t-req">(obligatorio)</span></label>
                    <input id="nuevo-destinatario-correo" name="email" type="email" value="{{ is_string(old('email')) ? old('email') : '' }}" maxlength="190" autocomplete="off"
                           class="g-input" aria-required="true"
                           @if ($errors->has('email')) aria-invalid="true" aria-describedby="nuevo-destinatario-correo-error" @endif>
                    @if ($errors->has('email'))
                        <p id="nuevo-destinatario-correo-error" role="alert" class="t-error">{{ $errors->first('email') }}</p>
                    @endif
                </div>
                <div class="t-field">
                    <label for="nuevo-destinatario-usuario" class="g-label">Usuario vinculado (opcional)</label>
                    <select id="nuevo-destinatario-usuario" name="user_id" class="g-select" aria-describedby="nuevo-destinatario-usuario-ayuda{{ $errors->has('user_id') ? ' nuevo-destinatario-usuario-error' : '' }}"
                            @if ($errors->has('user_id')) aria-invalid="true" @endif>
                        <option value="">Sin usuario</option>
                        @foreach ($users as $user)
                            <option value="{{ $user->id }}" @selected(is_scalar(old('user_id')) && (string) old('user_id') === (string) $user->id)>{{ $user->name }} ({{ $user->email }})</option>
                        @endforeach
                    </select>
                    <p id="nuevo-destinatario-usuario-ayuda" class="t-count">Si lo vinculas, las respuestas por correo enviadas desde esta dirección se registran como comentarios de ese usuario (mientras pueda iniciar sesión). Vincula solo direcciones que sean de esa persona.</p>
                    @if ($errors->has('user_id'))
                        <p id="nuevo-destinatario-usuario-error" role="alert" class="t-error">{{ $errors->first('user_id') }}</p>
                    @endif
                </div>
                <div class="t-field">
                    <div class="t-check__row">
                        <input id="nuevo-destinatario-confirmar" name="confirm_link" type="checkbox" value="1" @checked(old('confirm_link') === '1')
                               aria-describedby="nuevo-destinatario-confirmar-ayuda{{ $errors->has('confirm_link') ? ' nuevo-destinatario-confirmar-error' : '' }}"
                               @if ($errors->has('confirm_link')) aria-invalid="true" @endif>
                        <label for="nuevo-destinatario-confirmar">Solo si la dirección no es del usuario elegido: entiendo que cualquiera con acceso a este buzón podrá comentar como este usuario</label>
                    </div>
                    <p id="nuevo-destinatario-confirmar-ayuda" class="t-count">No hace falta si la dirección es el correo del usuario o el de una de sus identidades. Una dirección ya vinculada a otro usuario no se puede vincular.</p>
                    @if ($errors->has('confirm_link'))
                        <p id="nuevo-destinatario-confirmar-error" role="alert" class="t-error">{{ $errors->first('confirm_link') }}</p>
                    @endif
                </div>
                <button type="submit" class="g-btn g-btn--primary">Agregar destinatario</button>
            </form>
        </section>
    </div>
</x-admin.shell>
