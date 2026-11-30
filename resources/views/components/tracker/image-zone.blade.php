@props(['about', 'error' => null, 'labelledby' => null, 'hint' => 'una imagen por corrección'])
{{--
    The place to choose the picture of a correction: the add form and the "Cambiar imagen" / "+ Agregar imagen" forms of
    an item all use this one block (the approved mockup, T26).
    - Without JavaScript it is a plain file picker ("Elegir archivo", the real <input type="file"> sits over the button)
      and one sentence ("Elige una imagen de tu equipo."). Choosing a file and pressing the form's own button is the whole
      flow: the form is multipart and the server decides what a valid picture is.
    - The JavaScript of T29 adds paste (Ctrl+V), drag and drop and a preview. Everything only it can use starts `hidden`
      or empty here, so a page without it shows nothing half-working: the three sentences `.t-drop__fine`, `.t-drop__coarse`
      and `.t-drop__over` (the script un-hides them and hides `.t-drop__plain`), the `.t-drop__file` block (preview, name,
      size and "Quitar" of the chosen file) and the live region. `data-error` is the line of the server's message when
      the file was refused, and the script reuses it for its own checks.
    $about names the target for screen readers; $labelledby (the add form) names the group by the visible label instead.
    Plain text for {{ }}.
--}}
<div class="t-field-stack t-drop-wrap">
    <div @class(['t-drop', 'is-error' => $error]) role="group" @if ($labelledby) aria-labelledby="{{ $labelledby }}" @else aria-label="Adjuntar una imagen" @endif>
        <div class="t-drop__empty">
            <svg class="t-drop__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="1.6"/><path d="M4 18l5-5 4 4 3-3 4 4"/></svg>
            <div class="t-drop__body">
                <p class="t-drop__text"><span class="t-drop__plain">Elige una imagen de tu equipo.</span><span class="t-drop__fine" hidden>Pega con Ctrl+V, arrastra una imagen aquí o elige un archivo.</span><span class="t-drop__coarse" hidden>Elige una imagen de tu galería o toma una foto.</span><span class="t-drop__over" hidden>Suelta la imagen para adjuntarla.</span></p>
                <p class="t-drop__hint">PNG, JPG o WebP · máximo 5 MB · {{ $hint }}.</p>
            </div>
            <label class="g-btn t-drop__pick">Elegir archivo<span class="sr-only"> para {{ $about }}</span>
                <input type="file" name="image" accept="image/png,image/jpeg,image/webp" class="t-drop__input">
            </label>
        </div>
        <div class="t-drop__file" hidden>
            <span class="t-drop__preview"><img alt="Vista previa de la imagen elegida"></span>
            <div class="t-drop__body">
                <p class="t-drop__name" data-name></p>
                <p class="t-drop__hint" data-size></p>
            </div>
            <button type="button" class="t-link" data-clear>Quitar<span class="sr-only"> la imagen elegida</span></button>
        </div>
    </div>
    <p class="t-error" role="alert" data-error{{ $error ? '' : ' hidden' }}>{{ $error }}</p>
    <p class="sr-only" role="status" data-live></p>
</div>
