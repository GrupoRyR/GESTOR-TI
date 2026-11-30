@props(['event'])
{{-- One entry of the history of an app, as AuditTimeline::describe() words it. Every value is plain text for {{ }}. --}}
<li id="cambio-{{ $event['id'] }}" class="t-event">
    <p class="t-comment__meta">
        <strong>{{ $event['actor'] }}</strong>
        @if ($event['at'])
            <time datetime="{{ $event['at']->toIso8601String() }}">{{ $event['at']->format('d/m/Y H:i') }}</time>
        @endif
    </p>
    <p class="t-event__title">{{ $event['title'] }}</p>
    @if ($event['excerpt'] !== null)
        <p class="t-prose">«{{ $event['excerpt'] }}»</p>
    @endif
    @if ($event['changes'] !== [])
        <ul role="list" class="t-changes">
            @foreach ($event['changes'] as $change)
                <li><strong>{{ $change['label'] }}:</strong> @if ($change['old'] !== null){{ $change['old'] }} → @endif{{ $change['new'] }}</li>
            @endforeach
        </ul>
    @endif
</li>
