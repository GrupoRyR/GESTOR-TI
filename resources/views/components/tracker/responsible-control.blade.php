@props(['app', 'correction', 'people', 'pick' => false])
{{--
    The responsible of one correction.
    - Somebody is assigned and who is reading may pick ($pick): ONE disclosure whose summary is the chip (initials and
      name) plus the word "Cambiar"; the picker opens under it. Nothing else takes space until it is opened.
    - Nobody is assigned and who is reading may pick: the compact picker inline ("Asignar a…" and "Asignar").
    - Otherwise (a reader, or a finished item): the chip alone, or "Sin asignar".
    Everything is plain text for {{ }}; the initials are decoration (aria-hidden), the name is read as text.
--}}
@php
    $name = is_string($correction->assignee_name) && $correction->assignee_name !== '' ? $correction->assignee_name : '';
    $initials = collect(preg_split('/\s+/u', trim($name)))->filter()->take(2)
        ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    $about = \Illuminate\Support\Str::limit($correction->description, 60);
@endphp
@if ($name === '' && $pick)
    <x-tracker.assign-form :app="$app" :correction="$correction" :people="$people" unassigned />
@elseif ($name === '')
    <span class="t-who t-who--none">Sin asignar</span>
@elseif ($pick)
    <details class="t-who-edit">
        <summary class="t-who-sum list-none [&::-webkit-details-marker]:hidden"><span class="t-who"><span class="t-av" aria-hidden="true">{{ $initials }}</span><span class="t-who__name"><span class="sr-only">Responsable: </span>{{ $name }}</span></span><span class="t-who-sum__word">Cambiar<span class="sr-only"> responsable de «{{ $about }}»</span></span></summary>
        <x-tracker.assign-form :app="$app" :correction="$correction" :people="$people" />
    </details>
@else
    <span class="t-who"><span class="t-av" aria-hidden="true">{{ $initials }}</span><span class="t-who__name"><span class="sr-only">Responsable: </span>{{ $name }}</span></span>
@endif
