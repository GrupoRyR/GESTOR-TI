import assert from 'node:assert/strict';
import { test } from 'node:test';

import { setUpHeader } from '../../resources/js/header.js';
import { FakeDocument, FakeStorage } from './fake-dom.mjs';

function fakeSystem(dark) {
    const listeners = [];
    return {
        matches: dark,
        addEventListener: (type, handler) => type === 'change' && listeners.push(handler),
        change(next) {
            this.matches = next;
            for (const handler of listeners) handler({ matches: next });
        },
    };
}

function page({ stored, systemDark = false } = {}) {
    const doc = new FakeDocument();
    const storage = new FakeStorage(stored ? { 'g-theme': stored } : {});
    const system = fakeSystem(systemDark);
    const win = { localStorage: storage, navigator: {}, matchMedia: () => system };

    const menu = doc.element('details', { 'data-menu': '' });
    menu.open = true;
    const summary = doc.element('summary', {}, menu);
    const link = doc.element('a', { href: '/cuenta' }, menu);
    const outside = doc.element('p');

    const toggle = doc.element('button', { 'data-theme-toggle': '', hidden: '' });
    const sun = doc.element('span', { 'data-theme-icon': 'sun', hidden: '' }, toggle);
    const moon = doc.element('span', { 'data-theme-icon': 'moon' }, toggle);

    setUpHeader(doc, win);

    return { doc, storage, system, menu, summary, link, outside, toggle, sun, moon };
}

test('applies the stored theme and reveals the sun/moon button', () => {
    const { doc, toggle, sun } = page({ stored: 'dark' });

    assert.equal(doc.documentElement.getAttribute('data-theme'), 'dark');
    assert.equal(toggle.hidden, false);
    assert.equal(sun.hidden, false);
    assert.equal(toggle.getAttribute('aria-label'), 'Cambiar a modo claro');
});

test('with nothing stored the button follows the system and stores nothing', () => {
    const { doc, storage, toggle } = page({ systemDark: true });

    assert.equal(doc.documentElement.hasAttribute('data-theme'), false);
    assert.equal(toggle.getAttribute('aria-pressed'), 'true');
    assert.equal(storage.getItem('g-theme'), null);
});

test('a press switches to the opposite theme and stores it', () => {
    const { doc, storage, toggle, sun, moon } = page({ systemDark: true });

    doc.dispatch('click', { target: toggle });
    assert.equal(storage.getItem('g-theme'), 'light');
    assert.equal(doc.documentElement.getAttribute('data-theme'), 'light');
    assert.equal(toggle.getAttribute('aria-pressed'), 'false');
    assert.equal(moon.hidden, false);
    assert.equal(sun.hidden, true);

    doc.dispatch('click', { target: moon });
    assert.equal(storage.getItem('g-theme'), 'dark');
    assert.equal(doc.documentElement.getAttribute('data-theme'), 'dark');
});

test('a system change repaints the button only while nothing is stored', () => {
    const { doc, system, toggle } = page({ systemDark: false });
    assert.equal(toggle.getAttribute('aria-pressed'), 'false');

    system.change(true);
    assert.equal(toggle.getAttribute('aria-pressed'), 'true');

    doc.dispatch('click', { target: toggle });
    assert.equal(toggle.getAttribute('aria-pressed'), 'false');
    system.change(false);
    system.change(true);
    assert.equal(toggle.getAttribute('aria-pressed'), 'false');
});

test('works without matchMedia or with blocked storage', () => {
    const doc = new FakeDocument();
    const toggle = doc.element('button', { 'data-theme-toggle': '', hidden: '' });
    const win = {
        navigator: {},
        get localStorage() {
            throw new Error('blocked');
        },
    };

    setUpHeader(doc, win);
    assert.equal(toggle.hidden, false);
    doc.dispatch('click', { target: toggle });
    assert.equal(doc.documentElement.getAttribute('data-theme'), 'dark');
});

test('an outside click closes an open menu; a click inside keeps it open', () => {
    const { doc, menu, summary, outside } = page();

    doc.dispatch('click', { target: summary });
    assert.equal(menu.open, true);

    doc.dispatch('click', { target: outside });
    assert.equal(menu.open, false);
});

test('following a link inside the menu closes it', () => {
    const { doc, menu, link } = page();

    doc.dispatch('click', { target: link });
    assert.equal(menu.open, false);
});

