import test from 'node:test';
import assert from 'node:assert/strict';
import { bindSidebarRailFlyout } from '../../resources/js/sidebar-flyout.js';

function createFakeDom() {
    const docListeners = new Map();
    const winListeners = new Map();
    const timers = new Map();
    let timerId = 1;

    function createEl(tagName, attrs = {}, children = []) {
        const attrMap = new Map(Object.entries(attrs));
        const classes = new Set((attrs.class || '').split(/\s+/).filter(Boolean));
        const listeners = new Map();
        const dataset = {};
        for (const [k, v] of Object.entries(attrs)) {
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                dataset[camel] = String(v);
            }
        }

        let popoverOpen = false;
        let rect = { left: 0, right: 64, top: 100, bottom: 138, width: 64, height: 38 };

        const el = {
            tagName: tagName.toUpperCase(),
            id: attrs.id || '',
            hidden: Object.prototype.hasOwnProperty.call(attrs, 'hidden'),
            isConnected: true,
            parentElement: null,
            children: [],
            dataset,
            style: {
                setProperty(k, v) { this[k] = String(v); },
                removeProperty(k) { delete this[k]; },
            },
            _textContent: '',
            get textContent() {
                if (this.children.length === 0) return this._textContent;
                return this.children.map((c) => c.textContent).join('');
            },
            set textContent(v) {
                this._textContent = String(v ?? '');
                this.children = [];
            },
            classList: {
                add: (...names) => names.forEach((n) => classes.add(n)),
                remove: (...names) => names.forEach((n) => classes.delete(n)),
                contains: (n) => classes.has(n),
                toggle: (n, force) => {
                    const next = force === undefined ? !classes.has(n) : Boolean(force);
                    if (next) classes.add(n); else classes.delete(n);
                    return next;
                },
            },
            get className() { return [...classes].join(' '); },
            set className(v) {
                classes.clear();
                String(v || '').split(/\s+/).filter(Boolean).forEach((n) => classes.add(n));
            },
            getAttribute(k) {
                if (k === 'id') return this.id || null;
                if (k === 'class') return this.className || null;
                if (k.startsWith('data-')) {
                    const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                    return Object.prototype.hasOwnProperty.call(this.dataset, camel) ? this.dataset[camel] : null;
                }
                return attrMap.has(k) ? attrMap.get(k) : null;
            },
            setAttribute(k, v) {
                if (k === 'id') { this.id = String(v); return; }
                if (k === 'class') { this.className = String(v); return; }
                if (k.startsWith('data-')) {
                    const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                    this.dataset[camel] = String(v);
                }
                attrMap.set(k, String(v));
            },
            removeAttribute(k) {
                if (k.startsWith('data-')) {
                    const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                    delete this.dataset[camel];
                }
                attrMap.delete(k);
            },
            hasAttribute(k) {
                return this.getAttribute(k) !== null;
            },
            appendChild(child) {
                child.parentElement = el;
                child.ownerDocument = doc;
                el.children.push(child);
                return child;
            },
            replaceChildren(...nodes) {
                el.children.forEach((c) => { c.parentElement = null; });
                el.children = [];
                nodes.forEach((n) => el.appendChild(n));
            },
            remove() {
                if (!el.parentElement) return;
                el.parentElement.children = el.parentElement.children.filter((c) => c !== el);
                el.parentElement = null;
            },
            cloneNode(deep = false) {
                const cloned = createEl(el.tagName, Object.fromEntries(attrMap.entries()));
                cloned.className = el.className;
                cloned._textContent = el._textContent;
                if (deep) {
                    el.children.forEach((c) => cloned.appendChild(c.cloneNode(true)));
                }
                return cloned;
            },
            contains(target) {
                let cur = target;
                while (cur) {
                    if (cur === el) return true;
                    cur = cur.parentElement;
                }
                return false;
            },
            matches(selector) {
                return selector.split(',').some((raw) => {
                    const sel = raw.trim();
                    if (!sel) return false;
                    if (sel === ':popover-open') return popoverOpen;
                    const tagMatch = sel.match(/^([a-zA-Z0-9-]+)/);
                    if (tagMatch && el.tagName !== tagMatch[1].toUpperCase()) return false;
                    const idMatch = sel.match(/#([a-zA-Z0-9_-]+)/);
                    if (idMatch && el.id !== idMatch[1]) return false;
                    for (const cm of sel.matchAll(/\.([a-zA-Z0-9_-]+)/g)) {
                        if (!classes.has(cm[1])) return false;
                    }
                    for (const am of sel.matchAll(/\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\]/g)) {
                        const actual = el.getAttribute(am[1]);
                        if (actual === null) return false;
                        if (am[2] !== undefined && actual !== am[2]) return false;
                    }
                    return true;
                });
            },
            closest(selector) {
                let cur = el;
                while (cur) {
                    if (cur.matches(selector)) return cur;
                    cur = cur.parentElement;
                }
                return null;
            },
            querySelectorAll(selector) {
                const results = [];
                const walk = (node) => {
                    for (const child of node.children) {
                        if (child.matches(selector)) results.push(child);
                        walk(child);
                    }
                };
                walk(el);
                return results;
            },
            querySelector(selector) {
                return el.querySelectorAll(selector)[0] || null;
            },
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, new Set());
                listeners.get(type).add(fn);
            },
            removeEventListener(type, fn) {
                listeners.get(type)?.delete(fn);
            },
            dispatch(type, extra = {}) {
                let defaultPrevented = false;
                const event = {
                    type,
                    target: extra.target || el,
                    currentTarget: el,
                    preventDefault() { defaultPrevented = true; },
                    stopPropagation() {},
                    get defaultPrevented() { return defaultPrevented; },
                    ...extra,
                };
                // Bubble through ancestors up to document
                let cur = event.target;
                while (cur) {
                    for (const fn of [...(cur._listeners?.get(type) || [])]) {
                        fn({ ...event, currentTarget: cur });
                    }
                    cur = cur.parentElement;
                }
                for (const fn of [...(docListeners.get(type) || [])]) {
                    fn(event);
                }
                return event;
            },
            _listeners: listeners,
            showPopover() { popoverOpen = true; },
            hidePopover() { popoverOpen = false; },
            getBoundingClientRect: () => rect,
            setRect(next) { rect = { ...rect, ...next }; },
            focus() { doc.activeElement = el; },
        };

        for (const ch of children) {
            if (typeof ch === 'string') {
                el._textContent += ch;
            } else {
                el.appendChild(ch);
            }
        }
        return el;
    }

    const body = createEl('body');
    const docEl = createEl('html', { 'data-sidebar-collapsed': 'true' });
    const doc = {
        documentElement: docEl,
        body,
        activeElement: body,
        createElement: (tag) => createEl(tag),
        getElementById: (id) => body.querySelector(`#${id}`),
        querySelector: (sel) => body.querySelector(sel),
        addEventListener(type, fn) {
            if (!docListeners.has(type)) docListeners.set(type, new Set());
            docListeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            docListeners.get(type)?.delete(fn);
        },
        dispatch(type, extra = {}) {
            const event = { type, target: body, preventDefault() {}, stopPropagation() {}, ...extra };
            for (const fn of [...(docListeners.get(type) || [])]) fn(event);
        },
    };

    const win = {
        innerWidth: 1440,
        innerHeight: 900,
        AdasiTooltip: {
            hideCalls: 0,
            hide() { this.hideCalls += 1; },
        },
        setTimeout(fn, delay) {
            const id = timerId++;
            timers.set(id, { fn, delay });
            return id;
        },
        clearTimeout(id) {
            timers.delete(id);
        },
        addEventListener(type, fn) {
            if (!winListeners.has(type)) winListeners.set(type, new Set());
            winListeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            winListeners.get(type)?.delete(fn);
        },
        dispatch(type, extra = {}) {
            for (const fn of [...(winListeners.get(type) || [])]) fn({ type, ...extra });
        },
        flushTimers(minDelay = 0) {
            for (const [id, entry] of [...timers.entries()]) {
                if (entry.delay >= minDelay) {
                    timers.delete(id);
                    entry.fn();
                }
            }
        },
        pendingTimers() {
            return [...timers.values()];
        },
    };

    return { doc, win, body, createEl };
}

