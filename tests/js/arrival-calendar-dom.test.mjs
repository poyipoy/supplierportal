import test from 'node:test';
import assert from 'node:assert/strict';
import { bootArrivalCalendars, destroyArrivalCalendars } from '../../resources/js/arrival-calendar.js';

function camelToKebab(prop) {
    return prop.replace(/[A-Z]/g, (m) => `-${m.toLowerCase()}`);
}

class MiniElement {
    constructor(tagName) {
        this.tagName = tagName.toUpperCase();
        this.nodeType = 1;
        this.attrs = new Map();
        this.children = [];
        this.parentElement = null;
        this.listeners = new Map();
        this._text = '';
        this.value = '';
        this.checked = false;
        this.hidden = false;
        this.open = false;
        this._rect = { width: 1280, height: 600, top: 0, left: 0 };
        this.style = {
            props: new Map(),
            setProperty: (k, v) => this.style.props.set(k, String(v)),
            getPropertyValue: (k) => this.style.props.get(k) || '',
        };
        this.classList = {
            _set: () => new Set((this.attrs.get('class') || '').split(/\s+/).filter(Boolean)),
            add: (...names) => {
                const s = this.classList._set();
                names.forEach((n) => s.add(n));
                this.attrs.set('class', [...s].join(' '));
            },
            remove: (...names) => {
                const s = this.classList._set();
                names.forEach((n) => s.delete(n));
                this.attrs.set('class', [...s].join(' '));
            },
            toggle: (name, force) => {
                const s = this.classList._set();
                const shouldAdd = force === undefined ? !s.has(name) : Boolean(force);
                if (shouldAdd) s.add(name);
                else s.delete(name);
                this.attrs.set('class', [...s].join(' '));
                return shouldAdd;
            },
            contains: (name) => this.classList._set().has(name),
        };
        this.dataset = new Proxy({}, {
            get: (_, prop) => {
                if (typeof prop !== 'string') return undefined;
                return this.attrs.get(`data-${camelToKebab(prop)}`);
            },
            set: (_, prop, val) => {
                this.attrs.set(`data-${camelToKebab(String(prop))}`, String(val));
                return true;
            },
            deleteProperty: (_, prop) => {
                this.attrs.delete(`data-${camelToKebab(String(prop))}`);
                return true;
            },
        });
    }

    get id() { return this.attrs.get('id') || ''; }
    set id(v) { this.attrs.set('id', String(v)); }

    get className() { return this.attrs.get('class') || ''; }
    set className(v) { this.attrs.set('class', String(v)); }

    get href() { return this.attrs.get('href') || ''; }
    set href(v) { this.attrs.set('href', String(v)); }

    get type() { return this.attrs.get('type') || ''; }
    set type(v) { this.attrs.set('type', String(v)); }

    get textContent() {
        if (this.children.length === 0) return this._text;
        return this.children.map((c) => c.textContent).join('');
    }
    set textContent(v) {
        this.children = [];
        this._text = String(v ?? '');
    }

    setAttribute(name, value) {
        this.attrs.set(name, String(value));
    }

    getAttribute(name) {
        return this.attrs.has(name) ? this.attrs.get(name) : null;
    }

    hasAttribute(name) {
        return this.attrs.has(name);
    }

    removeAttribute(name) {
        this.attrs.delete(name);
    }

    appendChild(child) {
        child.parentElement = this;
        this.children.push(child);
        return child;
    }

    replaceChildren(...nodes) {
        this.children = [];
        this._text = '';
        for (const n of nodes) this.appendChild(n);
    }

    remove() {
        if (!this.parentElement) return;
        this.parentElement.children = this.parentElement.children.filter((c) => c !== this);
        this.parentElement = null;
    }

    cloneNode(deep = false) {
        const copy = new MiniElement(this.tagName);
        copy.attrs = new Map(this.attrs);
        copy._text = this._text;
        if (deep) {
            for (const c of this.children) copy.appendChild(c.cloneNode(true));
        }
        return copy;
    }

    contains(node) {
        let cur = node;
        while (cur) {
            if (cur === this) return true;
            cur = cur.parentElement;
        }
        return false;
    }

    getBoundingClientRect() { return this._rect; }

    focus() {
        globalThis.document.activeElement = this;
    }

