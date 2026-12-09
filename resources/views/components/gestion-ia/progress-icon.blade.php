@props(['name'])
{{-- G6b: the small line icons of the progress board (approved mockup), decoration beside a word, never alone. --}}
@switch($name)
    @case('good')
        <svg class="t-ico" data-icon="good" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        @break
    @case('warn')
        <svg class="t-ico" data-icon="warn" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
        @break
    @case('crit')
        <svg class="t-ico" data-icon="crit" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 3h8l5 5v8l-5 5H8l-5-5V8z"/><path d="M8.5 12h7"/></svg>
        @break
    @case('pending')
        <svg class="t-ico" data-icon="pending" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="8"/></svg>
        @break
    @case('in_progress')
        <svg class="t-ico" data-icon="in_progress" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="8"/><path d="M12 4a8 8 0 0 1 0 16z" fill="currentColor"/></svg>
        @break
    @case('done')
        <svg class="t-ico" data-icon="done" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="8"/><path d="M8 12l3 3 5-6"/></svg>
        @break
    @case('user')
        <svg class="t-ico" data-icon="user" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21a8 8 0 0 1 16 0"/></svg>
        @break
    @case('coordinator')
        <svg class="t-ico" data-icon="coordinator" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/></svg>
        @break
    @case('office')
        <svg class="t-ico" data-icon="office" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 21V6l8-3 8 3v15M9 21v-5h6v5M8 9h1M15 9h1M8 13h1M15 13h1"/></svg>
        @break
    @case('external')
        <svg class="t-ico" data-icon="external" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18a14 14 0 0 1 0-18"/></svg>
        @break
    @case('task')
        <svg class="t-ico" data-icon="task" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h9"/></svg>
        @break
    @case('date')
        <svg class="t-ico" data-icon="date" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="4" y="5" width="16" height="16" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/></svg>
        @break
    @case('back')
        <svg class="t-ico" data-icon="back" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M15 6l-6 6 6 6"/></svg>
        @break
@endswitch