function buildSidebarFixture({ body, createEl }) {
    const l1ProcTrigger = createEl('button', {
        type: 'button',
        class: 'sidebar-tree__trigger sidebar-tree__trigger--l1',
        'data-sidebar-group-trigger': 'purchasing-procurement',
        'aria-expanded': 'false',
    }, ['Procurement']);
    l1ProcTrigger.setRect({ left: 0, right: 64, top: 140, bottom: 178, width: 64, height: 38 });

    const l2SourcingTrigger = createEl('button', {
        type: 'button',
        class: 'sidebar-tree__trigger sidebar-tree__trigger--l2',
        'data-sidebar-group-trigger': 'purchasing-sourcing',
        'aria-expanded': 'false',
    }, ['Sourcing & Bidding']);

    const reqLink = createEl('a', {
        href: '/purchasing/requisitions',
        class: 'sidebar-link sidebar-link--l3',
        'data-sidebar-item': '',
        'data-sidebar-leaf': 'true',
    }, [
        createEl('span', { class: 'sidebar-link-label' }, ['Purchase Requisition']),
    ]);

    const l2SourcingGroup = createEl('li', {
        class: 'sidebar-tree__item sidebar-tree__item--group',
        'data-sidebar-group': 'purchasing-sourcing',
        'data-sidebar-level': '2',
        'data-sidebar-group-label': 'Sourcing & Bidding',
    }, [
        l2SourcingTrigger,
        createEl('div', { class: 'sidebar-tree__panel', 'data-sidebar-group-panel': 'purchasing-sourcing', hidden: '' }, [
            createEl('ul', { class: 'sidebar-tree__children' }, [
                createEl('li', { class: 'sidebar-tree__item' }, [reqLink]),
            ]),
        ]),
    ]);

    const poDirectLeaf = createEl('a', {
        href: '/purchasing/purchase-orders',
        class: 'sidebar-link sidebar-link--l2',
        'data-sidebar-item': '',
        'data-sidebar-leaf': 'true',
    }, [
        createEl('span', { class: 'sidebar-link-label' }, ['Purchase Order']),
    ]);

    const l1ProcGroup = createEl('li', {
        class: 'sidebar-tree__item sidebar-tree__item--group',
        'data-sidebar-group': 'purchasing-procurement',
        'data-sidebar-level': '1',
        'data-sidebar-group-label': 'Procurement',
    }, [
        l1ProcTrigger,
        createEl('div', { class: 'sidebar-tree__panel', 'data-sidebar-group-panel': 'purchasing-procurement', hidden: '' }, [
            createEl('ul', { class: 'sidebar-tree__children' }, [
                l2SourcingGroup,
                createEl('li', { class: 'sidebar-tree__item' }, [poDirectLeaf]),
            ]),
        ]),
    ]);

    const l1MasterTrigger = createEl('button', {
        type: 'button',
        class: 'sidebar-tree__trigger sidebar-tree__trigger--l1',
        'data-sidebar-group-trigger': 'purchasing-master',
        'aria-expanded': 'false',
    }, ['Master Data']);
    l1MasterTrigger.setRect({ left: 0, right: 64, top: 180, bottom: 218, width: 64, height: 38 });

    const matLink = createEl('a', {
        href: '/purchasing/master-data/material-hs-code',
        class: 'sidebar-link sidebar-link--l2',
        'data-sidebar-item': '',
        'data-sidebar-leaf': 'true',
    }, [
        createEl('span', { class: 'sidebar-link-label' }, ['Materials and HS Code']),
    ]);

    const l1MasterGroup = createEl('li', {
        class: 'sidebar-tree__item sidebar-tree__item--group',
        'data-sidebar-group': 'purchasing-master',
        'data-sidebar-level': '1',
        'data-sidebar-group-label': 'Master Data',
    }, [
        l1MasterTrigger,
        createEl('div', { class: 'sidebar-tree__panel', 'data-sidebar-group-panel': 'purchasing-master', hidden: '' }, [
            createEl('ul', { class: 'sidebar-tree__children' }, [
                createEl('li', { class: 'sidebar-tree__item' }, [matLink]),
            ]),
        ]),
    ]);

    const navEl = createEl('nav', { class: 'sidebar-menu' }, [
        createEl('ul', { class: 'sidebar-tree' }, [l1ProcGroup, l1MasterGroup]),
    ]);
    const hostEl = createEl('div', {
        id: 'sidebarRailFlyoutHost',
        class: 'sidebar-flyout-host',
        popover: 'manual',
        hidden: '',
        'data-sidebar-flyout-host': '',
    });
    const sidebarEl = createEl('aside', { id: 'sidebar', class: 'sidebar' }, [navEl, hostEl]);
    body.appendChild(sidebarEl);

    return { sidebarEl, navEl, hostEl, l1ProcTrigger, l1MasterTrigger };
}

