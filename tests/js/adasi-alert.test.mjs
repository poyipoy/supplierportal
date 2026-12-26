import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const root = path.resolve(import.meta.dirname, '../..');
const runtimeCode = fs.readFileSync(path.join(root, 'public/assets/js/adasi-alert.js'), 'utf8');

function createDomEnv(translations = {}) {
    let focusTarget = null;
    const docListeners = new Map();
    const toasts = [];
    const flashNodes = [];

    function makeNode(tagName, namespaceURI = null) {
        const attrs = new Map();
        const children = [];
        const listeners = new Map();
        const classes = new Set();

        const node = {
            tagName: String(tagName).toUpperCase(),
            namespaceURI,
            parentNode: null,
            children,
            attributes: attrs,
            hidden: false,
            disabled: false,
            required: false,
            autofocus: false,
            value: '',
            type: '',
            placeholder: '',
            maxLength: 0,
            open: false,
            returnValue: '',
            innerHTML: '',
            _textContent: '',
            dataset: {},
            get textContent() {
                if (children.length === 0) return this._textContent;
                return children.map((c) => c.textContent).join('');
            },
            set textContent(val) {
                children.length = 0;
                this._textContent = val === undefined || val === null ? '' : String(val);
            },
            get className() {
                return Array.from(classes).join(' ');
            },
            set className(val) {
                classes.clear();
                for (const part of String(val || '').split(/\s+/).filter(Boolean)) {
                    classes.add(part);
                }
            },
            classList: {
                add: (...tokens) => tokens.forEach((token) => classes.add(token)),
                remove: (...tokens) => tokens.forEach((token) => classes.delete(token)),
                contains: (token) => classes.has(token),
            },
            setAttribute(name, value) {
                if (name === 'class') {
                    this.className = value;
                    return;
                }
                attrs.set(name, String(value));
                if (name === 'open') this.open = true;
            },
            getAttribute(name) {
                if (name === 'class') return this.className;
                return attrs.has(name) ? attrs.get(name) : null;
            },
            hasAttribute(name) {
                if (name === 'open') return this.open || attrs.has('open');
                return attrs.has(name);
            },
            removeAttribute(name) {
                attrs.delete(name);
                if (name === 'open') this.open = false;
            },
            appendChild(child) {
                if (child.parentNode) child.parentNode.removeChild(child);
                child.parentNode = this;
                children.push(child);
                return child;
            },
            insertBefore(child, ref) {
                if (child.parentNode) child.parentNode.removeChild(child);
                child.parentNode = this;
                const idx = ref ? children.indexOf(ref) : -1;
                if (idx >= 0) children.splice(idx, 0, child);
                else children.push(child);
                return child;
            },
            removeChild(child) {
                const idx = children.indexOf(child);
                if (idx >= 0) children.splice(idx, 1);
                child.parentNode = null;
                return child;
            },
            remove() {
                if (this.parentNode) {
                    this.parentNode.removeChild(this);
                }
            },
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            dispatchEvent(event) {
                if (typeof event.preventDefault !== 'function') {
                    event.defaultPrevented = false;
                    event.preventDefault = function () {
                        this.defaultPrevented = true;
                    };
                }
                if (event.target === undefined) event.target = node;
                for (const fn of listeners.get(event.type) || []) {
                    fn(event);
                }
                return !event.defaultPrevented;
            },
            focus() {
                focusTarget = node;
            },
            click() {
                node.dispatchEvent({ type: 'click', target: node });
            },
            showModal() {
                this.open = true;
                attrs.set('open', '');
            },
            close(val) {
                if (val !== undefined) this.returnValue = String(val);
                this.open = false;
                attrs.delete('open');
                this.dispatchEvent({ type: 'close' });
            },
            getBoundingClientRect: () => ({ left: 100, right: 500, top: 100, bottom: 320, width: 400, height: 220 }),
            querySelector(selector) {
                return walkFind(node, selector, true);
            },
            querySelectorAll(selector) {
                return walkFind(node, selector, false);
            },
        };

        return node;
    }

    function matchesSimple(el, selector) {
        if (selector.startsWith('.')) {
            return el.classList.contains(selector.slice(1));
        }
        if (selector.startsWith('[')) {
            const attrName = selector.slice(1, -1).split('=')[0];
            return el.hasAttribute(attrName);
        }
        return el.tagName === selector.toUpperCase();
    }

    function walkFind(rootNode, selector, firstOnly) {
        const matches = [];
        const visit = (cur) => {
            for (const child of cur.children || []) {
                if (matchesSimple(child, selector)) {
                    matches.push(child);
                    if (firstOnly) return true;
                }
                if (visit(child) && firstOnly) return true;
            }
            return false;
        };
        visit(rootNode);
        return firstOnly ? (matches[0] || null) : matches;
    }

    const body = makeNode('body');
    const doc = {
        body,
        documentElement: makeNode('html'),
        createElement: (tag) => makeNode(tag),
        createElementNS: (ns, tag) => makeNode(tag, ns),
        querySelector: (selector) => {
            if (selector === '[data-adasi-flash]') return flashNodes[0] || null;
            return body.querySelector(selector);
        },
        querySelectorAll: (selector) => {
            if (selector === '[data-adasi-flash]') return [...flashNodes];
            return body.querySelectorAll(selector);
        },
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
    };

    const win = {
        document: doc,
        AdasiI18n: {
            t: (key) => translations[key] ?? key,
        },
        AdasiToast: {
            show: (payload) => {
                toasts.push(payload);
                return `toast-${toasts.length}`;
            },
        },
        __adasiToastQueue: [],
    };
    win.window = win;

    vm.runInNewContext(runtimeCode, {
        window: win,
        document: doc,
        console,
        Promise,
        Set,
        Object,
        Array,
        String,
        Boolean,
        Number,
    });

    return {
        win,
        doc,
        body,
        toasts,
        flashNodes,
        getFocused: () => focusTarget,
        triggerDOMContentLoaded: () => {
            for (const fn of docListeners.get('DOMContentLoaded') || []) fn();
        },
    };
}

