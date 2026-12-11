import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

// widget.js is a classic script served by the Tracker with its configuration in place of a marker
// (App\Http\Controllers\GestionIa\WidgetController). It is run here in a fresh context with a small fake host page, as
// the controller would serve it. Invented hosts only.

const SOURCE = readFileSync(new URL('../../resources/js/gestion-ia/widget.js', import.meta.url), 'utf8');
const TRACKER = 'https://tracker.example.test';
const CONFIG = { tracker: TRACKER, site: 'example.test', panel: '/gestion-ia/panel/', css: '/gestion-ia/widget.css' };

class Node {
    constructor(tag, doc) {
        this.tagName = tag.toUpperCase();
        this.ownerDocument = doc;
        this.attributes = new Map();
        this.children = [];
        this.parentNode = null;
        this.listeners = new Map();
        this.hidden = false;
        this.textContent = '';
        this.className = '';
        this.shadow = null;
        this.focused = false;
        if (tag === 'iframe') this.contentWindow = { posted: [], postMessage(data, target) { this.posted.push({ data, target }); } };
    }

    setAttribute(name, value) { this.attributes.set(name, String(value)); if (name === 'class') this.className = String(value); }
    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
    hasAttribute(name) { return this.attributes.has(name); }
    removeAttribute(name) { this.attributes.delete(name); }
    appendChild(child) { child.parentNode = this; this.children.push(child); return child; }
    append(...children) { children.forEach((child) => this.appendChild(child)); }
    addEventListener(type, handler) { this.listeners.set(type, [...(this.listeners.get(type) ?? []), handler]); }
    dispatch(type, event = {}) { for (const handler of this.listeners.get(type) ?? []) handler({ preventDefault() {}, ...event }); }
    focus() { this.ownerDocument.activeElement = this; this.focused = true; }
    attachShadow(options) { this.shadowOptions = options; this.shadow = new Node('#shadow-root', this.ownerDocument); return this.shadow; }
    get classList() {
        const node = this;
        const list = () => node.className.split(/\s+/).filter(Boolean);
        return {
            contains: (name) => list().includes(name),
            add: (name) => { if (!list().includes(name)) node.className = [...list(), name].join(' '); },
            remove: (name) => { node.className = list().filter((n) => n !== name).join(' '); },
            toggle: (name, force) => { const on = force ?? !list().includes(name); if (on) this.add?.(name); node.className = on ? [...new Set([...list(), name])].join(' ') : list().filter((n) => n !== name).join(' '); return on; },
        };
    }
    get innerHTML() { throw new Error('innerHTML must not be used'); }
    set innerHTML(value) { throw new Error('innerHTML must not be used'); }
    find(predicate) {
        const all = [];
        const walk = (node) => { for (const child of node.children) { all.push(child); walk(child); } if (node.shadow) walk(node.shadow); };
        walk(this);
        return all.filter(predicate);
    }
}

function host({ href = 'https://cartera.example.test/cartera/mes', code = 'APP-61', theme = null, withScript = true } = {}) {
    const url = new URL(href);
    const doc = {
        listeners: new Map(),
        activeElement: null,
        createElement(tag) { return new Node(tag, doc); },
        createElementNS(ns, tag) { return new Node(tag, doc); },
        addEventListener(type, handler) { this.listeners.set(type, [...(this.listeners.get(type) ?? []), handler]); },
        dispatch(type, event) { for (const handler of this.listeners.get(type) ?? []) handler(event); },
        querySelector(selector) { return selector === '[data-gestion-ia-widget]' ? ((doc.body?.children ?? []).find((c) => c.hasAttribute('data-gestion-ia-widget')) ?? null) : null; },
    };
    doc.documentElement = new Node('html', doc);
    if (theme) doc.documentElement.setAttribute('data-theme', theme);
    doc.body = new Node('body', doc);
    doc.currentScript = withScript ? new Node('script', doc) : null;
    if (withScript) {
        doc.currentScript.setAttribute('src', TRACKER + '/gestion-ia/widget.js');
        if (code !== null) doc.currentScript.setAttribute('data-proyecto', code);
    }

    const win = {
        location: { href: url.href, origin: url.origin, hostname: url.hostname, protocol: url.protocol },
        listeners: new Map(),
        opened: [],
        addEventListener(type, handler) { this.listeners.set(type, [...(this.listeners.get(type) ?? []), handler]); },
        dispatch(type, event) { for (const handler of this.listeners.get(type) ?? []) handler(event); },
        open(...args) { this.opened.push(args); return null; },
        encodeURIComponent,
    };

    return { doc, win };
}

