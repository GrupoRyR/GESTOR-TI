import assert from 'node:assert/strict';
import { test } from 'node:test';

import { clampCount, closeMessage, countMessage, isHostMessage } from '../../resources/js/gestion-ia-panel-core.js';
import { setUpPanel } from '../../resources/js/gestion-ia-panel.js';
import { FakeDocument } from './fake-dom.mjs';

const HOST = 'https://cartera.example.test';

function fakeParent() {
    return { sent: [], postMessage(data, target) { this.sent.push({ data, target }); } };
}

function fakeWindow({ parent = null } = {}) {
    const win = {
        listeners: new Map(),
        timers: [],
        opened: [],
        closed: false,
        reloaded: false,
        openResult: {},
        fetchResults: [],
        addEventListener(type, handler) { this.listeners.set(type, [...(this.listeners.get(type) ?? []), handler]); },
        dispatch(type, event) { for (const handler of this.listeners.get(type) ?? []) handler(event); },
        setTimeout(fn) { this.timers.push(fn); },
        runTimers() { const due = this.timers; this.timers = []; due.forEach((fn) => fn()); },
        open(url, name, features) { this.opened.push({ url, name, features }); return this.openResult; },
        close() { this.closed = true; },
        location: { reload: () => { win.reloaded = true; } },
        fetch(url) { win.fetchedUrl = url; const next = win.fetchResults.shift() ?? { signed_in: false }; return Promise.resolve({ ok: true, json: () => Promise.resolve(next) }); },
    };
    win.parent = parent ?? win;
    return win;
}

function panelPage({ hostOrigin = HOST, mode = 'marco', pending = '3' } = {}) {
    const doc = new FakeDocument();
    const attrs = { 'data-gestion-ia-panel': '', 'data-mode': mode, 'data-pending': pending, 'data-status-url': '/gestion-ia/panel/APP-61/estado' };
    if (hostOrigin) attrs['data-host-origin'] = hostOrigin;
    const root = doc.element('div', attrs);
    const close = doc.element('button', { 'data-panel-close': '', hidden: '' }, root);
    const main = doc.element('main', { id: 'contenido' }, root);
    const toggle = doc.element('a', { href: '#fallo-7', 'data-fail-toggle': '', 'aria-controls': 'fallo-7' }, main);
    const form = doc.element('form', { id: 'fallo-7', class: 't-pcheck__fail' }, main);
    const reason = doc.element('textarea', {}, form);
    return { doc, root, close, main, toggle, form, reason };
}

const keydown = (key, target) => ({ key, target, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } });
const click = (target) => ({ target, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } });

// ---- The message shapes --------------------------------------------------------------------------------------------

test('counts are whole numbers from 0 to 999', () => {
    assert.equal(clampCount('3'), 3);
    assert.equal(clampCount(5000), 999);
    for (const bad of ['-1', '2.5', 'abc', '', null, undefined, NaN, -4, 1.5, '<b>1</b>']) assert.equal(clampCount(bad), 0);
    assert.deepEqual(countMessage('2'), { source: 'gestion-ia', version: 1, type: 'count', pending: 2 });
    assert.deepEqual(closeMessage(), { source: 'gestion-ia', version: 1, type: 'close' });
});

test('the host «open» is accepted only from the expected origin and window with the exact shape', () => {
    const parent = {};
    const ok = { origin: HOST, source: parent, data: { source: 'gestion-ia-host', version: 1, type: 'open' } };

    assert.equal(isHostMessage(ok, HOST, parent), true);
    assert.equal(isHostMessage({ ...ok, origin: 'https://evil.example.test' }, HOST, parent), false);
    assert.equal(isHostMessage({ ...ok, origin: 'null' }, HOST, parent), false);
    assert.equal(isHostMessage({ ...ok, source: {} }, HOST, parent), false);
    assert.equal(isHostMessage(ok, null, parent), false);
    assert.equal(isHostMessage({ ...ok, data: { ...ok.data, extra: '<img src=x>' } }, HOST, parent), false);
    assert.equal(isHostMessage({ ...ok, data: { ...ok.data, version: '1' } }, HOST, parent), false);
    assert.equal(isHostMessage({ ...ok, data: { ...ok.data, type: 'close' } }, HOST, parent), false);
    assert.equal(isHostMessage({ ...ok, data: { source: 'gestion-ia-host', version: 1 } }, HOST, parent), false);
    assert.equal(isHostMessage({ ...ok, data: 'open' }, HOST, parent), false);
    assert.equal(isHostMessage({ ...ok, data: ['open'] }, HOST, parent), false);
});

// ---- Inside the launcher's iframe ----------------------------------------------------------------------------------

test('framed with a host origin, it posts the count to that exact origin, never to *', () => {
    const parent = fakeParent();
    const { doc } = panelPage();
    setUpPanel(doc, fakeWindow({ parent }));

    assert.deepEqual(parent.sent, [{ data: { source: 'gestion-ia', version: 1, type: 'count', pending: 3 }, target: HOST }]);
});