const bindFixture = () => {
    const env = createFakeDom();
    const fixture = buildSidebarFixture(env);
    const flyout = bindSidebarRailFlyout({
        sidebarEl: fixture.sidebarEl,
        hostEl: fixture.hostEl,
        doc: env.doc,
        win: env.win,
        isRailActive: () => env.doc.documentElement.dataset.sidebarCollapsed === 'true',
    });
    return { env, flyout, ...fixture };
};

const panelHeader = (hostEl) => hostEl.querySelector('[data-flyout-depth="1"]')?.querySelector('.sidebar-flyout__header')?.textContent.trim();

test('collapsed rail flyout opens Panel 1 only on click; hovering rail icons never opens or switches it', () => {
    const { env, flyout, hostEl, l1ProcTrigger, l1MasterTrigger } = bindFixture();

    // Hover alone does nothing and schedules no hover-intent timer.
    l1ProcTrigger.dispatch('pointerover', { pointerType: 'mouse' });
    assert.equal(flyout.isOpen(), false);
    assert.equal(env.win.pendingTimers().length, 0);

    // Click opens Panel 1 inside the single Top-Layer host and suppresses AdasiTooltip.
    l1ProcTrigger.dispatch('click');
    assert.equal(flyout.isOpen(), true);
    assert.equal(hostEl.hidden, false);
    assert.equal(hostEl.matches(':popover-open'), true);
    assert.equal(env.win.AdasiTooltip.hideCalls, 1);
    assert.equal(panelHeader(hostEl), 'Procurement');
    assert.equal(l1ProcTrigger.getAttribute('aria-expanded'), 'true');

    const branchBtn = hostEl.querySelector('[data-flyout-branch="purchasing-sourcing"]');
    assert.ok(branchBtn);

    // Hovering a sibling rail icon does not switch the open panel.
    l1MasterTrigger.dispatch('pointerover', { pointerType: 'mouse' });
    assert.equal(panelHeader(hostEl), 'Procurement');

    // Clicking the branch opens Panel 2 beside Panel 1.
    branchBtn.setRect({ left: 64, right: 304, top: 176, bottom: 210, width: 240, height: 34 });
    branchBtn.dispatch('click');
    const panel2 = hostEl.querySelector('[data-flyout-depth="2"]');
    assert.ok(panel2, 'Panel 2 should open beside Panel 1');
    assert.equal(branchBtn.classList.contains('is-branch-open'), true);
    assert.equal(branchBtn.getAttribute('aria-expanded'), 'true');
    assert.equal(panel2.querySelector('.sidebar-flyout__leaf')?.getAttribute('href'), '/purchasing/requisitions');

    // Clicking a sibling rail icon switches Panel 1 and drops Panel 2.
    l1MasterTrigger.dispatch('click');
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 1);
    assert.equal(panelHeader(hostEl), 'Master Data');
    assert.equal(l1ProcTrigger.getAttribute('aria-expanded'), 'false');

    // Clicking the open rail icon again closes the flyout and returns focus to it.
    l1MasterTrigger.dispatch('click');
    assert.equal(flyout.isOpen(), false);
    assert.equal(hostEl.hidden, true);
    assert.equal(env.doc.activeElement, l1MasterTrigger);

    flyout.destroy();
});

