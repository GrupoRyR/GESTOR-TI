@props(['name', 'label', 'value' => '', 'type' => 'text', 'required' => false, 'hint' => null, 'wide' => false])
@php
    // Ids are derived from the field name, so they are unique per page; the
    // error and hint ids exist only when their element is rendered.
    $id = 'campo-'.$name;
    $hasError = $errors->has($name);
    $describedBy = trim(($hint ? $id.'-ayuda ' : '').($hasError ? $id.'-error' : ''));
@endphp
<div @class(['t-field', 't-field--wide' => $wide])>
    <label for="{{ $id }}" class="g-label">{{ $label }}@if ($required) <span class="t-req">(obligatorio)</span>@endif</label>
    @if ($type === 'textarea')
        <textarea id="{{ $id }}" name="{{ $name }}" {{ $attributes->class(['t-textarea']) }} @if ($required) aria-required="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if ($hasError) aria-invalid="true" @endif>{{ $value }}</textarea>
    @elseif ($type === 'select')
        <select id="{{ $id }}" name="{{ $name }}" {{ $attributes->class(['g-select']) }} @if ($required) aria-required="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if ($hasError) aria-invalid="true" @endif>{{ $slot }}</select>
    @else
        <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" value="{{ $value }}" {{ $attributes->class(['g-input']) }} @if ($required) aria-required="true" @endif @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif @if ($hasError) aria-invalid="true" @endif>
    @endif
    @if ($hint)
        <p id="{{ $id }}-ayuda" class="t-count">{{ $hint }}</p>
    @endif
    @if ($hasError)
        <p id="{{ $id }}-error" role="alert" class="t-error">{{ $errors->first($name) }}</p>
    @endif
</div>
