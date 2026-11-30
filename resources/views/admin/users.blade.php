@use('App\Enums\UserRole')
<x-admin.shell title="Usuarios" current="users" lead="Crea usuarios y cambia sus roles. El acceso con Microsoft se vincula en Identidades.">
    <div class="flex flex-col gap-8">
        <section aria-labelledby="usuarios-titulo" class="flex flex-col gap-3">
            <h2 id="usuarios-titulo" class="a-h2">
                Usuarios
                <span class="g-pill">{{ $total }}</span>
            </h2>
            <p class="t-count">Para quitar el acceso a una persona, desvincula sus identidades en <a href="{{ route('admin.identities.index') }}" class="t-app__link">Identidades</a>. La etiqueta verde significa que tiene una identidad con tenant autorizado.</p>

            {{-- Folded: the list is the work here. It opens by itself when the form was refused, so the errors are not hidden. --}}
            <details class="t-add" id="nuevo-usuario"{{ $errors->hasAny(['name', 'email', 'role']) ? ' open' : '' }}>
                <summary class="g-btn g-btn--primary list-none [&::-webkit-details-marker]:hidden"><span aria-hidden="true">+&nbsp;</span>Crear usuario</summary>
                <p class="t-count">Sin contraseña: entra con Microsoft. Después vincula su cuenta en <a href="{{ route('admin.identities.index') }}" class="t-app__link">Identidades</a>; la empresa se toma de esa cuenta.</p>
                <form method="POST" action="{{ route('admin.users.store') }}" class="a-form a-form--wide" novalidate>
                    @csrf
                    <div class="t-field">
                        <label for="nuevo-nombre" class="g-label">Nombre <span class="t-req">(obligatorio)</span></label>
                        <input id="nuevo-nombre" name="name" type="text" value="{{ is_string(old('name')) ? old('name') : '' }}" maxlength="255" autocomplete="off"
                               class="g-input" aria-required="true"
                               @if ($errors->has('name')) aria-invalid="true" aria-describedby="nuevo-nombre-error" @endif>
                        @if ($errors->has('name'))
                            <p id="nuevo-nombre-error" role="alert" class="t-error">{{ $errors->first('name') }}</p>
                        @endif
                    </div>
                    <div class="t-field">
                        <label for="nuevo-correo" class="g-label">Correo <span class="t-req">(obligatorio)</span></label>
                        <input id="nuevo-correo" name="email" type="email" value="{{ is_string(old('email')) ? old('email') : '' }}" maxlength="190" autocomplete="off"
                               class="g-input" aria-required="true"
                               @if ($errors->has('email')) aria-invalid="true" aria-describedby="nuevo-correo-error" @endif>
                        @if ($errors->has('email'))
                            <p id="nuevo-correo-error" role="alert" class="t-error">{{ $errors->first('email') }}</p>
                        @endif
                    </div>
                    <div class="t-field">
                        <label for="nuevo-rol" class="g-label">Rol <span class="t-req">(obligatorio)</span></label>
                        <select id="nuevo-rol" name="role" class="g-select" aria-required="true" aria-describedby="nuevo-rol-ayuda{{ $errors->has('role') ? ' nuevo-rol-error' : '' }}"
                                @if ($errors->has('role')) aria-invalid="true" @endif>
                            <option value="">Elige un rol…</option>
                            @foreach ($roles as $role)
                                <option value="{{ $role->value }}" @selected(old('role') === $role->value)>{{ $role->label() }}</option>
                            @endforeach
                        </select>
                        <p id="nuevo-rol-ayuda" class="t-count">Administrador gestiona esta área; Gerencia crea y edita aplicaciones; Responsable edita las suyas; Lector solo consulta.</p>
                        @if ($errors->has('role'))
                            <p id="nuevo-rol-error" role="alert" class="t-error">{{ $errors->first('role') }}</p>
                        @endif
                    </div>
                    <button type="submit" class="g-btn g-btn--primary">Crear usuario</button>
                </form>
            </details>

            <form method="GET" action="{{ route('admin.users.index') }}" role="search" class="a-search">
                <div class="t-field">
                    <label for="buscar-usuario" class="g-label">Buscar por nombre o correo</label>
                    <input id="buscar-usuario" name="q" type="search" value="{{ $term }}" maxlength="100" class="g-input" autocomplete="off">
                </div>
                <button type="submit" class="g-btn">Buscar</button>
                @if ($term !== '')
                    <a href="{{ route('admin.users.index') }}" class="g-btn">Quitar búsqueda</a>
                @endif
            </form>

            @if ($users->isEmpty())
                <p class="a-empty">
                    @if ($term !== '')
                        No hay usuarios que coincidan con «{{ $term }}».
                    @else
                        Todavía no hay usuarios.
                    @endif
                </p>
            @else
                <ul role="list" class="a-list">
                    @foreach ($users as $user)
                        @php
                            $bag = $errors->getBag('usuario-'.$user->id);
                            $isMe = $user->id === $currentUserId;
                            $canSignIn = isset($signable[$user->id]);
                            // The raw column: a stored value that is not a role must not break the page.
                            $current = UserRole::tryFrom((string) $user->getRawOriginal('role'));
                        @endphp
                        <li id="usuario-{{ $user->id }}" data-user-row class="a-item">
                            <div class="a-item__main">
                                <p class="a-item__title">
                                    {{ $user->name }}
                                    <span class="g-pill">{{ $current?->label() ?? 'Sin rol' }}</span>
                                    @if ($isMe)
                                        <span class="g-pill">Tú</span>
                                    @endif
                                </p>
                                <dl class="t-facts a-facts">
                                    <div><dt>Correo</dt><dd class="break-all">{{ $user->email }}</dd></div>
                                    <div><dt>Empresa</dt><dd>{{ $user->company?->name ?? 'Sin empresa todavía' }} <span class="t-count">(sigue a la identidad con la que entra; no se edita)</span></dd></div>
                                    <div><dt>Identidades</dt><dd>{{ $user->identities_count === 1 ? '1 identidad' : $user->identities_count.' identidades' }}</dd></div>
                                    @if ($linkedRecipients->has($user->id))
                                        <div>
                                            <dt>Destinatarios vinculados</dt>
                                            <dd>
                                                <ul role="list" class="a-sublist-plain">
                                                    @foreach ($linkedRecipients->get($user->id) as $linked)
                                                        <li class="break-all">{{ $linked->email }} · {{ $kindLabels[$linked->kind] ?? $linked->kind }} ({{ $linked->active ? 'activo' : 'inactivo' }})</li>
                                                    @endforeach
                                                </ul>
                                                <span class="t-count">Quien controle estos buzones puede comentar como este usuario respondiendo por correo. <a href="{{ route('admin.recipients.index') }}" class="t-app__link">Ver destinatarios</a></span>
                                            </dd>
                                        </div>
                                    @endif
                                </dl>
                                <p class="a-states">
                                    <span class="g-pill {{ $canSignIn ? 'good' : 'warn' }}">{{ $canSignIn ? 'Puede iniciar sesión' : 'Sin acceso' }}</span>
                                </p>
                            </div>
                            <div class="a-item__actions">
                                @if ($isMe)
                                    <p class="t-count">No puedes cambiar tu propio rol: pídelo a otra persona administradora.</p>
                                @else
                                    {{-- On demand: a link-like summary opens the picker; a refused change opens it by itself. --}}
                                    <details class="t-role-edit"{{ $bag->has('role') ? ' open' : '' }}>
                                        <summary class="t-link list-none [&::-webkit-details-marker]:hidden">Cambiar rol<span class="sr-only"> de {{ $user->name }}</span></summary>
                                        <form method="POST" action="{{ route('admin.users.role.update', $user->id) }}" class="t-pick">
                                            @csrf
                                            @method('PUT')
                                            <label for="rol-{{ $user->id }}" class="sr-only">Rol de {{ $user->name }}</label>
                                            <select id="rol-{{ $user->id }}" name="role" class="g-select" aria-required="true"
                                                    @if ($bag->has('role')) aria-invalid="true" aria-describedby="rol-{{ $user->id }}-error" @endif>
                                                @foreach ($roles as $role)
                                                    <option value="{{ $role->value }}" @selected($current === $role)>{{ $role->label() }}</option>
                                                @endforeach
                                            </select>
                                            <button type="submit" class="g-btn">Guardar<span class="sr-only"> el rol de {{ $user->name }}</span></button>
                                        </form>
                                        @if ($bag->has('role'))
                                            <p id="rol-{{ $user->id }}-error" role="alert" class="t-error">{{ $bag->first('role') }}</p>
                                        @endif
                                    </details>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($total > $users->count())
                    <p class="t-count">Se muestran los primeros {{ $users->count() }} de {{ $total }}. Usa la búsqueda para encontrar al resto.</p>
                @endif
            @endif
        </section>
    </div>
</x-admin.shell>