function run(page, config = CONFIG) {
    const context = { window: page.win, document: page.doc, encodeURIComponent, JSON, Object, Array, Math, String, Number, RegExp };
    context.self = context.window;
    vm.createContext(context);
    vm.runInContext(SOURCE.replace('__GESTION_IA_CONFIG__', JSON.stringify(config)), context);

    const widgetHost = (page.doc.body?.children ?? []).find((c) => c.hasAttribute('data-gestion-ia-widget')) ?? null;
    const all = (predicate) => (widgetHost ? widgetHost.find(predicate) : []);
    return {
        context,
        widgetHost,
        button: all((n) => n.tagName === 'BUTTON')[0] ?? null,
        badge: all((n) => n.hasAttribute('data-badge'))[0] ?? null,
        label: all((n) => n.hasAttribute('data-count-label'))[0] ?? null,
        panel: all((n) => n.hasAttribute('data-panel'))[0] ?? null,
        iframe: all((n) => n.tagName === 'IFRAME')[0] ?? null,
        link: all((n) => n.tagName === 'LINK')[0] ?? null,
        wrap: all((n) => n.hasAttribute('data-wrap'))[0] ?? null,
    };
}

const count = (pending) => ({ source: 'gestion-ia', version: 1, type: 'count', pending });
const close = () => ({ source: 'gestion-ia', version: 1, type: 'close' });

// ---- Not breaking the host -----------------------------------------------------------------------------------------

test('it defines no global and uses no innerHTML', () => {
    const page = host();
    const { context, widgetHost } = run(page);
    const allowed = new Set(['window', 'document', 'encodeURIComponent', 'JSON', 'Object', 'Array', 'Math', 'String', 'Number', 'RegExp', 'self']);

    assert.deepEqual(Object.keys(context).filter((key) => !allowed.has(key)), []);
    assert.deepEqual(Object.keys(page.win).filter((key) => !['location', 'listeners', 'opened', 'addEventListener', 'dispatch', 'open', 'encodeURIComponent'].includes(key)), []);
    assert.ok(widgetHost, 'the widget adds one host element');
});

test('everything lives in a closed shadow root, styled only by the Tracker stylesheet', () => {
    const { widgetHost, link, wrap } = run(host());

    assert.equal(widgetHost.shadowOptions.mode, 'closed');
    assert.equal(link.getAttribute('rel'), 'stylesheet');
    assert.equal(link.getAttribute('href'), TRACKER + '/gestion-ia/widget.css');
    assert.equal(widgetHost.hasAttribute('style'), false);
    assert.equal(wrap.hidden, true, 'nothing shows before the stylesheet has loaded');
    link.dispatch('load');
    assert.equal(wrap.hidden, false);
});

test('it does nothing without a valid project code, without a configuration or when it already ran', () => {
    for (const code of [null, '', 'APP 61', '<b>', 'A'.repeat(40), '../x']) {
        assert.equal(run(host({ code })).widgetHost, null, `code ${code}`);
    }
    assert.equal(run(host(), { ...CONFIG, tracker: '' }).widgetHost, null);
    assert.equal(run(host({ withScript: false })).widgetHost, null);

    const page = host();
    run(page);
    run(page);
    assert.equal(page.doc.body.children.filter((c) => c.hasAttribute('data-gestion-ia-widget')).length, 1);
});

// ---- Same site: the panel in an iframe ------------------------------------------------------------------------------

test('on the same site it frames the panel with the host origin and the project code', () => {
    const { iframe, panel, button } = run(host());

    assert.ok(iframe);
    assert.equal(iframe.getAttribute('src'), TRACKER + '/gestion-ia/panel/APP-61?origen=' + encodeURIComponent('https://cartera.example.test'));
    assert.equal(iframe.getAttribute('title'), 'Gestión TI: pruebas y solicitudes de esta app');
    assert.equal(panel.hidden, true);
    assert.equal(button.getAttribute('aria-expanded'), 'false');
    assert.equal(button.textContent.includes('Pruebas y solicitudes') || button.find((n) => n.textContent.includes('Pruebas y solicitudes')).length > 0, true);
});

test('a subdomain of the site counts as the same site; a look-alike does not', () => {
    assert.ok(run(host({ href: 'https://a.b.example.test/x' })).iframe);
    assert.ok(run(host({ href: 'https://example.test/x' })).iframe);
    assert.equal(run(host({ href: 'https://example.test.evil.test/x' })).iframe, null);
    assert.equal(run(host({ href: 'https://evilexample.test/x' })).iframe, null);
    assert.equal(run(host({ href: 'http://cartera.example.test/x' })).iframe, null, 'plain http never frames');
    assert.equal(run(host(), { ...CONFIG, site: '' }).iframe, null, 'no site configured: always a window');
});

