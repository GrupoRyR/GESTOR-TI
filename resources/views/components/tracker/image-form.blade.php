@props(['app', 'correction', 'about'])
{{--
    Adds the picture of a correction, or puts a new one in place of the one it has ("Cambiar imagen"). A small multipart
    form to the attach-or-replace route: the drop zone and "Subir imagen". "Cancelar" is revealed by header.js and just
    closes the disclosure this form sits in (the same `data-cancel` wiring as "Conservar"); without JavaScript the
    summary of that disclosure closes it.
--}}
<form method="POST" action="{{ route('apps.corrections.image.store', [$app, $correction->id]) }}" enctype="multipart/form-data" class="t-img-form">
    @csrf
    <x-tracker.image-zone :about="$about" />
    <div class="t-confirm__row">
        <button type="submit" class="g-btn g-btn--primary">Subir imagen<span class="sr-only">: {{ $about }}</span></button>
        <button type="button" class="g-btn" data-cancel hidden>Cancelar</button>
    </div>
</form>
