import assert from 'node:assert/strict';
import { test } from 'node:test';

import { MAX_BYTES, MESSAGE_MISSING, MESSAGE_NOT_AN_IMAGE, MESSAGE_TOO_BIG } from '../../resources/js/correction-image-core.js';
import { setUpCorrectionImages } from '../../resources/js/correction-image.js';
import { FakeDocument } from './fake-dom.mjs';

// A browser that can set `input.files` from a DataTransfer and read a file as a data URL.
class FakeDataTransfer {
    constructor() {
        this.list = [];
        this.items = { add: (file) => this.list.push(file) };
    }

    get files() {
        return this.list;
    }
}

class FakeFileReader {
    static readers = [];

    readAsDataURL(file) {
        this.file = file;
        FakeFileReader.readers.push(this);
    }

    // The test decides when the read ends, like the browser does.
    finish(result = `data:${this.file.type};base64,AAAA`) {
        this.result = result;
        this.onload?.();
    }
}

const png = (name = 'image.png', size = 120_000) => ({ name, type: 'image/png', size });

// The markup of x-tracker.image-zone: the real parts the script reads.
function zone(doc, parent, { labelledby = null } = {}) {
    const wrap = doc.element('div', { class: 't-field-stack t-drop-wrap' }, parent);
    const attrs = { class: 't-drop', role: 'group' };
    if (labelledby) attrs['aria-labelledby'] = labelledby;
    else attrs['aria-label'] = 'Adjuntar una imagen';
    const group = doc.element('div', attrs, wrap);
    const empty = doc.element('div', { class: 't-drop__empty' }, group);
    const text = doc.element('p', { class: 't-drop__text' }, empty);
    const plain = doc.element('span', { class: 't-drop__plain' }, text);
    const fine = doc.element('span', { class: 't-drop__fine', hidden: '' }, text);
    const coarse = doc.element('span', { class: 't-drop__coarse', hidden: '' }, text);
    const over = doc.element('span', { class: 't-drop__over', hidden: '' }, text);
    const input = doc.element('input', { type: 'file', name: 'image', class: 't-drop__input' }, empty);
    const file = doc.element('div', { class: 't-drop__file', hidden: '' }, group);
    const preview = doc.element('img', { alt: 'Vista previa de la imagen elegida' }, doc.element('span', { class: 't-drop__preview' }, file));
    const name = doc.element('p', { 'data-name': '' }, file);
    const size = doc.element('p', { 'data-size': '' }, file);
    const clear = doc.element('button', { type: 'button', 'data-clear': '' }, file);
    const error = doc.element('p', { role: 'alert', 'data-error': '', hidden: '' }, wrap);
    const live = doc.element('p', { role: 'status', 'data-live': '' }, wrap);

    return { group, empty, plain, fine, coarse, over, input, file, preview, name, size, clear, error, live };
}

