// Board drag and drop: the pure parts (no DOM), so tests/js/board-drag.test.mjs can run them as they are.
// resources/js/board.js wires them to the page.
//
// A press becomes a drag in one of two ways, so a plain click and a vertical scroll keep working:
// - mouse and pen: after the pointer has moved a few pixels;
// - touch: after the finger has stayed almost still for a moment (a long press). Moving first means scrolling,
//   so the gesture is dropped and the browser scrolls the page.

export const MOUSE_THRESHOLD = 6; // px of movement before a mouse press turns into a drag
export const TOUCH_HOLD_MS = 300; // press time before a touch lifts the card
export const TOUCH_TOLERANCE = 8; // px a finger may drift during the hold before it counts as a scroll
export const EDGE_ZONE = 72; // px from the top or bottom of the viewport where dragging scrolls the page
export const EDGE_MAX_STEP = 14; // px per frame at the very edge

/**
 * One press-and-move gesture. It only decides what the gesture is; the page does the drawing.
 * phase: 'pressed' (waiting) -> 'dragging' | 'cancelled'; release() ends it.
 */
export class Gesture {
    constructor({ pointerType = 'mouse', x, y }) {
        this.touch = pointerType === 'touch';
        this.startX = x;
        this.startY = y;
        this.phase = 'pressed';
    }

    #distance(x, y) {
        return Math.hypot(x - this.startX, y - this.startY);
    }

    /** The pointer moved. Returns the phase. */
    move(x, y) {
        if (this.phase !== 'pressed') return this.phase;

        const distance = this.#distance(x, y);
        if (this.touch) {
            // Moving before the hold is over is a scroll, not a drag.
            if (distance > TOUCH_TOLERANCE) this.phase = 'cancelled';
        } else if (distance >= MOUSE_THRESHOLD) {
            this.phase = 'dragging';
        }
        return this.phase;
    }

    /** The touch hold time elapsed. Returns the phase. */
    hold() {
        if (this.touch && this.phase === 'pressed') this.phase = 'dragging';
        return this.phase;
    }

    /** The pointer was released: a drag ends in a drop, anything else was a tap or click. */
    release() {
        const result = this.phase === 'dragging' ? 'drop' : 'tap';
        this.phase = 'ended';
        return result;
    }

    cancel() {
        this.phase = 'cancelled';
        return this.phase;
    }
}

/**
 * The column under a point. `columns` are { key, left, top, right, bottom } rectangles; the left and top edges
 * belong to the column, the right and bottom ones do not. Returns the key, or null.
 */
export function columnAt(columns, x, y) {
    for (const column of columns) {
        if (x >= column.left && x < column.right && y >= column.top && y < column.bottom) return column.key;
    }
    return null;
}

/**
 * The status to move to when the card is dropped on `toKey`, or null when nothing should happen: no column,
 * the card's own column, or a column the card has no move form for (for example the "Otro" column).
 */
export function dropTarget(fromKey, toKey, availableTargets) {
    if (!toKey || toKey === fromKey) return null;
    return availableTargets.includes(toKey) ? toKey : null;
}

/** How far to scroll the page this frame while a card is held near the top or bottom edge (negative is up). */
export function edgeScrollDelta(y, viewportHeight) {
    let step = 0;
    if (y < EDGE_ZONE) {
        step = -Math.round(EDGE_MAX_STEP * Math.min(1, (EDGE_ZONE - Math.max(y, 0)) / EDGE_ZONE));
    } else if (y > viewportHeight - EDGE_ZONE) {
        step = Math.round(EDGE_MAX_STEP * Math.min(1, (y - (viewportHeight - EDGE_ZONE)) / EDGE_ZONE));
    }
    return step === 0 ? 0 : step; // never -0
}