test('the launcher opens and closes the panel; the one orange is the launcher only while closed', () => {
    const { button, panel, iframe } = run(host());

    assert.equal(button.classList.contains('is-primary'), true);
    button.dispatch('click');
    assert.equal(panel.hidden, false);
    assert.equal(button.getAttribute('aria-expanded'), 'true');
    assert.equal(button.classList.contains('is-primary'), false);
    // Objects made in the script's own context: compared by value.
    assert.deepEqual(JSON.parse(JSON.stringify(iframe.contentWindow.posted)), [{ data: { source: 'gestion-ia-host', version: 1, type: 'open' }, target: TRACKER }]);

    button.dispatch('click');
    assert.equal(panel.hidden, true);
    assert.equal(button.getAttribute('aria-expanded'), 'false');
});

test('Esc on the host page closes the panel and the focus goes back to the launcher', () => {
    const page = host();
    const { button, panel } = run(page);
    button.dispatch('click');

    page.doc.dispatch('keydown', { key: 'Escape' });
    assert.equal(panel.hidden, true);
    assert.equal(button.focused, true);
});

test('the badge shows the count from the panel, as text, only from the Tracker origin and the iframe', () => {
    const page = host();
    const { badge, label, iframe } = run(page);

    page.win.dispatch('message', { origin: TRACKER, source: iframe.contentWindow, data: count(3) });
    assert.equal(badge.hidden, false);
    assert.equal(badge.textContent, '3');
    assert.match(label.textContent, /3 pruebas por verificar/);

    const rejected = [
        { origin: 'https://evil.example.test', source: iframe.contentWindow, data: count(7) },
        { origin: TRACKER, source: {}, data: count(7) },
        { origin: TRACKER, source: iframe.contentWindow, data: { ...count(7), extra: 1 } },
        { origin: TRACKER, source: iframe.contentWindow, data: count('7') },
        { origin: TRACKER, source: iframe.contentWindow, data: count('<img src=x onerror=alert(1)>') },
        { origin: TRACKER, source: iframe.contentWindow, data: count(1.5) },
        { origin: TRACKER, source: iframe.contentWindow, data: count(-1) },
        { origin: TRACKER, source: iframe.contentWindow, data: count(5000) },
        { origin: TRACKER, source: iframe.contentWindow, data: { ...count(7), version: 2 } },
        { origin: TRACKER, source: iframe.contentWindow, data: '{"type":"count","pending":7}' },
    ];
    for (const event of rejected) page.win.dispatch('message', event);
    assert.equal(badge.textContent, '3');

    page.win.dispatch('message', { origin: TRACKER, source: iframe.contentWindow, data: count(0) });
    assert.equal(badge.hidden, true);
});

test('«close» from the panel closes it, only from the Tracker origin and the iframe', () => {
    const page = host();
    const { button, panel, iframe } = run(page);
    button.dispatch('click');

    page.win.dispatch('message', { origin: 'https://evil.example.test', source: iframe.contentWindow, data: close() });
    page.win.dispatch('message', { origin: TRACKER, source: {}, data: close() });
    assert.equal(panel.hidden, false);

    page.win.dispatch('message', { origin: TRACKER, source: iframe.contentWindow, data: close() });
    assert.equal(panel.hidden, true);
    assert.equal(button.focused, true);
});

// ---- Another site: the panel in its own window ---------------------------------------------------------------------

test('on another site the launcher opens the panel in a small top-level window and shows no count', () => {
    const page = host({ href: 'https://proveedores.example.net/pedidos' });
    const { iframe, badge, button } = run(page);

    assert.equal(iframe, null);
    assert.equal(badge.hidden, true);
    button.dispatch('click');

    assert.equal(page.win.opened.length, 1);
    const [url, name, features] = page.win.opened[0];
    assert.equal(url, TRACKER + '/gestion-ia/panel/APP-61?modo=ventana');
    assert.equal(typeof name, 'string');
    assert.match(features, /popup/);
    assert.match(features, /noopener/);
    assert.equal(button.hasAttribute('aria-expanded'), false);
});

test('the host page theme, when it says light or dark, is followed', () => {
    assert.equal(run(host({ theme: 'dark' })).wrap.getAttribute('data-theme'), 'dark');
    assert.equal(run(host({ theme: 'weird' })).wrap.getAttribute('data-theme'), null);
});

test('loaded in <head> before <body> exists, it waits instead of breaking the host', () => {
    const page = host();
    const body = page.doc.body;
    page.doc.body = null;
    assert.doesNotThrow(() => run(page));

    page.doc.body = body;
    page.doc.dispatch('DOMContentLoaded', {});
    assert.equal(body.children.filter((c) => c.hasAttribute('data-gestion-ia-widget')).length, 1);
});