function page({ withDialog = true } = {}) {
    const doc = new FakeDocument();

    // The add form: a disclosure, a form with the text and the zone named by a visible label.
    const add = doc.element('details', { id: 'agregar-correccion' });
    const addSummary = doc.element('summary', {}, add);
    const form = doc.element('form', { method: 'POST' }, add);
    const text = doc.element('textarea', { id: 'correccion' }, form);
    const addZone = zone(doc, form, { labelledby: 'correccion-imagen-etiqueta' });

    // An item the user may edit, without a picture: "+ Agregar imagen" holds the small form.
    const card = doc.element('li', { class: 't-correction t-item' });
    const complete = doc.element('button', { type: 'submit' }, card);
    const imgAdd = doc.element('details', { class: 't-img-add' }, card);
    const imgAddSummary = doc.element('summary', {}, imgAdd);
    const imgForm = doc.element('form', { class: 't-img-form', method: 'POST' }, imgAdd);
    const itemZone = zone(doc, imgForm);
    const upload = doc.element('button', { type: 'submit' }, imgForm);
    const cancel = doc.element('button', { type: 'button', 'data-cancel': '' }, imgForm);

    // An item with a picture: the thumbnail link, and "Cambiar imagen" inside "Más".
    const withPicture = doc.element('li', { class: 't-correction t-item' });
    const view = doc.element('details', { class: 't-img-view' }, withPicture);
    const thumb = doc.element('a', { href: '/apps/1/correcciones/9/imagen', 'data-lightbox': '' }, doc.element('figure', { class: 't-thumb' }, view));
    const small = doc.element('img', { class: 't-thumb__img', src: '/apps/1/correcciones/9/imagen', alt: 'Imagen adjunta a: Corregir el total' }, thumb);
    small.src = '/apps/1/correcciones/9/imagen';
    small.alt = 'Imagen adjunta a: Corregir el total';
    const more = doc.element('details', { class: 't-more' }, withPicture);
    const change = doc.element('details', { class: 't-confirm-wrap' }, doc.element('div', { class: 't-more__body' }, more));
    const changeForm = doc.element('form', { class: 't-img-form' }, change);
    const changeZone = zone(doc, changeForm);

    // A done item has the picture but no zone.
    const done = doc.element('li', { class: 't-correction t-item t-correction--done' });
    const doneButton = doc.element('button', { type: 'submit' }, done);

    const dialog = withDialog ? doc.element('dialog', { id: 'lightbox' }) : null;
    let big = null;
    let title = null;
    let closeButton = null;
    if (dialog) {
        const bar = doc.element('form', { method: 'dialog', class: 't-lightbox__bar' }, dialog);
        title = doc.element('p', { class: 't-lightbox__title', id: 'lightbox-title' }, bar);
        closeButton = doc.element('button', { type: 'submit', class: 't-lightbox__close' }, bar);
        big = doc.element('img', { class: 't-lightbox__img', alt: '' }, doc.element('div', { class: 't-lightbox__stage' }, dialog));
        dialog.calls = [];
        dialog.showModal = () => {
            dialog.calls.push('showModal');
            dialog.open = true;
        };
        dialog.close = () => {
            dialog.calls.push('close');
            dialog.open = false;
            dialog.dispatch('close');
        };
    }

    const win = { DataTransfer: FakeDataTransfer, FileReader: FakeFileReader };
    FakeFileReader.readers = [];
    setUpCorrectionImages(doc, win);

    return { doc, win, add, addSummary, form, text, addZone, card, complete, imgAdd, imgAddSummary, imgForm, itemZone, upload, cancel, withPicture, thumb, small, more, change, changeForm, changeZone, done, doneButton, dialog, big, title, closeButton };
}

const event = (target, extra = {}) => ({ target, prevented: false, preventDefault() { this.prevented = true; }, ...extra });
const clipboard = (files, text = '') => ({ files, getData: () => text });
const drag = (target, files, types = ['Files'], extra = {}) => event(target, { dataTransfer: { types, files }, ...extra });
const finishReading = () => FakeFileReader.readers.at(-1)?.finish();

test('the hints that need the script appear and the plain one goes', () => {
    const { addZone, itemZone } = page();

    for (const z of [addZone, itemZone]) {
        assert.equal(z.fine.hidden, false);
        assert.equal(z.coarse.hidden, false);
        assert.equal(z.over.hidden, false);
        assert.equal(z.plain.hidden, true);
    }
});

test('a zone can be reached with the keyboard and says what it accepts; a zone named by a visible label keeps that name', () => {
    const { addZone, itemZone } = page();

    assert.equal(itemZone.group.getAttribute('tabindex'), '0');
    assert.match(itemZone.group.getAttribute('aria-label'), /Adjuntar una imagen\. Pega con Ctrl\+V, arrastra un archivo aquí o usa «Elegir archivo»\./);

    assert.equal(addZone.group.getAttribute('tabindex'), '0');
    assert.equal(addZone.group.getAttribute('aria-labelledby'), 'correccion-imagen-etiqueta');
    assert.equal(addZone.group.getAttribute('aria-label'), null);
    assert.ok(addZone.group.getAttribute('aria-describedby'));
});

function paste(p, target, clip) {
    const e = event(target, { clipboardData: clip });
    p.doc.dispatch('paste', e);
    return e;
}

test('pasting a picture in the add form fills the input, opens the form and shows name and size after reading', () => {
    const p = page();
    const pasted = png('image.png', 150_000);

    const e = paste(p, p.text, clipboard([pasted]));

    assert.equal(e.prevented, true);
    assert.deepEqual(p.addZone.input.files, [pasted]);
    assert.equal(p.add.open, true);

    // Until the file is read the zone still shows the empty view.
    assert.equal(p.addZone.file.hidden, true);
    finishReading();
    assert.equal(p.addZone.file.hidden, false);
    assert.equal(p.addZone.empty.hidden, true);
    assert.equal(p.addZone.group.classList.contains('has-file'), true);
    assert.equal(p.addZone.name.textContent, 'Imagen pegada del portapapeles');
    assert.equal(p.addZone.size.textContent, '146 KB');
    assert.equal(p.addZone.preview.getAttribute('src'), 'data:image/png;base64,AAAA');
    assert.match(p.addZone.live.textContent, /Imagen lista: Imagen pegada del portapapeles, 146 KB\./);
});

