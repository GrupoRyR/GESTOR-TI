import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    MAX_BYTES,
    MESSAGE_MISSING,
    MESSAGE_NOT_AN_IMAGE,
    MESSAGE_TOO_BIG,
    carriesFiles,
    checkFile,
    displayName,
    formatSize,
    imageFromClipboard,
    opensViewer,
    pickDropped,
} from '../../resources/js/correction-image-core.js';

const file = (name, type, size = 1000) => ({ name, type, size });

test('the messages are the ones the server prints', () => {
    assert.equal(MESSAGE_NOT_AN_IMAGE, 'El archivo no es una imagen PNG, JPEG o WebP.');
    assert.equal(MESSAGE_TOO_BIG, 'La imagen no puede pesar más de 5 MB.');
    assert.equal(MESSAGE_MISSING, 'Elige una imagen para subir.');
    assert.equal(MAX_BYTES, 5 * 1024 * 1024);
});

test('PNG, JPEG and WebP up to 5 MB pass', () => {
    for (const type of ['image/png', 'image/jpeg', 'image/webp']) {
        assert.equal(checkFile(file('a', type)), null, type);
    }
    assert.equal(checkFile(file('big.png', 'image/png', MAX_BYTES)), null);
});

test('anything else is "not an image", whatever its name says', () => {
    for (const [name, type] of [
        ['a.gif', 'image/gif'],
        ['a.svg', 'image/svg+xml'],
        ['a.pdf', 'application/pdf'],
        ['a.png', 'text/plain'],
        ['a.txt', 'text/plain'],
        ['a.gif', ''],
        ['noextension', ''],
    ]) {
        assert.equal(checkFile(file(name, type)), MESSAGE_NOT_AN_IMAGE, `${name} (${type})`);
    }
});

test('a file with no type is judged by its extension, and the server still decides in the end', () => {
    assert.equal(checkFile(file('captura.PNG', '')), null);
    assert.equal(checkFile(file('foto.jpeg', '')), null);
    assert.equal(checkFile(file('foto.jpg', '')), null);
    assert.equal(checkFile(file('foto.webp', '')), null);
});

test('an empty file is not an image, and a file over 5 MB is too big', () => {
    assert.equal(checkFile(file('a.png', 'image/png', 0)), MESSAGE_NOT_AN_IMAGE);
    assert.equal(checkFile(file('a.png', 'image/png', MAX_BYTES + 1)), MESSAGE_TOO_BIG);
});

test('no file at all is the "missing" problem', () => {
    assert.equal(checkFile(null), MESSAGE_MISSING);
});

test('sizes are shown in KB below 1 MB and in MB with a decimal comma above', () => {
    assert.equal(formatSize(10), '1 KB');
    assert.equal(formatSize(2048), '2 KB');
    assert.equal(formatSize(1048576), '1,0 MB');
    assert.equal(formatSize(1572864), '1,5 MB');
    assert.equal(formatSize(MAX_BYTES), '5,0 MB');
});

test('a pasted picture is named for what it is; a chosen or dropped one keeps its own name', () => {
    assert.equal(displayName(file('image.png', 'image/png'), true), 'Imagen pegada del portapapeles');
    assert.equal(displayName(file('captura.png', 'image/png'), false), 'captura.png');
});

test('only a clipboard that holds a picture and no text is taken over', () => {
    const png = file('image.png', 'image/png');
    const data = (files, text = '') => ({ files, getData: () => text });

    assert.equal(imageFromClipboard(data([png])), png);
    assert.equal(imageFromClipboard(data([png], '   ')), png);
    // Copying a cell range gives text and a picture of it: the person means to paste the text.
    assert.equal(imageFromClipboard(data([png], 'a,b,c')), null);
    assert.equal(imageFromClipboard(data([file('a.pdf', 'application/pdf')])), null);
    assert.equal(imageFromClipboard(data([])), null);
    assert.equal(imageFromClipboard(null), null);
    assert.equal(imageFromClipboard({}), null);
});

test('a drop gives the first picture, or else the first file (so it gets the right error)', () => {
    const txt = file('a.txt', 'text/plain');
    const png = file('a.png', 'image/png');
    const jpg = file('b.jpg', 'image/jpeg');

    assert.equal(pickDropped([txt, png, jpg]), png);
    assert.equal(pickDropped([txt]), txt);
    assert.equal(pickDropped([]), null);
    assert.equal(pickDropped(null), null);
});

test('a drag carries files only when its types say so', () => {
    assert.equal(carriesFiles(['Files']), true);
    assert.equal(carriesFiles(['text/plain', 'Files']), true);
    assert.equal(carriesFiles(['text/plain']), false);
    assert.equal(carriesFiles(undefined), false);
    assert.equal(carriesFiles(null), false);
});

test('only a plain click opens the viewer: Ctrl, Cmd, Shift, Alt and the middle button keep the link', () => {
    assert.equal(opensViewer({ button: 0 }), true);
    assert.equal(opensViewer({}), true);
    for (const extra of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { altKey: true }, { button: 1 }, { button: 2 }]) {
        assert.equal(opensViewer({ button: 0, ...extra }), false, JSON.stringify(extra));
    }
});
