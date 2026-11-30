import assert from 'node:assert/strict';
import { test } from 'node:test';

import { setUpForm } from '../../resources/js/form.js';
import { FakeDocument } from './fake-dom.mjs';

function page() {
    const doc = new FakeDocument();
    const fold = doc.element('details', { id: 'agregar-persona' });
    const input = doc.element('input', { id: 'campo-new_person', name: 'new_person' }, fold);
    const button = doc.element('button', { type: 'submit', name: 'return_to', value: 'APP-05' }, fold);
    const other = doc.element('input', { id: 'campo-name', name: 'name' });

    button.clicks = 0;
    button.click = () => {
        button.clicks += 1;
    };

    setUpForm(doc);

    return { doc, input, button, other };
}

function press(doc, target, extra = {}) {
    const event = { key: 'Enter', target, prevented: false, preventDefault() { this.prevented = true; }, ...extra };
    doc.dispatch('keydown', event);

    return event;
}

test('Enter in the new-person input clicks its own add button instead of saving the app', () => {
    const { doc, input, button } = page();

    const event = press(doc, input);

    assert.equal(button.clicks, 1);
    assert.equal(event.prevented, true);
});

test('Enter in any other field is left alone: it still saves the app', () => {
    const { doc, other, button } = page();

    const event = press(doc, other);

    assert.equal(button.clicks, 0);
    assert.equal(event.prevented, false);
});

test('other keys in the new-person input do nothing', () => {
    const { doc, input, button } = page();

    const event = press(doc, input, { key: 'a' });

    assert.equal(button.clicks, 0);
    assert.equal(event.prevented, false);
});

test('a modified Enter and an Enter that confirms an input method composition are left alone', () => {
    const { doc, input, button } = page();

    for (const extra of [{ ctrlKey: true }, { metaKey: true }, { altKey: true }, { shiftKey: true }, { isComposing: true }]) {
        const event = press(doc, input, extra);
        assert.equal(event.prevented, false, JSON.stringify(extra));
    }

    assert.equal(button.clicks, 0);
});

test('without a button in the fold nothing is prevented', () => {
    const doc = new FakeDocument();
    const fold = doc.element('details');
    const input = doc.element('input', { name: 'new_person' }, fold);
    setUpForm(doc);

    const event = press(doc, input);

    assert.equal(event.prevented, false);
});