    scrollIntoView() {}

    showModal() {
        this.open = true;
        this.setAttribute('open', '');
    }

    close() {
        this.open = false;
        this.removeAttribute('open');
        this.dispatchEvent({ type: 'close', target: this });
    }

    addEventListener(type, fn) {
        if (!this.listeners.has(type)) this.listeners.set(type, new Set());
        this.listeners.get(type).add(fn);
    }

    removeEventListener(type, fn) {
        this.listeners.get(type)?.delete(fn);
    }

    dispatchEvent(event) {
        const evt = {
            defaultPrevented: false,
            preventDefault() { this.defaultPrevented = true; },
            stopPropagation() { this.propagationStopped = true; },
            ...event,
            target: event.target || this,
        };
        let cur = evt.target;
        while (cur) {
            for (const fn of [...(cur.listeners.get(evt.type) || [])]) {
                fn(evt);
            }
            if (evt.propagationStopped) break;
            cur = cur.parentElement;
        }
        return !evt.defaultPrevented;
    }

    matches(selector) {
        return selector.split(',').some((part) => this._matchesSingle(part.trim()));
    }

    _matchesSingle(sel) {
        if (!sel) return false;
        if (sel.includes(' ')) {
            const parts = sel.split(/\s+/);
            if (!this._matchesSingle(parts[parts.length - 1])) return false;
            let cur = this.parentElement;
            const ancestorSel = parts.slice(0, -1).join(' ');
            while (cur) {
                if (cur._matchesSingle(ancestorSel)) return true;
                cur = cur.parentElement;
            }
            return false;
        }
        const tagMatch = sel.match(/^([a-z0-9-]+)/i);
        if (tagMatch && this.tagName !== tagMatch[1].toUpperCase()) return false;
        const idMatch = sel.match(/#([a-zA-Z0-9_-]+)/);
        if (idMatch && this.id !== idMatch[1]) return false;
        const attrRe = /\[([a-z0-9-]+)(?:="([^"]*)")?\]/gi;
        let m;
        while ((m = attrRe.exec(sel)) !== null) {
            const [, attrName, expected] = m;
            if (!this.attrs.has(attrName)) return false;
            if (expected !== undefined && this.attrs.get(attrName) !== expected) return false;
        }
        return true;
    }

    closest(selector) {
        let cur = this;
        while (cur) {
            if (cur.matches(selector)) return cur;
            cur = cur.parentElement;
        }
        return null;
    }

    querySelectorAll(selector) {
        const results = [];
        const walk = (node) => {
            for (const child of node.children) {
                if (child.matches(selector)) results.push(child);
                walk(child);
            }
        };
        walk(this);
        return results;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }
}

class MiniInput extends MiniElement {
    constructor() { super('input'); }
}

function buildCalendarDom(payload, width = 1280) {
    const workspace = new MiniElement('div');
    workspace.setAttribute('data-arrival-calendar-workspace', '');
    workspace.setAttribute('data-portal', payload.portal || 'purchasing');
    workspace.setAttribute('data-month', payload.month || '2026-10');
    workspace._rect.width = width;

    const summary = new MiniElement('p');
    summary.setAttribute('data-arrival-month-summary', '');
    workspace.appendChild(summary);

    for (const kind of ['all', 'shipment', 'po']) {
        const btn = new MiniElement('button');
        btn.setAttribute('data-cal-filter', kind);
        btn.setAttribute('aria-pressed', kind === 'all' ? 'true' : 'false');
        const cnt = new MiniElement('span');
        cnt.setAttribute('data-cal-filter-count', kind);
        btn.appendChild(cnt);
        workspace.appendChild(btn);
    }

    const hideCb = new MiniInput();
    hideCb.setAttribute('data-cal-hide-superseded', '');
    workspace.appendChild(hideCb);

    const splitHost = new MiniElement('div');
    splitHost.setAttribute('data-arrival-cal-workspace', '');
    splitHost._rect.width = width;
    workspace.appendChild(splitHost);

    const table = new MiniElement('table');
    table.setAttribute('data-arrival-calendar', payload.month || '2026-10');
    const tbody = new MiniElement('tbody');
    const tr = new MiniElement('tr');
    for (const iso of Object.keys(payload.dayLabels)) {
        const td = new MiniElement('td');
        td.setAttribute('data-day', iso);
        const trigger = new MiniElement('button');
        trigger.setAttribute('data-arrival-day-trigger', iso);
        trigger.setAttribute('tabindex', iso === payload.initialSelectedDay ? '0' : '-1');
        const count = new MiniElement('span');
        count.setAttribute('data-arrival-day-count', '');
        trigger.appendChild(count);
        td.appendChild(trigger);
        const ul = new MiniElement('ul');
        ul.setAttribute('data-arrival-day-chips', '');
        td.appendChild(ul);
        tr.appendChild(td);
    }
    tbody.appendChild(tr);
    table.appendChild(tbody);
    splitHost.appendChild(table);

    const makeInspector = (isDrawer) => {
        const host = new MiniElement(isDrawer ? 'dialog' : 'aside');
        host.setAttribute(isDrawer ? 'data-arrival-inspector-drawer' : 'data-arrival-inspector', '');
        const title = new MiniElement('h3');
        title.setAttribute('data-inspector-title', '');
        host.appendChild(title);
        const todayBadge = new MiniElement('span');
        todayBadge.setAttribute('data-inspector-today-badge', '');
        host.appendChild(todayBadge);
        const insSummary = new MiniElement('p');
        insSummary.setAttribute('data-inspector-summary', '');
        host.appendChild(insSummary);
        for (const step of ['prev', 'next']) {
            const b = new MiniElement('button');
            b.setAttribute('data-inspector-step', step);
            host.appendChild(b);
        }
        const noticeWrap = new MiniElement('div');
        noticeWrap.setAttribute('data-inspector-filter-notice', '');
        const noticeText = new MiniElement('span');
        noticeText.setAttribute('data-inspector-filter-notice-text', '');
        noticeWrap.appendChild(noticeText);
        host.appendChild(noticeWrap);

        const holidays = new MiniElement('div');
        holidays.setAttribute('data-inspector-holidays', '');
        host.appendChild(holidays);

        const searchWrap = new MiniElement('div');
        searchWrap.setAttribute('data-inspector-search-wrap', '');
        const searchInput = new MiniInput();
        searchInput.setAttribute('data-inspector-search', '');
        const searchClear = new MiniElement('button');
        searchClear.setAttribute('data-inspector-search-clear', '');
        searchWrap.appendChild(searchInput);
        searchWrap.appendChild(searchClear);
        host.appendChild(searchWrap);

        const body = new MiniElement('div');
        body.setAttribute('data-inspector-body', '');
        host.appendChild(body);
        return host;
    };

    const inspector = makeInspector(false);
    splitHost.appendChild(inspector);

    const drawer = makeInspector(true);
    workspace.appendChild(drawer);

    const undatedDialog = new MiniElement('dialog');
    undatedDialog.id = 'arrivalUndatedDialog';
    const undatedSearch = new MiniInput();
    undatedSearch.setAttribute('data-undated-search', '');
    undatedDialog.appendChild(undatedSearch);
    for (const [num, sup] of [['PO/UND/01', 'Alpha Steel'], ['PO/UND/02', 'Beta Metals']]) {
        const li = new MiniElement('li');
        li.setAttribute('data-undated-item', '');
        li.setAttribute('data-undated-haystack', `${num} ${sup}`.toLowerCase());
        li.textContent = `${num} ${sup}`;
        undatedDialog.appendChild(li);
    }
    const undatedEmpty = new MiniElement('p');
    undatedEmpty.setAttribute('data-undated-empty-search', '');
    undatedEmpty.hidden = true;
    undatedDialog.appendChild(undatedEmpty);
    const undatedStatus = new MiniElement('span');
    undatedStatus.setAttribute('data-undated-status', '');
    undatedStatus.setAttribute('data-undated-total', '2');
    undatedDialog.appendChild(undatedStatus);
    workspace.appendChild(undatedDialog);

    const iconBank = new MiniElement('div');
    iconBank.setAttribute('data-arrival-icon-bank', '');
    for (const key of ['po_estimate', 'po_arrival', 'shipment_estimate', 'shipment_arrival', 'holiday', 'info', 'arrow_right']) {
        const span = new MiniElement('span');
        span.setAttribute('data-icon-key', key);
        const svg = new MiniElement('svg');
        svg.setAttribute('data-lucide', key);
        span.appendChild(svg);
        iconBank.appendChild(span);
    }
    workspace.appendChild(iconBank);

    const script = new MiniElement('script');
    script.setAttribute('type', 'application/json');
    script.setAttribute('data-arrival-calendar-data', '');
    script.textContent = JSON.stringify(payload);
    workspace.appendChild(script);

    const live = new MiniElement('div');
    live.setAttribute('data-arrival-live', '');
    workspace.appendChild(live);

    return { workspace, inspector, drawer, undatedDialog, table, hideCb };
}

function withDomEnv(fn) {
    const prev = {
        window: globalThis.window,
        document: globalThis.document,
        Element: globalThis.Element,
        HTMLInputElement: globalThis.HTMLInputElement,
        ResizeObserver: globalThis.ResizeObserver,
    };

    const storageMap = new Map();
    const observers = [];
    const disconnectedObservers = [];

    class MockResizeObserver {
        constructor(cb) { this.cb = cb; this.targets = []; observers.push(this); }
        observe(el) { this.targets.push(el); }
        disconnect() { disconnectedObservers.push(this); }
        trigger(width) { this.cb([{ contentRect: { width } }]); }
    }

    globalThis.Element = MiniElement;
    globalThis.HTMLInputElement = MiniInput;
    globalThis.ResizeObserver = MockResizeObserver;
    globalThis.document = {
        documentElement: new MiniElement('html'),
        activeElement: null,
        createElement: (tag) => (tag.toLowerCase() === 'input' ? new MiniInput() : new MiniElement(tag)),
    };
    globalThis.window = {
        innerWidth: 1280,
        location: { origin: 'https://portal.example.test' },
        sessionStorage: {
            getItem: (k) => (storageMap.has(k) ? storageMap.get(k) : null),
            setItem: (k, v) => storageMap.set(k, String(v)),
            removeItem: (k) => storageMap.delete(k),
        },
        getComputedStyle: () => ({ fontSize: '16px' }),
        setTimeout,
        clearTimeout,
        requestAnimationFrame: (cb) => cb(),
        matchMedia: () => ({ matches: true }),
        addEventListener: () => {},
        removeEventListener: () => {},
    };

    try {
        return fn({ storageMap, observers, disconnectedObservers });
    } finally {
        Object.assign(globalThis, prev);
    }
}

test('arrival-calendar DOM controller neutralizes XSS payloads, bad kinds, and cross-origin URLs', () => {
    withDomEnv(({ disconnectedObservers }) => {
        const xssSupplier = 'PT </script><img src=x onerror=alert(1)>';
        const xssNumber = 'PO/001" onclick="alert(1)';
        const payload = {
            portal: 'purchasing',
            isSupplier: false,
            month: '2026-10',
            monthName: 'October 2026',
            today: '2026-10-10',
            initialSelectedDay: '2026-10-10',
            days: {
                '2026-10-10': [
                    {
                        kind: 'po_estimate" onmouseover="alert(1)',
                        category: 'po',
                        stage: 'estimated',
                        number: xssNumber,
                        url: 'javascript:alert(1)',
                        supplier: xssSupplier,
                        superseded: false,
                    },
                    {
                        kind: 'shipment_estimate',
                        category: 'shipment',
                        stage: 'estimated',
                        number: 'SHP/EXT/01',
                        url: 'https://evil.example/steal',
                        supplier: 'Safe Co',
                        superseded: false,
                    },
                    {
                        kind: 'shipment_arrival',
                        category: 'shipment',
                        stage: 'arrived',
                        number: 'SHP/BSL/02',
                        url: '/\\evil.example/steal',
                        supplier: 'Safe Co',
                        superseded: false,
                    },
                    {
                        kind: 'po_arrival',
                        category: 'po',
                        stage: 'arrived',
                        number: 'PO/OK/03',
                        url: 'https://portal.example.test/v1/ADSI_DEV/purchasing/purchase-orders/abc',
                        supplier: 'Safe Co',
                        superseded: false,
                    },
                ],
            },
            holidays: {},
            dayLabels: {
                '2026-10-10': { long: 'Saturday, 10 October 2026', short: '10 Oct' },
                '2026-10-11': { long: 'Sunday, 11 October 2026', short: '11 Oct' },
            },
            i18n: {
                po_estimate: 'PO estimate',
                po_arrival: 'PO arrived',
                shipment_estimate: 'Shipment estimate',
                shipment_arrival: 'Shipment arrived',
                more_chip: '+:count more',
                group_arrived: 'Arrived',
                group_shipment_estimates: 'Expected shipments',
                group_po_estimates: 'Expected purchase orders',
            },
        };

        const { workspace, inspector, table } = buildCalendarDom(payload, 1280);
        bootArrivalCalendars(workspace);

        // Trigger a filter click to force full DOM rendering of both grid chips and inspector items
        const allBtn = workspace.querySelector('[data-cal-filter="all"]');
        allBtn.dispatchEvent({ type: 'click', target: allBtn });

        // Grid cell renders max 2 chips + "+2 more" button
        const cell = table.querySelector('td[data-day="2026-10-10"]');
        const chips = cell.querySelectorAll('li');
        assert.equal(chips.length, 2);
        assert.equal(cell.querySelector('[data-arrival-day-more]').textContent, '+2 more');

        // Malicious kind coerced to allowlisted po_estimate, zero script/img nodes created
        assert.equal(chips[0].dataset.entry, 'po_estimate');
        assert.equal(chips[0].className, 'ui-arrival-chip ui-arrival-chip--po_estimate');
        assert.equal(workspace.querySelectorAll('img').length, 0);

        // Dangerous URLs coerced to '#', same-origin normalized to relative path
        const inspectorLinks = inspector.querySelectorAll('a');
        const hrefByNum = new Map(inspectorLinks.map((a) => [a.textContent, a.href]));
        assert.equal(hrefByNum.get(xssNumber), '#');
        assert.equal(hrefByNum.get('SHP/EXT/01'), '#');
        assert.equal(hrefByNum.get('SHP/BSL/02'), '#');
        assert.equal(hrefByNum.get('PO/OK/03'), '/v1/ADSI_DEV/purchasing/purchase-orders/abc');

        // Supplier XSS string stored safely as textContent, never parsed as HTML
        const supplierNodes = inspector.querySelectorAll('p');
        assert.ok(supplierNodes.some((p) => p.textContent === xssSupplier));

        // Synchronous destruction via captured node array disconnects ResizeObserver cleanly
        destroyArrivalCalendars([workspace]);
        assert.equal(disconnectedObservers.length, 1);
    });
});

test('arrival-calendar DOM controller handles filtering, Escape ordering, focus handoff, arrow nav, resize, undated dialog, and full destroy', () => {
    withDomEnv(({ observers }) => {
        const entries = Array.from({ length: 6 }, (_, i) => ({
            kind: i < 3 ? 'shipment_estimate' : 'po_estimate',
            category: i < 3 ? 'shipment' : 'po',
            stage: 'estimated',
            number: i < 3 ? `SHP/00${i + 1}` : `PO/00${i + 1}`,
            url: `/v1/ADSI_DEV/purchasing/shipments/hash${i + 1}`,
            supplier: i === 0 ? 'Krakatau Steel' : 'Nippon Steel',
            superseded: i === 5,
        }));

        const payload = {
            portal: 'purchasing',
            isSupplier: false,
            month: '2026-10',
            monthName: 'October 2026',
            today: '2026-10-10',
            initialSelectedDay: '2026-10-10',
            days: { '2026-10-10': entries },
            holidays: {},
            dayLabels: {
                '2026-10-10': { long: 'Saturday, 10 October 2026', short: '10 Oct' },
                '2026-10-11': { long: 'Sunday, 11 October 2026', short: '11 Oct' },
            },
            i18n: {
                po_estimate: 'PO estimate',
                shipment_estimate: 'Shipment estimate',
                more_chip: '+:count more',
                group_shipment_estimates: 'Expected shipments',
                group_po_estimates: 'Expected purchase orders',
                without_estimate_status: 'Showing :shown of :total',
            },
        };

        // Boot at medium width (900px -> 56.25rem) so clicking a day opens the native drawer
        const { workspace, drawer, undatedDialog, table, hideCb } = buildCalendarDom(payload, 900);
        bootArrivalCalendars(workspace);

        // ArrowRight moves roving tabindex & focus from 10 Oct to 11 Oct; boundary ArrowRight does not preventDefault
        const day10Btn = table.querySelector('[data-arrival-day-trigger="2026-10-10"]');
        const day11Btn = table.querySelector('[data-arrival-day-trigger="2026-10-11"]');
        const movedRight = day10Btn.dispatchEvent({ type: 'keydown', key: 'ArrowRight', target: day10Btn });
        assert.equal(movedRight, false);
        assert.equal(globalThis.document.activeElement, day11Btn);
        assert.equal(day11Btn.getAttribute('tabindex'), '0');
        assert.equal(day10Btn.getAttribute('tabindex'), '-1');
        const boundaryRight = day11Btn.dispatchEvent({ type: 'keydown', key: 'ArrowRight', target: day11Btn });
        assert.equal(boundaryRight, true, 'boundary arrow press must let native browser scroll proceed');

        // Clicking 10 Oct opens medium drawer
        day10Btn.dispatchEvent({ type: 'click', target: day10Btn });
        assert.equal(drawer.open, true);

        // Local search input is visible for >= 5 entries and filters to matching entry
        const searchWrap = drawer.querySelector('[data-inspector-search-wrap]');
        assert.equal(searchWrap.hidden, false);
        const searchInput = drawer.querySelector('[data-inspector-search]');
        searchInput.value = 'krakatau';
        searchInput.dispatchEvent({ type: 'input', target: searchInput });
        assert.equal(drawer.querySelectorAll('a').length, 1);

        // Realistic Escape ordering inside drawer: keydown fires first (must NOT pre-clear before adasi:modal-hide)
        searchInput.focus();
        searchInput.dispatchEvent({ type: 'keydown', key: 'Escape', target: searchInput });
        assert.equal(searchInput.value, 'krakatau', 'keydown must defer drawer Escape clearing to adasi:modal-hide');

        const hideEvent = { type: 'adasi:modal-hide', target: drawer, detail: { reason: 'escape' } };
        const allowedToHide = drawer.dispatchEvent(hideEvent);
        assert.equal(allowedToHide, false);
        assert.equal(searchInput.value, '');
        assert.equal(drawer.querySelectorAll('a').length, 6);

        // Resize from medium -> wide auto-closes open drawer
        observers[0].trigger(1280);
        assert.equal(drawer.open, false);

        // Undated POs dialog search filters and resets on close
        undatedDialog.showModal();
        const undatedSearch = undatedDialog.querySelector('[data-undated-search]');
        undatedSearch.value = 'beta';
        undatedSearch.dispatchEvent({ type: 'input', target: undatedSearch });
        assert.equal(undatedDialog.querySelector('[data-undated-status]').textContent, 'Showing 1 of 2');
        undatedDialog.close();
        assert.equal(undatedSearch.value, '');
        assert.equal(undatedDialog.querySelector('[data-undated-status]').textContent, 'Showing 2 of 2');

        // Re-open undated dialog and toggle hideSuperseded (persisted to sessionStorage)
        undatedDialog.showModal();
        hideCb.checked = true;
        hideCb.dispatchEvent({ type: 'change', target: hideCb });

        // Jump from empty day 11 Oct to nearest active day 10 Oct restores focus to inspector title
        day11Btn.dispatchEvent({ type: 'click', target: day11Btn });
        const jumpBtn = workspace.querySelector('[data-arrival-jump-day]');
        assert.ok(jumpBtn);
        jumpBtn.dispatchEvent({ type: 'click', target: jumpBtn });
        assert.equal(globalThis.document.activeElement, workspace.querySelector('[data-arrival-inspector] [data-inspector-title]'));

        // Destroying workspace closes open undated dialog cleanly
        destroyArrivalCalendars([workspace]);
        assert.equal(undatedDialog.open, false);

        // Remounting preserves hideSuperseded filter from sessionStorage
        const second = buildCalendarDom(payload, 1280);
        bootArrivalCalendars(second.workspace);
        assert.equal(second.hideCb.checked, true);
        destroyArrivalCalendars([second.workspace]);
    });
});
