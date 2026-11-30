<x-admin.shell title="Actividad" current="activity" lead="Cambios de administración registrados con quién los hizo: vínculos, roles, destinatarios, tenants y ajustes. Solo lectura.">
    @if ($entries === [])
        <p class="a-empty">Todavía no hay actividad de administración.</p>
    @else
        <ul role="list" class="a-list">
            @foreach ($entries as $entry)
                <li data-activity-row="{{ $entry['id'] }}" class="a-item">
                    <div class="a-item__main">
                        <p class="a-item__title">
                            {{ $entry['title'] }}
                            <span class="g-pill">{{ $entry['subject'] }}</span>
                        </p>
                        <p class="t-count">
                            {{ $entry['at'] }} · {{ $entry['actor'] }} · <span>{{ $entry['channel'] }}</span>
                        </p>
                        @if ($entry['summary'] !== [])
                            <ul role="list" class="a-sublist-plain">
                                @foreach ($entry['summary'] as $line)
                                    <li class="break-all">{{ $line }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($total > count($entries))
            <p class="t-count">Se muestran las {{ count($entries) }} más recientes de {{ $total }}.</p>
        @endif
    @endif
</x-admin.shell>
