// The picture of a correction: paste, drag and drop, a preview, and the in-page full-screen viewer. Loaded by header.js
// only on the pages that have a drop zone (`.t-drop`) or a thumbnail link (`a[data-lightbox]`), as a separate chunk.
//
// Everything here is an enhancement. Without this script the zone is a plain file picker inside a multipart form and the
// thumbnail is a link to the image that opens in a new tab: choosing a file and pressing the form's own button is the
// whole flow, and the server decides what a picture is. The script never sends anything by itself.
//
// - Paste (Ctrl+V): a picture on the clipboard goes into the zone of the form or item the focus is in. Text, and
//   anything with no zone to receive it, is left to the browser.
// - Drag and drop: a file dropped on a zone, or on an item card that holds one (the zone opens by itself).
// - The file is put in the real <input type="file"> through a DataTransfer, so the form posts it like a chosen one.
//   The preview is a data URL (the CSP lets the page show `data:` images and nothing else besides its own).
// - The checks (type, 5 MB) say the server's own sentences before anything is uploaded.
// - The viewer is the one native <dialog id="lightbox"> of the page: showModal(), Esc and the "Cerrar" form close it
//   natively; a click on the ground closes it here; the focus goes back to the thumbnail.
//
// setUpCorrectionImages() takes the document and window so tests/js/correction-image.test.mjs can run it on a fake DOM.
// Delegated listeners on the document, so it finds the markup whatever the page does with it. The pure parts are in
// correction-image-core.js.

import {
    MESSAGE_MISSING,
    MESSAGE_PICK_INSTEAD,
    carriesFiles,
    checkFile,
    displayName,
    formatSize,
    imageFromClipboard,
    opensViewer,
    pickDropped,
} from './correction-image-core.js';

const ZONE = '.t-drop';
const FORM = '.t-img-form';
const CARD = 'li.t-correction';
const GROUND_EXCEPTIONS = '.t-lightbox__img, .t-lightbox__close, .t-lightbox__title';
const LONG_LABEL = 'Adjuntar una imagen. Pega con Ctrl+V, arrastra un archivo aquí o usa «Elegir archivo».';

/** The only zone inside `scope`, or null: with none or several there is nowhere sure to put a picture. */
function onlyZone(scope) {
    const zones = scope?.querySelectorAll?.(ZONE) ?? [];

    return zones.length === 1 ? zones[0] : null;
}

/** The zone that gets a picture pasted while `target` has the focus: its own, its form's, its disclosure's, its card's. */
function zoneForPaste(target) {
    const own = target?.closest?.(ZONE);
    if (own) return own;

    for (const scope of ['form', 'details', CARD]) {
        const zone = onlyZone(target?.closest?.(scope));
        if (zone) return zone;
    }

    return null;
}

/** What a dragged file would land on: a zone (`is-over`), or an item card that holds one (`is-drop-target`). */
function dropTarget(target) {
    const zone = target?.closest?.(ZONE);
    if (zone) return { node: zone, zone, mark: 'is-over' };

    const card = target?.closest?.(CARD);
    const inCard = onlyZone(card?.querySelector?.(FORM));

    return inCard ? { node: card, zone: inCard, mark: 'is-drop-target' } : null;
}

/** Opens every disclosure around the zone, so what was just put in it is seen. */
function openAround(zone) {
    for (let details = zone.closest('details'); details; details = details.parentElement?.closest?.('details')) {
        details.open = true;
    }
}

