/*
 * Gestión IA launcher (contract despliegues-gestion-ia 1.1). Served by the Tracker at /gestion-ia/widget.js, with its
 * configuration put in place of the marker below (App\Http\Controllers\GestionIa\WidgetController). A host app adds:
 *
 *     <script src="https://<tracker host>/gestion-ia/widget.js" data-proyecto="APP-61" defer></script>
 *
 * - It adds ONE element to the page (`<div data-gestion-ia-widget>`) and puts everything else in its CLOSED shadow root:
 *   no global variable, no style attribute, no CSS that reaches the host page and no host CSS that reaches in (widget.css
 *   starts with `:host { all: initial }`). Nothing shows until the Tracker stylesheet has loaded; if it cannot load, the
 *   launcher stays hidden and the host page is untouched.
 * - Same site as the Tracker (a host of the configured `site`, over https): the button «Pruebas y solicitudes» opens the
 *   panel in an iframe inside a floating container that paints the glass (the iframe is transparent). The Tracker's
 *   SameSite=Lax session cookie is sent there because the frame is same-site. The badge counts the person's pending checks.
 * - Any other site: the same button opens the panel in a small top-level window (A6), with `noopener`. No count: the
 *   launcher has no session there.
 * - Messages (both ways) have a fixed shape and are checked for origin AND window: from the panel only when the origin is
 *   the Tracker's and the source is this iframe; to the panel only with the Tracker's origin as target. The count is a
 *   number put in with textContent; message data never becomes HTML. The same checks live in
 *   resources/js/gestion-ia-panel-core.js for the panel side (this file is a classic script and cannot import it).
 * - Esc (on the host page, or the panel's own «close»), closes the panel and the focus goes back to the launcher. On a
 *   phone the panel fills the screen (widget.css).
 */
