@use('App\Support\Audit\AuditTimeline')
<x-admin.shell title="Identidades" current="identities" lead="Vincula cada cuenta de Microsoft con un usuario del tracker. Nada se vincula por correo: tú eliges el usuario.">
    <div class="flex flex-col gap-8">
        <section aria-labelledby="pendientes-titulo" class="flex flex-col gap-3">
            <h2 id="pendientes-titulo" class="a-h2">
                Solicitudes pendientes
                <span class="g-pill">{{ $pendingTotal }}</span>
            </h2>
            <p class="t-count">Personas de un tenant autorizado que iniciaron sesión y esperan acceso. Al rechazar una solicitud se elimina; si la persona vuelve a entrar, aparecerá otra vez.</p>

            @if ($requests->isEmpty())
                <p class="a-empty">No hay solicitudes pendientes.</p>
            @else
                <ul role="list" class="a-list">
                    @foreach ($requests as $pending)
                        @php
                            $bag = $errors->getBag('solicitud-'.$pending->id);
                            $hasError = $bag->has('user_id');
                        @endphp
                        <li id="solicitud-{{ $pending->id }}" class="a-item">
                            <div class="a-item__main">
                                <p class="a-item__title">{{ $pending->name }}</p>
                                <dl class="t-facts a-facts">
                                    <div><dt>Correo</dt><dd class="break-all">{{ $pending->email }}</dd></div>
                                    <div><dt>Empresa</dt><dd>{{ $pending->company?->name }}</dd></div>
                                    <div><dt>Tenant</dt><dd class="a-code">{{ $pending->tenant_id }}</dd></div>
                                    <div><dt>Última vez</dt><dd>{{ $pending->last_seen_at?->timezone(AuditTimeline::TIMEZONE)->format('d/m/Y H:i') }}</dd></div>
                                </dl>
                            </div>
                            <div class="a-item__actions">
                                <form method="POST" action="{{ route('admin.identities.approve', $pending->id) }}" class="a-form">
                                    @csrf
                                    <div class="t-field">
                                        <label for="usuario-{{ $pending->id }}" class="g-label">Vincular con el usuario</label>
                                        <select id="usuario-{{ $pending->id }}" name="user_id" class="g-select" required aria-required="true"
                                                @if ($hasError) aria-invalid="true" aria-describedby="usuario-{{ $pending->id }}-error" @endif>
                                            <option value="">Elige un usuario…</option>
                                            @foreach ($users as $user)
                                                <option value="{{ $user->id }}">{{ $user->name }} ({{ $user->email }})</option>
                                            @endforeach
                                        </select>
                                        @if ($hasError)
                                            <p id="usuario-{{ $pending->id }}-error" role="alert" class="t-error">{{ $bag->first('user_id') }}</p>
                                        @endif
                                    </div>
                                    <button type="submit" class="g-btn g-btn--primary">Aprobar y vincular<span class="sr-only"> a {{ $pending->email }}</span></button>
                                </form>
                                <x-tracker.confirm-action :action="route('admin.identities.reject', $pending->id)" summary="Rechazar…" confirm="Rechazar solicitud"
                                    :about="'la solicitud de '.$pending->email"
                                    :question="'¿Rechazar la solicitud de '.$pending->email.'? Se elimina la solicitud. Si la persona vuelve a entrar, aparecerá otra vez.'" />
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($pendingTotal > $requests->count())
                    <p class="t-count">Se muestran las {{ $requests->count() }} más recientes de {{ $pendingTotal }}.</p>
                @endif
            @endif
        </section>

        <section aria-labelledby="vinculadas-titulo" class="flex flex-col gap-3">
            <h2 id="vinculadas-titulo" class="a-h2">Identidades vinculadas</h2>
            <p class="t-count">Una identidad «Sin acceso» pertenece a una empresa sin tenant o con otro tenant: no puede iniciar sesión. Al desvincular, la persona vuelve a quedar pendiente la próxima vez que entre. Nunca se quita la última identidad con acceso de un administrador.</p>

            @if ($linked->isEmpty())
                <p class="a-empty">Todavía no hay identidades vinculadas.</p>
            @else
                <ul role="list" class="a-list">
                    @foreach ($linked as $owner)
                        <li class="a-item a-item--stack">
                            <div class="a-item__main">
                                <p class="a-item__title">{{ $owner->name }} <span class="g-pill">{{ $owner->role?->label() }}</span></p>
                                <p class="t-count break-all">{{ $owner->email }}</p>
                            </div>
                            <ul role="list" class="a-sublist">
                                @foreach ($owner->identities as $identity)
                                    @php
                                        $companyTenant = $identity->company?->tenant_id;
                                        $canSignIn = $companyTenant !== null && $companyTenant === $identity->tenant_id;
                                    @endphp
                                    <li id="vinculada-{{ $identity->id }}" class="a-subitem">
                                        <div class="a-item__main">
                                            <p class="break-all font-semibold">{{ $identity->email }}</p>
                                            <p class="t-count">
                                                {{ $identity->company?->name }} ·
                                                <span class="a-code">{{ $identity->tenant_id }}</span>
                                            </p>
                                            <p class="a-states">
                                                <span class="g-pill {{ $canSignIn ? 'good' : 'warn' }}">{{ $canSignIn ? 'Con acceso' : 'Sin acceso' }}</span>
                                                @if ($identity->id === $sessionIdentityId)
                                                    <span class="g-pill">Tu sesión actual</span>
                                                @endif
                                            </p>
                                        </div>
                                        <x-tracker.confirm-action :action="route('admin.identities.unlink', $identity->id)" summary="Desvincular…" confirm="Desvincular identidad"
                                            :about="$identity->email"
                                            :question="'¿Desvincular la identidad '.$identity->email.' de '.$owner->name.'? Esa cuenta de Microsoft dejará de dar acceso; si la persona vuelve a entrar con ella, quedará pendiente otra vez.'" />
                                    </li>
                                @endforeach
                            </ul>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</x-admin.shell>
