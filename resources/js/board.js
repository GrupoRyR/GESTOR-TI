// Board drag and drop: press a card and drag it to another status column. Loaded by header.js only on the board,
// and only worth anything to someone who may move cards (those cards carry `data-move`).
//
// Nothing here moves a card by itself. Dropping submits the card's own hidden move form for the target status
// (`.t-move-forms`: POST, CSRF token and `from` check), so the server rules, the audit and the refusal message of
// a stale board are the server's. Dragging is the only way to move a card from the board; the status field of the
// edit form is the way without a pointer.
//
// Mouse: the drag starts after a few pixels. Touch: after a long press, so scrolling the page still works.
// The decisions live in board-drag.js; this file only reads and draws the page. Styles are set through the CSSOM
// (allowed by the page's CSP), never with a style attribute.

import { Gesture, TOUCH_HOLD_MS, columnAt, dropTarget, edgeScrollDelta } from './board-drag.js';

const CARD = '[data-move]';
const COLUMN = '[data-column]';
// Controls inside a card that keep their own behavior: a press on them never starts a drag.
const OWN_CONTROLS = 'button, input, select, textarea, form, label';

export function setUpBoard(doc, win) {
    const board = doc.querySelector('[data-view="board"]');
    if (!board) return;

    const hint = doc.querySelector('[data-drag-hint]');
    if (hint) hint.hidden = false;

    let active = null;
    let swallowClick = false;

    const columns = () =>
        [...board.querySelectorAll(COLUMN)].map((element) => {
            const rect = element.getBoundingClientRect();
            return { key: element.dataset.column, element, left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom };
        });

    const blockScroll = (event) => {
        if (event.cancelable) event.preventDefault();
    };

    function highlight() {
        const found = columnAt(columns(), active.x, active.y);
        active.dropKey = dropTarget(active.fromKey, found, active.targets);
        for (const column of board.querySelectorAll(COLUMN)) {
            column.classList.toggle('is-drop-target', column.dataset.column === active.dropKey);
        }
    }

    function place() {
        active.ghost.style.transform = `translate(${active.x - active.grabX}px, ${active.y - active.grabY}px)`;
        highlight();
    }

    function tick() {
        if (!active?.ghost) return;
        const step = edgeScrollDelta(active.y, win.innerHeight);
        if (step !== 0) {
            win.scrollBy(0, step);
            place();
        }
        active.frame = win.requestAnimationFrame(tick);
    }

    function lift() {
        if (active.ghost) return;

        const rect = active.card.getBoundingClientRect();
        const ghost = active.card.cloneNode(true);
        // A copy to look at: no ids (they would repeat), no move forms, no way to interact with it.
        for (const element of ghost.querySelectorAll('[id]')) element.removeAttribute('id');
        ghost.querySelector('.t-move-forms')?.remove();
        ghost.removeAttribute('data-move');
        ghost.removeAttribute('data-app-code');
        ghost.classList.add('t-ghost');
        ghost.setAttribute('aria-hidden', 'true');
        ghost.setAttribute('inert', '');
        ghost.style.width = `${rect.width}px`;
        doc.body.append(ghost);

        active.ghost = ghost;
        active.dragged = true;
        active.grabX = active.gesture.startX - rect.left;
        active.grabY = active.gesture.startY - rect.top;
        active.card.classList.add('is-dragging');
        doc.body.classList.add('is-dragging-card');
        if (active.gesture.touch) doc.addEventListener('touchmove', blockScroll, { passive: false });

        place();
        active.frame = win.requestAnimationFrame(tick);
    }

    // Takes the drag visuals down but leaves the gesture's listeners to finish().
    function undraw() {
        if (!active?.ghost) return;
        win.cancelAnimationFrame(active.frame);
        active.ghost.remove();
        active.ghost = null;
        active.card.classList.remove('is-dragging');
        doc.body.classList.remove('is-dragging-card');
        doc.removeEventListener('touchmove', blockScroll);
        for (const column of board.querySelectorAll(COLUMN)) column.classList.remove('is-drop-target');
    }

    function finish() {
        win.clearTimeout(active.timer);
        undraw();
        doc.removeEventListener('pointermove', onMove);
        doc.removeEventListener('pointerup', onUp);
        doc.removeEventListener('pointercancel', onCancel);
        active = null;
    }

    function onMove(event) {
        if (!active || event.pointerId !== active.pointerId) return;

        active.x = event.clientX;
        active.y = event.clientY;

        const phase = active.gesture.move(active.x, active.y);
        if (phase === 'cancelled' && !active.dragged) {
            finish(); // a touch that moved before the hold was over: the browser scrolls
        } else if (phase === 'dragging' && !active.aborted) {
            if (active.ghost) place();
            else lift();
        }
    }

    function onUp(event) {
        if (!active || event.pointerId !== active.pointerId) return;

        active.x = event.clientX;
        active.y = event.clientY;

        let form = null;
        if (active.ghost && !active.aborted) {
            highlight();
            form = [...active.card.querySelectorAll('form')].find((candidate) => candidate.querySelector('input[name="to"]')?.value === active.dropKey);
        }

        // A drag ends with a click on the card's link: that click must not open the detail.
        if (active.gesture.release() === 'drop') {
            swallowClick = true;
            win.setTimeout(() => {
                swallowClick = false;
            }, 400);
        }

        const card = active.card;
        finish();

        if (form) {
            card.classList.add('is-moving');
            board.setAttribute('aria-busy', 'true');
            form.submit();
        }
    }

    function onCancel(event) {
        if (active && event.pointerId === active.pointerId) finish();
    }

    board.addEventListener('pointerdown', (event) => {
        if (active) return;
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        if (event.isPrimary === false) return;

        const card = event.target.closest?.(CARD);
        if (!card || event.target.closest(OWN_CONTROLS)) return;

        const column = card.closest(COLUMN);
        if (!column) return;

        active = {
            card,
            pointerId: event.pointerId,
            gesture: new Gesture({ pointerType: event.pointerType, x: event.clientX, y: event.clientY }),
            x: event.clientX,
            y: event.clientY,
            fromKey: column.dataset.column,
            targets: [...card.querySelectorAll('form input[name="to"]')].map((input) => input.value),
            dropKey: null,
            ghost: null,
            dragged: false,
            aborted: false,
            timer: 0,
            frame: 0,
            grabX: 0,
            grabY: 0,
        };

        doc.addEventListener('pointermove', onMove);
        doc.addEventListener('pointerup', onUp);
        doc.addEventListener('pointercancel', onCancel);

        if (active.gesture.touch) {
            active.timer = win.setTimeout(() => {
                if (active && active.gesture.hold() === 'dragging') lift();
            }, TOUCH_HOLD_MS);
        }
    });

    // The link inside a card is natively draggable and the browser would start its own drag, cancelling ours.
    board.addEventListener('dragstart', (event) => {
        if (event.target.closest?.(CARD)) event.preventDefault();
    });

    // A long press on touch opens the context menu of the link: not while we are waiting for the hold.
    board.addEventListener('contextmenu', (event) => {
        if (active?.gesture.touch) event.preventDefault();
    });

    board.addEventListener(
        'click',
        (event) => {
            if (!swallowClick) return;
            swallowClick = false;
            event.preventDefault();
            event.stopPropagation();
        },
        true,
    );

    // Escape puts the card back; the release that follows drops nothing and opens nothing.
    doc.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !active?.dragged) return;
        active.aborted = true;
        undraw();
    });
}