test('pasting text, or text with a picture of it, is left to the browser', () => {
    const p = page();

    const onlyText = paste(p, p.text, clipboard([], 'hola'));
    const both = paste(p, p.text, clipboard([png()], 'a,b,c'));

    assert.equal(onlyText.prevented, false);
    assert.equal(both.prevented, false);
    assert.equal(p.addZone.input.files, null);
});

test('a picture pasted where there is no zone to receive it is left alone', () => {
    const p = page();

    const onDone = paste(p, p.doneButton, clipboard([png()]));
    const onBody = paste(p, p.doc.documentElement, clipboard([png()]));

    assert.equal(onDone.prevented, false);
    assert.equal(onBody.prevented, false);
    assert.equal(p.addZone.input.files, null);
    assert.equal(p.itemZone.input.files, null);
});

test('a picture pasted anywhere in an item card goes to that item, and opens its disclosure', () => {
    const p = page();
    const pasted = png();

    const e = paste(p, p.complete, clipboard([pasted]));

    assert.equal(e.prevented, true);
    assert.deepEqual(p.itemZone.input.files, [pasted]);
    assert.equal(p.imgAdd.open, true);
    assert.equal(p.addZone.input.files, null);
});

test('a picture pasted into an item that has one opens "Más" and "Cambiar imagen" for the new one', () => {
    const p = page();

    paste(p, p.thumb, clipboard([png()]));

    assert.equal(p.more.open, true);
    assert.equal(p.change.open, true);
    assert.equal(p.changeZone.input.files.length, 1);
});

test('pasting without DataTransfer support says to use the picker instead', () => {
    const p = page();
    p.win.DataTransfer = undefined;

    paste(p, p.text, clipboard([png()]));

    assert.equal(p.addZone.error.hidden, false);
    assert.equal(p.addZone.error.textContent, 'Tu navegador no permite pegar o arrastrar aquí. Usa «Elegir archivo».');
    assert.equal(p.addZone.group.classList.contains('is-error'), true);
});

test('dragging a file over a zone or a card marks it and allows the drop; other drags are ignored', () => {
    const p = page();

    const overZone = drag(p.addZone.empty, [png()]);
    p.doc.dispatch('dragover', overZone);
    assert.equal(overZone.prevented, true);
    assert.equal(p.addZone.group.classList.contains('is-over'), true);

    const overCard = drag(p.complete, [png()]);
    p.doc.dispatch('dragenter', overCard);
    assert.equal(overCard.prevented, true);
    assert.equal(p.card.classList.contains('is-drop-target'), true);

    const overText = drag(p.complete, [], ['text/plain']);
    p.doc.dispatch('dragover', overText);
    assert.equal(overText.prevented, false);

    const overDone = drag(p.doneButton, [png()]);
    p.doc.dispatch('dragover', overDone);
    assert.equal(overDone.prevented, false);
    assert.equal(p.done.classList.contains('is-drop-target'), false);
});

test('leaving the zone clears the mark, moving inside it does not', () => {
    const p = page();
    p.doc.dispatch('dragover', drag(p.addZone.empty, [png()]));

    p.doc.dispatch('dragleave', drag(p.addZone.empty, [png()], ['Files'], { relatedTarget: p.addZone.plain }));
    assert.equal(p.addZone.group.classList.contains('is-over'), true);

    p.doc.dispatch('dragleave', drag(p.addZone.empty, [png()], ['Files'], { relatedTarget: p.text }));
    assert.equal(p.addZone.group.classList.contains('is-over'), false);

    p.doc.dispatch('dragover', drag(p.complete, [png()]));
    p.doc.dispatch('dragleave', drag(p.complete, [png()], ['Files'], { relatedTarget: null }));
    assert.equal(p.card.classList.contains('is-drop-target'), false);
});

test('dropping a picture on a zone fills it and clears the marks', () => {
    const p = page();
    const dropped = png('captura.png');
    p.doc.dispatch('dragover', drag(p.addZone.empty, [dropped]));

    const e = drag(p.addZone.empty, [dropped]);
    p.doc.dispatch('drop', e);

    assert.equal(e.prevented, true);
    assert.deepEqual(p.addZone.input.files, [dropped]);
    assert.equal(p.addZone.group.classList.contains('is-over'), false);
    finishReading();
    assert.equal(p.addZone.name.textContent, 'captura.png');
});