test('Escape closes the only open menu and returns focus to its summary', () => {
    const { doc, menu, summary, outside } = page();

    doc.dispatch('keydown', { key: 'Escape', target: outside });
    assert.equal(menu.open, false);
    assert.equal(summary.focused, true);
});

test('other keys leave the menu open', () => {
    const { doc, menu, outside } = page();

    doc.dispatch('keydown', { key: 'Enter', target: outside });
    assert.equal(menu.open, true);
});

test('"Conservar" is revealed and closes its confirmation, returning focus to the summary', () => {
    const doc = new FakeDocument();
    const confirmation = doc.element('details');
    confirmation.open = true;
    const summary = doc.element('summary', {}, confirmation);
    const form = doc.element('form', {}, confirmation);
    const keep = doc.element('button', { 'data-cancel': '' }, form);
    keep.hidden = true;
    const other = doc.element('details', { 'data-menu': '' });
    other.open = true;

    setUpHeader(doc, { localStorage: new FakeStorage(), navigator: {} });
    assert.equal(keep.hidden, false);

    doc.dispatch('click', { target: keep });
    assert.equal(confirmation.open, false);
    assert.equal(summary.focused, true);
    // Not a menu: the menu rule is untouched.
    assert.equal(other.open, false);
});

test('a click that is not on a "Conservar" button leaves a confirmation open', () => {
    const doc = new FakeDocument();
    const confirmation = doc.element('details');
    confirmation.open = true;
    const submit = doc.element('button', {}, confirmation);

    setUpHeader(doc, { localStorage: new FakeStorage(), navigator: {} });
    doc.dispatch('click', { target: submit });

    assert.equal(confirmation.open, true);
});

test('submitting a data-logout form tells the service worker to purge', () => {
    const doc = new FakeDocument();
    const messages = [];
    const win = {
        localStorage: new FakeStorage(),
        navigator: { serviceWorker: { controller: { postMessage: (m) => messages.push(m) }, getRegistration: async () => null } },
    };
    const form = doc.element('form', { 'data-logout': '' });
    setUpHeader(doc, win);

    doc.dispatch('submit', { target: form });

    assert.deepEqual(messages, ['purge']);
});

test('submitting another form does not purge', () => {
    const doc = new FakeDocument();
    const messages = [];
    const win = {
        localStorage: new FakeStorage(),
        navigator: { serviceWorker: { controller: { postMessage: (m) => messages.push(m) }, getRegistration: async () => null } },
    };
    const form = doc.element('form', {});
    setUpHeader(doc, win);

    doc.dispatch('submit', { target: form });

    assert.deepEqual(messages, []);
});

test('after a refused submit the focus goes to the first invalid field', () => {
    const doc = new FakeDocument();
    const valid = doc.element('input', { name: 'name' });
    const first = doc.element('input', { name: 'email', 'aria-invalid': 'true' });
    const second = doc.element('select', { name: 'role', 'aria-invalid': 'true' });

    setUpHeader(doc, { navigator: {} });

    assert.equal(valid.focused, false);
    assert.equal(first.focused, true);
    assert.equal(second.focused, false);
});

test('the app form error summary keeps the focus', () => {
    const doc = new FakeDocument();
    doc.element('div', { id: 'formulario-error' });
    const field = doc.element('input', { name: 'name', 'aria-invalid': 'true' });

    setUpHeader(doc, { navigator: {} });

    assert.equal(field.focused, false);
});

test('a form on its way is marked busy, a stopped one is not, and pageshow clears the marks', async () => {
    const doc = new FakeDocument();
    const listeners = {};
    const win = { navigator: {}, addEventListener: (type, handler) => (listeners[type] = handler) };
    const form = doc.element('form', {});
    const button = doc.element('button', { type: 'submit' }, form);
    const stopped = doc.element('form', {});

    setUpHeader(doc, win);

    doc.dispatch('submit', { target: form, submitter: button, defaultPrevented: false });
    doc.dispatch('submit', { target: stopped, defaultPrevented: true });
    await new Promise((resolve) => setTimeout(resolve, 5));

    assert.equal(form.getAttribute('aria-busy'), 'true');
    assert.equal(button.hasAttribute('data-busy'), true);
    assert.equal(stopped.hasAttribute('aria-busy'), false);

    listeners.pageshow();
    assert.equal(form.hasAttribute('aria-busy'), false);
    assert.equal(button.hasAttribute('data-busy'), false);
});
