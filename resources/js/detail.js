// The detail page of an app: ONE confirmation dialog for every "Eliminar" (corrections and modules) and the scroll
// position that survives an action. Loaded by header.js only where `[data-detail]` exists.
//
// - Every trash button is the summary of a `<details class="t-trash-wrap">` that holds the real two-step form (CSRF,
//   method, the question). Without this script that disclosure is the confirmation. With it, a click on the trash opens
//   the page's single <dialog>, filled from the form's `data-confirm-*` attributes, and a confirmed dialog submits THAT
//   form: the server rules, CSRF and audit are the form's own.
// - A form marked `data-keep-scroll` saves the scroll position when it is submitted; the page that answers it puts the
//   person back there (the redirect already points at the neighbouring item, so without this script the page still
//   lands next to where they were). The saved value expires after a few seconds and is used once.
//
// The decisions about the saved position are pure (no DOM) so tests/js/detail.test.mjs can run them as they are.
// Text goes in with textContent, never as markup.

export const SCROLL_PREFIX = 'tracker-scroll:';
export const SCROLL_TTL_MS = 15000;

/** Remembers where the page was scrolled to for this path. Storage may be blocked: then nothing is saved. */
export function saveScroll(storage, path, y, now) {
    try {
        storage.setItem(SCROLL_PREFIX + path, JSON.stringify({ y: Math.round(y), at: now }));
    } catch {
        // no storage, no restore: the anchor of the redirect still lands near the item
    }
}

/** The saved position for this path, used once: null when there is none, it is too old or it is not a position. */
export function takeScroll(storage, path, now) {
    try {
        const key = SCROLL_PREFIX + path;
        const raw = storage.getItem(key);
        storage.removeItem(key);
        if (!raw) return null;

        const saved = JSON.parse(raw);
        if (!saved || !Number.isFinite(saved.y) || saved.y < 0 || !Number.isFinite(saved.at) || now - saved.at > SCROLL_TTL_MS || now < saved.at) return null;

        return saved.y;
    } catch {
        return null;
    }
}

export function setUpDetail(doc, win) {
    const storage = (() => {
        try {
            return win.sessionStorage;
        } catch {
            return null;
        }
    })();
    const path = win.location.pathname;

    // Back where the person was, after an action of this page.
    if (storage) {
        const y = takeScroll(storage, path, Date.now());
        if (y !== null) win.requestAnimationFrame(() => win.scrollTo(0, y));
    }

    doc.addEventListener('submit', (event) => {
        if (storage && event.target.closest?.('[data-keep-scroll]')) saveScroll(storage, path, win.scrollY, Date.now());
    });

    const dialog = doc.querySelector('dialog[data-confirm-dialog]');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const title = dialog.querySelector('.t-dialog__title');
    const quote = dialog.querySelector('[data-confirm-quote]');
    const text = dialog.querySelector('[data-confirm-text]');
    const button = dialog.querySelector('[data-confirm-button]');
    const defaultText = text.textContent;
    let source = null;
    let opener = null;

    doc.addEventListener('click', (event) => {
        const summary = event.target.closest?.('details.t-trash-wrap > summary');
        const form = summary?.parentElement.querySelector('form[data-confirm-title]');
        if (!summary || !form) return;

        // The disclosure stays closed: the dialog is the confirmation.
        event.preventDefault();
        source = form;
        opener = summary;
        title.textContent = form.dataset.confirmTitle;
        quote.textContent = form.dataset.confirmQuote ? '«' + form.dataset.confirmQuote + '»' : '';
        quote.hidden = !form.dataset.confirmQuote;
        text.textContent = form.dataset.confirmText || defaultText;
        button.textContent = form.dataset.confirmLabel || 'Eliminar';
        dialog.returnValue = '';
        dialog.showModal();
    });

    // A click on the backdrop (the dialog element itself, outside its content) cancels.
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close('cancel');
    });

    dialog.addEventListener('close', () => {
        const form = source;
        const back = opener;
        source = null;
        opener = null;

        if (dialog.returnValue === 'confirm' && form) {
            if (storage) saveScroll(storage, path, win.scrollY, Date.now());
            form.submit();
        } else {
            back?.focus();
        }
    });
}
