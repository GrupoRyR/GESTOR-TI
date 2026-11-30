// The picture of a correction: the pure parts (no DOM), so tests/js/correction-image-core.test.mjs can run them as they
// are. resources/js/correction-image.js wires them to the page.
//
// The checks and the messages mirror the server's (App\Support\Corrections\CorrectionImageStore): the script only saves a
// useless upload and shows the same sentence sooner. The server still decides what a picture is, by its content.

export const MAX_BYTES = 5 * 1024 * 1024; // 5 MB, like CorrectionImageStore::MAX_BYTES
export const ACCEPTED_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

export const MESSAGE_MISSING = 'Elige una imagen para subir.';
export const MESSAGE_NOT_AN_IMAGE = 'El archivo no es una imagen PNG, JPEG o WebP.';
export const MESSAGE_TOO_BIG = 'La imagen no puede pesar más de 5 MB.';
// Only the script has this one: a browser that cannot set a file input from a paste or a drop.
export const MESSAGE_PICK_INSTEAD = 'Tu navegador no permite pegar o arrastrar aquí. Usa «Elegir archivo».';

const TYPE_BY_EXTENSION = { png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', webp: 'image/webp' };

// Some systems give a file no type; its extension is then the only hint (the server still reads the content).
function typeOf(file) {
    if (file.type) return file.type;

    const extension = /\.([a-z0-9]+)$/i.exec(file.name ?? '')?.[1]?.toLowerCase();

    return TYPE_BY_EXTENSION[extension] ?? '';
}

/** The sentence to show when a file cannot be a correction's picture, or null when it can. */
export function checkFile(file) {
    if (!file) return MESSAGE_MISSING;
    if (!ACCEPTED_TYPES.includes(typeOf(file)) || file.size === 0) return MESSAGE_NOT_AN_IMAGE;
    if (file.size > MAX_BYTES) return MESSAGE_TOO_BIG;

    return null;
}

/** "146 KB" below 1 MB, "1,5 MB" above. */
export function formatSize(bytes) {
    if (bytes < 1048576) return `${Math.max(1, Math.round(bytes / 1024))} KB`;

    return `${(bytes / 1048576).toFixed(1).replace('.', ',')} MB`;
}

/** What to call the chosen file in the preview: a screenshot from the clipboard is always named "image.png". */
export function displayName(file, pasted) {
    return pasted ? 'Imagen pegada del portapapeles' : file.name;
}

/**
 * The picture to take from a paste, or null to leave the paste to the browser. A clipboard that also carries text is the
 * person's text (copying cells from a sheet gives both the cells and a picture of them), so only a picture alone counts.
 */
export function imageFromClipboard(data) {
    const image = Array.from(data?.files ?? []).find((file) => file.type?.startsWith('image/'));
    if (!image) return null;

    const text = data.getData?.('text/plain') ?? '';

    return text.trim() === '' ? image : null;
}

/** The file to take from a drop: the first picture or, when there is none, the first file (so it gets its own error). */
export function pickDropped(files) {
    const list = Array.from(files ?? []);

    return list.find((file) => file.type?.startsWith('image/')) ?? list[0] ?? null;
}

/** True when what is being dragged includes files (a dragged piece of text must not light up a drop zone). */
export function carriesFiles(types) {
    return Array.from(types ?? []).includes('Files');
}

/** A plain click opens the viewer; a modified click or the middle button is the person asking for the link itself. */
export function opensViewer(event) {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return false;

    return (event.button ?? 0) === 0;
}
