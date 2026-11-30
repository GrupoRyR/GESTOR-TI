@props(['app', 'correction', 'people', 'unassigned' => false])
{{--
    Changes the responsible of one correction: a compact select of the catalog of people ("Sin responsable" included) and
    a button. Works without JavaScript.
    - $unassigned: the correction has nobody yet, so the form is shown inline as "Asignar a…" + "Asignar".
    - Otherwise it is the body of the "Cambiar" disclosure (see responsible-control): "Guardar".
    A name the correction already has that is not in the catalog (old data) stays selectable.
--}}
@php
    $current = is_string($correction->assignee_name) && $correction->assignee_name !== '' ? $correction->assignee_name : '';
    $inList = $current === '' || in_array(mb_strtolower($current), array_map('mb_strtolower', $people), true);
    $about = \Illuminate\Support\Str::limit($correction->description, 60);
@endphp
<form method="POST" action="{{ route('apps.corrections.assign', [$app, $correction->id]) }}" class="t-pick">
    @csrf
    @method('PUT')
    <label for="responsable-{{ $correction->id }}" class="sr-only">Responsable de: {{ $about }}</label>
    <select id="responsable-{{ $correction->id }}" name="assignee_name" class="g-select">
        @if ($unassigned)
            <option value="" selected>Asignar a…</option>
        @else
            <option value="" @selected($current === '')>Sin responsable</option>
        @endif
        @unless ($inList)
            <option value="{{ $current }}" selected>{{ $current }} (actual, fuera de la lista)</option>
        @endunless
        @foreach ($people as $person)
            <option value="{{ $person }}" @selected(mb_strtolower($current) === mb_strtolower($person))>{{ $person }}</option>
        @endforeach
    </select>
    <button type="submit" class="g-btn">{{ $unassigned ? 'Asignar' : 'Guardar' }}<span class="sr-only">: {{ $about }}</span></button>
</form>