test('AdasiAlert freezes complete native dialog API without SweetAlert dependency', () => {
    const { win } = createDomEnv();
    assert.ok(win.AdasiAlert);
    assert.equal(Object.isFrozen(win.AdasiAlert), true);
    for (const fn of ['confirm', 'confirmDanger', 'prompt', 'alert', 'success', 'error', 'warning', 'info', 'toast', 'notification', 'showValidationMessage', 'resetValidationMessage']) {
        assert.equal(typeof win.AdasiAlert[fn], 'function', `AdasiAlert.${fn} must be defined`);
    }
    assert.equal(win.Swal, undefined);
});

test('confirmDanger uses native showModal, closes on cancel safely, and puts autofocus on cancel button', async () => {
    const { win, body, getFocused } = createDomEnv({
        'js.actions.confirmation': 'Confirmation',
        'js.actions.cancel': 'Cancel',
    });

    const promise = win.AdasiAlert.confirmDanger({
        title: 'Discard unsaved changes?',
        text: 'You have 3 unsaved change(s). Switching now will discard them.',
        confirmText: 'Discard & Switch',
        cancelText: 'Stay Here',
    });

    const dialog = body.querySelector('[data-adasi-alert-dialog]');
    assert.ok(dialog);
    assert.equal(dialog.open, true);
    assert.equal(dialog.getAttribute('closedby'), 'closerequest');
    assert.equal(dialog.getAttribute('data-adasi-alert-tone'), 'warning');
    assert.equal(dialog.classList.contains('ui-infor-dialog'), true);

    const cancelBtn = dialog.querySelector('.adasi-alert-btn--cancel');
    const confirmBtn = dialog.querySelector('.adasi-alert-btn--danger');
    assert.ok(cancelBtn);
    assert.ok(confirmBtn);
    assert.equal(cancelBtn.autofocus, true);
    assert.equal(getFocused(), cancelBtn, 'confirmDanger must autofocus safe Cancel button');

    // Backdrop click must NOT dismiss destructive confirmation
    dialog.dispatchEvent({ type: 'click', target: dialog, clientX: 10, clientY: 10 });
    assert.equal(dialog.open, true);

    cancelBtn.click();
    const result = await promise;
    assert.deepEqual({ ...result }, { isConfirmed: false, isDismissed: true, dismiss: 'cancel' });
    assert.equal(dialog.parentNode, null, 'Closed dialog must clean up from DOM');
    assert.equal(dialog.returnValue, '');
});

