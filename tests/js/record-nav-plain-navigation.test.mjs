import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { test } from 'node:test';

const repoRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => readFileSync(resolve(repoRoot, rel), 'utf8');

const layout = read('resources/views/layouts/app.blade.php');
const appCss = read('resources/css/app.css');
const recordCss = read('resources/css/flush/record.css');
const shellCss = read('resources/css/workspace-shell.css');
const appJs = read('resources/js/app.js');

test('record navigation leaves a short-lived marker on click and consumes it on the next load', () => {
    assert.match(layout, /const KEY = 'adasi:skip-page-fade';/);
    assert.match(layout, /closest\('a\[data-record-nav\]'\)/);
    assert.match(layout, /sessionStorage\.removeItem\(KEY\)/);
    assert.match(layout, /document\.documentElement\.dataset\.skipPageFade = 'true'/);
});

test('the marker is consumed in <head>, before <main class="ui-page-fade"> can start animating', () => {
    const markerAt = layout.indexOf("'adasi:skip-page-fade'");
    const headEndAt = layout.indexOf('</head>');
    const mainAt = layout.indexOf('class="content-area ui-page-fade"');
    assert.ok(markerAt > 0 && markerAt < headEndAt, 'marker script must live in <head>');
    assert.ok(mainAt > headEndAt, 'page-fade main must come after <head>');
});

test('the marker disables only the page fade animation', () => {
    const rule = appCss.match(/html\[data-skip-page-fade="true"\]\s+\.ui-page-fade\s*\{[^}]*\}/);
    assert.ok(rule, 'skip rule must exist');
    assert.match(rule[0], /animation:\s*none;/);
});

test('flush split top pane locks its ratio via flex-basis instead of stretching before bottom pane parses', () => {
    assert.match(recordCss, /\.ui-record-ws\[data-record-fill="true"\]\s+\.ui-record-ws__top\s*\{[^}]*flex:\s*0\s+1\s+calc\(var\(--ui-record-top-ratio,\s*40\)\s*\*\s*1%\);/);
    assert.match(recordCss, /\.ui-record-ws\[data-record-fill="true"\]\s+\.ui-record-ws__bottom\s*\{[^}]*flex:\s*1\s+1\s+0%;/);
});

test('record-workspace boot is tracked by AdasiEmbedReadiness before staging swaps reveal the frame', () => {
    assert.match(appJs, /import\('\.\/record-workspace'\)\.then\([^\n]*\);\s*embedReadiness\?\.trackPromise\?\./);
});

test('workspace-shell.css keeps staging detail-switch iframes offscreen at full panel bounds', () => {
    const rule = shellCss.match(/\.workspace-frame--staging\s*\{[^}]*\}/);
    assert.ok(rule, '.workspace-frame--staging rule must exist');
    assert.match(rule[0], /position:\s*absolute;/);
    assert.match(rule[0], /opacity:\s*0;/);
    assert.match(rule[0], /visibility:\s*hidden;/);
    assert.match(rule[0], /pointer-events:\s*none;/);
});

