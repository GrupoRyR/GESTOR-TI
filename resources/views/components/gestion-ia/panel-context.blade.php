@props(['context'])
{{-- The panel's context (`modo`, `origen`) as hidden fields of a form, so its answer stays in the same frame and window. --}}
@foreach ($context->parameters() as $name => $value)
    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
@endforeach