test('an opened cascade stays open while the pointer leaves it and closes only on a click elsewhere', () => {
    const { env, flyout, sidebarEl, hostEl, l1ProcTrigger } = bindFixture();

    l1ProcTrigger.dispatch('click');
    const branchBtn = hostEl.querySelector('[data-flyout-branch="purchasing-sourcing"]');
    branchBtn.dispatch('click');
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 2);

    // Moving onto a sibling leaf row, out of the flyout, and out of the rail closes nothing.
    const poLeaf = hostEl.querySelector('[data-flyout-depth="1"]')?.querySelector('.sidebar-flyout__leaf');
    assert.ok(poLeaf);
    poLeaf.dispatch('pointerover', { pointerType: 'mouse', clientX: 120, clientY: 230 });
    hostEl.dispatch('pointerleave', { pointerType: 'mouse', relatedTarget: env.body });
    sidebarEl.dispatch('pointerleave', { pointerType: 'mouse', relatedTarget: env.body });
    env.win.flushTimers();
    assert.equal(flyout.isOpen(), true);
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 2);

    // A press inside the flyout keeps it open.
    poLeaf.dispatch('pointerdown', { button: 0 });
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 2);

    // A second click on the open branch folds its child panel back in, keeping Panel 1.
    branchBtn.dispatch('click');
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 1);
    assert.equal(branchBtn.getAttribute('aria-expanded'), 'false');
    branchBtn.dispatch('click');
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 2);

    // A click anywhere else on the page closes the whole cascade.
    env.doc.dispatch('pointerdown', { target: env.body, button: 0 });
    assert.equal(flyout.isOpen(), false);
    assert.equal(hostEl.hidden, true);
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 0);

    flyout.destroy();
});

