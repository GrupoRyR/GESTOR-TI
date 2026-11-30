{{--
    B4 Roles del proyecto (Admin only): choose a project, add a role (the one orange of the screen), then per role a folding
    card with the approver mark, «Añadir persona» (name and Microsoft e-mail) and the trash of each person and of the role.
    Without JavaScript every trash is a disclosure with its own two-step confirmation; with it, the page's single dialog
    (detail.js, `data-detail`) confirms instead. A refused form reopens itself with its errors. Everything is printed with
    {{ }}; role names that came from a deployment record are data too.
--}}
@php
    $roleBag = $errors->getBag('rol');
    $roleOld = old('form') === 'rol';
@endphp
<x-gestion-ia.shell title="Roles del proyecto" current="roles" data-detail>
    <section class="g-banner t-ia-head" aria-label="Proyecto y nuevo rol">
        @if ($app === null)
            <div class="vd-panel t-pad">
                <p class="t-sum">Aún no hay aplicaciones. Crea una en el portafolio para darle roles.</p>
            </div>
        @else
            <form method="GET" action="{{ route('gestion-ia.roles.index') }}" class="t-row t-proj-row">
                <div class="t-proj">
                    <label for="proyecto" class="g-label">Proyecto</label>
                    <select id="proyecto" name="app" class="g-select">
                        @foreach ($apps as $option)
                            <option value="{{ $option->code }}" @selected($option->is($app))>{{ $option->name }} ({{ $option->code }})</option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="g-btn t-sm">Ver roles</button>
            </form>

            <details class="t-add" id="nuevo-rol" @if ($roleBag->any()) open @endif>
                <summary class="g-btn g-btn--primary list-none [&::-webkit-details-marker]:hidden"><span aria-hidden="true">+&nbsp;</span>Añadir rol</summary>
                <form method="POST" action="{{ route('gestion-ia.roles.store') }}" class="t-comment-form vd-panel" novalidate>
                    @csrf
                    <input type="hidden" name="form" value="rol">
                    <input type="hidden" name="app" value="{{ $app->code }}">
                    <div class="t-field-stack">
                        <label for="rol-nombre" class="g-label">Nombre del rol <span class="t-req">(obligatorio)</span></label>
                        <input id="rol-nombre" name="name" type="text" maxlength="{{ \App\Models\ProjectRole::MAX_NAME }}" class="g-input" aria-required="true" autocomplete="off"
                               value="{{ $roleOld && is_string(old('name')) ? old('name') : '' }}" placeholder="Por ejemplo: jefe de cobranza"
                               @if ($roleBag->has('name')) aria-invalid="true" aria-describedby="rol-nombre-error" @endif>
                        @if ($roleBag->has('name'))
                            <p id="rol-nombre-error" role="alert" class="t-error">{{ $roleBag->first('name') }}</p>
                        @endif
                    </div>
                    <label class="t-check">
                        <input type="checkbox" name="is_approver" value="1" @checked($roleOld && old('is_approver') === '1')>
                        <span>Es el aprobador del área: aprueba las solicitudes de su equipo. Solo un rol por proyecto; si otro lo era, deja de serlo.</span>
                    </label>
                    <button type="submit" class="g-btn g-btn--primary self-start">Añadir rol</button>
                </form>
            </details>
        @endif
    </section>

    @if ($app !== null)
        @if ($roles->isEmpty())
            <section class="g-card">
                <div class="vd-panel t-pad t-empty-note">
                    <p class="t-sum">{{ $app->name }} aún no tiene roles.</p>
                    <p class="t-by2">Usa «Añadir rol» arriba. Los roles que nombre un despliegue de esta aplicación aparecen aquí solos, sin personas.</p>
                </div>
            </section>
        @else
            <div class="flex flex-col gap-4">
                @foreach ($roles as $role)
                    @php
                        $bag = $errors->getBag('persona'.$role->id);
                        $mine = old('form') === 'persona'.$role->id;
                        $count = $role->members->count();
                        $open = $bag->any() || $count === 0 || $roles->count() <= 3;
                    @endphp
                    <details class="g-card t-fold-card" id="rol-{{ $role->id }}" @if ($open) open @endif>
                        <summary>
                            <x-tracker.icon-chevron />
                            <h2 class="t-fold-card__title">{{ $role->name }} <span class="t-col__count cifras">{{ $count }}</span></h2>
                            @if ($role->is_approver)
                                <span class="g-pill good">Aprobador</span>
                            @endif
                            <span class="t-fold-card__peek">{{ $count === 1 ? '1 persona' : $count.' personas' }}</span>
                        </summary>
                        <div class="t-fold-card__body">
                            <p class="t-by2">Clave en los registros de despliegue: <span class="t-code-ver">{{ $role->key }}</span></p>
                            <div class="t-fold-actions">
                                <details class="t-add" @if ($bag->any()) open @endif>
                                    <summary class="g-btn t-sm list-none [&::-webkit-details-marker]:hidden"><span aria-hidden="true">+&nbsp;</span>Añadir persona<span class="sr-only"> a {{ $role->name }}</span></summary>
                                    <form method="POST" action="{{ route('gestion-ia.roles.members.store', $role->id) }}" class="t-comment-form vd-panel" novalidate>
                                        @csrf
                                        <input type="hidden" name="form" value="persona{{ $role->id }}">
                                        <div class="t-form-grid">
                                            <div class="t-field-stack">
                                                <label class="g-label" for="persona-{{ $role->id }}-nombre">Nombre <span class="t-req">(obligatorio)</span></label>
                                                <input id="persona-{{ $role->id }}-nombre" name="name" type="text" maxlength="{{ \App\Models\ProjectRoleMember::MAX_NAME }}" class="g-input" aria-required="true" autocomplete="off"
                                                       value="{{ $mine && is_string(old('name')) ? old('name') : '' }}"
                                                       @if ($bag->has('name')) aria-invalid="true" aria-describedby="persona-{{ $role->id }}-nombre-error" @endif>
                                                @if ($bag->has('name'))
                                                    <p id="persona-{{ $role->id }}-nombre-error" role="alert" class="t-error">{{ $bag->first('name') }}</p>
                                                @endif
                                            </div>
                                            <div class="t-field-stack">
                                                <label class="g-label" for="persona-{{ $role->id }}-correo">Correo de Microsoft <span class="t-req">(obligatorio)</span></label>
                                                <input id="persona-{{ $role->id }}-correo" name="email" type="email" maxlength="{{ \App\Models\ProjectRoleMember::MAX_EMAIL }}" class="g-input" aria-required="true" autocomplete="off"
                                                       value="{{ $mine && is_string(old('email')) ? old('email') : '' }}" placeholder="nombre@empresa.com"
                                                       @if ($bag->has('email')) aria-invalid="true" aria-describedby="persona-{{ $role->id }}-correo-error" @endif>
                                                @if ($bag->has('email'))
                                                    <p id="persona-{{ $role->id }}-correo-error" role="alert" class="t-error">{{ $bag->first('email') }}</p>
                                                @endif
                                            </div>
                                        </div>
                                        <p class="t-count">Entra con esa cuenta de Microsoft y verá las pruebas de este rol.</p>
                                        <button type="submit" class="g-btn self-start">Añadir persona</button>
                                    </form>
                                </details>
                                <form method="POST" action="{{ route('gestion-ia.roles.approver', $role->id) }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="approver" value="{{ $role->is_approver ? '0' : '1' }}">
                                    <button type="submit" class="g-btn t-sm">{{ $role->is_approver ? 'Quitar aprobador' : 'Marcar como aprobador' }}<span class="sr-only"> {{ $role->name }}</span></button>
                                </form>
                                <details class="t-confirm-wrap t-trash-wrap t-role-del-wrap">
                                    <summary class="g-btn t-sm t-role-del list-none [&::-webkit-details-marker]:hidden"><x-tracker.icon-trash />Eliminar rol<span class="sr-only"> {{ $role->name }}</span></summary>
                                    <form method="POST" action="{{ route('gestion-ia.roles.destroy', $role->id) }}" class="t-confirm"
                                          data-confirm-title="¿Eliminar este rol?" data-confirm-quote="{{ $role->name }}" data-confirm-label="Eliminar rol"
                                          data-confirm-text="Sus {{ $count }} {{ $count === 1 ? 'persona deja' : 'personas dejan' }} de ver sus pruebas. Las pruebas de este rol quedan «sin rol». Quedará registrado en el historial.">
                                        @csrf
                                        @method('DELETE')
                                        <p>¿Eliminar el rol «{{ $role->name }}»? Sus personas dejan de ver sus pruebas y sus pruebas quedan «sin rol».</p>
                                        <div class="t-confirm__row">
                                            <button type="submit" class="g-btn t-danger">Eliminar rol</button>
                                            <button type="button" class="g-btn" data-cancel hidden>Conservar</button>
                                        </div>
                                    </form>
                                </details>
                            </div>

                            @if ($count === 0)
                                <p class="t-note">Este rol aún no tiene personas.</p>
                            @else
                                <ul class="t-list" aria-label="Personas de {{ $role->name }}">
                                    @foreach ($role->members as $member)
                                        @php
                                            $initials = collect(preg_split('/\s+/u', trim($member->name)))->filter()->take(2)
                                                ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('') ?: '?';
                                        @endphp
                                        <li class="vd-fila t-member">
                                            <span class="t-avatar" aria-hidden="true">{{ $initials }}</span>
                                            <span class="t-member__id"><span class="t-member__name">{{ $member->name }}</span><span class="t-member__mail">{{ $member->email }}</span></span>
                                            <details class="t-confirm-wrap t-trash-wrap">
                                                <summary class="g-btn t-trash list-none [&::-webkit-details-marker]:hidden" title="Quitar del rol">
                                                    <x-tracker.icon-trash />
                                                    <span class="sr-only">Quitar a {{ $member->name }} de {{ $role->name }}</span>
                                                </summary>
                                                <form method="POST" action="{{ route('gestion-ia.roles.members.destroy', [$role->id, $member->id]) }}" class="t-confirm"
                                                      data-confirm-title="¿Quitar a esta persona del rol?" data-confirm-quote="{{ $member->name }} · {{ $role->name }}" data-confirm-label="Quitar"
                                                      data-confirm-text="Dejará de ver las pruebas de este rol. Quedará registrado en el historial.">
                                                    @csrf
                                                    @method('DELETE')
                                                    <p>¿Quitar a {{ $member->name }} de «{{ $role->name }}»? Dejará de ver las pruebas de este rol.</p>
                                                    <div class="t-confirm__row">
                                                        <button type="submit" class="g-btn t-danger">Quitar</button>
                                                        <button type="button" class="g-btn" data-cancel hidden>Conservar</button>
                                                    </div>
                                                </form>
                                            </details>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    </details>
                @endforeach
            </div>
        @endif
    @endif

    <x-tracker.confirm-dialog />
</x-gestion-ia.shell>
