// liquid-glass-ryr skill asset: copied on 2026-11-04 from Portal RYR feat/glass-3-header (resources/js/header.js).
// Portal header (components/portal-header), loaded on every page by
// components/layouts/app.blade.php and imported by resources/js/home.js (so
// the saved offline home has it too). Plain JavaScript: no Livewire or Alpine.
//
// - The sun/moon theme button of the top bar (resources/js/theme.js): shown
//   only here, since it does nothing without this script.
// - Header menus (<details data-menu>: the user menu, «Secciones», the
//   company menu): they work without JavaScript; this closes them on a click
//   elsewhere, after following a link inside and on Escape.
// - «Cerrar sesión» (form[data-logout]) on any page: the service worker
//   forgets the saved pages of this user.
//
// setUpHeader() takes the document and window so tests/js/header.test.mjs
// can run it on a fake DOM.

import { applyTheme, nextTheme, paintToggle, readTheme, storeTheme } from './theme.js';

const OPEN_MENUS = 'details[data-menu][open]';

export function setUpHeader(doc, win) {
    const storage = (() => {
        try {
            return win.localStorage;
        } catch {
            return null;
        }
    })();

    // The sun/moon button: hidden in the markup (it does nothing without this script), shown and painted here.
    const system = (() => {
        try {
            return win.matchMedia?.('(prefers-color-scheme: dark)') ?? null;
        } catch {
            return null;
        }
    })();
    const systemDark = () => Boolean(system?.matches);

    applyTheme(doc, readTheme(storage));
    paintToggle(doc, systemDark());

    doc.addEventListener('click', (event) => {
        if (!event.target.closest?.('[data-theme-toggle]')) return;

        const theme = nextTheme(doc, systemDark());
        storeTheme(storage, theme);
        applyTheme(doc, theme);
        paintToggle(doc, systemDark());
    });

    // While nothing is stored the page follows the system: a system change repaints the button.
    system?.addEventListener?.('change', () => {
        if (!readTheme(storage)) paintToggle(doc, systemDark());
    });

    // Capture phase: menus close before any page handler runs, so one that
    // opens a menu (the home screen's «Cuenta» in its bottom bar) keeps it open.
    doc.addEventListener(
        'click',
        (event) => {
            for (const menu of doc.querySelectorAll(OPEN_MENUS)) {
                if (!menu.contains(event.target) || event.target.closest?.('a[href]')) menu.open = false;
            }
        },
        true,
    );

    // The menu holding the focus, or else the only open one (focus may have
    // stayed on the page after a click on its summary).
    doc.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;

        const open = doc.querySelectorAll(OPEN_MENUS);
        const menu = event.target.closest?.(OPEN_MENUS) ?? (open.length === 1 ? open[0] : null);
        if (!menu) return;

        menu.open = false;
        menu.querySelector('summary')?.focus();
    });

    // After a refused submit the page comes back with the values kept and the fields marked aria-invalid: the focus goes to
    // the first of them, so a keyboard or screen reader user lands on what to fix. The app form has its own error summary
    // (#formulario-error, focused by autofocus), which is left in charge.
    if (!doc.querySelector('#formulario-error')) doc.querySelector('[aria-invalid="true"]')?.focus();

    // "Conservar" in a two-step confirmation (button[data-cancel] inside a <details>): without JavaScript it would do
    // nothing, so the markup hides it and it is shown here. A click closes the confirmation and puts the focus back
    // on its summary. These disclosures are not menus (no data-menu): an outside click leaves them as they are.
    for (const button of doc.querySelectorAll('[data-cancel]')) button.hidden = false;

    doc.addEventListener('click', (event) => {
        const cancel = event.target.closest?.('[data-cancel]');
        const confirmation = cancel?.closest('details');
        if (!confirmation) return;

        confirmation.open = false;
        confirmation.querySelector('summary')?.focus();
    });

    // Loading state: a form on its way is aria-busy and its button data-busy (the progress cursor, tracker-ventana.css).
    // Checked one tick later, so a submit that another handler stopped (the trash opens its dialog instead) is not marked.
    // Nothing is disabled, nothing changes size. Coming back through the browser's back button clears the marks.
    doc.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form?.matches?.('form')) return;

        (win.setTimeout ?? setTimeout)(() => {
            if (event.defaultPrevented) return;
            form.setAttribute('aria-busy', 'true');
            event.submitter?.setAttribute('data-busy', '');
        }, 0);
    });

    win.addEventListener?.('pageshow', () => {
        for (const form of doc.querySelectorAll('form[aria-busy]')) form.removeAttribute('aria-busy');
        for (const button of doc.querySelectorAll('[data-busy]')) button.removeAttribute('data-busy');
    });

    // Signing out also sends Clear-Site-Data; this covers browsers without it:
    // the saved pages go, and so does this browser's phone notice subscription
    // («Avisos en el celular»; the server forgets it on logout too).
    doc.addEventListener('submit', (event) => {
        const worker = win.navigator?.serviceWorker;
        if (!worker || !event.target.matches?.('[data-logout]')) return;

        worker.controller?.postMessage('purge');
        Promise.resolve()
            .then(() => worker.getRegistration('/'))
            .then((registration) => registration?.pushManager?.getSubscription())
            .then((subscription) => subscription && subscription.unsubscribe())
            .catch(() => {});
    });
}

if (typeof document !== 'undefined') {
    setUpHeader(document, window);

    // Dragging cards between board columns: only on the board, and only when some card may be moved.
    // A separate chunk, so every other page downloads nothing extra.
    if (document.querySelector('[data-view="board"] [data-move]')) {
        import('./board.js').then((board) => board.setUpBoard(document, window)).catch(() => {});
    }

    // The app form: Enter in the "Agregar persona" input adds the person instead of saving the app. Another separate chunk,
    // loaded only where that input exists.
    if (document.querySelector('[name="new_person"]')) {
        import('./form.js').then((form) => form.setUpForm(document)).catch(() => {});
    }

    // The detail page of an app: the one delete dialog and the scroll position kept after an action. Its own chunk.
    if (document.querySelector('[data-detail]')) {
        import('./detail.js').then((detail) => detail.setUpDetail(document, window)).catch(() => {});
    }

    // The Gestión IA verification panel and the end page of its sign-in: messages to the host app, Esc, the «No funciona»
    // toggle and the sign-in popup. Its own chunk, only on those pages.
    if (document.querySelector('[data-gestion-ia-panel], [data-gestion-ia-done]')) {
        import('./gestion-ia-panel.js').then((panel) => panel.setUpPanel(document, window)).catch(() => {});
    }

    // The picture of a correction (paste, drag and drop, preview, the full-screen viewer): only where a drop zone or a
    // thumbnail link exists. Without this chunk the zone is a plain file picker and the thumbnail a link to the image.
    if (document.querySelector('.t-drop, a[data-lightbox]')) {
        import('./correction-image.js').then((images) => images.setUpCorrectionImages(document, window)).catch(() => {});
    }
}