test('alert({ tone }) and info allow light-dismiss while keeping text XSS-safe', async () => {
    const { win, body } = createDomEnv({ 'js.alert.error': 'Error', 'js.alert.info': 'Information' });

    const errPromise = win.AdasiAlert.alert({
        tone: 'error',
        title: 'Update Error',
        text: '<img src=x onerror=alert(1)>',
    });

    const errDialog = body.querySelector('[data-adasi-alert-dialog]');
    assert.ok(errDialog);
    assert.equal(errDialog.getAttribute('closedby'), 'any');
    assert.equal(errDialog.getAttribute('data-adasi-alert-tone'), 'error');

    const textEl = errDialog.querySelector('.adasi-alert-text');
    assert.equal(textEl.textContent, '<img src=x onerror=alert(1)>');
    assert.equal(textEl.children.length, 0);

    // Backdrop click outside panel rect dismisses light-dismiss alerts
    errDialog.dispatchEvent({ type: 'click', target: errDialog, clientX: 5, clientY: 5 });
    const res = await errPromise;
    assert.deepEqual({ ...res }, { isConfirmed: false, isDismissed: true, dismiss: 'backdrop' });
});

test('prompt validates required input, keeps dialog open on error, and resolves trimmed input', async () => {
    const { win, body, getFocused } = createDomEnv({
        'js.actions.input': 'Input',
        'js.actions.submit': 'Send',
        'js.actions.cancel': 'Cancel',
    });

    const promise = win.AdasiAlert.prompt({
        title: 'Request Revision',
        inputLabel: 'Notes (Required)',
        required: true,
        requiredMessage: 'Notes are required.',
        confirmText: 'Send',
    });

    const dialog = body.querySelector('[data-adasi-alert-dialog]');
    const input = dialog.querySelector('.adasi-alert-input');
    const confirmBtn = dialog.querySelector('.adasi-alert-btn--primary');
    const validation = dialog.querySelector('.adasi-alert-validation');

    assert.equal(getFocused(), input);
    confirmBtn.click();
    await new Promise((r) => setTimeout(r, 0));

    assert.equal(dialog.open, true);
    assert.equal(validation.textContent, 'Notes are required.');
    assert.equal(validation.getAttribute('aria-live'), 'polite');
    assert.equal(validation.getAttribute('role'), null);
    assert.equal(input.getAttribute('aria-invalid'), 'true');

    input.value = '  Updated PO lines  ';
    input.dispatchEvent({ type: 'keydown', key: 'Enter' });
    const result = await promise;
    assert.deepEqual({ ...result }, { isConfirmed: true, isDismissed: false, value: 'Updated PO lines' });
});

