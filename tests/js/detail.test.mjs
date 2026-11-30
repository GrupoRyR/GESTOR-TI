import assert from 'node:assert/strict';
import { test } from 'node:test';

import { SCROLL_PREFIX, SCROLL_TTL_MS, saveScroll, takeScroll } from '../../resources/js/detail.js';

/** A storage that behaves like sessionStorage for the three calls the script makes. */
function fakeStorage(initial = {}) {
    const data = { ...initial };
    return {
        data,
        getItem: (key) => (key in data ? data[key] : null),
        setItem: (key, value) => {
            data[key] = String(value);
        },
        removeItem: (key) => {
            delete data[key];
        },
    };
}

test('a saved position comes back once, rounded, for the same path', () => {
    const storage = fakeStorage();
    saveScroll(storage, '/apps/APP-05', 412.6, 1000);

    assert.equal(takeScroll(storage, '/apps/APP-05', 1500), 413);
    assert.equal(takeScroll(storage, '/apps/APP-05', 1500), null, 'used once');
});

test('another path never sees the position', () => {
    const storage = fakeStorage();
    saveScroll(storage, '/apps/APP-05', 300, 1000);

    assert.equal(takeScroll(storage, '/apps/APP-06', 1100), null);
    assert.ok(`${SCROLL_PREFIX}/apps/APP-05` in storage.data, 'the other path keeps its own entry');
});

test('a position older than the limit is dropped and removed', () => {
    const storage = fakeStorage();
    saveScroll(storage, '/apps/APP-05', 300, 1000);

    assert.equal(takeScroll(storage, '/apps/APP-05', 1000 + SCROLL_TTL_MS + 1), null);
    assert.deepEqual(storage.data, {});
});

test('the limit itself still counts as fresh and a clock that went back does not', () => {
    const storage = fakeStorage();
    saveScroll(storage, '/p', 50, 5000);
    assert.equal(takeScroll(storage, '/p', 5000 + SCROLL_TTL_MS), 50);

    saveScroll(storage, '/p', 50, 5000);
    assert.equal(takeScroll(storage, '/p', 4000), null);
});

test('junk in the storage is ignored, never thrown', () => {
    for (const raw of ['not json', '{}', '{"y":-5,"at":1}', '{"y":"7","at":1}', '{"y":7}', 'null', '[]']) {
        const storage = fakeStorage({ [`${SCROLL_PREFIX}/p`]: raw });
        assert.equal(takeScroll(storage, '/p', 10), null, raw);
    }
});

test('a blocked storage means no restore, not an error', () => {
    const blocked = {
        getItem() {
            throw new Error('blocked');
        },
        setItem() {
            throw new Error('blocked');
        },
        removeItem() {
            throw new Error('blocked');
        },
    };

    assert.doesNotThrow(() => saveScroll(blocked, '/p', 10, 1));
    assert.equal(takeScroll(blocked, '/p', 2), null);
});