export function setUpCorrectionImages(doc, win) {
    const pending = new Map(); // zone -> the read that may still end; any newer one, or a reset, makes it stale
    let counter = 0;

    const parts = (zone) => {
        const wrap = zone.closest('.t-drop-wrap');
        const file = zone.querySelector('.t-drop__file');

        return {
            input: zone.querySelector('.t-drop__input'),
            empty: zone.querySelector('.t-drop__empty'),
            file,
            preview: file?.querySelector('img'),
            name: file?.querySelector('[data-name]'),
            size: file?.querySelector('[data-size]'),
            error: wrap?.querySelector('[data-error]'),
            live: wrap?.querySelector('[data-live]'),
        };
    };

    /** Back to the empty zone: no file, no preview, no error. */
    const reset = (zone, { keepInput = false } = {}) => {
        const { input, empty, file, error } = parts(zone);

        pending.set(zone, ++counter);
        zone.classList.remove('is-over', 'is-error', 'has-file');
        zone.removeAttribute('aria-invalid');
        if (empty) empty.hidden = false;
        if (file) file.hidden = true;
        if (error) {
            error.hidden = true;
            error.textContent = '';
        }
        if (input && !keepInput) input.value = '';
    };

    const fail = (zone, message) => {
        reset(zone);

        const { error, live } = parts(zone);
        zone.classList.add('is-error');
        zone.setAttribute('aria-invalid', 'true');
        if (error) {
            error.textContent = message;
            error.hidden = false;
        }
        if (live) live.textContent = message;
    };

    const showFile = (zone, name, size, source) => {
        const { empty, file, preview, name: nameLine, size: sizeLine, live } = parts(zone);

        reset(zone, { keepInput: true });
        zone.classList.add('has-file');
        if (empty) empty.hidden = true;
        if (file) file.hidden = false;
        if (preview) {
            if (source) preview.setAttribute('src', source);
            else preview.removeAttribute('src');
        }
        if (nameLine) nameLine.textContent = name;
        if (sizeLine) sizeLine.textContent = size;
        if (live) live.textContent = `Imagen lista: ${name}, ${size}.`;
    };

    /** Puts a file in the real input, as if it had been chosen. False when this browser cannot. */
    const attach = (input, file) => {
        try {
            const transfer = new win.DataTransfer();
            transfer.items.add(file);
            input.files = transfer.files;

            return true;
        } catch {
            return false;
        }
    };

    /** A file arrives: from the picker (already in the input), a paste or a drop. Checks it and shows its preview. */
    const setFile = (zone, file, { pasted = false, chosen = false } = {}) => {
        const problem = checkFile(file);
        if (problem) return fail(zone, problem);

        const { input } = parts(zone);
        if (!chosen && !attach(input, file)) return fail(zone, MESSAGE_PICK_INSTEAD);

        const name = displayName(file, pasted);
        const size = formatSize(file.size);
        const token = ++counter;
        pending.set(zone, token);

        const reader = new win.FileReader();
        reader.onload = () => {
            if (pending.get(zone) === token) showFile(zone, name, size, reader.result);
        };
        reader.onerror = () => {
            if (pending.get(zone) === token) showFile(zone, name, size, null);
        };
        reader.readAsDataURL(file);
    };

    // The zones: reachable by the keyboard (a click or Tab puts the focus on the group, and Ctrl+V works from there), with
    // the instructions in their name, and the sentences only this script makes true.
    let sequence = 0;
    for (const zone of doc.querySelectorAll(ZONE)) {
        zone.setAttribute('tabindex', '0');

        if (zone.getAttribute('aria-labelledby')) {
            // Named by a visible label: keep that name and add the instructions as its description.
            const text = zone.querySelector('.t-drop__text');
            if (text) {
                if (!text.getAttribute('id')) text.setAttribute('id', `t-drop-text-${++sequence}`);
                zone.setAttribute('aria-describedby', text.getAttribute('id'));
            }
        } else {
            zone.setAttribute('aria-label', LONG_LABEL);
        }
    }
    for (const sentence of doc.querySelectorAll('.t-drop__fine, .t-drop__coarse, .t-drop__over')) sentence.hidden = false;
    for (const sentence of doc.querySelectorAll('.t-drop__plain')) sentence.hidden = true;

    // Choosing a file with the picker: look at it before it is uploaded. A refused file is taken out of the input.
    doc.addEventListener('change', (event) => {
        const input = event.target;
        if (!input?.matches?.('.t-drop__input')) return;

        const zone = input.closest(ZONE);
        if (zone) setFile(zone, input.files?.[0] ?? null, { chosen: true });
    });

    doc.addEventListener('paste', (event) => {
        const picture = imageFromClipboard(event.clipboardData);
        if (!picture) return;

        const zone = zoneForPaste(event.target);
        if (!zone) return;

        event.preventDefault();
        openAround(zone);
        setFile(zone, picture, { pasted: true });
    });

    const mark = (target) => target.node.classList.add(target.mark);
    const unmark = (target) => target.node.classList.remove(target.mark);

    const onDragOver = (event) => {
        if (!carriesFiles(event.dataTransfer?.types)) return;

        const target = dropTarget(event.target);
        if (!target) return;

        event.preventDefault(); // without it the browser would not let the file be dropped here
        try {
            event.dataTransfer.dropEffect = 'copy';
        } catch {
            // A read-only drag: the mark is still right.
        }
        mark(target);
    };
    doc.addEventListener('dragenter', onDragOver);
    doc.addEventListener('dragover', onDragOver);

    doc.addEventListener('dragleave', (event) => {
        const target = dropTarget(event.target);
        if (!target) return;
        // Moving from one part of the target to another also leaves the first part.
        if (event.relatedTarget && target.node.contains(event.relatedTarget)) return;

        unmark(target);
    });

    doc.addEventListener('drop', (event) => {
        const target = dropTarget(event.target);
        if (!target) return;

        const file = pickDropped(event.dataTransfer?.files);
        if (!file && !carriesFiles(event.dataTransfer?.types)) return; // a dragged piece of text: not ours

        event.preventDefault(); // otherwise the browser would open the file in this tab
        unmark(target);
        if (!file) return;

        openAround(target.zone);
        setFile(target.zone, file);
    });

    // An item's small form needs a file: say so here instead of sending nothing to the server.
    doc.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form?.matches?.(FORM)) return;

        const zone = form.querySelector(ZONE);
        const input = zone?.querySelector('.t-drop__input');
        if (!zone || !input || input.files?.length) return;

        event.preventDefault();
        fail(zone, MESSAGE_MISSING);
        zone.focus();
    });

    const dialog = doc.querySelector('#lightbox');
    let opener = null;

    if (dialog) {
        dialog.addEventListener('close', () => {
            // Esc, the "Cerrar" form and the ground all end here: release the picture and give the focus back.
            dialog.querySelector('.t-lightbox__img')?.removeAttribute('src');
            opener?.focus();
            opener = null;
        });
    }

    doc.addEventListener('click', (event) => {
        const target = event.target;

        const clear = target?.closest?.('[data-clear]');
        if (clear) {
            const zone = clear.closest(ZONE);
            if (zone) {
                reset(zone);
                zone.focus();
            }

            return;
        }

        // "Cancelar" closes the disclosure (header.js); here it also forgets the file that was chosen.
        const cancel = target?.closest?.('[data-cancel]');
        if (cancel) {
            const zone = cancel.closest(FORM)?.querySelector(ZONE);
            if (zone) reset(zone);

            return;
        }

        if (!dialog) return;

        const link = target?.closest?.('[data-lightbox]');
        if (link) {
            // A modified click, or a browser that cannot open a modal dialog, keeps the plain link (a new tab).
            if (!opensViewer(event) || typeof dialog.showModal !== 'function') return;

            const thumbnail = link.querySelector('img');
            if (!thumbnail) return;

            try {
                dialog.showModal();
            } catch {
                return;
            }

            const big = dialog.querySelector('.t-lightbox__img');
            const description = thumbnail.alt ?? '';
            big?.setAttribute('src', thumbnail.currentSrc || thumbnail.src || thumbnail.getAttribute('src'));
            if (big) big.alt = description;
            const title = dialog.querySelector('.t-lightbox__title');
            if (title) title.textContent = description;

            opener = link;
            event.preventDefault();

            return;
        }

        // The ground: anywhere in the dialog (its backdrop is the dialog itself) except the picture, the title and "Cerrar".
        if (dialog.open && dialog.contains(target) && !target.closest?.(GROUND_EXCEPTIONS)) dialog.close();
    });
}
