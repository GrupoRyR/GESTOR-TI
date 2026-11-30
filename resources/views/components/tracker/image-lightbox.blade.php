{{--
    The full-screen viewer of a correction's picture: ONE native <dialog> per page (the page prints it only when some
    correction has a picture). It stays closed, so it is invisible and inert without JavaScript, where the thumbnail is
    a link to the image instead. The script of T29 opens it with showModal(), puts the picture and its description in the
    <img> and the title, closes it with the "Cerrar" button (a `method="dialog"` form), Esc or a click on the ground, and
    gives the focus back to the thumbnail. The <img> has no src until then, so it requests nothing.
--}}
<dialog class="t-lightbox" id="lightbox" aria-labelledby="lightbox-title">
    <form method="dialog" class="t-lightbox__bar">
        <p class="t-lightbox__title" id="lightbox-title">Imagen adjunta</p>
        <button type="submit" class="g-btn t-lightbox__close"><svg class="t-lightbox__x" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>Cerrar<span class="sr-only"> la imagen</span></button>
    </form>
    <div class="t-lightbox__stage"><img class="t-lightbox__img" alt=""></div>
</dialog>
