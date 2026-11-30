@props(['tone' => 'danger'])
{{--
    The ONE confirmation dialog of the detail page (a native <dialog>, opened with showModal()). It is empty and closed
    until detail.js fills it from the `data-confirm-*` attributes of the form the person asked to submit: title, the
    quoted name, an optional sentence and the confirm button's label. Without JavaScript nothing here is used: the trash
    buttons are disclosures that show their own two-step confirmation. Nothing from the page is printed unescaped.
    `tone`: `danger` (default, deletions) or `primary` (G4b «Hecho»: a non-destructive, final action; the orange pill is
    then that screen's one orange).
--}}
<dialog id="confirmar" class="t-dialog" aria-labelledby="confirmar-titulo" data-confirm-dialog>
    <form method="dialog" class="t-dialog__body">
        <h2 class="t-dialog__title" id="confirmar-titulo"></h2>
        <p class="t-dialog__quote" data-confirm-quote></p>
        <p class="t-dialog__text" data-confirm-text>No se puede deshacer. Quedará registrado en el historial.</p>
        <div class="t-dialog__row">
            <button type="submit" value="cancel" class="g-btn" autofocus>Cancelar</button>
            <button type="submit" value="confirm" @class(['g-btn', 't-danger' => $tone !== 'primary', 'g-btn--primary' => $tone === 'primary']) data-confirm-button>Eliminar</button>
        </div>
    </form>
</dialog>