test('presses inside the rail: primary press off a trigger closes, secondary press and context menu keep the flyout', () => {
    const { env, flyout, navEl, hostEl, l1ProcTrigger } = bindFixture();
    const ctxMenu = env.createEl('div', { class: 'workspace-session-menu', hidden: '', 'data-workspace-session-menu': '' });
    env.body.appendChild(ctxMenu);

    l1ProcTrigger.dispatch('click');
    assert.equal(flyout.isOpen(), true);

    // Pressing the rail trigger itself is left to the click toggle.
    l1ProcTrigger.dispatch('pointerdown', { button: 0 });
    assert.equal(flyout.isOpen(), true);

    // A secondary (context) press on the rail and a press inside the context menu keep it open.
    navEl.dispatch('pointerdown', { button: 2 });
    assert.equal(flyout.isOpen(), true);
    ctxMenu.hidden = false;
    ctxMenu.dispatch('pointerdown', { button: 0 });
    assert.equal(flyout.isOpen(), true);
    ctxMenu.hidden = true;

    // A primary press on empty rail space closes it.
    navEl.dispatch('pointerdown', { button: 0 });
    assert.equal(flyout.isOpen(), false);
    assert.equal(hostEl.hidden, true);

    flyout.destroy();
});

test('cascading rail flyout supports ArrowRight/ArrowLeft depth traversal and iframe blur dismissal', () => {
    const { env, flyout, hostEl, l1ProcTrigger } = bindFixture();

    // Keyboard ArrowRight on rail trigger opens Panel 1 immediately and focuses first menuitem
    l1ProcTrigger.focus();
    l1ProcTrigger.dispatch('keydown', { key: 'ArrowRight' });
    assert.equal(flyout.isOpen(), true);
    const panel1 = hostEl.querySelector('[data-flyout-depth="1"]');
    const branchBtn = panel1.querySelector('[data-flyout-branch="purchasing-sourcing"]');
    assert.equal(env.doc.activeElement, branchBtn);

    // ArrowRight on branch opens Panel 2 and focuses first leaf inside Panel 2
    branchBtn.dispatch('keydown', { key: 'ArrowRight' });
    const panel2 = hostEl.querySelector('[data-flyout-depth="2"]');
    assert.ok(panel2);
    const leafLink = panel2.querySelector('.sidebar-flyout__leaf');
    assert.equal(env.doc.activeElement, leafLink);

    // ArrowLeft inside Panel 2 steps back to Panel 1 branch trigger (closing only Panel 2)
    leafLink.dispatch('keydown', { key: 'ArrowLeft' });
    assert.equal(hostEl.querySelector('[data-flyout-depth="2"]'), null);
    assert.equal(hostEl.querySelector('[data-flyout-depth="1"]') !== null, true);
    assert.equal(env.doc.activeElement, branchBtn);

    // Window blur while activeElement is an iframe dismisses open flyout cleanly
    const iframeEl = env.createEl('iframe');
    env.body.appendChild(iframeEl);
    env.doc.activeElement = iframeEl;
    env.win.dispatch('blur');
    assert.equal(flyout.isOpen(), false);
    assert.equal(hostEl.hidden, true);

    flyout.destroy();
});

