<x-admin.shell title="Administración" current="home" lead="Usuarios, acceso, empresas y avisos por correo. Solo para administradores.">
    <ul role="list" class="a-tiles">
        <li>
            <a href="{{ route('admin.users.index') }}" class="g-card a-tile">
                <span class="a-tile__title">Usuarios</span>
                <span class="a-tile__text">
                    {{ $usersCount === 1 ? '1 usuario' : $usersCount.' usuarios' }}.
                    Crea usuarios y cambia sus roles.
                </span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.identities.index') }}" class="g-card a-tile">
                <span class="a-tile__title">Identidades</span>
                <span class="a-tile__text">
                    @if ($pendingRequests > 0)
                        {{ $pendingRequests === 1 ? '1 solicitud pendiente' : $pendingRequests.' solicitudes pendientes' }} de vincular.
                    @else
                        No hay solicitudes pendientes.
                    @endif
                    Vincula cuentas de Microsoft a usuarios.
                </span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.companies.index') }}" class="g-card a-tile">
                <span class="a-tile__title">Empresas y tenants</span>
                <span class="a-tile__text">
                    @if ($companiesWithoutTenant > 0)
                        {{ $companiesWithoutTenant === 1 ? '1 empresa sin tenant' : $companiesWithoutTenant.' empresas sin tenant' }}: nadie puede iniciar sesión con ella.
                    @else
                        Todas las empresas tienen tenant.
                    @endif
                    Define qué tenants de Microsoft pueden entrar.
                </span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.recipients.index') }}" class="g-card a-tile">
                <span class="a-tile__title">Destinatarios</span>
                <span class="a-tile__text">
                    @if ($kindsWithoutRecipients > 0)
                        {{ $kindsWithoutRecipients === 1 ? '1 aviso sin destinatarios activos' : $kindsWithoutRecipients.' avisos sin destinatarios activos' }}: nadie lo recibirá.
                    @else
                        Cada aviso tiene destinatarios activos.
                    @endif
                    Quién recibe el aviso de aplicación nueva y el resumen diario.
                </span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.deliveries.index') }}" class="g-card a-tile">
                <span class="a-tile__title">Envíos</span>
                <span class="a-tile__text">
                    @if ($failedDeliveries > 0)
                        {{ $failedDeliveries === 1 ? '1 correo fallido' : $failedDeliveries.' correos fallidos' }}.
                    @else
                        Ningún correo fallido.
                    @endif
                    Estado de la bandeja de salida y hora del resumen diario.
                </span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.inbound.index') }}" class="g-card a-tile">
                <span class="a-tile__title">Respuestas</span>
                <span class="a-tile__text">
                    {{ $inboundWeek === 1 ? '1 mensaje' : $inboundWeek.' mensajes' }} en los últimos 7 días.
                    Qué pasó con las respuestas por correo.
                </span>
            </a>
        </li>
        <li>
            <a href="{{ route('admin.activity.index') }}" class="g-card a-tile">
                <span class="a-tile__title">Actividad</span>
                <span class="a-tile__text">Los últimos cambios de administración y quién los hizo.</span>
            </a>
        </li>
    </ul>
</x-admin.shell>