test('framed without a host origin the server accepted, it posts nothing and keeps the close button hidden', () => {
    const parent = fakeParent();
    const { doc, close } = panelPage({ hostOrigin: null });
    setUpPanel(doc, fakeWindow({ parent }));

    assert.deepEqual(parent.sent, []);
    assert.equal(close.hidden, true);
});

test('the close button and Esc ask the host to close the panel', () => {
    const parent = fakeParent();
    const { doc, close, main } = panelPage();
    setUpPanel(doc, fakeWindow({ parent }));
    parent.sent = [];

    assert.equal(close.hidden, false);
    close.dispatch('click', {});
    doc.dispatch('keydown', keydown('Escape', main));

    assert.deepEqual(parent.sent.map((m) => [m.data.type, m.target]), [['close', HOST], ['close', HOST]]);
});

test('only the host «open» from the parent and the host origin moves the focus into the panel', () => {
    const parent = fakeParent();
    const { doc, main } = panelPage();
    const win = fakeWindow({ parent });
    setUpPanel(doc, win);
    const data = { source: 'gestion-ia-host', version: 1, type: 'open' };

    win.dispatch('message', { origin: 'https://evil.example.test', source: parent, data });
    win.dispatch('message', { origin: HOST, source: {}, data });
    assert.equal(main.focused, false);

    win.dispatch('message', { origin: HOST, source: parent, data });
    assert.equal(main.focused, true);
});

// ---- Its own window (A6) -------------------------------------------------------------------------------------------

test('in its own window the close button and Esc close the window and nothing is posted', () => {
    const { doc, close, main } = panelPage({ mode: 'ventana', hostOrigin: null });
    const win = fakeWindow();
    setUpPanel(doc, win);

    assert.equal(close.hidden, false);
    doc.dispatch('keydown', keydown('Escape', main));
    assert.equal(win.closed, true);
});

// ---- «No funciona» -------------------------------------------------------------------------------------------------

test('«No funciona» becomes a toggle that opens its form and focuses the reason', () => {
    const { doc, toggle, form, reason } = panelPage();
    setUpPanel(doc, fakeWindow({ parent: fakeParent() }));

    assert.equal(toggle.getAttribute('role'), 'button');
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');

    const event = click(toggle);
    doc.dispatch('click', event);
    assert.equal(event.defaultPrevented, true);
    assert.equal(form.classList.contains('is-open'), true);
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(reason.focused, true);

    doc.dispatch('keydown', keydown(' ', toggle));
    assert.equal(form.classList.contains('is-open'), false);
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');
});

// ---- Signing in from inside the iframe -----------------------------------------------------------------------------

test('«Iniciar sesión» opens a popup and the panel reloads once the session exists', async () => {
    const { doc, root } = panelPage({ pending: '0' });
    const link = doc.element('a', { href: '/gestion-ia/panel/APP-61/entrar?volver=listo', 'data-panel-sign-in': '' }, root);
    const wait = doc.element('p', { 'data-sign-in-wait': '', hidden: '' }, root);
    const win = fakeWindow({ parent: fakeParent() });
    win.fetchResults = [{ signed_in: false, pending: null }, { signed_in: true, pending: 2 }];
    setUpPanel(doc, win, { pollMs: 1 });

    const event = click(link);
    doc.dispatch('click', event);
    assert.equal(event.defaultPrevented, true);
    assert.deepEqual(win.opened.map((o) => o.url), ['/gestion-ia/panel/APP-61/entrar?volver=listo']);
    assert.equal(wait.hidden, false);

    for (let i = 0; i < 2; i += 1) {
        win.runTimers();
        await new Promise((resolve) => setImmediate(resolve));
    }

    assert.equal(win.fetchedUrl, '/gestion-ia/panel/APP-61/estado');
    assert.equal(win.reloaded, true);
});

test('a blocked popup leaves the link to open its new tab', () => {
    const { doc, root } = panelPage();
    const link = doc.element('a', { href: '/entrar', 'data-panel-sign-in': '' }, root);
    const win = fakeWindow({ parent: fakeParent() });
    win.openResult = null;
    setUpPanel(doc, win);

    const event = click(link);
    doc.dispatch('click', event);
    assert.equal(event.defaultPrevented, false);
});

test('the end page of the sign-in closes itself only when the session exists', () => {
    const doc = new FakeDocument();
    doc.element('div', { 'data-gestion-ia-done': '', 'data-signed-in': '' });
    const win = fakeWindow();
    setUpPanel(doc, win);
    win.runTimers();
    assert.equal(win.closed, true);

    const other = new FakeDocument();
    other.element('div', { 'data-gestion-ia-done': '' });
    const win2 = fakeWindow();
    setUpPanel(other, win2);
    win2.runTimers();
    assert.equal(win2.closed, false);
});