test('confirm with async preConfirm blocks Esc in-flight, displays thrown error in-dialog, and resolves value on retry', async () => {
    const { win, body } = createDomEnv();
    let attempt = 0;

    const promise = win.AdasiAlert.confirm({
        title: 'Reconnect session',
        confirmText: 'Reconnect',
        preConfirm: async () => {
            attempt += 1;
            if (attempt === 1) {
                throw new Error('CSRF token expired');
            }
            return { token: 'fresh-token' };
        },
    });

    const dialog = body.querySelector('[data-adasi-alert-dialog]');
    const confirmBtn = dialog.querySelector('.adasi-alert-btn--primary');
    const validation = dialog.querySelector('.adasi-alert-validation');

    confirmBtn.click();
    // While async preConfirm is in flight, Esc cancel event must be prevented without closing
    const cancelEv = { type: 'cancel', defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    dialog.dispatchEvent(cancelEv);
    assert.equal(cancelEv.defaultPrevented, true);
    assert.equal(dialog.open, true);

    await new Promise((r) => setTimeout(r, 0));
    assert.equal(dialog.open, true);
    assert.equal(validation.textContent, 'CSRF token expired');

    confirmBtn.click();
    const res = await promise;
    assert.equal(res.isConfirmed, true);
    assert.equal(res.isDismissed, false);
    assert.equal(res.value.token, 'fresh-token');
});

test('prompt without inputLabel receives aria-label fallback and single h2 heading hierarchy', async () => {
    const { win, body } = createDomEnv();

    const p1 = win.AdasiAlert.prompt({ title: 'Rename Saved View', placeholder: 'View name' });
    const d1 = body.querySelector('[data-adasi-alert-dialog]');
    const titleEl1 = d1.querySelector('.adasi-alert-title');
    const headerEl1 = d1.querySelector('.adasi-alert-header-title');
    assert.equal(titleEl1?.tagName, 'H2');
    assert.equal(titleEl1?.textContent, 'Rename Saved View');
    assert.equal(headerEl1?.tagName, 'SPAN');
    assert.equal(headerEl1?.textContent, 'Input');
    assert.equal(d1.querySelector('.adasi-alert-input')?.getAttribute('aria-label'), 'Rename Saved View');
    d1.querySelector('.adasi-alert-close').click();
    await p1;

    const p2 = win.AdasiAlert.info({ text: 'Text-only message' });
    const d2 = body.querySelector('[data-adasi-alert-dialog]');
    const headerEl2 = d2.querySelector('.adasi-alert-header-title');
    assert.equal(headerEl2?.tagName, 'H2');
    assert.equal(headerEl2?.textContent, 'Information');
    d2.querySelector('.adasi-alert-btn--primary').click();
    await p2;
});

test('sequential alerts replace prior open dialog cleanly and flash tags flush to AdasiToast', async () => {
    const { win, body, flashNodes, toasts, triggerDOMContentLoaded } = createDomEnv();

    const first = win.AdasiAlert.info({ title: 'First alert' });
    const firstDialog = body.querySelector('[data-adasi-alert-dialog]');
    assert.equal(firstDialog.open, true);

    const second = win.AdasiAlert.success({ title: 'Second alert' });
    const firstOutcome = await first;
    assert.deepEqual({ ...firstOutcome }, { isConfirmed: false, isDismissed: true });

    const dialogs = body.querySelectorAll('[data-adasi-alert-dialog]');
    assert.equal(dialogs.length, 1);
    dialogs[0].querySelector('.adasi-alert-btn--primary').click();
    const secondOutcome = await second;
    assert.equal(secondOutcome.isConfirmed, true);

    const flashEl = {
        attrs: { 'data-type': 'success', 'data-title': 'Saved', 'data-message': 'Permissions updated.', 'data-duration': '4000' },
        removed: false,
        getAttribute(name) { return this.attrs[name] ?? null; },
        remove() { this.removed = true; },
    };
    flashNodes.push(flashEl);
    triggerDOMContentLoaded();
    assert.equal(toasts.length, 1);
    assert.equal(toasts[0].title, 'Saved');
    assert.equal(toasts[0].message, 'Permissions updated.');
    assert.equal(flashEl.removed, true);
});

test('alert({ html }) never assigns raw unsanitized HTML when DOMParser is unavailable', async () => {
    const { win, body } = createDomEnv();
    const payload = '<img src=x onerror=alert(1)><script>alert(2)</script><b>Safe</b>';
    const promise = win.AdasiAlert.alert({ title: 'HTML Test', html: payload });

    const dialog = body.querySelector('[data-adasi-alert-dialog]');
    const htmlEl = dialog.querySelector('.adasi-alert-html');
    assert.ok(htmlEl);
    assert.equal(htmlEl.textContent, payload);
    assert.equal(htmlEl.children.length, 0);

    dialog.querySelector('.adasi-alert-btn--primary').click();
    await promise;
});

