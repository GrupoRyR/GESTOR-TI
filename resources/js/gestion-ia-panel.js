// The verification panel of an app (Gestión IA G2, mockup A1, A2 and A6). Loaded by header.js only on the panel pages
// (`[data-gestion-ia-panel]`, `[data-gestion-ia-done]`), as its own chunk.
//
// Everything here is an enhancement: without it «Funciona» and «Enviar reporte» are plain forms, «No funciona» is a link
// to its form (shown by `:target`), and «Iniciar sesión» opens the sign-in in a new tab.
//
// - Inside the launcher's iframe, with a host origin the server accepted (`data-host-origin`): it posts the pending count
//   for the launcher's badge and «close» (close button, Esc) to the parent, with that exact origin as target, and takes
//   the focus when the host says the panel opened (gestion-ia-panel-core.js has the message shapes and checks).
// - In its own window (A6, `data-mode="ventana"`): the close button and Esc close the window.
// - «No funciona» becomes a toggle (aria-expanded) that opens the failure form and moves the focus to its reason.
// - «Iniciar sesión» inside the panel opens the Tracker sign-in in a top-level popup (Microsoft refuses to be framed) and
//   polls `estado` until the session exists, then reloads. The popup cannot tell the panel itself: the Tracker's
//   Cross-Origin-Opener-Policy (same-origin) severs it from its opener, the host app. The end page closes itself.
//
// setUpPanel() takes the document and window so tests/js/gestion-ia-panel.test.mjs can run it on a fake DOM.

import { closeMessage, countMessage, isHostMessage } from './gestion-ia-panel-core.js';

const POLL_MS = 2000;
const MAX_POLLS = 150; // five minutes

function framedIn(win) {
    try {
        return win.parent !== undefined && win.parent !== null && win.parent !== win;
    } catch {
        return true;
    }
}

export function setUpPanel(doc, win, { pollMs = POLL_MS, maxPolls = MAX_POLLS } = {}) {
    const later = win.setTimeout?.bind(win) ?? setTimeout;

    // The end page of the popup sign-in: close it once the session exists (a browser may refuse; the text says what to do).
    const done = doc.querySelector('[data-gestion-ia-done]');
    if (done) {
        if (done.hasAttribute('data-signed-in')) {
            later(() => {
                try {
                    win.close();
                } catch {
                    // Nothing to do: the page tells the person to close it.
                }
            }, 800);
        }

        return;
    }

    const root = doc.querySelector('[data-gestion-ia-panel]');
    if (!root) return;

    const framed = framedIn(win);
    const hostOrigin = framed ? (root.getAttribute('data-host-origin') || null) : null;
    const parentWindow = framed ? win.parent : null;
    const ownWindow = !framed && root.getAttribute('data-mode') === 'ventana';
    const talks = Boolean(hostOrigin && parentWindow);

    const post = (message) => {
        if (talks) parentWindow.postMessage(message, hostOrigin);
    };

    const closePanel = () => {
        if (talks) post(closeMessage());
        else if (ownWindow) win.close();
    };

    post(countMessage(root.getAttribute('data-pending')));

    const closeButton = doc.querySelector('[data-panel-close]');
    if (closeButton && (talks || ownWindow)) {
        closeButton.hidden = false;
        closeButton.addEventListener('click', closePanel);
    }

    doc.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && (talks || ownWindow) && !event.defaultPrevented && !event.target?.closest?.('dialog[open]')) {
            closePanel();
        }

        // «No funciona» is a link that acts as a button: Space presses it too.
        if (event.key === ' ' && event.target?.closest?.('[data-fail-toggle]')) {
            event.preventDefault();
            toggleFailure(event.target.closest('[data-fail-toggle]'));
        }
    });

    win.addEventListener('message', (event) => {
        if (isHostMessage(event, hostOrigin, parentWindow)) doc.querySelector('#contenido')?.focus();
    });

    // «No funciona»: a toggle for its failure form. A form the server sent back with errors starts open.
    const formOf = (toggle) => doc.querySelector('#' + toggle.getAttribute('aria-controls'));
    for (const toggle of doc.querySelectorAll('[data-fail-toggle]')) {
        toggle.setAttribute('role', 'button');
        toggle.setAttribute('aria-expanded', String(Boolean(formOf(toggle)?.classList.contains('is-open'))));
    }

    function toggleFailure(toggle) {
        const form = formOf(toggle);
        if (!form) return;

        const open = !form.classList.contains('is-open');
        if (open) form.classList.add('is-open');
        else form.classList.remove('is-open');
        toggle.setAttribute('aria-expanded', String(open));
        if (open) form.querySelector('textarea')?.focus();
    }

    doc.addEventListener('click', (event) => {
        const toggle = event.target?.closest?.('[data-fail-toggle]');
        if (toggle) {
            event.preventDefault();
            toggleFailure(toggle);

            return;
        }

        const signIn = event.target?.closest?.('[data-panel-sign-in]');
        if (!signIn) return;

        const popup = win.open(signIn.getAttribute('href'), 'gestion-ia-entrar', 'popup,width=520,height=720');
        if (!popup) return; // Blocked: the link opens its new tab instead.

        event.preventDefault();
        const wait = doc.querySelector('[data-sign-in-wait]');
        if (wait) wait.hidden = false;
        startPolling();
    });

    let polling = false;
    function startPolling() {
        const url = root.getAttribute('data-status-url');
        if (polling || !url || typeof win.fetch !== 'function') return;
        polling = true;

        let polls = 0;
        const check = () => {
            polls += 1;
            win.fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
                .then((response) => (response.ok ? response.json() : null))
                .then((status) => {
                    if (status && status.signed_in === true) {
                        win.location.reload();
                    } else if (polls < maxPolls) {
                        later(check, pollMs);
                    } else {
                        polling = false;
                    }
                })
                .catch(() => {
                    if (polls < maxPolls) later(check, pollMs);
                    else polling = false;
                });
        };

        later(check, pollMs);
    }
}
