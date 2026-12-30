/**
 * A small DOM for behavior tests: HTML parsing, simple selectors, bubbling events and focus. It has no layout.
 * Compare elements with `===`: a failed assert.equal() on an element prints the whole tree, which takes minutes.
 */
const VOID_TAGS = new Set(['input', 'img', 'br', 'hr', 'meta', 'link']);
const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', '#039': "'", middot: '·' };
const decode = (text) => text.replace(/&(#039|amp|lt|gt|quot|middot);/g, (_, name) => ENTITIES[name]);
const encode = (text) => String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const kebab = (name) => name.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`);
const camel = (name) => name.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());

const SIMPLE_SELECTOR = /^(?:([a-z][\w-]*)|#([\w-]+)|\.((?:\\.|[\w-])+)|\[([\w-]+)(?:([*^])?="([^"]*)")?\]|:not\(([^)]+)\)|:popover-open)/i;

function matchesCompound(element, compound) {
    let rest = compound;
    while (rest) {
        const match = rest.match(SIMPLE_SELECTOR);
        if (!match) throw new Error(`Unsupported selector: ${compound}`);
        const [text, tag, id, className, attribute, operator, value, negated] = match;
        if (tag && element.tagName !== tag.toUpperCase()) return false;
        if (id && element.id !== id) return false;
        if (className && !element.classList.contains(className.replace(/\\/g, ''))) return false;
        if (attribute) {
            const actual = element.getAttribute(attribute);
            if (actual === null) return false;
            if (value !== undefined && !(operator === '*' ? actual.includes(value) : operator === '^' ? actual.startsWith(value) : actual === value)) return false;
        }
        if (negated && matchesCompound(element, negated)) return false;
        if (text === ':popover-open' && !element.popoverOpen) return false;
        rest = rest.slice(text.length);
    }
    return true;
}

function matchesSelector(element, selector) {
    return selector.split(',').some((part) => {
        const compounds = part.trim().split(/\s+/);
        if (!matchesCompound(element, compounds.pop())) return false;
        let ancestor = element.parentElement;
        while (compounds.length) {
            if (compounds.at(-1) === '>') {
                compounds.pop();
                if (!ancestor || !matchesCompound(ancestor, compounds.at(-1))) return false;
            }
            while (ancestor && !matchesCompound(ancestor, compounds.at(-1))) ancestor = ancestor.parentElement;
            if (!ancestor) return false;
            compounds.pop();
            ancestor = ancestor.parentElement;
        }
        return true;
    });
}

class MiniTarget {
    listeners = {};

    addEventListener(type, listener, options = {}) {
        (this.listeners[type] ??= []).push({ listener, once: Boolean(options?.once) });
    }

    removeEventListener(type, listener) {
        this.listeners[type] = (this.listeners[type] ?? []).filter((entry) => entry.listener !== listener);
    }

    dispatchEvent(event) {
        Object.defineProperty(event, 'target', { value: this, configurable: true });
        for (let node = this; node; node = event.bubbles ? node.parentNode ?? node.defaultView : null) {
            for (const entry of [...(node.listeners?.[event.type] ?? [])]) {
                if (entry.once) node.removeEventListener(event.type, entry.listener);
                entry.listener.call(node, event);
            }
            if (event.cancelBubble) break;
        }
        return !event.defaultPrevented;
    }
}

export class MiniElement extends MiniTarget {
    attributes = new Map();
    childNodes = [];
    parentNode = null;
    scrollTop = 0;
    scrollHeight = 0;
    clientHeight = 0;
    style = {};

    constructor(tagName, ownerDocument) {
        super();
        this.tagName = tagName.toUpperCase();
        this.ownerDocument = ownerDocument;
        if (this.tagName === 'INPUT') this.files = [];
        this.dataset = new Proxy(this, {
            get: (element, name) => element.getAttribute(`data-${kebab(name)}`) ?? undefined,
            set: (element, name, value) => { element.setAttribute(`data-${kebab(name)}`, value); return true; },
            deleteProperty: (element, name) => { element.removeAttribute(`data-${kebab(name)}`); return true; },
            has: (element, name) => element.hasAttribute(`data-${kebab(name)}`),
            ownKeys: (element) => [...element.attributes.keys()].filter((key) => key.startsWith('data-')).map((key) => camel(key.slice(5))),
            getOwnPropertyDescriptor: () => ({ enumerable: true, configurable: true }),
        });
    }

    get parentElement() { return this.parentNode instanceof MiniElement ? this.parentNode : null; }
    get children() { return this.childNodes.filter((node) => node instanceof MiniElement); }
    get lastElementChild() { return this.children.at(-1) ?? null; }
    get previousElementSibling() {
        const siblings = this.parentNode?.children ?? [];
        return siblings[siblings.indexOf(this) - 1] ?? null;
    }
    get isConnected() {
        let node = this;
        while (node.parentNode) node = node.parentNode;
        return node === this.ownerDocument;
    }

    getAttribute(name) { return this.attributes.get(name) ?? null; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    removeAttribute(name) { this.attributes.delete(name); }
    hasAttribute(name) { return this.attributes.has(name); }
    toggleAttribute(name, force = !this.hasAttribute(name)) {
        if (force) this.setAttribute(name, '');
        else this.removeAttribute(name);
    }

    get classList() {
        const names = () => (this.getAttribute('class') ?? '').split(/\s+/).filter(Boolean);
        const write = (list) => this.setAttribute('class', list.join(' '));
        return {
            contains: (name) => names().includes(name),
            add: (...added) => write([...new Set([...names(), ...added])]),
            remove: (...removed) => write(names().filter((name) => !removed.includes(name))),
            toggle: (name, force = !names().includes(name)) => {
                write(force ? [...new Set([...names(), name])] : names().filter((item) => item !== name));
                return force;
            },
        };
    }

    get value() { return this.currentValue ?? this.getAttribute('value') ?? ''; }
    set value(value) {
        if (this.type === 'file') this.files = [];
        else this.currentValue = String(value);
    }

    get textContent() { return this.childNodes.map((node) => node.textContent).join(''); }
    set textContent(value) { this.replaceChildren(...(value === '' ? [] : [{ textContent: String(value) }])); }

    get innerHTML() {
        return this.childNodes.map((node) => (node instanceof MiniElement ? node.outerHTML : encode(node.textContent))).join('');
    }
    set innerHTML(html) { this.replaceChildren(...parseNodes(html, this.ownerDocument)); }
    get outerHTML() {
        const tag = this.tagName.toLowerCase();
        const attributes = [...this.attributes].map(([name, value]) => ` ${name}="${encode(value)}"`).join('');
        return VOID_TAGS.has(tag) ? `<${tag}${attributes}>` : `<${tag}${attributes}>${this.innerHTML}</${tag}>`;
    }

    insertAt(index, nodes) {
        for (const node of nodes) node.remove?.();
        for (const node of nodes) node.parentNode = this;
        this.childNodes.splice(index, 0, ...nodes);
    }
    append(...nodes) { this.insertAt(this.childNodes.length, nodes); }
    prepend(...nodes) { this.insertAt(0, nodes); }
    insertBefore(node, reference) { this.insertAt(reference ? this.childNodes.indexOf(reference) : this.childNodes.length, [node]); }
    replaceChildren(...nodes) {
        for (const node of this.childNodes) node.parentNode = null;
        this.childNodes = [];
        this.append(...nodes);
    }
    insertAdjacentHTML(position, html) {
        const nodes = parseNodes(html, this.ownerDocument);
        if (position === 'beforebegin') this.parentNode.insertAt(this.parentNode.childNodes.indexOf(this), nodes);
        if (position === 'afterbegin') this.prepend(...nodes);
        if (position === 'beforeend') this.append(...nodes);
    }
    remove() {
        if (!this.parentNode) return;
        this.parentNode.childNodes.splice(this.parentNode.childNodes.indexOf(this), 1);
        this.parentNode = null;
    }

    contains(node) {
        for (let current = node; current; current = current.parentNode) if (current === this) return true;
        return false;
    }
    matches(selector) { return matchesSelector(this, selector); }
    closest(selector) {
        for (let node = this; node; node = node.parentElement) if (node.matches(selector)) return node;
        return null;
    }
    querySelectorAll(selector) {
        return this.children.flatMap((child) => [
            ...(child.matches(selector) ? [child] : []),
            ...(child.tagName === 'TEMPLATE' ? [] : child.querySelectorAll(selector)),
        ]);
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; }

    focus() {
        if (this.isConnected && !this.closest('[hidden], .tw\\:hidden') && !this.disabled) this.ownerDocument.activeElement = this;
    }
    click() { this.dispatchEvent(new Event('click', { bubbles: true, cancelable: true })); }
    requestSubmit() { this.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); }
    hidePopover() { this.popoverOpen = false; }
}

for (const name of ['id', 'type', 'title', 'action', 'content', 'className']) {
    const attribute = name === 'className' ? 'class' : name;
    Object.defineProperty(MiniElement.prototype, name, {
        get() {
            // Templates here hold one root element, so its copy stands in for the fragment.
            if (name === 'content' && this.tagName === 'TEMPLATE') return { cloneNode: () => parseNodes(this.children[0].outerHTML, this.ownerDocument)[0] };
            return this.getAttribute(attribute) ?? '';
        },
        set(value) { this.setAttribute(attribute, value); },
    });
}
for (const [name, attribute] of [['hidden', 'hidden'], ['disabled', 'disabled'], ['readOnly', 'readonly']]) {
    Object.defineProperty(MiniElement.prototype, name, {
        get() { return this.hasAttribute(attribute); },
        set(value) { this.toggleAttribute(attribute, Boolean(value)); },
    });
}

function parseNodes(html, ownerDocument) {
    const root = { childNodes: [] };
    const stack = [root];
    const add = (node) => {
        node.parentNode = stack.at(-1) === root ? null : stack.at(-1);
        stack.at(-1).childNodes.push(node);
    };
    for (const [, closing, tag, attributes, selfClosing, text] of html.matchAll(/<(?:\/([\w-]+)\s*|([\w-]+)((?:\s+[^\s=>/]+(?:="[^"]*")?)*)\s*(\/?))>|([^<]+)/g)) {
        if (text !== undefined) {
            add({ textContent: decode(text) });
        } else if (closing) {
            if (stack.length > 1) stack.pop();
        } else {
            const element = new MiniElement(tag, ownerDocument);
            for (const [, name, value] of attributes.matchAll(/([^\s=]+)(?:="([^"]*)")?/g)) element.setAttribute(name, decode(value ?? ''));
            add(element);
            if (!selfClosing && !VOID_TAGS.has(tag)) stack.push(element);
        }
    }
    return root.childNodes;
}

/** Installs `window`, `document` and `Element` as globals, holding the given body markup. Returns an undo function. */
export function installDom(html, windowProperties = {}) {
    const document = new MiniElement('html');
    document.ownerDocument = document;
    document.body = new MiniElement('body', document);
    document.append(document.body);
    document.body.innerHTML = html;
    document.activeElement = document.body;
    document.createElement = (tag) => new MiniElement(tag, document);
    document.getElementById = (id) => document.querySelector(`#${id}`);

    const window = Object.assign(new MiniTarget(), { document, location: { origin: 'https://portal.example.test' } }, windowProperties);
    document.defaultView = window;
    const globals = { window, document, Element: MiniElement, requestAnimationFrame: (callback) => callback() };
    const previous = Object.fromEntries(Object.keys(globals).map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)]));
    for (const [name, value] of Object.entries(globals)) Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });

    return () => {
        for (const [name, descriptor] of Object.entries(previous)) {
            if (descriptor) Object.defineProperty(globalThis, name, descriptor);
            else delete globalThis[name];
        }
    };
}

/** Fires a bubbling, cancelable event with extra properties such as `key`. */
export function fire(target, type, properties = {}) {
    const event = Object.assign(new Event(type, { bubbles: true, cancelable: true }), properties);
    target.dispatchEvent(event);
    return event;
}

/** Lets pending promise callbacks run. */
export const settle = () => new Promise((resolve) => { setImmediate(resolve); });