test('dropping a picture on an item card opens the closed control and fills its zone', () => {
    const p = page();
    const dropped = png('captura.png');
    p.doc.dispatch('dragover', drag(p.complete, [dropped]));
    assert.equal(p.imgAdd.open, false);

    const e = drag(p.complete, [dropped]);
    p.doc.dispatch('drop', e);

    assert.equal(e.prevented, true);
    assert.equal(p.imgAdd.open, true);
    assert.deepEqual(p.itemZone.input.files, [dropped]);
    assert.equal(p.card.classList.contains('is-drop-target'), false);
});

test('a drop that carries no file, or lands where there is no zone, is left to the browser', () => {
    const p = page();

    const text = drag(p.complete, [], ['text/plain']);
    p.doc.dispatch('drop', text);
    const done = drag(p.doneButton, [png()]);
    p.doc.dispatch('drop', done);

    assert.equal(text.prevented, false);
    assert.equal(done.prevented, false);
    assert.equal(p.itemZone.input.files, null);
});

test('a dropped file that is not a picture shows the server\'s message and fills nothing', () => {
    const p = page();

    p.doc.dispatch('drop', drag(p.addZone.empty, [{ name: 'a.gif', type: 'image/gif', size: 100 }]));

    assert.equal(p.addZone.input.files, null);
    assert.equal(p.addZone.error.hidden, false);
    assert.equal(p.addZone.error.textContent, MESSAGE_NOT_AN_IMAGE);
    assert.equal(p.addZone.group.classList.contains('is-error'), true);
    assert.equal(p.addZone.group.getAttribute('aria-invalid'), 'true');
    assert.equal(p.addZone.live.textContent, MESSAGE_NOT_AN_IMAGE);
});

test('a picture over 5 MB shows the size message and is not attached', () => {
    const p = page();

    paste(p, p.text, clipboard([png('image.png', MAX_BYTES + 1)]));

    assert.equal(p.addZone.input.files, null);
    assert.equal(p.addZone.error.textContent, MESSAGE_TOO_BIG);
    assert.equal(p.addZone.group.classList.contains('has-file'), false);
});

test('choosing a file with the picker shows its preview without touching the input again', () => {
    const p = page();
    const chosen = png('foto.png', 2_000_000);
    p.itemZone.input.files = [chosen];

    p.doc.dispatch('change', event(p.itemZone.input));

    assert.deepEqual(p.itemZone.input.files, [chosen]);
    finishReading();
    assert.equal(p.itemZone.name.textContent, 'foto.png');
    assert.equal(p.itemZone.size.textContent, '1,9 MB');
    assert.equal(p.itemZone.group.classList.contains('has-file'), true);
});

test('choosing a bad file with the picker clears it, so it is never uploaded', () => {
    const p = page();
    p.itemZone.input.files = [{ name: 'a.gif', type: 'image/gif', size: 10 }];
    p.itemZone.input.value = 'C:\\fakepath\\a.gif';

    p.doc.dispatch('change', event(p.itemZone.input));

    assert.equal(p.itemZone.input.value, '');
    assert.equal(p.itemZone.error.textContent, MESSAGE_NOT_AN_IMAGE);
});

test('a good file after a mistake clears the error', () => {
    const p = page();
    paste(p, p.text, clipboard([png('image.png', MAX_BYTES + 1)]));
    assert.equal(p.addZone.error.hidden, false);

    paste(p, p.text, clipboard([png()]));
    finishReading();

    assert.equal(p.addZone.error.hidden, true);
    assert.equal(p.addZone.error.textContent, '');
    assert.equal(p.addZone.group.classList.contains('is-error'), false);
    assert.equal(p.addZone.group.getAttribute('aria-invalid'), null);
});

test('"Quitar" takes the file out, brings back the empty zone and puts the focus on it', () => {
    const p = page();
    paste(p, p.text, clipboard([png()]));
    finishReading();

    p.doc.dispatch('click', event(p.addZone.clear));

    assert.equal(p.addZone.input.value, '');
    assert.equal(p.addZone.file.hidden, true);
    assert.equal(p.addZone.empty.hidden, false);
    assert.equal(p.addZone.group.classList.contains('has-file'), false);
    assert.equal(p.addZone.group.focused, true);
});

test('a read that ends after "Quitar" does not bring the preview back', () => {
    const p = page();
    paste(p, p.text, clipboard([png()]));
    const reader = FakeFileReader.readers.at(-1);

    p.doc.dispatch('click', event(p.addZone.clear));
    reader.finish();

    assert.equal(p.addZone.file.hidden, true);
    assert.equal(p.addZone.group.classList.contains('has-file'), false);
});