test('cascading rail flyout respects defaultPrevented Escape, Tab dismissal, modal-show dismissal, and Escape focus restore', () => {
    const { env, flyout, hostEl, l1ProcTrigger } = bindFixture();

    // Open Panel 1 + Panel 2 via keyboard
    l1ProcTrigger.dispatch('keydown', { key: 'ArrowRight' });
    const branchBtn = hostEl.querySelector('[data-flyout-branch="purchasing-sourcing"]');
    branchBtn.dispatch('keydown', { key: 'ArrowRight' });
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 2);

    // defaultPrevented Escape (e.g. handled by context menu) must leave flyout open
    env.doc.dispatch('keydown', { key: 'Escape', defaultPrevented: true });
    assert.equal(flyout.isOpen(), true);
    assert.equal(hostEl.querySelectorAll('.sidebar-flyout-panel').length, 2);

    // Tab out of flyout closes the manual popover cleanly
    const leafLink = hostEl.querySelector('[data-flyout-depth="2"]')?.querySelector('.sidebar-flyout__leaf');
    leafLink.dispatch('keydown', { key: 'Tab' });
    assert.equal(flyout.isOpen(), false);

    // Reopen and verify adasi:modal-show dismisses flyout immediately
    l1ProcTrigger.dispatch('click');
    assert.equal(flyout.isOpen(), true);
    env.doc.dispatch('adasi:modal-show');
    assert.equal(flyout.isOpen(), false);

    // Escape closes the stack and restores focus to the rail trigger
    l1ProcTrigger.dispatch('click');
    env.doc.dispatch('keydown', { key: 'Escape' });
    assert.equal(flyout.isOpen(), false);
    assert.equal(env.doc.activeElement, l1ProcTrigger);

    flyout.destroy();
});

const panelCount = (hostEl) => hostEl.querySelectorAll('.sidebar-flyout-panel').length;
const panelRows = (hostEl) => {
    const panel1 = hostEl.querySelector('[data-flyout-depth="1"]');
    return {
        branchBtn: panel1.querySelector('[data-flyout-branch="purchasing-sourcing"]'),
        poLeaf: panel1.querySelector('.sidebar-flyout__leaf'),
    };
};

test('resting on a branch row previews its child panel, which folds back when the pointer settles elsewhere or leaves', () => {
    const { env, flyout, hostEl, l1ProcTrigger } = bindFixture();
    l1ProcTrigger.dispatch('click');
    const { branchBtn, poLeaf } = panelRows(hostEl);

    // Hover waits for a short intent delay, then opens Panel 2 without a click.
    branchBtn.dispatch('pointerover', { pointerType: 'mouse', clientX: 120, clientY: 190 });
    assert.equal(panelCount(hostEl), 1);
    assert.deepEqual(env.win.pendingTimers().map((t) => t.delay), [150]);
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 2);
    assert.equal(branchBtn.getAttribute('aria-expanded'), 'true');

    // Settling on a sibling row (moving away from Panel 2) folds the preview.
    poLeaf.dispatch('pointerover', { pointerType: 'mouse', clientX: 110, clientY: 240 });
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 1);
    assert.equal(branchBtn.getAttribute('aria-expanded'), 'false');

    // Leaving the rail and flyout folds a preview after a grace period, keeping Panel 1.
    branchBtn.dispatch('pointerover', { pointerType: 'mouse', clientX: 120, clientY: 190 });
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 2);
    hostEl.dispatch('pointerleave', { pointerType: 'mouse', relatedTarget: env.body });
    assert.equal(panelCount(hostEl), 2);
    assert.deepEqual(env.win.pendingTimers().map((t) => t.delay), [300]);
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 1);
    assert.equal(flyout.isOpen(), true);

    // Touch input never previews on hover; it relies on taps.
    branchBtn.dispatch('pointerover', { pointerType: 'touch' });
    assert.equal(env.win.pendingTimers().length, 0);

    flyout.destroy();
});

