// Minimal fake DOM for the glass scripts, which take `(doc, win)`.
// Supports only what the scripts under test use; not a general DOM. It knows tags, `[attr]`, `[attr="value"]`,
// `.class` and `#id` in simple selectors (no descendant or child combinators), `classList`, per-element listeners.

export class FakeElement {
    constructor(attrs = {}) {
        this.attrs = new Map(Object.entries(attrs));
        this.hidden = 'hidden' in attrs;
        this.open = false;
        this.children = [];
        this.parent = null;
        this.focused = false;
        this.textContent = '';
        this.value = '';
        this.files = null;
        this.listeners = new Map();
        this.classList = {
            contains: (name) => this.#classes().includes(name),
            add: (...names) => this.#setClasses([...new Set([...this.#classes(), ...names])]),
            remove: (...names) => this.#setClasses(this.#classes().filter((name) => !names.includes(name))),
        };
    }

    #classes() {
        return (this.attrs.get('class') ?? '').split(/\s+/).filter(Boolean);
    }

    #setClasses(names) {
        this.attrs.set('class', names.join(' '));
    }

    get parentElement() {
        return this.parent;
    }

    get dataset() {
        const out = {};
        for (const [name, value] of this.attrs) {
            if (name.startsWith('data-')) {
                out[name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = value;
            }
        }
        return out;
    }

    append(child) {
        child.parent = this;
        this.children.push(child);
        return child;
    }

    getAttribute(name) {
        return this.attrs.has(name) ? this.attrs.get(name) : null;
    }

    setAttribute(name, value) {
        this.attrs.set(name, String(value));
    }

    removeAttribute(name) {
        this.attrs.delete(name);
    }

    hasAttribute(name) {
        return this.attrs.has(name);
    }

    contains(other) {
        for (let node = other; node; node = node.parent) if (node === this) return true;
        return false;
    }

    // Selector support: `[attr]`, `[attr="value"]`, `tag`, `tag[attr]`, `details[data-menu][open]`, `.class`,
    // `li.class`, `#id`, and comma lists of those.
    matches(selector) {
        return selector.split(',').some((part) => this.#matchesOne(part.trim()));
    }

    #matchesOne(selector) {
        const tag = /^[a-z]+/.exec(selector)?.[0];
        if (tag && tag !== this.tagName) return false;

        const bare = selector.replace(/\[[^\]]*\]/g, '');
        const classes = [...bare.matchAll(/\.([\w-]+)/g)].map((match) => match[1]);
        if (!classes.every((name) => this.classList.contains(name))) return false;

        const id = /#([\w-]+)/.exec(bare)?.[1];
        if (id && this.getAttribute('id') !== id) return false;

        const conditions = [...selector.matchAll(/\[([a-z-]+)(?:\*?=("[^"]*"))?\]/g)];
        return conditions.every(([, name, quoted]) => {
            if (name === 'open' && !quoted) return this.open;
            if (!this.hasAttribute(name)) return false;
            if (!quoted) return true;
            const wanted = quoted.slice(1, -1);
            return selector.includes(`${name}*=`) ? this.getAttribute(name).includes(wanted) : this.getAttribute(name) === wanted;
        });
    }

    closest(selector) {
        for (let node = this; node; node = node.parent) if (node.matches?.(selector)) return node;
        return null;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] ?? null;
    }

    querySelectorAll(selector) {
        const found = [];
        const walk = (node) => {
            for (const child of node.children) {
                if (child.matches(selector)) found.push(child);
                walk(child);
            }
        };
        walk(this);
        return found;
    }

    focus() {
        this.focused = true;
    }

    addEventListener(type, handler) {
        const list = this.listeners.get(type) ?? [];
        list.push(handler);
        this.listeners.set(type, list);
    }

    dispatch(type, event = {}) {
        for (const handler of [...(this.listeners.get(type) ?? [])]) handler(event);
    }
}

export class FakeDocument {
    constructor() {
        this.documentElement = new FakeElement();
        this.documentElement.tagName = 'html';
        this.listeners = new Map();
    }

    element(tagName, attrs = {}, parent = this.documentElement) {
        const element = new FakeElement(attrs);
        element.tagName = tagName;
        parent.append(element);
        return element;
    }

    querySelector(selector) {
        return this.documentElement.querySelector(selector);
    }

    querySelectorAll(selector) {
        return this.documentElement.querySelectorAll(selector);
    }

    addEventListener(type, handler, capture = false) {
        const list = this.listeners.get(type) ?? [];
        list.push({ handler, capture });
        this.listeners.set(type, list);
    }

    // Capture listeners run first, like in a real dispatch.
    dispatch(type, event) {
        const list = [...(this.listeners.get(type) ?? [])].sort((a, b) => Number(b.capture) - Number(a.capture));
        for (const { handler } of list) handler(event);
    }
}

export class FakeStorage {
    constructor(initial = {}) {
        this.data = new Map(Object.entries(initial));
    }

    getItem(key) {
        return this.data.has(key) ? this.data.get(key) : null;
    }

    setItem(key, value) {
        this.data.set(key, String(value));
    }

    removeItem(key) {
        this.data.delete(key);
    }
}