(function () {
    'use strict';

    var CONFIG = __GESTION_IA_CONFIG__;
    var win = window;
    var doc = document;
    var script = doc.currentScript;

    var PANEL_SOURCE = 'gestion-ia';
    var HOST_SOURCE = 'gestion-ia-host';
    var VERSION = 1;
    var MAX_COUNT = 999;
    var SVG = 'http://www.w3.org/2000/svg';

    if (!CONFIG || typeof CONFIG.tracker !== 'string' || !/^https?:\/\/[a-z0-9.:[\]-]+$/.test(CONFIG.tracker) || !script) return;

    var code = script.getAttribute('data-proyecto');
    if (typeof code !== 'string' || !/^[A-Za-z0-9][A-Za-z0-9-]{0,31}$/.test(code)) return;
    if (doc.querySelector('[data-gestion-ia-widget]')) return;

    var tracker = CONFIG.tracker;
    var location = win.location;
    var framed = sameSite(location.hostname, CONFIG.site) && location.protocol === 'https:';
    var panelPath = tracker + CONFIG.panel + encodeURIComponent(code);

    function sameSite(hostname, site) {
        if (typeof site !== 'string' || site === '' || typeof hostname !== 'string') return false;
        var host = hostname.toLowerCase().replace(/\.$/, '');
        site = site.toLowerCase();

        return host === site || (host.length > site.length && host.slice(-(site.length + 1)) === '.' + site);
    }

    function element(tag, attributes, text) {
        var node = doc.createElement(tag);
        for (var name in attributes) {
            if (Object.prototype.hasOwnProperty.call(attributes, name)) node.setAttribute(name, attributes[name]);
        }
        if (text) node.textContent = text;

        return node;
    }

    function icon() {
        var svg = doc.createElementNS(SVG, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        svg.setAttribute('class', 'icon');
        var paths = ['M9 11l3 3 8-8', 'M20 12v6a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9'];
        for (var i = 0; i < paths.length; i += 1) {
            var path = doc.createElementNS(SVG, 'path');
            path.setAttribute('d', paths[i]);
            svg.appendChild(path);
        }

        return svg;
    }

    /** A message from the panel, or null: the Tracker's origin, this iframe, and exactly one of the two shapes. */
    function panelMessage(event, frameWindow) {
        if (!event || event.origin !== tracker || !frameWindow || event.source !== frameWindow) return null;

        var data = event.data;
        if (data === null || typeof data !== 'object' || Array.isArray(data)) return null;
        if (data.source !== PANEL_SOURCE || data.version !== VERSION) return null;

        var keys = Object.keys(data).sort().join(',');
        if (data.type === 'close' && keys === 'source,type,version') return { type: 'close' };
        if (data.type === 'count' && keys === 'pending,source,type,version' && typeof data.pending === 'number'
            && Math.floor(data.pending) === data.pending && data.pending >= 0 && data.pending <= MAX_COUNT) {
            return { type: 'count', pending: data.pending };
        }

        return null;
    }

    // ---- The markup, in a closed shadow root ----
    var hostElement = element('div', { 'data-gestion-ia-widget': '' });
    var root = hostElement.attachShadow({ mode: 'closed' });
    var stylesheet = element('link', { rel: 'stylesheet', href: tracker + CONFIG.css });
    var wrap = element('div', { class: 'w', 'data-wrap': '' });
    wrap.hidden = true;

    var theme = doc.documentElement.getAttribute('data-theme');
    if (theme === 'light' || theme === 'dark') wrap.setAttribute('data-theme', theme);

    var launch = element('div', { class: 'launch' });
    var button = element('button', { type: 'button', class: 'btn is-primary' });
    var badge = element('span', { class: 'badge', 'aria-hidden': 'true', 'data-badge': '' });
    badge.hidden = true;
    var countLabel = element('span', { class: 'sr', 'data-count-label': '' });
    button.appendChild(icon());
    button.appendChild(element('span', {}, 'Pruebas y solicitudes'));
    button.appendChild(badge);
    button.appendChild(countLabel);
    launch.appendChild(button);
    wrap.appendChild(launch);

    var panel = null;
    var frame = null;

    if (framed) {
        panel = element('div', { class: 'panel', id: 'gestion-ia-panel', role: 'dialog', 'aria-label': 'Pruebas y solicitudes', 'data-panel': '' });
        panel.hidden = true;
        frame = element('iframe', {
            src: panelPath + '?origen=' + encodeURIComponent(location.origin),
            title: 'Gestión TI: pruebas y solicitudes de esta app',
            referrerpolicy: 'strict-origin-when-cross-origin',
        });
        panel.appendChild(frame);
        wrap.appendChild(panel);
        button.setAttribute('aria-expanded', 'false');
        button.setAttribute('aria-controls', 'gestion-ia-panel');
    }

    root.appendChild(stylesheet);
    root.appendChild(wrap);
    stylesheet.addEventListener('load', function () {
        wrap.hidden = false;
    });

    // A script in <head> without `defer` runs before <body> exists: wait for it instead of throwing on the host page.
    if (doc.body) doc.body.appendChild(hostElement);
    else doc.addEventListener('DOMContentLoaded', function () {
        // Two copies in <head> both passed the first check: only the first one to get here adds its launcher.
        if (!doc.querySelector('[data-gestion-ia-widget]')) doc.body.appendChild(hostElement);
    });

    // ---- Behaviour ----
    function isOpen() {
        return panel !== null && !panel.hidden;
    }

    function setOpen(open) {
        if (panel === null) return;

        panel.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
        // One orange per screen: the launcher is the primary action only while the panel is closed.
        if (open) button.classList.remove('is-primary');
        else button.classList.add('is-primary');

        if (open) {
            if (frame.contentWindow) frame.contentWindow.postMessage({ source: HOST_SOURCE, version: VERSION, type: 'open' }, tracker);
            if (typeof frame.focus === 'function') frame.focus();
        } else {
            button.focus();
        }
    }

    function showCount(pending) {
        badge.textContent = pending > 0 ? String(pending) : '';
        badge.hidden = pending === 0;
        countLabel.textContent = pending === 0 ? '' : ', ' + pending + (pending === 1 ? ' prueba por verificar' : ' pruebas por verificar');
    }

    button.addEventListener('click', function () {
        if (framed) {
            setOpen(!isOpen());

            return;
        }

        win.open(panelPath + '?modo=ventana', 'gestion-ia-' + code, 'popup,width=420,height=720,noopener');
    });

    doc.addEventListener('keydown', function (event) {
        if (event && event.key === 'Escape' && isOpen()) setOpen(false);
    });

    if (framed) {
        win.addEventListener('message', function (event) {
            var message = panelMessage(event, frame.contentWindow);
            if (message === null) return;

            if (message.type === 'count') showCount(message.pending);
            else if (message.type === 'close' && isOpen()) setOpen(false);
        });
    }
})();