test('a failed read still shows the name and size, without a preview', () => {
    const p = page();
    paste(p, p.text, clipboard([png('foto.png')]));

    const reader = FakeFileReader.readers.at(-1);
    reader.onerror?.();

    assert.equal(p.addZone.file.hidden, false);
    assert.equal(p.addZone.name.textContent, 'Imagen pegada del portapapeles');
    assert.equal(p.addZone.preview.getAttribute('src'), null);
});

test('sending the small form with no file says so and does not send it; with a file it goes', () => {
    const p = page();

    const empty = event(p.imgForm);
    p.doc.dispatch('submit', empty);
    assert.equal(empty.prevented, true);
    assert.equal(p.itemZone.error.textContent, MESSAGE_MISSING);
    assert.equal(p.itemZone.group.focused, true);

    p.itemZone.input.files = [png()];
    const filled = event(p.imgForm);
    p.doc.dispatch('submit', filled);
    assert.equal(filled.prevented, false);
});

test('the add form is never held back: its picture is optional', () => {
    const p = page();

    const e = event(p.form);
    p.doc.dispatch('submit', e);

    assert.equal(e.prevented, false);
});

test('"Cancelar" in the small form forgets the chosen file', () => {
    const p = page();
    paste(p, p.complete, clipboard([png()]));
    finishReading();

    p.doc.dispatch('click', event(p.cancel));

    assert.equal(p.itemZone.input.value, '');
    assert.equal(p.itemZone.file.hidden, true);
    assert.equal(p.itemZone.empty.hidden, false);
});

test('a click on the thumbnail opens the viewer with the picture and its description, and keeps the link from opening', () => {
    const p = page();

    const e = event(p.small, { button: 0 });
    p.doc.dispatch('click', e);

    assert.deepEqual(p.dialog.calls, ['showModal']);
    assert.equal(e.prevented, true);
    assert.equal(p.big.getAttribute('src'), '/apps/1/correcciones/9/imagen');
    assert.equal(p.big.alt, 'Imagen adjunta a: Corregir el total');
    assert.equal(p.title.textContent, 'Imagen adjunta a: Corregir el total');
});

test('Ctrl, Cmd, Shift and middle clicks keep the link: the viewer stays closed', () => {
    const p = page();

    for (const extra of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { button: 1 }]) {
        const e = event(p.small, { button: 0, ...extra });
        p.doc.dispatch('click', e);
        assert.equal(e.prevented, false, JSON.stringify(extra));
    }
    assert.deepEqual(p.dialog.calls, []);
    assert.equal(p.big.getAttribute('src'), null);
});

test('a browser without showModal, or one that refuses it, keeps the plain link', () => {
    const missing = page();
    missing.dialog.showModal = undefined;
    const a = event(missing.small, { button: 0 });
    missing.doc.dispatch('click', a);
    assert.equal(a.prevented, false);

    const refusing = page();
    refusing.dialog.showModal = () => {
        throw new Error('InvalidStateError');
    };
    const b = event(refusing.small, { button: 0 });
    refusing.doc.dispatch('click', b);
    assert.equal(b.prevented, false);
    assert.equal(refusing.big.getAttribute('src'), null);
});

test('a click on the ground closes the viewer; one on the picture, the title or "Cerrar" does not close it by script', () => {
    const p = page();
    p.doc.dispatch('click', event(p.small, { button: 0 }));
    assert.equal(p.dialog.open, true);

    for (const inside of [p.big, p.title, p.closeButton]) {
        p.doc.dispatch('click', event(inside, { button: 0 }));
    }
    assert.equal(p.dialog.open, true);

    p.doc.dispatch('click', event(p.dialog, { button: 0 }));
    assert.equal(p.dialog.open, false);
    assert.deepEqual(p.dialog.calls, ['showModal', 'close']);
});

test('when the viewer closes (button, Esc or ground) the picture is released and the focus returns to the thumbnail', () => {
    const p = page();
    p.doc.dispatch('click', event(p.small, { button: 0 }));
    assert.equal(p.big.getAttribute('src'), '/apps/1/correcciones/9/imagen');

    p.dialog.dispatch('close');

    assert.equal(p.big.getAttribute('src'), null);
    assert.equal(p.thumb.focused, true);
});

test('without the viewer on the page nothing is intercepted and nothing breaks', () => {
    const p = page({ withDialog: false });

    const e = event(p.small, { button: 0 });
    p.doc.dispatch('click', e);

    assert.equal(e.prevented, false);
});