test('WorkspaceShell stages detail-switch navigation offscreen and swaps in place without blanking or spawning tabs', async () => {
    const saved = {
        window: globalThis.window,
        document: globalThis.document,
        HTMLElement: globalThis.HTMLElement,
        HTMLButtonElement: globalThis.HTMLButtonElement,
        CustomEvent: globalThis.CustomEvent,
        localStorage: globalThis.localStorage,
        CSS: globalThis.CSS,
    };

    const ORIGIN = 'http://adasi_portal_supplier.test';
    const PREFIX = '/v1/ADSI_DEV';

    class MiniClassList {
        constructor(el, initial = []) { this.el = el; this.set = new Set(initial.filter(Boolean)); }
        add(...n) { n.forEach((c) => this.set.add(c)); }
        remove(...n) { n.forEach((c) => this.set.delete(c)); }
        toggle(c, f) { if (f === undefined) { this.set.has(c) ? this.set.delete(c) : this.set.add(c); } else if (f) this.set.add(c); else this.set.delete(c); }
        contains(c) { return this.set.has(c); }
        toString() { return Array.from(this.set).join(' '); }
    }

    function simpleMatch(el, token) {
        if (!token || token === '*') return true;
        const notMatch = token.match(/:not\(\[([^\]]+)\]\)/);
        let base = token;
        if (notMatch) {
            if (el.hasAttribute(notMatch[1])) return false;
            base = token.replace(notMatch[0], '');
        }
        const idMatch = base.match(/#([A-Za-z0-9_-]+)/);
        if (idMatch && el.id !== idMatch[1]) return false;
        const classes = Array.from(base.matchAll(/\.([A-Za-z0-9_-]+)/g)).map((m) => m[1]);
        const attrs = Array.from(base.matchAll(/\[([^\]=]+)(?:="([^"]*)")?\]/g)).map((m) => [m[1], m[2]]);
        const tag = base.replace(/#[A-Za-z0-9_-]+/g, '').replace(/\.[A-Za-z0-9_-]+/g, '').replace(/\[[^\]]+\]/g, '').trim();
        if (tag && el.tagName.toLowerCase() !== tag.toLowerCase()) return false;
        if (classes.some((c) => !el.classList.contains(c))) return false;
        for (const [k, v] of attrs) {
            if (!el.hasAttribute(k)) return false;
            if (v !== undefined && el.getAttribute(k) !== v) return false;
        }
        return true;
    }

    function selectorMatches(el, selector) {
        return selector.split(',').some((part) => {
            const tokens = part.trim().replace(/:scope\s*>\s*/g, '').split(/\s+/).filter(Boolean);
            if (!tokens.length || !simpleMatch(el, tokens[tokens.length - 1])) return false;
            let cur = el.parentNode;
            for (let i = tokens.length - 2; i >= 0; i -= 1) {
                while (cur && !simpleMatch(cur, tokens[i])) cur = cur.parentNode;
                if (!cur) return false;
                cur = cur.parentNode;
            }
            return true;
        });
    }

    class MiniElement {
        constructor(tagName = 'div') {
            this.tagName = String(tagName).toUpperCase();
            this.attrs = new Map();
            this.classList = new MiniClassList(this);
            this.style = { setProperty: () => {}, removeProperty: () => {} };
            this.children = [];
            this.parentNode = null;
            this.listeners = new Map();
            this.hidden = false;
            this.disabled = false;
            this.tabIndex = 0;
            this._text = '';
            this.dataset = new Proxy({}, {
                get: (_t, prop) => this.attrs.get(`data-${String(prop).replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`)}`),
                set: (_t, prop, val) => { this.attrs.set(`data-${String(prop).replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`)}`, String(val)); return true; },
                deleteProperty: (_t, prop) => { this.attrs.delete(`data-${String(prop).replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`)}`); return true; },
            });
        }
        get className() { return this.classList.toString(); }
        set className(val) { this.classList = new MiniClassList(this, String(val || '').split(/\s+/)); }
        get parentElement() { return this.parentNode; }
        get firstElementChild() { return this.children[0] || null; }
        get firstChild() { return this.children[0] || null; }
        get isConnected() { let c = this; while (c) { if (c === doc.body || c === doc.documentElement) return true; c = c.parentNode; } return false; }
        get id() { return this.getAttribute('id') || ''; }
        set id(v) { this.setAttribute('id', v); }
        get href() { return this.getAttribute('href') || ''; }
        set href(v) { this.setAttribute('href', v); }
        get src() { return this.getAttribute('src') || ''; }
        set src(v) { this.setAttribute('src', v); }
        get textContent() { return this.children.length ? this._text + this.children.map((c) => c.textContent).join('') : this._text; }
        set textContent(v) { this._text = String(v ?? ''); this.children = []; }
        setAttribute(k, v) { if (k === 'hidden') this.hidden = true; this.attrs.set(k, String(v)); }
        getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
        hasAttribute(k) { return k === 'hidden' ? this.hidden || this.attrs.has('hidden') : this.attrs.has(k); }
        removeAttribute(k) { if (k === 'hidden') this.hidden = false; this.attrs.delete(k); }
        appendChild(child) { if (child.parentNode) child.remove(); child.parentNode = this; this.children.push(child); return child; }
        append(...nodes) { nodes.forEach((n) => this.appendChild(n)); }
        before(node) { const idx = this.parentNode?.children.indexOf(this) ?? -1; if (idx !== -1) { node.parentNode = this.parentNode; this.parentNode.children.splice(idx, 0, node); } }
        remove() { const idx = this.parentNode?.children.indexOf(this) ?? -1; if (idx !== -1) this.parentNode.children.splice(idx, 1); this.parentNode = null; }
        replaceChildren(...nodes) { this.children.forEach((c) => { c.parentNode = null; }); this.children = []; nodes.forEach((n) => this.appendChild(n)); }
        cloneNode(deep = false) { const copy = new MiniElement(this.tagName); copy.className = this.className; for (const [k, v] of this.attrs) copy.attrs.set(k, v); if (deep) this.children.forEach((c) => copy.appendChild(c.cloneNode(true))); return copy; }
        querySelectorAll(selector) { const out = []; const walk = (n) => { for (const c of n.children) { if (selectorMatches(c, selector)) out.push(c); walk(c); } }; walk(this); return out; }
        querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
        matches(selector) { return selectorMatches(this, selector); }
        closest(selector) { let cur = this; while (cur) { if (selectorMatches(cur, selector)) return cur; cur = cur.parentNode; } return null; }
        contains(node) { let cur = node; while (cur) { if (cur === this) return true; cur = cur.parentNode; } return false; }
        getBoundingClientRect() { return { left: 0, top: 0, width: 1200, height: 800, right: 1200, bottom: 800 }; }
        addEventListener(type, fn, capture = false) { const arr = this.listeners.get(type) ?? []; arr.push({ fn, capture: Boolean(capture) }); this.listeners.set(type, arr); }
        removeEventListener(type, fn) { const arr = this.listeners.get(type) ?? []; this.listeners.set(type, arr.filter((e) => e.fn !== fn)); }
        dispatchEvent(evt) {
            evt.target ??= this;
            for (const h of this.listeners.get(evt.type) ?? []) h.fn(evt);
            return !evt.defaultPrevented;
        }
        focus() { doc.activeElement = this; }
    }
    class MiniButton extends MiniElement { constructor() { super('button'); } }

    const storageMap = new Map();
    const fakeStorage = {
        getItem: (k) => (storageMap.has(k) ? storageMap.get(k) : null),
        setItem: (k, v) => storageMap.set(k, String(v)),
        removeItem: (k) => storageMap.delete(k),
    };
    const doc = {
        hidden: false,
        title: 'PO-001',
        activeElement: null,
        documentElement: new MiniElement('html'),
        body: new MiniElement('body'),
        listeners: new Map(),
        createElement: (tag) => (tag === 'button' ? new MiniButton() : new MiniElement(tag)),
        addEventListener(type, fn, capture = false) { const arr = this.listeners.get(type) ?? []; arr.push({ fn, capture: Boolean(capture) }); this.listeners.set(type, arr); },
        removeEventListener(type, fn) { const arr = this.listeners.get(type) ?? []; this.listeners.set(type, arr.filter((e) => e.fn !== fn)); },
        querySelector: (s) => doc.body.querySelector(s),
        querySelectorAll: (s) => doc.body.querySelectorAll(s),
        getElementById: (id) => doc.body.querySelector(`[id="${id}"]`),
    };
    doc.documentElement.appendChild(doc.body);
    const el = (tag, attrs = {}, children = []) => {
        const node = tag === 'button' ? new MiniButton() : new MiniElement(tag);
        for (const [k, v] of Object.entries(attrs)) { if (k === 'class') node.className = v; else node.setAttribute(k, v); }
        for (const child of children) { if (typeof child === 'string') node.textContent = child; else node.appendChild(child); }
        return node;
    };

    const ssrFrameEl = el('iframe', { class: 'workspace-frame', 'data-workspace-frame': 'initial' });
    const ssrPanelEl = el('div', { class: 'workspace-panel is-active', 'data-workspace-panel': 'initial' }, [ssrFrameEl]);
    const framesEl = el('div', { 'data-workspace-frames': '' }, [ssrPanelEl]);
    const stageEl = el('main', { 'data-workspace-stage': '' }, [framesEl]);
    const tablistEl = el('div', { 'data-workspace-sessionlist': '' });
    const tabbarEl = el('div', { 'data-workspace-sessionbar': '' }, [tablistEl]);
    const sidebarEl = el('aside', { id: 'sidebar' }, [
        el('a', { href: `${ORIGIN}${PREFIX}/purchasing/purchase-orders`, class: 'sidebar-link' }, ['Purchase Orders']),
    ]);
    const liveRegionEl = el('span', { 'data-workspace-live-region': '' });
    const tplRoot = el('div');
    ['x', 'check', 'layers', 'square-stack', 'chevron-down', 'chevron-right', 'copy', 'refresh-cw', 'external-link', 'compass', 'star', 'bookmark', 'pin', 'pin-off', 'rotate-ccw', 'arrow-left', 'arrow-right', 'trash-2', 'arrow-up-right', 'panel-left', 'ellipsis-vertical'].forEach((name) => {
        const tpl = el('template', { 'data-workspace-icon': name });
        tpl.content = { firstElementChild: el('svg', { class: 'ui-icon', 'aria-hidden': 'true' }) };
        tplRoot.appendChild(tpl);
    });
    doc.body.append(sidebarEl, tabbarEl, stageEl, liveRegionEl, tplRoot);

    const historyCalls = [];
    const fakeWin = {
        location: { origin: ORIGIN, href: `${ORIGIN}${PREFIX}/purchasing/purchase-orders/hash1`, assign: () => {} },
        innerWidth: 1366,
        innerHeight: 900,
        document: doc,
        localStorage: fakeStorage,
        history: {
            replaceState: (_s, _t, url) => historyCalls.push(url),
            pushState: (_s, _t, url) => historyCalls.push(url),
        },
        matchMedia: () => ({ matches: false }),
        getComputedStyle: () => ({ transitionDuration: '0ms', transitionDelay: '0ms', columnGap: '4px', gap: '4px', getPropertyValue: () => '' }),
        requestAnimationFrame: (cb) => { cb(); return 1; },
        setTimeout: () => 1,
        clearTimeout: () => {},
        addEventListener: () => {},
        dispatchEvent: () => true,
        AdasiWorkspaceShellConfig: {
            enabled: true,
            initialMode: 'page',
            initialTab: {
                key: 'purchasing-purchase-orders',
                label: 'PO-001',
                url: `${ORIGIN}${PREFIX}/purchasing/purchase-orders/hash1`,
            },
            userId: 42,
            portalScope: 'import',
            pathPrefix: PREFIX.slice(1),
            menuPathTitles: { [`${PREFIX}/purchasing/purchase-orders`]: 'Purchase Orders' },
            catalog: [{
                key: 'purchase-orders',
                label: 'Purchase Orders',
                href: `${ORIGIN}${PREFIX}/purchasing/purchase-orders`,
            }],
            indexPaths: [`${PREFIX}/purchasing/purchase-orders`],
            i18n: { readyAnnouncement: ':label is ready' },
        },
    };

    globalThis.window = fakeWin;
    globalThis.document = doc;
    globalThis.HTMLElement = MiniElement;
    globalThis.HTMLButtonElement = MiniButton;
    globalThis.CustomEvent = class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } };
    globalThis.localStorage = fakeStorage;
    globalThis.CSS = { escape: (s) => String(s) };

    try {
        const { bootWorkspaceShell } = await import(pathToFileURL(resolve(repoRoot, 'resources/js/workspace-shell.js')).href);
        const shell = bootWorkspaceShell();

        const panel = framesEl.querySelector('[data-workspace-panel]');
        assert.ok(panel, 'initial record panel exists');
        const initialIframe = panel.querySelector('iframe.workspace-frame');
        assert.ok(initialIframe);
        const initialWin = {
            location: { href: `${ORIGIN}${PREFIX}/purchasing/purchase-orders/hash1?_embed=1` },
            focus() {},
        };
        initialIframe.contentWindow = initialWin;
        initialIframe.contentDocument = { title: 'PO-001', documentElement: { dataset: {} }, querySelector: () => null };
        const initialTabCount = tablistEl.querySelectorAll('[role="tab"]').length;

        const outcome = shell.handleEmbedLinkClick(
            initialWin,
            `${ORIGIN}${PREFIX}/purchasing/purchase-orders/hash2`,
            'PO-002',
            { detailSwitch: true },
        );
        assert.equal(outcome, 'handled', 'detailSwitch must be handled via staging swap rather than blanking the active iframe');
        assert.equal(tablistEl.querySelectorAll('[role="tab"]').length, initialTabCount, 'detailSwitch must stay in the same tab');

        const iframesDuringStage = panel.querySelectorAll('iframe.workspace-frame');
        assert.equal(iframesDuringStage.length, 2, 'active iframe stays visible while staging iframe loads behind it');
        const stagingIframe = iframesDuringStage.find((f) => f !== initialIframe);
        assert.ok(stagingIframe.classList.contains('workspace-frame--staging'));
        assert.equal(initialIframe.classList.contains('workspace-frame--staging'), false);
        assert.match(stagingIframe.src, /\/hash2\?_embed=1/);

        let resolveReadiness;
        const readinessPromise = new Promise((res) => { resolveReadiness = res; });
        const stagingReadiness = { isReady: false, whenReady: () => readinessPromise };
        const stagingWin = {
            location: { href: `${ORIGIN}${PREFIX}/purchasing/purchase-orders/hash2?_embed=1` },
            AdasiEmbedReadiness: stagingReadiness,
            focus() {},
        };
        stagingIframe.contentWindow = stagingWin;
        stagingIframe.contentDocument = {
            title: 'PO-002',
            documentElement: { dataset: {} },
            querySelector: () => null,
            addEventListener: () => {},
        };

        stagingIframe.dispatchEvent({ type: 'load' });
        assert.equal(panel.querySelectorAll('iframe.workspace-frame').length, 2, 'old iframe remains visible until readiness resolves');

        stagingReadiness.isReady = true;
        resolveReadiness();
        await Promise.resolve();
        await Promise.resolve();

        const iframesAfterCommit = panel.querySelectorAll('iframe.workspace-frame');
        assert.equal(iframesAfterCommit.length, 1, 'old iframe is removed only once the staged frame is ready');
        assert.equal(iframesAfterCommit[0], stagingIframe);
        assert.equal(stagingIframe.classList.contains('workspace-frame--staging'), false);
        assert.equal(panel.classList.contains('is-leaving'), false, 'no panel leave transition is triggered');
        assert.match(doc.title, /PO-002/);
        assert.match(historyCalls[historyCalls.length - 1] || '', /\/hash2$/);
    } finally {
        if (saved.window === undefined) delete globalThis.window; else globalThis.window = saved.window;
        if (saved.document === undefined) delete globalThis.document; else globalThis.document = saved.document;
        if (saved.HTMLElement === undefined) delete globalThis.HTMLElement; else globalThis.HTMLElement = saved.HTMLElement;
        if (saved.HTMLButtonElement === undefined) delete globalThis.HTMLButtonElement; else globalThis.HTMLButtonElement = saved.HTMLButtonElement;
        if (saved.CustomEvent === undefined) delete globalThis.CustomEvent; else globalThis.CustomEvent = saved.CustomEvent;
        if (saved.localStorage === undefined) delete globalThis.localStorage; else globalThis.localStorage = saved.localStorage;
        if (saved.CSS === undefined) delete globalThis.CSS; else globalThis.CSS = saved.CSS;
    }
});
