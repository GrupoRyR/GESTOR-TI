// The postMessage contract between the verification panel (inside the launcher's iframe) and widget.js (on the host
// page), contract `despliegues-gestion-ia` 1.1. Pure functions, shared by gestion-ia-panel.js and its tests. widget.js is
// a classic script served as it is, so it repeats the same checks (see its comments); both sides are tested.
//
// Panel -> host, always posted with the host's exact origin as target (never '*'):
//   {source: 'gestion-ia', version: 1, type: 'count', pending: <integer 0..999>}   the badge of the launcher
//   {source: 'gestion-ia', version: 1, type: 'close'}                             close the panel (close button, Esc)
// Host -> panel, posted with the Tracker's origin as target:
//   {source: 'gestion-ia-host', version: 1, type: 'open'}                         the panel was opened: take the focus
//
// A message is accepted only when its origin is the expected one, its source is the expected window (the parent for the
// panel, the iframe for the host) and its data has exactly these keys and values. Message data is never used as HTML.

export const PANEL_SOURCE = 'gestion-ia';
export const HOST_SOURCE = 'gestion-ia-host';
export const VERSION = 1;
export const MAX_COUNT = 999;

/** A count as the panel reports it: a whole number from 0 to MAX_COUNT, anything else is 0. */
export function clampCount(value) {
    const number = typeof value === 'string' && /^\d{1,6}$/.test(value) ? Number(value) : value;

    return Number.isInteger(number) && number > 0 ? Math.min(number, MAX_COUNT) : 0;
}

export function countMessage(pending) {
    return { source: PANEL_SOURCE, version: VERSION, type: 'count', pending: clampCount(pending) };
}

export function closeMessage() {
    return { source: PANEL_SOURCE, version: VERSION, type: 'close' };
}

function hasExactKeys(data, keys) {
    if (data === null || typeof data !== 'object' || Array.isArray(data)) return false;
    if (Object.getPrototypeOf(data) !== Object.prototype && Object.getPrototypeOf(data) !== null) return false;

    const own = Object.keys(data).sort();

    return own.length === keys.length && own.every((key, index) => key === [...keys].sort()[index]);
}

/** Whether a `message` event received by the panel is the host's «open», from the expected origin and window. */
export function isHostMessage(event, hostOrigin, parentWindow) {
    if (!hostOrigin || !event || event.origin !== hostOrigin || !parentWindow || event.source !== parentWindow) return false;

    const data = event.data;

    return hasExactKeys(data, ['source', 'type', 'version'])
        && data.source === HOST_SOURCE
        && data.version === VERSION
        && data.type === 'open';
}
