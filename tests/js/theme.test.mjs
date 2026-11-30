import assert from 'node:assert/strict';
import { test } from 'node:test';

import { applyTheme, effectiveTheme, mediaFor, nextTheme, paintToggle, readTheme, storeTheme, THEME_KEY } from '../../resources/js/theme.js';
import { FakeDocument, FakeStorage } from './fake-dom.mjs';

const LIGHT = '(prefers-color-scheme: light)';
const DARK = '(prefers-color-scheme: dark)';

test('mediaFor keeps the original media when the system decides', () => {
    assert.equal(mediaFor(DARK, null), DARK);
    assert.equal(mediaFor(DARK, 'bogus'), DARK);
});

test('mediaFor turns a scheme media into all / not all for a chosen theme', () => {
    assert.equal(mediaFor(DARK, 'dark'), 'all');
    assert.equal(mediaFor(LIGHT, 'dark'), 'not all');
    assert.equal(mediaFor(LIGHT, 'light'), 'all');
    assert.equal(mediaFor(DARK, 'light'), 'not all');
});

test('mediaFor leaves media without a color scheme untouched', () => {
    assert.equal(mediaFor('(min-width: 768px)', 'dark'), '(min-width: 768px)');
});

test('readTheme accepts only light or dark', () => {
    assert.equal(readTheme(new FakeStorage({ [THEME_KEY]: 'dark' })), 'dark');
    assert.equal(readTheme(new FakeStorage({ [THEME_KEY]: 'light' })), 'light');
    assert.equal(readTheme(new FakeStorage({ [THEME_KEY]: '<script>' })), null);
    assert.equal(readTheme(new FakeStorage()), null);
});

test('readTheme survives blocked storage', () => {
    const blocked = {
        getItem() {
            throw new Error('blocked');
        },
    };
    assert.equal(readTheme(blocked), null);
});

test('storeTheme stores a valid theme and clears the key for the system', () => {
    const storage = new FakeStorage();
    storeTheme(storage, 'dark');
    assert.equal(storage.getItem(THEME_KEY), 'dark');
    storeTheme(storage, null);
    assert.equal(storage.getItem(THEME_KEY), null);
});

test('storeTheme survives blocked storage', () => {
    const blocked = {
        setItem() {
            throw new Error('blocked');
        },
    };
    assert.doesNotThrow(() => storeTheme(blocked, 'dark'));
});

test('applyTheme sets data-theme and rewrites the theme-color metas', () => {
    const doc = new FakeDocument();
    const light = doc.element('meta', { name: 'theme-color', content: '#F5F5F2', media: LIGHT });
    const dark = doc.element('meta', { name: 'theme-color', content: '#121315', media: DARK });

    applyTheme(doc, 'dark');

    assert.equal(doc.documentElement.getAttribute('data-theme'), 'dark');
    assert.equal(light.getAttribute('media'), 'not all');
    assert.equal(dark.getAttribute('media'), 'all');
});

test('applyTheme with the system restores the original media and removes data-theme', () => {
    const doc = new FakeDocument();
    const dark = doc.element('meta', { name: 'theme-color', content: '#121315', media: DARK });

    applyTheme(doc, 'light');
    assert.equal(dark.getAttribute('media'), 'not all');

    applyTheme(doc, null);
    assert.equal(doc.documentElement.hasAttribute('data-theme'), false);
    assert.equal(dark.getAttribute('media'), DARK);
});

test('effectiveTheme is the chosen theme, else the system one', () => {
    const doc = new FakeDocument();
    assert.equal(effectiveTheme(doc, true), 'dark');
    assert.equal(effectiveTheme(doc, false), 'light');

    doc.documentElement.setAttribute('data-theme', 'light');
    assert.equal(effectiveTheme(doc, true), 'light');

    doc.documentElement.setAttribute('data-theme', 'bogus');
    assert.equal(effectiveTheme(doc, true), 'dark');
});

test('nextTheme is the opposite of the theme in effect', () => {
    const doc = new FakeDocument();
    assert.equal(nextTheme(doc, true), 'light');
    assert.equal(nextTheme(doc, false), 'dark');

    doc.documentElement.setAttribute('data-theme', 'dark');
    assert.equal(nextTheme(doc, false), 'light');
});

function toggle(doc) {
    const button = doc.element('button', { 'data-theme-toggle': '', hidden: '' });
    const sun = doc.element('span', { 'data-theme-icon': 'sun', hidden: '' }, button);
    const moon = doc.element('span', { 'data-theme-icon': 'moon' }, button);

    return { button, sun, moon };
}

test('paintToggle shows the button with the sun, aria-pressed and a label in dark', () => {
    const doc = new FakeDocument();
    const { button, sun, moon } = toggle(doc);

    paintToggle(doc, true);

    assert.equal(button.hidden, false);
    assert.equal(button.getAttribute('aria-pressed'), 'true');
    assert.equal(button.getAttribute('aria-label'), 'Cambiar a modo claro');
    assert.equal(sun.hidden, false);
    assert.equal(moon.hidden, true);
});

test('paintToggle shows the moon and says what a press does in light', () => {
    const doc = new FakeDocument();
    const { button, sun, moon } = toggle(doc);
    doc.documentElement.setAttribute('data-theme', 'light');

    paintToggle(doc, true);

    assert.equal(button.getAttribute('aria-pressed'), 'false');
    assert.equal(button.getAttribute('aria-label'), 'Cambiar a modo oscuro');
    assert.equal(sun.hidden, true);
    assert.equal(moon.hidden, false);
});