test('moving diagonally toward an open preview across a sibling row keeps it open (aim corridor)', () => {
    const { env, flyout, hostEl, l1ProcTrigger } = bindFixture();
    l1ProcTrigger.dispatch('click');
    const { branchBtn, poLeaf } = panelRows(hostEl);

    branchBtn.dispatch('pointerover', { pointerType: 'mouse', clientX: 120, clientY: 190 });
    env.win.flushTimers();
    const panel2 = hostEl.querySelector('[data-flyout-depth="2"]');
    panel2.setRect({ left: 303, right: 543, top: 176, bottom: 420, width: 240, height: 244 });

    branchBtn.dispatch('pointermove', { clientX: 150, clientY: 195 });
    poLeaf.dispatch('pointerover', { pointerType: 'mouse', clientX: 190, clientY: 215 });
    assert.deepEqual(env.win.pendingTimers().map((t) => t.delay), [300], 'aiming at Panel 2 uses the longer grace delay');

    // Reaching Panel 2 cancels the pending fold.
    panel2.querySelector('.sidebar-flyout__leaf').dispatch('pointerover', { pointerType: 'mouse', clientX: 320, clientY: 230 });
    assert.equal(env.win.pendingTimers().length, 0);
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 2);

    flyout.destroy();
});

test('clicking a branch pins its panel: sibling hover and leaving no longer fold it until a click elsewhere', () => {
    const { env, flyout, hostEl, l1ProcTrigger } = bindFixture();
    l1ProcTrigger.dispatch('click');
    const { branchBtn, poLeaf } = panelRows(hostEl);

    // A click that lands before the hover-intent timer opens a pinned panel; the timer then no-ops.
    branchBtn.dispatch('pointerover', { pointerType: 'mouse', clientX: 120, clientY: 190 });
    branchBtn.dispatch('click');
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 2);

    // Pinned: hovering a sibling row schedules nothing and leaving keeps it.
    poLeaf.dispatch('pointerover', { pointerType: 'mouse', clientX: 110, clientY: 240 });
    assert.equal(env.win.pendingTimers().length, 0);
    hostEl.dispatch('pointerleave', { pointerType: 'mouse', relatedTarget: env.body });
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 2);

    // A second click on the pinned branch folds it.
    branchBtn.dispatch('click');
    assert.equal(panelCount(hostEl), 1);

    // Clicking a branch that is only previewed pins it instead of folding it.
    branchBtn.dispatch('pointerover', { pointerType: 'mouse', clientX: 121, clientY: 191 });
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 2);
    branchBtn.dispatch('click');
    assert.equal(panelCount(hostEl), 2);
    hostEl.dispatch('pointerleave', { pointerType: 'mouse', relatedTarget: env.body });
    env.win.flushTimers();
    assert.equal(panelCount(hostEl), 2);

    // Only a click elsewhere closes the pinned cascade.
    env.doc.dispatch('pointerdown', { target: env.body, button: 0 });
    assert.equal(flyout.isOpen(), false);

    flyout.destroy();
});

test('flyout rows carry an overflow-only name tooltip placed above the row', () => {
    const { flyout, hostEl, l1ProcTrigger } = bindFixture();
    l1ProcTrigger.dispatch('click');
    const { branchBtn, poLeaf } = panelRows(hostEl);

    for (const row of [branchBtn, poLeaf]) {
        assert.equal(row.getAttribute('data-ui-tooltip'), row.querySelector('.sidebar-flyout__label').textContent.trim());
        assert.equal(row.getAttribute('data-ui-tooltip-when'), 'overflow');
        assert.equal(row.getAttribute('data-ui-tooltip-placement'), 'top');
        assert.ok(row.querySelector('[data-ui-tooltip-measure]'));
    }

    flyout.destroy();
});
