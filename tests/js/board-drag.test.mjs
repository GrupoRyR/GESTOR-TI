import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    EDGE_MAX_STEP,
    EDGE_ZONE,
    Gesture,
    MOUSE_THRESHOLD,
    TOUCH_TOLERANCE,
    columnAt,
    dropTarget,
    edgeScrollDelta,
} from '../../resources/js/board-drag.js';

test('a mouse press becomes a drag only after it has moved a few pixels', () => {
    const gesture = new Gesture({ pointerType: 'mouse', x: 100, y: 100 });

    assert.equal(gesture.move(100 + MOUSE_THRESHOLD - 1, 100), 'pressed');
    assert.equal(gesture.move(100 + MOUSE_THRESHOLD, 100), 'dragging');
    // Once dragging it stays a drag, even when the pointer comes back.
    assert.equal(gesture.move(100, 100), 'dragging');
});

test('the distance counts in both directions, not just along x', () => {
    const gesture = new Gesture({ pointerType: 'pen', x: 0, y: 0 });

    assert.equal(gesture.move(4, 4), 'pressed'); // 5.66 px
    assert.equal(gesture.move(5, 5), 'dragging'); // 7.07 px
});

test('a mouse press released without moving is a tap (the click goes through)', () => {
    const gesture = new Gesture({ pointerType: 'mouse', x: 10, y: 10 });

    gesture.move(12, 11);
    assert.equal(gesture.release(), 'tap');
    assert.equal(gesture.phase, 'ended');
});

test('a released drag is a drop', () => {
    const gesture = new Gesture({ pointerType: 'mouse', x: 0, y: 0 });

    gesture.move(40, 0);
    assert.equal(gesture.release(), 'drop');
});

test('a touch that stays still for the hold lifts the card', () => {
    const gesture = new Gesture({ pointerType: 'touch', x: 50, y: 50 });

    assert.equal(gesture.move(50 + TOUCH_TOLERANCE, 50), 'pressed'); // a little drift is fine
    assert.equal(gesture.hold(), 'dragging');
    // After the lift any movement is the drag.
    assert.equal(gesture.move(300, 400), 'dragging');
    assert.equal(gesture.release(), 'drop');
});

test('a touch that moves before the hold is a scroll and is dropped', () => {
    const gesture = new Gesture({ pointerType: 'touch', x: 50, y: 50 });

    assert.equal(gesture.move(50, 50 + TOUCH_TOLERANCE + 1), 'cancelled');
    // The hold timer firing late changes nothing.
    assert.equal(gesture.hold(), 'cancelled');
});

test('a mouse never needs the hold, and a touch tap releases as a tap', () => {
    const mouse = new Gesture({ pointerType: 'mouse', x: 0, y: 0 });
    assert.equal(mouse.hold(), 'pressed');

    const touch = new Gesture({ pointerType: 'touch', x: 0, y: 0 });
    assert.equal(touch.release(), 'tap');
});

test('cancel ends the gesture', () => {
    const gesture = new Gesture({ pointerType: 'mouse', x: 0, y: 0 });

    assert.equal(gesture.cancel(), 'cancelled');
    assert.equal(gesture.move(100, 100), 'cancelled');
});

const columns = [
    { key: 'pendiente', left: 0, top: 0, right: 100, bottom: 200 },
    { key: 'en_desarrollo', left: 110, top: 0, right: 210, bottom: 200 },
];

test('columnAt finds the column under the point, edges included on the left and top only', () => {
    assert.equal(columnAt(columns, 50, 50), 'pendiente');
    assert.equal(columnAt(columns, 110, 0), 'en_desarrollo');
    assert.equal(columnAt(columns, 100, 50), null); // the right edge and the gap belong to no column
    assert.equal(columnAt(columns, 105, 50), null);
    assert.equal(columnAt(columns, 50, 200), null);
    assert.equal(columnAt(columns, -1, 50), null);
    assert.equal(columnAt([], 5, 5), null);
});

test('dropTarget ignores no column, the own column and columns without a move form', () => {
    const forms = ['pendiente', 'en_pruebas', 'produccion'];

    assert.equal(dropTarget('en_desarrollo', 'en_pruebas', forms), 'en_pruebas');
    assert.equal(dropTarget('en_desarrollo', null, forms), null);
    assert.equal(dropTarget('en_pruebas', 'en_pruebas', forms), null);
    assert.equal(dropTarget('en_desarrollo', 'otro', forms), null);
    assert.equal(dropTarget('en_desarrollo', 'en_desarrollo', forms), null);
});

test('edgeScrollDelta scrolls near the top and bottom edges, harder the closer, and never in the middle', () => {
    const height = 800;

    assert.equal(edgeScrollDelta(400, height), 0);
    assert.equal(edgeScrollDelta(EDGE_ZONE, height), 0);
    assert.equal(edgeScrollDelta(height - EDGE_ZONE, height), 0);

    assert.equal(edgeScrollDelta(0, height), -EDGE_MAX_STEP);
    assert.equal(edgeScrollDelta(-30, height), -EDGE_MAX_STEP); // pointer above the viewport
    assert.equal(edgeScrollDelta(height, height), EDGE_MAX_STEP);
    assert.equal(edgeScrollDelta(height + 30, height), EDGE_MAX_STEP);

    const near = Math.abs(edgeScrollDelta(EDGE_ZONE - 10, height));
    const far = Math.abs(edgeScrollDelta(10, height));
    assert.ok(near > 0 && near < far, 'closer to the edge scrolls faster');
    assert.ok(edgeScrollDelta(10, height) < 0 && edgeScrollDelta(height - 10, height) > 0);
});
