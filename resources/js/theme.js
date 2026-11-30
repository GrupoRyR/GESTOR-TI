// liquid-glass-ryr skill asset: copied on 2026-11-04 from Portal RYR feat/glass-3-header (resources/js/theme.js),
// turned into the glass-segurex sun/moon button on 2026-11-27 (assets/js/theme-toggle.js, layout-snippets.md §1 B).
// No side effects of its own: resources/js/header.js wires it to the page, and tests/js/theme.test.mjs runs it under
// Node.
//
// - The sun/moon button ([data-theme-toggle] in components/layouts/app.blade.php) is the only theme control. A press
//   switches to the opposite of the theme in effect (the system's while nothing is stored) and stores it.
// - The choice lives in localStorage['g-theme'] ("light" or "dark"; none means the system decides), read before the
//   first paint by the inline script of components/layouts/app.blade.php. Storage may be blocked.
// - <html data-theme> drives the CSS (`dark` variant of resources/css/app.css).
// - What only CSS cannot switch follows too: the browser bar colors
//   (<meta name="theme-color" media="(prefers-color-scheme: …)">) and the dark app icons
//   (<picture><source media="(prefers-color-scheme: dark)">). Their media turn "all" or "not all"; the server value
//   is kept in data-scheme-media. Without JavaScript they keep following the system and the button stays hidden.
// - The icon shows the theme a press switches to: the sun in dark, the moon in light. aria-pressed is "true" in dark
//   and aria-label says what a press does.

export const THEME_KEY = 'g-theme';

const SCHEME = /\(\s*prefers-color-scheme\s*:\s*(light|dark)\s*\)/;
const SCHEME_BOUND = 'meta[name="theme-color"][media*="prefers-color-scheme"], source[media*="prefers-color-scheme"], [data-scheme-media]';

const isTheme = (value) => value === 'light' || value === 'dark';

/** The media of a scheme-bound element under a theme (null: the system). */
export function mediaFor(original, theme) {
    const scheme = SCHEME.exec(original ?? '');

    if (!scheme || !isTheme(theme)) return original;

    return scheme[1] === theme ? 'all' : 'not all';
}

/** "light", "dark" or null (the system). */
export function readTheme(storage) {
    try {
        const value = storage?.getItem(THEME_KEY);

        return isTheme(value) ? value : null;
    } catch {
        return null;
    }
}

export function storeTheme(storage, theme) {
    try {
        if (isTheme(theme)) storage?.setItem(THEME_KEY, theme);
        else storage?.removeItem(THEME_KEY);
    } catch {
        // Blocked storage: the choice lasts until the page closes.
    }
}

export function applyTheme(doc, theme) {
    const chosen = isTheme(theme) ? theme : null;

    if (chosen) doc.documentElement.setAttribute('data-theme', chosen);
    else doc.documentElement.removeAttribute('data-theme');

    for (const element of doc.querySelectorAll(SCHEME_BOUND)) {
        if (!element.hasAttribute('data-scheme-media')) element.setAttribute('data-scheme-media', element.getAttribute('media'));
        element.setAttribute('media', mediaFor(element.getAttribute('data-scheme-media'), chosen));
    }
}

/** The theme in effect: the one on <html data-theme>, else the system's (`systemDark`: does the system prefer dark). */
export function effectiveTheme(doc, systemDark) {
    const chosen = doc.documentElement.getAttribute('data-theme');

    if (isTheme(chosen)) return chosen;

    return systemDark ? 'dark' : 'light';
}

/** The theme a press of the button switches to. */
export function nextTheme(doc, systemDark) {
    return effectiveTheme(doc, systemDark) === 'dark' ? 'light' : 'dark';
}

/**
 * Shows every sun/moon button and paints it for the theme in effect: the sun icon in dark, the moon in light (both
 * icons are in the markup, each in a <span data-theme-icon="sun"|"moon">; this only toggles their `hidden`).
 */
export function paintToggle(doc, systemDark) {
    const dark = effectiveTheme(doc, systemDark) === 'dark';

    for (const button of doc.querySelectorAll('[data-theme-toggle]')) {
        button.setAttribute('aria-pressed', String(dark));
        button.setAttribute('aria-label', dark ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro');
        for (const icon of button.querySelectorAll('[data-theme-icon]')) {
            icon.hidden = icon.getAttribute('data-theme-icon') !== (dark ? 'sun' : 'moon');
        }
        button.hidden = false;
    }
}
