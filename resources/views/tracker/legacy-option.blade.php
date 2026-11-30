{{-- The stored value is outside the enum: keep it as the selected option, so a plain save does not rewrite it. --}}
@if (isset($legacy[$key]))
    <option value="{{ $legacy[$key] }}" @selected($chosen($key, $legacy[$key]))>Valor actual: «{{ $legacy[$key] }}» (no válido)</option>
@endif
