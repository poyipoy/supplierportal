import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    extractDistinctZoomItems,
    filterAndSortZoomRows,
    filterZoomItems,
    formatZoomTitle,
    normalizeZoomCellText,
    normalizeZoomPayload,
    openSearchZoomModal,
} from '../../resources/js/infor-search-zoom.js';
import { buildAgGridZoomItemsFetcher } from '../../resources/js/grid/adasi-ag-search-dialog.js';

function createZoomLookupFixture({ appendBeforeSibling = false } = {}) {
    class MockEl {
        constructor(doc, tag, attrs = {}) {
            this.ownerDocument = doc;
            this.tagName = String(tag).toUpperCase();
            this.attrs = new Map();
            this.dataset = {};
            this.children = [];
            this.parentNode = null;
            this.listeners = new Map();
            this.className = '';
            this.textContent = '';
            this.value = '';
            this.checked = false;
            this.disabled = false;
            this.hidden = false;
            this.open = false;
            this.returnValue = '';
            this.tabIndex = -1;
            this.clientWidth = 900;
            this.clientHeight = 420;
            this.offsetHeight = 420;
            this.scrollWidth = 100;
            this.scrollTop = 0;
            this.style = { setProperty: () => {}, removeProperty: () => {} };
            this.classList = {
                add: (...names) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    names.forEach((n) => set.add(n));
                    this.className = [...set].join(' ');
                },
                remove: (...names) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    names.forEach((n) => set.delete(n));
                    this.className = [...set].join(' ');
                },
                toggle: (name, force) => {
                    const has = this.classList.contains(name);
                    const next = force === undefined ? !has : Boolean(force);
                    if (next) this.classList.add(name);
                    else this.classList.remove(name);
                    return next;
                },
                contains: (n) => this.className.split(/\s+/).includes(n),
            };
            for (const [k, v] of Object.entries(attrs)) {
                if (k === 'value') this.value = String(v);
                else if (k === 'class') this.className = String(v);
                else if (k === 'hidden') this.hidden = true;
                else if (k === 'disabled') this.disabled = true;
                else if (k === 'type') this.type = String(v);
                this.setAttribute(k, v);
            }
        }
        get isConnected() { return true; }
        get parentElement() { return this.parentNode; }
        get firstElementChild() { return this.children[0] || null; }
        get lastElementChild() { return this.children[this.children.length - 1] || null; }
        get nextElementSibling() {
            if (!this.parentNode) return null;
            const i = this.parentNode.children.indexOf(this);
            return i >= 0 ? (this.parentNode.children[i + 1] || null) : null;
        }
        get previousElementSibling() {
            if (!this.parentNode) return null;
            const i = this.parentNode.children.indexOf(this);
            return i > 0 ? this.parentNode.children[i - 1] : null;
        }
        get childElementCount() { return this.children.length; }
        setAttribute(k, v) {
            this.attrs.set(String(k), String(v));
            if (k === 'id') this.id = String(v);
            if (k === 'type') this.type = String(v);
            if (k === 'hidden') this.hidden = true;
            if (k === 'disabled') this.disabled = true;
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                this.dataset[camel] = String(v);
            }
        }
        getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
        hasAttribute(k) { return k === 'hidden' ? this.hidden : this.attrs.has(k); }
        removeAttribute(k) {
            this.attrs.delete(k);
            if (k === 'hidden') this.hidden = false;
            if (k === 'disabled') this.disabled = false;
        }
        append(...nodes) {
            for (const n of nodes) {
                if (typeof n === 'string') continue;
                if (n.parentNode) {
                    n.parentNode.children = n.parentNode.children.filter((c) => c !== n);
                }
                n.parentNode = this;
                this.children.push(n);
            }
            return this;
        }
        appendChild(node) {
            this.append(node);
            return node;
        }
        replaceChildren(...nodes) {
            this.children.forEach((c) => { c.parentNode = null; });
            this.children = [];
            this.append(...nodes);
        }
        cloneNode() {
            return new MockEl(this.ownerDocument, this.tagName, { class: this.className });
        }
        contains(target) {
            if (target === this) return true;
            for (const c of this.walk()) {
                if (c === target) return true;
            }
            return false;
        }
        *walk() {
            for (const c of this.children) {
                yield c;
                yield* c.walk();
            }
        }
        matches(selector) {
            return String(selector).split(',').map((s) => s.trim()).some((part) => {
                if (!part || part.includes(':popover-open')) return false;
                const chain = part.split(/\s+/).filter(Boolean);
                if (chain.length > 1) {
                    if (!this.matches(chain[chain.length - 1])) return false;
                    let ancestor = this.parentNode;
                    for (let i = chain.length - 2; i >= 0; i -= 1) {
                        while (ancestor && !ancestor.matches(chain[i])) ancestor = ancestor.parentNode;
                        if (!ancestor) return false;
                        ancestor = ancestor.parentNode;
                    }
                    return true;
                }
                if (part === 'dialog[open]') return this.tagName === 'DIALOG' && Boolean(this.open);
                const attrEq = part.match(/^\[([^=\]]+)="([^"]*)"\]$/);
                if (attrEq) return this.getAttribute(attrEq[1]) === attrEq[2];
                const doubleAttr = part.match(/^\[([^\]]+)\]\[([^\]]+)\]$/);
                if (doubleAttr) return this.hasAttribute(doubleAttr[1]) && this.hasAttribute(doubleAttr[2]);
                const attrMatch = part.match(/^\[([^\]]+)\]$/);
                if (attrMatch) return this.hasAttribute(attrMatch[1]);
                const classes = [...part.matchAll(/\.([\w-]+)/g)].map((m) => m[1]);
                const tagHead = part.replace(/[.#\[].*$/, '').trim();
                const idMatch = part.match(/#([\w-]+)/);
                if (tagHead && this.tagName !== tagHead.toUpperCase()) return false;
                if (idMatch && this.id !== idMatch[1]) return false;
                if (classes.length > 0 && !classes.every((c) => this.classList.contains(c))) return false;
                return Boolean(tagHead || idMatch || classes.length > 0);
            });
        }
        getBoundingClientRect() {
            return { left: 120, right: 280, top: 80, bottom: 106, width: 160, height: 26 };
        }
        showPopover() {}
        hidePopover() {}
        remove() {
            if (!this.parentNode) return;
            this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
            this.parentNode = null;
        }
        querySelectorAll(selector) { return [...this.walk()].filter((el) => el.matches(selector)); }
        querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
        closest(selector) {
            let cur = this;
            while (cur) {
                if (cur.matches(selector)) return cur;
                cur = cur.parentNode;
            }
            return null;
        }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(fn);
        }
        removeEventListener(type, fn) {
            const list = this.listeners.get(type);
            if (!list) return;
            this.listeners.set(type, list.filter((f) => f !== fn));
        }
        dispatchEvent(event) {
            if (!event.target) Object.defineProperty(event, 'target', { value: this, configurable: true });
            event.preventDefault = event.preventDefault || (() => { event.defaultPrevented = true; });
            event.stopPropagation = event.stopPropagation || (() => { event.propagationStopped = true; });
            let cur = this;
            while (cur) {
                for (const fn of cur.listeners.get(event.type) || []) fn(event);
                if (event.propagationStopped || !event.bubbles) break;
                cur = cur.parentNode;
            }
        }
        focus() { this.ownerDocument.activeElement = this; }
        showModal() { this.open = true; this.setAttribute('open', ''); }
        close(reason = '') {
            this.returnValue = reason;
            this.open = false;
            this.removeAttribute('open');
            this.dispatchEvent({ type: 'close', bubbles: false });
        }
    }

    const docListeners = new Map();
    const doc = {
        activeElement: null,
        body: null,
        documentElement: { lang: 'en', clientWidth: 1280, clientHeight: 800 },
        createElement: (tag) => new MockEl(doc, tag),
        createElementNS: (_ns, tag) => new MockEl(doc, tag),
        createDocumentFragment: () => ({
            children: [],
            appendChild(n) { this.children.push(n); return n; },
            append(...nodes) { this.children.push(...nodes); },
        }),
        querySelector: (sel) => doc.body.querySelector(sel),
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            if (!docListeners.has(type)) return;
            docListeners.set(type, docListeners.get(type).filter((f) => f !== fn));
        },
    };
    doc.body = new MockEl(doc, 'body');
    const origReplace = MockEl.prototype.replaceChildren;
    MockEl.prototype.replaceChildren = function (...nodes) {
        const flat = [];
        for (const n of nodes) {
            if (n && !n.tagName && Array.isArray(n.children)) flat.push(...n.children);
            else flat.push(n);
        }
        return origReplace.call(this, ...flat);
    };

    const zoomDialogEl = new MockEl(doc, 'dialog', {
        id: 'adasiSearchZoomDialog',
        class: 'ui-native-dialog ui-lookup-modal ui-search-zoom-dialog',
        'data-adasi-search-zoom-dialog': '',
    });
    const titleEl = new MockEl(doc, 'h2', { class: 'ui-lookup-modal__title', 'data-zoom-title': '' });
    const okBtn = new MockEl(doc, 'button', { 'data-zoom-ok': '', 'aria-disabled': 'true' });
    const cancelBtn = new MockEl(doc, 'button', { 'data-zoom-cancel': '' });
    const closeBtn = new MockEl(doc, 'button', { 'data-zoom-close': '' });
    const sortTrigger = new MockEl(doc, 'button', { 'data-zoom-sort-trigger': '' });
    const sortMenu = new MockEl(doc, 'ul', { popover: 'auto', 'data-zoom-sort-menu': '' });
    const refreshBtn = new MockEl(doc, 'button', { 'data-zoom-refresh': '' });
    const helpBtn = new MockEl(doc, 'button', { 'data-zoom-help': '' });
    const toggleFilterBtn = new MockEl(doc, 'button', { 'data-zoom-toggle-filter': '' });
    const clearFiltersBtn = new MockEl(doc, 'button', { 'data-zoom-clear-filters': '', 'aria-disabled': 'true' });
    const resetSortBtn = new MockEl(doc, 'button', { 'data-zoom-reset-sort': '' });
    const chipsEl = new MockEl(doc, 'div', { 'data-zoom-search-chips': '', hidden: '' });

    const gridWrap = new MockEl(doc, 'div', { 'data-zoom-grid-wrap': '' });
    const cornerFilterBtn = new MockEl(doc, 'button', { 'data-zoom-corner-filter': '', 'aria-pressed': 'true' });
    const cornerDot = new MockEl(doc, 'span', { 'data-zoom-corner-dot': '', hidden: '' });
    cornerFilterBtn.append(cornerDot);
    const tableScroll = new MockEl(doc, 'div', { 'data-zoom-scroll': '' });
    const tableEl = new MockEl(doc, 'table', { class: 'ui-lookup-modal__table', 'data-zoom-table': '' });
    const colgroupEl = new MockEl(doc, 'colgroup', { 'data-zoom-colgroup': '' });
    const theadEl = new MockEl(doc, 'thead', { 'data-zoom-thead': '' });
    const tbodyEl = new MockEl(doc, 'tbody', { 'data-zoom-tbody': '' });
    tableEl.append(colgroupEl, theadEl, tbodyEl);
    tableScroll.append(tableEl);

    const railEl = new MockEl(doc, 'div', { 'data-zoom-rail': '' });
    const railTrack = new MockEl(doc, 'div', { 'data-zoom-rail-track': '' });
    const railThumb = new MockEl(doc, 'div', { 'data-zoom-rail-thumb': '' });
    railTrack.append(railThumb);
    const railButtons = ['first', 'prev-page', 'up', 'down', 'next-page', 'last'].map((dir) => (
        new MockEl(doc, 'button', { 'data-lookup-rail-nav': dir, 'aria-disabled': 'true' })
    ));
    railEl.append(...railButtons, railTrack);
    gridWrap.append(cornerFilterBtn, tableScroll, railEl);

    const filterStatusEl = new MockEl(doc, 'span', { 'data-zoom-filter-status': '', hidden: '' });
    const summaryEl = new MockEl(doc, 'span', { 'data-zoom-summary': '' });
    const fieldTagEl = new MockEl(doc, 'span', { 'data-zoom-field-tag': '' });
    const liveEl = new MockEl(doc, 'span', { 'data-zoom-live': '' });

    const pickTpl = new MockEl(doc, 'template', { 'data-search-zoom-pick-icon': '' });
    pickTpl.append(new MockEl(doc, 'svg', { viewBox: '0 0 12 12' }));
    const checkTpl = new MockEl(doc, 'template', { 'data-search-zoom-check-icon': '' });
    checkTpl.append(new MockEl(doc, 'svg', {}));

    const i18nEl = new MockEl(doc, 'script', { 'data-search-zoom-i18n': '' });
    i18nEl.textContent = JSON.stringify({
        title: ':field - Zoom',
        title_generic: 'Zoom',
        sort_asc: ':column (A-Z)',
        sort_desc: ':column (Z-A)',
        records_summary: 'Records :from-:to of :total',
        pick_column: 'Quick Pick',
        pick_record: 'Select :label',
        select_row: 'Select',
        loading: 'Loading records...',
        empty: 'No matching records found.',
        error: 'Could not load values right now.',
        retry: 'Retry',
        clear_filters: 'Clear Filters',
        all_fields: 'All Fields (Keyword)',
        qbe: {
            all_option: 'All',
            clear_filter_menu: 'Clear Filter',
            select_all: 'Select All',
            date_placeholder: 'Select date',
            clear_date: 'Clear date',
            text_placeholder: 'Filter...',
        },
        calendar: {
            choose_date: 'Choose date',
            today: 'Today',
            clear: 'Clear',
        },
    });

    const gridIconTpls = ['chevron-down', 'calendar-days', 'ban', 'search', 'check', 'minus', 'x', 'circle', 'info', 'circle-check', 'triangle-alert', 'circle-x', 'list-filter'].map((name) => {
        const t = new MockEl(doc, 'template', { 'data-adasi-grid-icon': name });
        const svg = new MockEl(doc, 'svg', { class: `ui-icon ui-icon--xs` });
        t.content = {
            firstElementChild: svg,
            querySelector: (s) => (svg.matches(s) ? svg : null),
        };
        t.append(svg);
        return t;
    });

    zoomDialogEl.append(
        titleEl, okBtn, cancelBtn, closeBtn, sortTrigger, sortMenu, refreshBtn, helpBtn,
        toggleFilterBtn, clearFiltersBtn, resetSortBtn, chipsEl, gridWrap,
        filterStatusEl, summaryEl, fieldTagEl, liveEl, pickTpl, checkTpl, ...gridIconTpls, i18nEl,
    );

    const siblingDialog = new MockEl(doc, 'dialog', { id: 'adasiLookupModal' });
    doc.body.append(zoomDialogEl);
    if (appendBeforeSibling) {
        doc.body.append(siblingDialog);
    }

    const triggerEl = new MockEl(doc, 'input', { 'data-search-text-input': '' });
    doc.body.append(triggerEl);

    return {
        doc,
        zoomDialogEl,
        siblingDialog,
        titleEl,
        okBtn,
        cancelBtn,
        sortTrigger,
        sortMenu,
        clearFiltersBtn,
        cornerFilterBtn,
        cornerDot,
        chipsEl,
        colgroupEl,
        theadEl,
        tbodyEl,
        filterStatusEl,
        summaryEl,
        fieldTagEl,
        triggerEl,
    };
}

test('filterAndSortZoomRows filters across QBE columns + rawCells, sorts, and deduplicates specific column vs keeps all rows on __all__', () => {
    assert.equal(normalizeZoomCellText('—'), '');
    assert.equal(normalizeZoomCellText('  PR   001 '), 'PR 001');
    assert.equal(formatZoomTitle('Supplier'), 'Supplier - Zoom');

    const { columns, rows } = normalizeZoomPayload({
        columns: [
            { key: 'po_number', label: 'PO Number' },
            { key: 'supplier', label: 'Supplier' },
            { key: 'total', label: 'Total', align: 'right' },
        ],
        rows: [
            { value: 'PT Adasi Steel', cells: { po_number: 'PO/01', supplier: 'PT Adasi Steel', total: 'Rp 250.000' }, rawCells: { total: '250000' } },
            { value: 'PT Adasi Steel', cells: { po_number: 'PO/02', supplier: 'PT Adasi Steel', total: 'Rp 500.000' }, rawCells: { total: '500000' } },
            { value: 'PT Karya', cells: { po_number: 'PO/03', supplier: 'PT Karya', total: 'Rp 100.000' }, rawCells: { total: '100000' } },
        ],
    }, { fieldKey: 'supplier' });

    const dedupedSupplier = filterAndSortZoomRows(rows, { columns, fieldKey: 'supplier', sortCol: 'po_number', sortDir: 'asc' });
    assert.deepEqual(dedupedSupplier.map((r) => [r.value, r.cells.po_number]), [
        ['PT Adasi Steel', 'PO/01'],
        ['PT Karya', 'PO/03'],
    ]);

    const allRows = filterAndSortZoomRows(rows, { columns, fieldKey: '__all__', filters: { total: '500000' } });
    assert.deepEqual(allRows.map((r) => r.cells.po_number), ['PO/02']);

    const items = extractDistinctZoomItems([{ code: 'A1', name: 'Plate' }, { code: 'a1', name: '' }], {
        fieldKey: 'code',
        resolveFieldValue: (r) => r.code,
        resolveContext: (r) => r.name,
    });
    assert.equal(items.length, 1);
    assert.equal(filterZoomItems(items, 'plate').length, 1);
});

test('openSearchZoomModal matches LookupModal Chrome (QBE [A] header, Corner Filter, Sort by, Pick ◁, 3-deep DOM stacking)', async () => {
    const f = createZoomLookupFixture({ appendBeforeSibling: true });
    const picked = [];

    const session = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Supplier',
        valueColumnLabel: 'Supplier',
        fieldKey: 'supplier',
        initialFilter: 'Adasi',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: {},
        fetchItems: async () => ({
            columns: [
                { key: 'po_number', label: 'PO Number' },
                { key: 'supplier', label: 'Supplier' },
                { key: 'city', label: 'City' },
            ],
            rows: [
                { value: 'PT Adasi Steel', cells: { po_number: 'PO/01', supplier: 'PT Adasi Steel', city: 'Bekasi' } },
                { value: 'PT Adasi Steel', cells: { po_number: 'PO/02', supplier: 'PT Adasi Steel', city: 'Bekasi' } },
                { value: 'PT Adasi Pipe', cells: { po_number: 'PO/03', supplier: 'PT Adasi Pipe', city: 'Jakarta' } },
                { value: 'PT Lain', cells: { po_number: 'PO/04', supplier: 'PT Lain', city: 'Bandung' } },
            ],
        }),
        onPick: (v) => picked.push(v),
    });

    // 3-deep stack: moved to body end above adasiLookupModal.
    assert.equal(f.doc.body.lastElementChild, f.zoomDialogEl);
    assert.equal(f.zoomDialogEl.open, true);
    assert.equal(f.titleEl.textContent, 'Supplier - Zoom');

    await Promise.resolve();
    await Promise.resolve();

    // Header has 2 rows (column headings + [A] QBE filters), pre-filled on target column.
    assert.equal(f.theadEl.children.length, 2);
    const qbeSupplier = f.theadEl.querySelector('[data-zoom-qbe-col="supplier"]');
    assert.ok(qbeSupplier);
    assert.equal(qbeSupplier.value, 'Adasi');

    // Deduplicated to 2 matching unique suppliers + status bar active filter cue.
    // Lookup Modal parity: no row is auto-checked on load and OK stays disabled until selected.
    assert.equal(f.tbodyEl.children.length, 2);
    assert.equal(f.filterStatusEl.hidden, false);
    assert.equal(f.cornerDot.hidden, false);
    assert.equal(f.summaryEl.textContent, 'Records 1-2 of 2');
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(
        f.tbodyEl.querySelectorAll('input[type="checkbox"]').every((cb) => cb.checked === false),
        true,
        'No checkbox should be auto-checked on initial load',
    );
    f.okBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(picked.length, 0, 'Clicking disabled OK before selection must not pick');
    assert.equal(f.zoomDialogEl.open, true);

    // Corner Filter hides QBE filter row cleanly.
    f.cornerFilterBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.theadEl.children.length, 1);
    assert.equal(f.cornerFilterBtn.getAttribute('aria-pressed'), 'false');

    // Sort menu populated with columns.
    assert.equal(f.sortMenu.children.length, 6);

    // IME composing Enter ignored; real Enter on second row picks 'PT Adasi Pipe'.
    const secondRow = f.tbodyEl.children[1];
    secondRow.dispatchEvent({ type: 'keydown', key: 'Enter', isComposing: true, bubbles: true });
    assert.equal(picked.length, 0);
    secondRow.dispatchEvent({ type: 'keydown', key: 'Enter', isComposing: false, bubbles: true });

    assert.deepEqual(picked, ['PT Adasi Pipe']);
    assert.equal(f.zoomDialogEl.open, false);
    assert.equal(f.doc.activeElement, f.triggerEl);
    session.close();
});

test('openSearchZoomModal handles Retry error recovery, Clear Filters empty recovery, and All Fields search chip', async () => {
    const f = createZoomLookupFixture();
    let fail = true;

    openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Purchase Orders',
        fieldKey: '__all__',
        initialFilter: 'MISSING',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: {},
        fetchItems: async () => {
            if (fail) throw new Error('boom');
            return {
                columns: [{ key: 'po_number', label: 'PO Number' }, { key: 'supplier', label: 'Supplier' }],
                rows: [{ value: 'PO/10', cells: { po_number: 'PO/10', supplier: 'PT Adasi' } }],
            };
        },
        onPick: () => {},
    });

    await Promise.resolve();
    await Promise.resolve();

    const retryBtn = f.tbodyEl.querySelector('[data-zoom-state-action="retry"]');
    assert.ok(retryBtn);
    assert.equal(retryBtn.classList.contains('ui-btn'), false, 'Retry button must not use undefined .ui-btn class');
    assert.equal(retryBtn.classList.contains('ui-button'), true);
    assert.equal(retryBtn.classList.contains('tw:border-outline-strong'), true);

    fail = false;
    retryBtn.dispatchEvent({ type: 'click', bubbles: true });
    await Promise.resolve();
    await Promise.resolve();

    // Unmatched carried All Fields chip produces empty row with Clear Filters action.
    assert.equal(f.chipsEl.hidden, false);
    const clearStateBtn = f.tbodyEl.querySelector('[data-zoom-state-action="clear"]');
    assert.ok(clearStateBtn);
    assert.equal(clearStateBtn.classList.contains('ui-btn'), false, 'Clear button must not use undefined .ui-btn class');
    assert.equal(clearStateBtn.classList.contains('ui-button'), true);

    clearStateBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.chipsEl.hidden, true);
    assert.equal(f.tbodyEl.children.length, 1);
    assert.equal(f.summaryEl.textContent, 'Records 1-1 of 1');
});

test('buildAgGridZoomItemsFetcher returns multi-column { columns, rows } with rawCells and formatted cells', async () => {
    const requestedUrls = [];
    const serverFetcher = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: '/purchasing/po/grid?tab=open',
                state: { sort: [{ col: 'po_number', dir: 'desc' }], extraParams: { supplier: '42' } },
                columns: [
                    { field: 'po_number', headerName: 'PO Number', type: 'link' },
                    { field: 'supplier_name', headerName: 'Supplier', type: 'text' },
                    { field: 'total_idr', headerName: 'Total', type: 'money' },
                    { field: 'actions', headerName: 'Actions', type: 'actions' },
                ],
                columnMetaMap: {
                    po_number: { field: 'po_number', type: 'link', filter: 'text' },
                    supplier_name: { field: 'supplier_name', type: 'text', filter: 'text' },
                    total_idr: { field: 'total_idr', type: 'money', filter: 'number' },
                },
                fetchFn: async (url) => {
                    requestedUrls.push(url);
                    return {
                        ok: true,
                        status: 200,
                        json: async () => ({
                            data: [
                                { cells: { po_number: { raw: 'PO/01', formatted: 'PO/01' }, supplier_name: { raw: 'PT Baja', formatted: 'PT Baja' }, total_idr: { raw: 250000, formatted: 'Rp 250.000' } } },
                            ],
                        }),
                    };
                },
            }),
        },
        isLocalFind: false,
    });

    const res = await serverFetcher({ field: 'total_idr', filters: { total_idr: '250000' } });
    assert.equal(requestedUrls.length, 1);
    assert.match(requestedUrls[0], /tab=open/);
    assert.match(requestedUrls[0], /supplier=42/);
    assert.match(requestedUrls[0], /filters%5Btotal_idr%5D%5Bop%5D=eq/);
    assert.deepEqual(res.columns.map((c) => c.key), ['po_number', 'supplier_name', 'total_idr']);
    assert.equal(res.rows[0].value, '250000');
    assert.equal(res.rows[0].cells.total_idr, 'Rp 250.000');
    assert.equal(res.rows[0].rawCells.total_idr, '250000');

    const localFetcher = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                columns: [{ field: 'material', headerName: 'Material', type: 'text' }],
                columnMetaMap: {},
            }),
            api: {
                forEachNode: (cb) => {
                    cb({ rowPinned: true, data: { material: 'TOTAL' } });
                    cb({ rowPinned: false, data: { material: 'Round Bar' } });
                },
            },
        },
        isLocalFind: true,
    });
    const localRes = await localFetcher({ field: '__all__' });
    assert.equal(localRes.rows.length, 1);
    assert.equal(localRes.rows[0].value, 'Round Bar');
});

test('filterAndSortZoomRows supports multi-select status arrays and ISO / formatted date filtering', () => {
    const columns = [
        { key: 'remark', label: 'Remark', type: 'text', filter_type: 'text' },
        {
            key: 'status',
            label: 'Status',
            type: 'status',
            filter_type: 'status',
            filter_options: [
                { value: 'draft', label: 'Draft' },
                { value: 'submitted', label: 'Submitted' },
                { value: 'completed', label: 'Completed' },
            ],
        },
        { key: 'created_at', label: 'Date Created', type: 'datetime', filter_type: 'date' },
    ];
    const rows = [
        {
            value: 'Note A',
            cells: { remark: 'Note A', status: 'Draft', created_at: '17 Nov 2026, 08:34 WIB' },
            rawCells: { remark: 'Note A', status: 'draft', created_at: '2026-11-17T08:34:00Z' },
        },
        {
            value: 'Note B',
            cells: { remark: 'Note B', status: 'Submitted', created_at: '18 Nov 2026, 09:49 WIB' },
            rawCells: { remark: 'Note B', status: 'submitted', created_at: '2026-11-18T09:49:00Z' },
        },
        {
            value: 'Note C',
            cells: { remark: 'Note C', status: 'Completed', created_at: '18 Nov 2026, 15:16 WIB' },
            rawCells: { remark: 'Note C', status: 'completed', created_at: '2026-11-18T15:16:00Z' },
        },
    ];

    const byStatusArray = filterAndSortZoomRows(rows, {
        columns,
        fieldKey: '__all__',
        filters: { status: ['submitted', 'completed'] },
    });
    assert.deepEqual(byStatusArray.map((r) => r.value), ['Note B', 'Note C']);

    const byIsoDate = filterAndSortZoomRows(rows, {
        columns,
        fieldKey: '__all__',
        filters: { created_at: '2026-11-18' },
    });
    assert.deepEqual(byIsoDate.map((r) => r.value), ['Note B', 'Note C']);

    const byFormattedOnly = filterAndSortZoomRows(
        rows.map((r) => ({ value: r.value, cells: r.cells, rawCells: {} })),
        {
            columns,
            fieldKey: '__all__',
            filters: { created_at: '2026-11-18' },
        },
    );
    assert.deepEqual(byFormattedOnly.map((r) => r.value), ['Note B', 'Note C']);
});

test('openSearchZoomModal renders AG Grid parity headers, StatusMultiFilter, DateInput, and .ui-status-chip cells', async () => {
    const f = createZoomLookupFixture();
    const ctrl = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Remark',
        fieldKey: 'remark',
        fetchItems: async () => ({
            columns: [
                { key: 'remark', label: 'Remark', type: 'text', filter_type: 'text', width: 220 },
                {
                    key: 'status',
                    label: 'Status',
                    type: 'status',
                    filter_type: 'status',
                    filter_options: [
                        { value: 'draft', label: 'Draft' },
                        { value: 'submitted', label: 'Submitted' },
                        { value: 'completed', label: 'Completed' },
                    ],
                    width: 140,
                },
                { key: 'created_at', label: 'Date Created', type: 'datetime', filter_type: 'date', width: 180 },
            ],
            rows: [
                {
                    value: 'Alpha remark',
                    cells: { remark: 'Alpha remark', status: 'Completed', created_at: '18 Nov 2026, 09:49 WIB' },
                    rawCells: { remark: 'Alpha remark', status: 'completed', created_at: '2026-11-18T09:49:00Z' },
                    cellMeta: { status: { type: 'status', tone: 'success', icon: 'circle-check', label: 'Completed' } },
                },
                {
                    value: 'Beta remark',
                    cells: { remark: 'Beta remark', status: 'Submitted', created_at: '17 Nov 2026, 08:34 WIB' },
                    rawCells: { remark: 'Beta remark', status: 'submitted', created_at: '2026-11-17T08:34:00Z' },
                    cellMeta: { status: { type: 'status', tone: 'info', icon: 'info', label: 'Submitted' } },
                },
            ],
        }),
        doc: f.doc,
        win: { innerWidth: 1280, innerHeight: 800 },
    });

    await Promise.resolve();
    await Promise.resolve();

    const headerLabels = f.theadEl.querySelectorAll('.ui-search-zoom__th-label');
    assert.deepEqual(headerLabels.map((el) => el.textContent), ['Remark', 'Status', 'Date Created']);

    const filterThs = f.theadEl.querySelectorAll('.ui-search-zoom__filter-th');
    assert.equal(filterThs.length, 3);
    // Text col has [A] pill + text input
    assert.equal(filterThs[0].querySelector('.ui-search-zoom__op-pill')?.textContent, '[A]');
    // Status col uses AdasiStatusMultiFilter without `=` operator pill beside it
    assert.equal(filterThs[1].querySelector('.ui-search-zoom__op-pill'), null);
    const statusTrigger = filterThs[1].querySelector('.ui-ag-status-filter__trigger');
    assert.ok(statusTrigger, 'Status QBE uses AdasiStatusMultiFilter trigger');
    // Date col uses `=` pill + AdasiAgDateInput trigger
    assert.equal(filterThs[2].querySelector('.ui-search-zoom__op-pill')?.textContent, '=');
    const dateTrigger = filterThs[2].querySelector('.ui-ag-date-input__trigger');
    assert.ok(dateTrigger, 'Date QBE uses AdasiAgDateInput trigger');
    assert.equal(dateTrigger.querySelector('.ui-ag-date-input__value')?.textContent, 'Select date');

    // Body renders colored .ui-status-chip badges inside status cells
    const statusChips = f.tbodyEl.querySelectorAll('.ui-status-chip');
    assert.equal(statusChips.length, 2);
    assert.equal(statusChips[0].classList.contains('ui-status-chip--success'), true);
    assert.equal(statusChips[1].classList.contains('ui-status-chip--info'), true);

    // Open multi-select Status popover, check Clear Filter + Select All + colored .ui-status-chip option pills, toggle Draft (no matching rows -> 0) then Submitted -> filters cleanly
    statusTrigger.dispatchEvent({ type: 'click', bubbles: true });
    const statusPopover = f.zoomDialogEl.querySelector('.ui-ag-status-filter__popover');
    assert.ok(statusPopover, 'Status multi-select popover mounts inside zoom dialog');
    assert.ok(statusPopover.querySelector('.ui-ag-status-filter__clear'));
    assert.ok(statusPopover.querySelector('.ui-ag-status-filter__select-all'));
    const statusOptChips = statusPopover.querySelectorAll('.ui-ag-status-filter__option')
        .filter((btn) => Boolean(btn.querySelector('.ui-status-chip')));
    assert.equal(statusOptChips.length, 3);

    const submittedOpt = statusPopover.querySelectorAll('.ui-ag-status-filter__option')
        .find((btn) => btn.getAttribute('data-value') === 'submitted');
    submittedOpt.dispatchEvent({ type: 'click', bubbles: true });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(f.tbodyEl.children.length, 1);
    assert.ok(f.tbodyEl.querySelector('.ui-status-chip--info'));

    // Reset filter via Clear button in status popover, then verify DateInput opens calendar panel and filters by picked day
    statusPopover.querySelector('.ui-ag-status-filter__clear').dispatchEvent({ type: 'click', bubbles: true });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(f.tbodyEl.children.length, 2);

    dateTrigger.dispatchEvent({ type: 'click', bubbles: true });
    const calPanel = f.zoomDialogEl.querySelector('.ui-ag-calendar-panel');
    assert.ok(calPanel, 'DateInput calendar popup mounts inside open Zoom dialog');
    assert.equal(calPanel.hidden, false);

    ctrl.close();
    assert.equal(f.zoomDialogEl.querySelector('.ui-ag-status-filter__popover'), null, 'Closing Zoom cleans up QBE popovers');
    assert.equal(f.zoomDialogEl.querySelector('.ui-ag-calendar-panel'), null, 'Closing Zoom cleans up calendar panels');
});

test('buildAgGridZoomItemsFetcher serializes status multi-select arrays, dates, and row cellMeta', async () => {
    const requestedUrls = [];
    const fetcher = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: '/supplier/grid/data',
                columns: [
                    { field: 'remark', headerName: 'Remark', type: 'text', filter: 'text' },
                    {
                        field: 'status',
                        headerName: 'Status',
                        type: 'status',
                        filter: 'select',
                        filterOptions: [
                            { value: 'draft', label: 'Draft' },
                            { value: 'completed', label: 'Completed' },
                        ],
                    },
                    { field: 'created_at', headerName: 'Date Created', type: 'datetime', filter: 'date' },
                ],
                columnMetaMap: {
                    remark: { field: 'remark', type: 'text', filter: 'text' },
                    status: {
                        field: 'status',
                        type: 'status',
                        filter: 'select',
                        filterOptions: [
                            { value: 'draft', label: 'Draft' },
                            { value: 'completed', label: 'Completed' },
                        ],
                    },
                    created_at: { field: 'created_at', type: 'datetime', filter: 'date' },
                },
                fetchFn: async (url) => {
                    requestedUrls.push(url);
                    return {
                        ok: true,
                        status: 200,
                        json: async () => ({
                            data: [
                                {
                                    cells: {
                                        remark: { raw: 'Done note', formatted: 'Done note' },
                                        status: { type: 'status', raw: 'completed', label: 'Completed', tone: 'success', icon: 'circle-check' },
                                        created_at: { type: 'datetime', raw: '2026-11-18T09:49:00Z', formatted: '18 Nov 2026, 09:49 WIB' },
                                    },
                                },
                            ],
                        }),
                    };
                },
            }),
        },
        isLocalFind: false,
    });

    const payload = await fetcher({
        field: '__all__',
        filters: {
            status: ['draft', 'completed'],
            created_at: '2026-11-18',
        },
    });

    assert.equal(requestedUrls.length, 1);
    assert.match(requestedUrls[0], /filters%5Bstatus%5D%5Bop%5D=in/);
    assert.match(requestedUrls[0], /filters%5Bcreated_at%5D%5Bop%5D=eq/);
    assert.match(requestedUrls[0], /filters%5Bcreated_at%5D%5Bval%5D=2026-11-18/);
    assert.equal(payload.columns[1].filter_type, 'status');
    assert.equal(payload.columns[2].filter_type, 'date');
    assert.equal(payload.rows[0].cellMeta.status.tone, 'success');
    assert.equal(payload.rows[0].cellMeta.status.icon, 'circle-check');
    assert.equal(payload.rows[0].rawCells.created_at, '2026-11-18T09:49:00Z');
});

test('BusinessTime midnight-offset datetime rows survive date filtering under dmy/iso prefs and derived status headers upgrade on populate', async () => {
    const columns = [
        { key: 'remark', label: 'Remark', type: 'text', filter_type: 'text' },
        { key: 'created_at', label: 'Date Created', type: 'datetime', filter_type: 'date' },
    ];
    const rows = [
        {
            value: 'Early morning WIB',
            cells: { remark: 'Early morning WIB', created_at: '18 Nov 2026 03:00 WIB' },
            rawCells: { remark: 'Early morning WIB', created_at: '2026-11-17T20:00:00Z' },
        },
        {
            value: 'Previous day WIB',
            cells: { remark: 'Previous day WIB', created_at: '17 Nov 2026 22:00 WIB' },
            rawCells: { remark: 'Previous day WIB', created_at: '2026-11-17T15:00:00Z' },
        },
    ];
    const dmyWin = {
        AdasiPreferences: {
            regional: { timezone: 'Asia/Jakarta', date_format: 'dmy' },
            displayDate: (iso) => `${iso.slice(8, 10)}/${iso.slice(5, 7)}/${iso.slice(0, 4)}`,
        },
    };
    const filteredWib = filterAndSortZoomRows(rows, {
        columns,
        fieldKey: '__all__',
        filters: { created_at: '2026-11-18' },
        win: dmyWin,
    });
    assert.deepEqual(filteredWib.map((r) => r.value), ['Early morning WIB']);

    const formattedOnlyWib = filterAndSortZoomRows(
        rows.map((r) => ({ value: r.value, cells: r.cells, rawCells: {} })),
        { columns, fieldKey: '__all__', filters: { created_at: '2026-11-18' }, win: dmyWin },
    );
    assert.deepEqual(formattedOnlyWib.map((r) => r.value), ['Early morning WIB']);

    const f = createZoomLookupFixture();
    let callCount = 0;
    const ctrl = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Comparison',
        fieldKey: '__all__',
        fetchItems: async () => {
            callCount += 1;
            if (callCount === 1) {
                return {
                    columns: [{ key: 'status', label: 'Status', type: 'status', filter_type: 'status', filter_options: [] }],
                    rows: [],
                };
            }
            return {
                columns: [{ key: 'status', label: 'Status', type: 'status', filter_type: 'status', filter_options: [] }],
                rows: [{
                    value: 'Custom',
                    cells: { status: 'Custom' },
                    cellMeta: { status: { type: 'status', tone: 'warning', label: 'Custom' } },
                }],
            };
        },
        doc: f.doc,
        win: { innerWidth: 1280, innerHeight: 800 },
    });

    await Promise.resolve();
    await Promise.resolve();
    assert.equal(f.theadEl.querySelector('.ui-ag-status-filter__trigger'), null);

    ctrl.refresh();
    await Promise.resolve();
    await Promise.resolve();
    const upgraded = f.theadEl.querySelector('.ui-ag-status-filter__trigger');
    assert.ok(upgraded, 'Derived status header upgrades to AdasiStatusMultiFilter after rows populate');
    upgraded.dispatchEvent({ type: 'click', bubbles: true });
    const chipOpt = f.zoomDialogEl.querySelector('.ui-ag-status-filter__option')?.querySelector?.('.ui-status-chip');
    assert.ok(chipOpt?.classList?.contains('ui-status-chip--warning'), 'Status option inherits learned row cellMeta tone');
    ctrl.close();
});

test('filterAndSortZoomRows evaluates all text, number, and date QBE operators accurately', () => {
    const columns = [
        { key: 'code', label: 'Code', type: 'text', filter_type: 'text' },
        { key: 'amount', label: 'Amount', type: 'number', filter_type: 'number' },
        { key: 'doc_date', label: 'Date', type: 'date', filter_type: 'date' },
    ];
    const rows = [
        { value: 'A1', cells: { code: 'PT-ALPHA-01', amount: '100', doc_date: '10 Nov 2026' }, rawCells: { code: 'PT-ALPHA-01', amount: 100, doc_date: '2026-11-10' } },
        { value: 'B2', cells: { code: 'CV-BETA-02', amount: '250', doc_date: '15 Nov 2026' }, rawCells: { code: 'CV-BETA-02', amount: 250, doc_date: '2026-11-15' } },
        { value: 'C3', cells: { code: '', amount: '', doc_date: '' }, rawCells: { code: '', amount: '', doc_date: '' } },
    ];

    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { code: { op: 'starts', val: 'PT-' } } }).map((r) => r.value), ['A1']);
    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { code: { op: 'ends', val: '-02' } } }).map((r) => r.value), ['B2']);
    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { code: { op: 'not_contains', val: 'ALPHA' } } }).map((r) => r.value), ['B2', 'C3']);
    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { code: { op: 'empty' } } }).map((r) => r.value), ['C3']);
    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { code: { op: 'not_empty' } } }).map((r) => r.value), ['A1', 'B2']);
    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { amount: { op: 'gt', val: '150' } } }).map((r) => r.value), ['B2']);
    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { amount: { op: 'between', val: '100', val_to: '250' } } }).map((r) => r.value), ['A1', 'B2']);
    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { doc_date: { op: 'gt', val: '2026-11-12' } } }).map((r) => r.value), ['B2']);
    assert.deepEqual(filterAndSortZoomRows(rows, { columns, filters: { doc_date: { op: 'between', val: '2026-11-01', val_to: '2026-11-12' } } }).map((r) => r.value), ['A1']);
});

test('openSearchZoomModal interactive operator menu executes operators, preserves pending op, and forwards to fetch', async () => {
    const f = createZoomLookupFixture();
    const seenRequests = [];

    const ctrl = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Items',
        fieldKey: '__all__',
        fetchItems: async (req) => {
            seenRequests.push(req);
            return {
                columns: [
                    { key: 'code', label: 'Code', type: 'text', filter_type: 'text' },
                    { key: 'qty', label: 'Qty', type: 'number', filter_type: 'number' },
                ],
                rows: [
                    { value: '1', cells: { code: 'PT-ALPHA', qty: '10' }, rawCells: { code: 'PT-ALPHA', qty: 10 } },
                    { value: '2', cells: { code: 'PT-BETA', qty: '50' }, rawCells: { code: 'PT-BETA', qty: 50 } },
                    { value: '3', cells: { code: 'CV-GAMMA', qty: '90' }, rawCells: { code: 'CV-GAMMA', qty: 90 } },
                ],
            };
        },
        doc: f.doc,
        win: { innerWidth: 1280, innerHeight: 800 },
    });

    await Promise.resolve();
    await Promise.resolve();

    // Open operator menu on 'code' column while input is empty -> select `starts` (`[A`)
    const codeOpBtn = f.theadEl.querySelector('[data-zoom-op-btn="code"]');
    assert.ok(codeOpBtn);
    assert.equal(codeOpBtn.textContent, '[A]');
    codeOpBtn.dispatchEvent({ type: 'click', bubbles: true });
    const opMenu = f.zoomDialogEl.querySelector('.ui-zoom-operator-menu');
    assert.ok(opMenu && !opMenu.hidden);
    const startsOpt = opMenu.querySelector('[data-op="starts"]');
    assert.ok(startsOpt);
    startsOpt.dispatchEvent({ type: 'click', bubbles: true });
    await Promise.resolve();

    // Pending operator persists without marking filter active yet
    const refreshedOpBtn = f.theadEl.querySelector('[data-zoom-op-btn="code"]');
    assert.equal(refreshedOpBtn.textContent, '[A');
    assert.equal(refreshedOpBtn.classList.contains('is-pending'), true);
    assert.equal(f.filterStatusEl.hidden, true);
    assert.equal(f.tbodyEl.children.length, 3);

    // Typing uses effective `starts` operator and NEVER resets back to `[A]`
    const codeInput = f.theadEl.querySelector('[data-zoom-qbe-col="code"]');
    codeInput.value = 'PT-';
    codeInput.dispatchEvent({ type: 'input', bubbles: true });
    assert.equal(refreshedOpBtn.textContent, '[A');
    assert.equal(f.tbodyEl.children.length, 2);
    assert.equal(f.filterStatusEl.hidden, false);

    // Backspacing input to empty preserves pending `starts` operator
    codeInput.value = '';
    codeInput.dispatchEvent({ type: 'input', bubbles: true });
    assert.equal(refreshedOpBtn.textContent, '[A');
    assert.equal(f.tbodyEl.children.length, 3);

    // Numeric `between` subview filters qty [20..60]
    const qtyOpBtn = f.theadEl.querySelector('[data-zoom-op-btn="qty"]');
    qtyOpBtn.dispatchEvent({ type: 'click', bubbles: true });
    const qtyMenu = f.zoomDialogEl.querySelector('.ui-zoom-operator-menu');
    qtyMenu.querySelector('[data-op="between"]').dispatchEvent({ type: 'click', bubbles: true });
    const rangeInputs = qtyMenu.querySelectorAll('.ui-ag-operator-menu__number');
    assert.equal(rangeInputs.length, 2);
    rangeInputs[0].value = '20';
    rangeInputs[1].value = '60';
    qtyMenu.querySelector('[data-op-range-apply="true"]').dispatchEvent({ type: 'click', bubbles: true });
    await Promise.resolve();
    assert.deepEqual([...f.tbodyEl.children].map((tr) => tr.children[2].textContent), ['PT-BETA']);

    // Clear Filters resets both active filter and pending operator
    f.clearFiltersBtn.dispatchEvent({ type: 'click', bubbles: true });
    await Promise.resolve();
    assert.equal(f.theadEl.querySelector('[data-zoom-op-btn="code"]').textContent, '[A]');
    assert.equal(f.tbodyEl.children.length, 3);
    assert.ok(seenRequests.some((r) => r.filters?.qty?.op === 'between' && r.filters?.qty?.val === '20'));

    ctrl.close();
});

test('loading/empty/error state row clears stale columns on reopen and centers horizontally and vertically', async () => {
    const css = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8');
    assert.match(css, /\.ui-lookup-modal__table:has\(>\s*tbody\s*>\s*tr\s*>\s*\.ui-lookup-modal__state\)\s*\{[^}]*height:\s*100%/);
    assert.match(css, /\.ui-lookup-modal__state\s*\{[^}]*text-align:\s*center[^}]*vertical-align:\s*middle/s);

    const f = createZoomLookupFixture();
    // Simulate stale thead/colgroup/table width left over from a previous session
    const staleTr = f.doc.createElement('tr');
    for (let i = 0; i < 7; i += 1) {
        staleTr.appendChild(f.doc.createElement('th'));
        f.colgroupEl.appendChild(f.doc.createElement('col'));
    }
    const tableEl = f.zoomDialogEl.querySelector('[data-zoom-table]');
    f.theadEl.appendChild(staleTr);
    tableEl.style.width = '900px';

    let resolveFetch;
    const ctrl = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Comparable Purchase Requisitions',
        fieldKey: '__all__',
        fetchItems: () => new Promise((r) => { resolveFetch = r; }),
        doc: f.doc,
        win: { innerWidth: 1280, innerHeight: 800 },
    });

    assert.equal(f.theadEl.children.length, 0);
    assert.equal(f.colgroupEl.children.length, 0);
    assert.equal(tableEl.style.width, '');
    const stateTd = f.tbodyEl.querySelector('.ui-lookup-modal__state');
    assert.ok(stateTd);
    assert.equal(stateTd.colSpan, 3);

    resolveFetch({
        columns: [
            { key: 'a', label: 'A', type: 'text', filter_type: 'text' },
            { key: 'b', label: 'B', type: 'text', filter_type: 'text' },
            { key: 'c', label: 'C', type: 'text', filter_type: 'text' },
            { key: 'd', label: 'D', type: 'text', filter_type: 'text' },
            { key: 'e', label: 'E', type: 'text', filter_type: 'text' },
        ],
        rows: [],
    });
    await Promise.resolve();
    await Promise.resolve();

    // When 5 data columns (+2 utility = 7) are rendered and state is empty, colSpan spans all 7
    const emptyTd = f.tbodyEl.querySelector('.ui-lookup-modal__state');
    assert.ok(emptyTd);
    assert.equal(emptyTd.colSpan, 7);

    ctrl.close();
});

const GRID_FIXTURE_SCRIPT = fileURLToPath(new URL('../Support/grid-response-zoom-fixture.php', import.meta.url));
const REPO_ROOT = fileURLToPath(new URL('../../', import.meta.url));

function serializePhpGridResponse(scenario, query = {}) {
    const rawJson = execFileSync(
        'php',
        [GRID_FIXTURE_SCRIPT, String(scenario), JSON.stringify(query)],
        { cwd: REPO_ROOT, encoding: 'utf8' },
    );
    return JSON.parse(rawJson);
}

function flushMicrotasks() {
    return new Promise((resolveTick) => setTimeout(resolveTick, 0));
}

test('PHP GridResponse contract: Purchasing PO Search Zoom maps data[] to unique suppliers, PO numbers, All Fields, filter & Clear Filters', async () => {
    const requestedUrls = [];
    const poColumns = [
        { field: 'po_number', headerName: 'PO Number', type: 'link', filter: 'text' },
        { field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' },
        { field: 'total_idr', headerName: 'Total (IDR)', type: 'money', filter: 'number' },
        { field: 'status', headerName: 'Status', type: 'status', filter: 'select', filterOptions: [
            { value: 'active', label: 'Active' },
            { value: 'waiting_qc', label: 'Waiting QC' },
            { value: 'completed', label: 'Completed' },
        ] },
        { field: 'created_at', headerName: 'Created', type: 'date', filter: 'date' },
    ];
    const poColumnMetaMap = Object.fromEntries(poColumns.map((c) => [c.field, c]));

    const fetcher = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: '/purchasing/purchase-orders/grid-data',
                state: { sort: [], extraParams: { supplier_scope: 'import' } },
                columns: poColumns,
                columnMetaMap: poColumnMetaMap,
                fetchFn: async (url) => {
                    requestedUrls.push(url);
                    const parsed = new URL(url, 'https://portal.test');
                    const payload = serializePhpGridResponse('po', {
                        po_number: parsed.searchParams.get('filters[po_number][val]') || '',
                        supplier_name: parsed.searchParams.get('filters[supplier_name][val]') || '',
                        search: parsed.searchParams.get('search') || '',
                    });
                    assert.equal(Array.isArray(payload.data), true, 'PHP GridResponse must serialize rows under data[]');
                    assert.equal('rows' in payload, false, 'PHP GridResponse must not expose a rows alias');
                    return { ok: true, status: 200, json: async () => payload };
                },
            }),
        },
        isLocalFind: false,
    });

    const f = createZoomLookupFixture();
    const pickedSuppliers = [];

    // 1. Supplier Zoom without filter -> 3 POs deduplicated to 2 unique suppliers; OK picks first
    const supSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Supplier',
        valueColumnLabel: 'Supplier',
        fieldKey: 'supplier_name',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: { setTimeout: (fn) => { fn(); return 1; }, clearTimeout: () => {} },
        fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => fetcher({
            field: fieldKey, query, filters, search, sortCol, sortDir, signal,
        }),
        onPick: (val) => pickedSuppliers.push(val),
    });
    await flushMicrotasks();

    assert.equal(requestedUrls.length, 1);
    const firstReq = new URL(requestedUrls[0], 'https://portal.test');
    assert.equal(firstReq.searchParams.get('mode'), 'paginated');
    assert.equal(firstReq.searchParams.get('per_page'), '100');
    assert.equal(firstReq.searchParams.get('page'), '1');
    assert.equal(firstReq.searchParams.get('supplier_scope'), 'import');

    assert.equal(f.tbodyEl.children.length, 2);
    assert.equal(f.summaryEl.textContent, 'Records 1-2 of 2');
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(
        f.tbodyEl.querySelectorAll('input[type="checkbox"]').every((cb) => cb.checked === false),
        true,
    );

    // Selecting row 0 enables OK, then OK picks first unique supplier (PT Alfa)
    f.tbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    f.okBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.deepEqual(pickedSuppliers, ['PT Alfa']);
    supSession.close();

    // 2. Reopen Supplier Zoom: filter by "Beta" -> 1 supplier, Clear Filters -> 2 suppliers, Enter on row 2 picks PT Beta
    const supFilterSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Supplier',
        valueColumnLabel: 'Supplier',
        fieldKey: 'supplier_name',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: { setTimeout: (fn) => { fn(); return 1; }, clearTimeout: () => {} },
        fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => fetcher({
            field: fieldKey, query, filters, search, sortCol, sortDir, signal,
        }),
        onPick: (val) => pickedSuppliers.push(val),
    });
    await flushMicrotasks();
    assert.equal(f.tbodyEl.children.length, 2);

    const supQbeInput = f.theadEl.querySelector('[data-zoom-qbe-col="supplier_name"]');
    assert.ok(supQbeInput);
    supQbeInput.value = 'Beta';
    supQbeInput.dispatchEvent({ type: 'input', bubbles: true });
    await flushMicrotasks();
    assert.equal(f.tbodyEl.children.length, 1);
    assert.equal(f.summaryEl.textContent, 'Records 1-1 of 1');

    f.clearFiltersBtn.dispatchEvent({ type: 'click', bubbles: true });
    await flushMicrotasks();
    assert.equal(f.tbodyEl.children.length, 2);
    assert.equal(f.summaryEl.textContent, 'Records 1-2 of 2');

    f.tbodyEl.children[1].dispatchEvent({ type: 'keydown', key: 'Enter', isComposing: false, bubbles: true });
    assert.deepEqual(pickedSuppliers, ['PT Alfa', 'PT Beta']);
    supFilterSession.close();

    // 3. PO Number Zoom -> 3 unique PO numbers
    const pickedPos = [];
    const poSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'PO Number',
        valueColumnLabel: 'PO Number',
        fieldKey: 'po_number',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: {},
        fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => fetcher({
            field: fieldKey, query, filters, search, sortCol, sortDir, signal,
        }),
        onPick: (val) => pickedPos.push(val),
    });
    await flushMicrotasks();
    assert.equal(f.tbodyEl.children.length, 3);
    assert.equal(f.summaryEl.textContent, 'Records 1-3 of 3');
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    f.tbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    f.okBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.deepEqual(pickedPos, ['PO/12/2026/001']);
    poSession.close();

    // 4. All Fields Zoom -> keeps all 3 PO rows
    const allSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Purchase Orders',
        fieldKey: '__all__',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: {},
        fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => fetcher({
            field: fieldKey, query, filters, search, sortCol, sortDir, signal,
        }),
        onPick: () => {},
    });
    await flushMicrotasks();
    assert.equal(f.tbodyEl.children.length, 3);
    assert.equal(f.summaryEl.textContent, 'Records 1-3 of 3');
    allSession.close();
});

test('PHP GridResponse contract: Purchasing Shipments Search Zoom maps shipment_number and supplier_name via shared adapter', async () => {
    const shipmentColumns = [
        { field: 'shipment_number', headerName: 'Shipment No.', type: 'link', filter: 'text' },
        { field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' },
        { field: 'shipment_date', headerName: 'Shipment Date', type: 'date', filter: 'date' },
        { field: 'status', headerName: 'Status', type: 'status', filter: 'select' },
    ];
    const shipmentColumnMetaMap = Object.fromEntries(shipmentColumns.map((c) => [c.field, c]));

    const fetcher = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: '/purchasing/shipments/grid-data',
                state: { sort: [], extraParams: {} },
                columns: shipmentColumns,
                columnMetaMap: shipmentColumnMetaMap,
                fetchFn: async (url) => {
                    const parsed = new URL(url, 'https://portal.test');
                    const payload = serializePhpGridResponse('shipments', {
                        shipment_number: parsed.searchParams.get('filters[shipment_number][val]') || '',
                        supplier_name: parsed.searchParams.get('filters[supplier_name][val]') || '',
                        search: parsed.searchParams.get('search') || '',
                    });
                    return { ok: true, status: 200, json: async () => payload };
                },
            }),
        },
        isLocalFind: false,
    });

    const f = createZoomLookupFixture();
    const picked = [];

    const supSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Supplier',
        valueColumnLabel: 'Supplier',
        fieldKey: 'supplier_name',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: {},
        fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => fetcher({
            field: fieldKey, query, filters, search, sortCol, sortDir, signal,
        }),
        onPick: (val) => picked.push(val),
    });
    await flushMicrotasks();
    assert.equal(f.tbodyEl.children.length, 2);
    assert.equal(f.summaryEl.textContent, 'Records 1-2 of 2');
    f.tbodyEl.children[1].dispatchEvent({ type: 'keydown', key: 'Enter', isComposing: false, bubbles: true });
    assert.deepEqual(picked, ['PT Gamma']);
    supSession.close();

    const shpSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Shipment No.',
        valueColumnLabel: 'Shipment No.',
        fieldKey: 'shipment_number',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: {},
        fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => fetcher({
            field: fieldKey, query, filters, search, sortCol, sortDir, signal,
        }),
        onPick: (val) => picked.push(val),
    });
    await flushMicrotasks();
    assert.equal(f.tbodyEl.children.length, 3);
    assert.equal(f.summaryEl.textContent, 'Records 1-3 of 3');
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    f.tbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    f.okBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.deepEqual(picked, ['PT Gamma', 'SHP/12/2026/001']);
    shpSession.close();
});

test('Remote AG Grid Zoom distinguishes valid empty data[] from malformed payloads, never leaks local rows, and recovers on Retry', async () => {
    const columns = [
        { field: 'po_number', headerName: 'PO Number', type: 'link', filter: 'text' },
        { field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' },
    ];
    const columnMetaMap = Object.fromEntries(columns.map((c) => [c.field, c]));

    const makeFetcher = (fetchFn) => buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: '/purchasing/purchase-orders/grid-data',
                state: { sort: [], extraParams: {} },
                columns,
                columnMetaMap,
                fetchFn,
            }),
            api: {
                forEachNode: (cb) => {
                    cb({ rowPinned: false, data: { cells: { po_number: { raw: 'LOCAL-ONLY' }, supplier_name: { raw: 'Local Fallback Leak' } } } });
                },
            },
        },
        isLocalFind: false,
    });

    const f = createZoomLookupFixture();

    // 1. Valid empty PHP GridResponse -> empty state, OK disabled, no Retry button
    const emptyPayload = serializePhpGridResponse('po_empty');
    const emptyFetcher = makeFetcher(async () => ({ ok: true, status: 200, json: async () => emptyPayload }));
    const emptySession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Supplier',
        fieldKey: 'supplier_name',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: {},
        fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => emptyFetcher({
            field: fieldKey, query, filters, search, sortCol, sortDir, signal,
        }),
        onPick: () => {},
    });
    await flushMicrotasks();
    assert.equal(f.summaryEl.textContent, 'Records 0-0 of 0');
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(f.tbodyEl.querySelector('[data-zoom-state-action="retry"]'), null);
    assert.match(f.tbodyEl.querySelector('.ui-lookup-modal__state')?.textContent || '', /No matching records found\./);
    emptySession.close();

    // 2. Empty data[] with nonzero pagination.total must NOT fabricate rows
    const zeroRowsNonzeroTotal = makeFetcher(async () => ({
        ok: true,
        status: 200,
        json: async () => ({ data: [], pagination: { page: 1, per_page: 100, total: 9 } }),
    }));
    const zeroRes = await zeroRowsNonzeroTotal({ field: 'supplier_name' });
    assert.equal(zeroRes.rows.length, 0);

    // 3. Malformed HTTP 200 responses must throw and render localized error + Retry (never silent empty or local fallback)
    const malformedCases = [
        { name: 'corrupted JSON', responder: async () => ({ ok: true, status: 200, json: async () => { throw new SyntaxError('Unexpected token'); } }) },
        { name: 'empty object {}', responder: async () => ({ ok: true, status: 200, json: async () => ({}) }) },
        { name: 'wrong key { rows: [...] }', responder: async () => ({ ok: true, status: 200, json: async () => ({ rows: [{ cells: { supplier_name: { raw: 'PT Wrong Key' } } }] }) }) },
        { name: 'non-array data (null)', responder: async () => ({ ok: true, status: 200, json: async () => ({ data: null }) }) },
        { name: 'non-array data (string)', responder: async () => ({ ok: true, status: 200, json: async () => ({ data: 'bad' }) }) },
        { name: 'non-array data (object)', responder: async () => ({ ok: true, status: 200, json: async () => ({ data: { 0: {} } }) }) },
    ];

    const validPoPayload = serializePhpGridResponse('po');

    for (const tc of malformedCases) {
        let attempt = 0;
        const fetcher = makeFetcher(async () => {
            attempt += 1;
            if (attempt === 1) return tc.responder();
            return { ok: true, status: 200, json: async () => validPoPayload };
        });

        const session = openSearchZoomModal({
            dialogEl: f.zoomDialogEl,
            title: 'Supplier',
            fieldKey: 'supplier_name',
            triggerEl: f.triggerEl,
            doc: f.doc,
            win: {},
            fetchItems: ({ fieldKey, query, filters, search, sortCol, sortDir, signal }) => fetcher({
                field: fieldKey, query, filters, search, sortCol, sortDir, signal,
            }),
            onPick: () => {},
        });
        await flushMicrotasks();

        const retryBtn = f.tbodyEl.querySelector('[data-zoom-state-action="retry"]');
        assert.ok(retryBtn, `Malformed case "${tc.name}" must render a Retry button`);
        assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true', `Malformed case "${tc.name}" must disable OK`);
        const stateText = f.tbodyEl.querySelector('.ui-lookup-modal__state')?.textContent || '';
        assert.match(stateText, /Could not load values right now\./, `Malformed case "${tc.name}" must show localized error`);
        assert.doesNotMatch(stateText, /Local Fallback Leak|PT Wrong Key|Unexpected token/, `Malformed case "${tc.name}" must not leak internal or fallback data`);

        // Retry with valid PHP GridResponse recovers cleanly (rows start unchecked until user selects)
        retryBtn.dispatchEvent({ type: 'click', bubbles: true });
        await flushMicrotasks();
        assert.equal(f.tbodyEl.querySelector('[data-zoom-state-action="retry"]'), null, `Retry for "${tc.name}" should clear error`);
        assert.equal(f.tbodyEl.children.length, 2, `Retry for "${tc.name}" should render 2 unique suppliers`);
        assert.equal(f.summaryEl.textContent, 'Records 1-2 of 2');
        assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
        assert.equal(
            f.tbodyEl.querySelectorAll('input[type="checkbox"]').every((cb) => cb.checked === false),
            true,
            `Retry for "${tc.name}" must not auto-check any row`,
        );
        session.close();
    }
});

test('Remote AG Grid Zoom enforces same-origin/safe URLs and 401/419 session handoff without falling back to local rows', async () => {
    const handledStatuses = [];
    const sessionWin = {
        location: { origin: 'https://portal.test' },
        AdasiSessionSync: { handleActionResponse: (res) => handledStatuses.push(res.status) },
    };

    const sessionFetcher = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: '/purchasing/purchase-orders/grid-data',
                columns: [{ field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' }],
                columnMetaMap: {},
                fetchFn: async () => ({ ok: false, status: 419, json: async () => ({}) }),
            }),
        },
        isLocalFind: false,
        win: sessionWin,
    });
    await assert.rejects(
        sessionFetcher({ field: 'supplier_name' }),
        (err) => err?.name === 'AbortError',
    );
    assert.deepEqual(handledStatuses, [419]);

    let fetchCalled = false;
    for (const badUrl of ['javascript:alert(1)', '//evil.test/grid', 'https://evil.test/grid']) {
        const unsafeFetcher = buildAgGridZoomItemsFetcher({
            controller: {
                getSearchMeta: () => ({
                    dataUrl: badUrl,
                    columns: [{ field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' }],
                    columnMetaMap: {},
                    fetchFn: async () => { fetchCalled = true; return { ok: true, status: 200, json: async () => ({ data: [] }) }; },
                }),
                api: {
                    forEachNode: (cb) => cb({ rowPinned: false, data: { cells: { supplier_name: { raw: 'Local Leak' } } } }),
                },
            },
            isLocalFind: false,
            win: sessionWin,
        });
        await assert.rejects(unsafeFetcher({ field: 'supplier_name' }), /Invalid grid URL/);
    }
    assert.equal(fetchCalled, false, 'Unsafe/cross-origin URL must never invoke fetch');

    // Cross-origin URL must ALSO be refused when win is null or only exposes location.href
    for (const edgeWin of [null, {}, { location: { href: 'https://portal.test/purchasing/po' } }]) {
        const edgeFetcher = buildAgGridZoomItemsFetcher({
            controller: {
                getSearchMeta: () => ({
                    dataUrl: 'https://evil.test/grid',
                    columns: [{ field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' }],
                    columnMetaMap: {},
                    fetchFn: async () => { fetchCalled = true; return { ok: true, status: 200, json: async () => ({ data: [] }) }; },
                }),
            },
            isLocalFind: false,
            win: edgeWin,
        });
        await assert.rejects(edgeFetcher({ field: 'supplier_name' }), /Invalid grid URL/);
    }
    assert.equal(fetchCalled, false, 'Cross-origin URL without win.location.origin must never invoke fetch');

    // Same-origin absolute URL with location.href (without explicit origin) succeeds
    let sameOriginUrl = '';
    const hrefOnlyFetcher = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: 'https://portal.test/purchasing/po/grid-data',
                columns: [{ field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' }],
                columnMetaMap: {},
                fetchFn: async (url) => { sameOriginUrl = url; return { ok: true, status: 200, json: async () => ({ data: [] }) }; },
            }),
        },
        isLocalFind: false,
        win: { location: { href: 'https://portal.test/purchasing/po' } },
    });
    await hrefOnlyFetcher({ field: 'supplier_name' });
    assert.match(sameOriginUrl, /^https:\/\/portal\.test\/purchasing\/po\/grid-data\?/);

    // Remote grid with missing fetchFn fails closed instead of reading local api.forEachNode()
    const missingFetch = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: '/purchasing/po/grid-data',
                columns: [{ field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' }],
                columnMetaMap: {},
            }),
            api: {
                forEachNode: (cb) => cb({ rowPinned: false, data: { cells: { supplier_name: { raw: 'Local Leak' } } } }),
            },
        },
        isLocalFind: false,
        win: null,
    });
    await assert.rejects(missingFetch({ field: 'supplier_name' }), /Grid fetch unavailable/);

    // Non-object elements inside payload.data are rejected as malformed
    for (const badData of [[null], ['bad'], [123], [[]]]) {
        const badRowFetcher = buildAgGridZoomItemsFetcher({
            controller: {
                getSearchMeta: () => ({
                    dataUrl: '/purchasing/po/grid-data',
                    columns: [{ field: 'supplier_name', headerName: 'Supplier', type: 'text', filter: 'text' }],
                    columnMetaMap: {},
                    fetchFn: async () => ({ ok: true, status: 200, json: async () => ({ data: badData }) }),
                }),
            },
            isLocalFind: false,
        });
        await assert.rejects(badRowFetcher({ field: 'supplier_name' }), /Invalid grid response/);
    }

    // Numeric/money columns skip non-numeric QBE filter strings instead of forwarding broken server filters
    const numericUrls = [];
    const numFetcher = buildAgGridZoomItemsFetcher({
        controller: {
            getSearchMeta: () => ({
                dataUrl: '/purchasing/po/grid-data',
                columns: [{ field: 'total_idr', headerName: 'Total', type: 'money', filter: 'number' }],
                columnMetaMap: { total_idr: { field: 'total_idr', type: 'money', filter: 'number' } },
                fetchFn: async (u) => { numericUrls.push(u); return { ok: true, status: 200, json: async () => ({ data: [] }) }; },
            }),
        },
        isLocalFind: false,
    });
    const numMetaRes = await numFetcher({ field: 'total_idr', filters: { total_idr: { op: 'gt', val: 'not-a-number' } } });
    assert.equal(numMetaRes.columns[0].filter_type, 'number');
    assert.equal(numericUrls[0].includes('not-a-number'), false);
    await numFetcher({ field: 'total_idr', filters: { total_idr: { op: 'gt', val: '250000' } } });
    assert.match(numericUrls[1], /filters%5Btotal_idr%5D%5Bop%5D=gt/);
    assert.match(numericUrls[1], /filters%5Btotal_idr%5D%5Bval%5D=250000/);
});

test('openSearchZoomModal resets stale rail offset on error and clears stale sortMenu on reopen', async () => {
    const f = createZoomLookupFixture();
    let attempt = 0;
    const rows = Array.from({ length: 30 }, (_, idx) => ({
        value: `PO-${idx + 1}`,
        cells: { po_number: `PO-${idx + 1}`, supplier_name: `Sup ${idx + 1}` },
    }));

    const firstSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'PO Number',
        fieldKey: 'po_number',
        doc: f.doc,
        win: {},
        fetchItems: async () => {
            attempt += 1;
            if (attempt === 1) {
                return {
                    columns: [
                        { key: 'po_number', label: 'PO Number', type: 'text', filter_type: 'text' },
                        { key: 'supplier_name', label: 'Supplier', type: 'text', filter_type: 'text' },
                    ],
                    rows,
                };
            }
            throw new Error('Invalid grid response');
        },
    });
    await flushMicrotasks();

    const sortMenu = f.zoomDialogEl.querySelector('[data-zoom-sort-menu]');
    const sortTrigger = f.zoomDialogEl.querySelector('[data-zoom-sort-trigger]');
    const railTrack = f.zoomDialogEl.querySelector('[data-zoom-rail-track]');
    const railButtons = f.zoomDialogEl.querySelectorAll('[data-zoom-rail] [data-lookup-rail-nav]');
    assert.ok(sortMenu.children.length > 0, 'first session populates sort menu');

    // Move to the last window (offset > 0), then trigger refresh that fails
    const lastBtn = railButtons.find((b) => b.getAttribute('data-lookup-rail-nav') === 'last');
    lastBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.notEqual(railTrack.getAttribute('aria-valuenow'), '0');

    firstSession.refresh();
    await flushMicrotasks();

    assert.equal(railTrack.getAttribute('aria-valuenow'), '0', 'error state must reset rail offset to 0');
    assert.equal(railTrack.getAttribute('aria-valuemax'), '0');
    assert.equal(
        railButtons.every((b) => b.getAttribute('aria-disabled') === 'true'),
        true,
        'all rail buttons must be disabled during error state',
    );
    firstSession.close();

    // Reopening for a new entity whose initial fetch fails must NOT retain previous sortMenu options
    const secondSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Shipments',
        fieldKey: 'shipment_number',
        doc: f.doc,
        win: {},
        fetchItems: async () => { throw new Error('Invalid grid response'); },
    });
    await flushMicrotasks();
    assert.equal(sortMenu.children.length, 0, 'reopen must clear stale sortMenu options from prior session');
    assert.equal(sortTrigger.hidden, true, 'sortTrigger must stay hidden when new session has no loaded columns');
    secondSession.close();
});

test('openSearchZoomModal does not auto-check rows on load, scroll, sort, or QBE ArrowDown; OK enables only after explicit selection', async () => {
    const f = createZoomLookupFixture();
    const picked = [];
    const rows = Array.from({ length: 24 }, (_, idx) => ({
        value: `PO/12/2026/${String(idx + 1).padStart(3, '0')}`,
        cells: {
            po_number: `PO/12/2026/${String(idx + 1).padStart(3, '0')}`,
            supplier: idx % 2 === 0 ? 'PT Alfa' : 'PT Beta',
        },
    }));
    let pendingRefreshResolve = null;
    let fetchCount = 0;

    const session = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Purchase Orders',
        fieldKey: '__all__',
        triggerEl: f.triggerEl,
        doc: f.doc,
        win: {},
        fetchItems: () => {
            fetchCount += 1;
            if (fetchCount === 2) {
                return new Promise((res) => { pendingRefreshResolve = res; });
            }
            return Promise.resolve({
                columns: [
                    { key: 'po_number', label: 'PO Number', type: 'text', filter_type: 'text' },
                    { key: 'supplier', label: 'Supplier', type: 'text', filter_type: 'text' },
                ],
                rows,
            });
        },
        onPick: (val) => picked.push(val),
    });
    await flushMicrotasks();

    const getCheckboxes = () => f.tbodyEl.querySelectorAll('input[type="checkbox"]');
    const railButtons = f.zoomDialogEl.querySelectorAll('[data-zoom-rail] [data-lookup-rail-nav]');
    const firstBtn = railButtons.find((b) => b.getAttribute('data-lookup-rail-nav') === 'first');
    const lastBtn = railButtons.find((b) => b.getAttribute('data-lookup-rail-nav') === 'last');

    // 1. Initial load: zero checkboxes checked, no row marked selected/active, OK disabled, row 0 tabbable
    assert.ok(f.tbodyEl.children.length > 0);
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);
    assert.equal(f.tbodyEl.children.every((tr) => !tr.classList.contains('is-selected') && !tr.classList.contains('is-active')), true);
    assert.equal(f.tbodyEl.children[0].tabIndex, 0);
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    f.okBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(picked.length, 0);

    // 2. ArrowDown from QBE moves focus to row 0 without auto-checking or enabling OK
    const qbePo = f.theadEl.querySelector('[data-zoom-qbe-col="po_number"]');
    qbePo.dispatchEvent({ type: 'keydown', key: 'ArrowDown', bubbles: true });
    assert.equal(f.doc.activeElement, f.tbodyEl.children[0]);
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');

    // 3. Rail navigation & keyboard PageDown/End without selection never auto-check any row
    lastBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    f.tbodyEl.children[0].dispatchEvent({ type: 'keydown', key: 'Home', bubbles: true });
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');

    // 4. Sort without selection never auto-checks any row
    const sortDescBtn = f.sortMenu.querySelectorAll('button')[1];
    sortDescBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    const resetSortBtn = f.zoomDialogEl.querySelector('[data-zoom-reset-sort]');
    resetSortBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);

    // 5. Checkbox check enables OK; uncheck disables OK again
    const cb1 = getCheckboxes()[1];
    cb1.checked = true;
    cb1.dispatchEvent({ type: 'change', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    assert.equal(f.tbodyEl.children[1].classList.contains('is-selected'), true);
    assert.equal(getCheckboxes()[1].checked, true);

    const cb1After = getCheckboxes()[1];
    cb1After.checked = false;
    cb1After.dispatchEvent({ type: 'change', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);

    // 6. Space key selects focused row; scrolling off-window preserves selection & keeps other window unchecked; scrolling back shows checkbox checked
    f.tbodyEl.children[0].dispatchEvent({ type: 'keydown', key: ' ', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    assert.equal(getCheckboxes()[0].checked, true);

    lastBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false', 'Selection persists across window scrolling');
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true, 'Off-window selection must not check any row in another window');

    firstBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(getCheckboxes()[0].checked, true, 'Scrolling back restores visible check on selected row');

    // 7. Filtering OUT the selected row clears selection & disables OK (prevents picking hidden filtered-out row)
    const qbeSupplier = f.theadEl.querySelector('[data-zoom-qbe-col="supplier"]');
    qbeSupplier.value = 'Beta';
    qbeSupplier.dispatchEvent({ type: 'input', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);
    f.okBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(picked.length, 0);

    // Clear filter back to full dataset -> still no auto-check
    f.clearFiltersBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);

    // 8. Refresh disables OK while loading, then rehydrates still-present selection without auto-checking others
    f.tbodyEl.children[2].dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    fetchCount = 1; // Next call becomes fetch #2 (deferred)
    session.refresh();
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true', 'OK disabled during refresh loading');
    pendingRefreshResolve({
        columns: [
            { key: 'po_number', label: 'PO Number', type: 'text', filter_type: 'text' },
            { key: 'supplier', label: 'Supplier', type: 'text', filter_type: 'text' },
        ],
        rows: rows.map((r) => ({ ...r, cells: { ...r.cells } })),
    });
    await flushMicrotasks();
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    assert.equal(getCheckboxes()[2].checked, true);

    // Click OK -> commits row 2
    f.okBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.deepEqual(picked, ['PO/12/2026/003']);
    assert.equal(f.zoomDialogEl.open, false);

    // 9. Quick-pick arrow (<) and dblclick work immediately even when nothing is checked
    const pickedQuick = [];
    const quickSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Purchase Orders',
        fieldKey: '__all__',
        doc: f.doc,
        win: {},
        fetchItems: async () => ({
            columns: [{ key: 'po_number', label: 'PO Number', type: 'text', filter_type: 'text' }],
            rows: [
                { value: 'SAME', cells: { po_number: 'SAME', note: 'Row 1' } },
                { value: 'SAME', cells: { po_number: 'SAME', note: 'Row 2' } },
                { value: 'PO/99', cells: { po_number: 'PO/99', note: 'Row 3' } },
            ],
        }),
        onPick: (val) => pickedQuick.push(val),
    });
    await flushMicrotasks();

    // Duplicate value in __all__: selecting row 0 checks ONLY row 0, not row 1
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    f.tbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
    const dupChecks = f.tbodyEl.querySelectorAll('input[type="checkbox"]');
    assert.equal(dupChecks[0].checked, true);
    assert.equal(dupChecks[1].checked, false);

    // Uncheck row 0, then click quick-pick arrow (<) on row 2 directly without checking it
    dupChecks[0].checked = false;
    dupChecks[0].dispatchEvent({ type: 'change', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    f.tbodyEl.children[2].querySelector('.ui-lookup-modal__pick-btn').dispatchEvent({ type: 'click', bubbles: true });
    assert.deepEqual(pickedQuick, ['PO/99']);
    assert.equal(f.zoomDialogEl.open, false);
    quickSession.close();
});

test('openSearchZoomModal prevents silent wrong-row selection on duplicate __all__ filter/refresh, preserves checkbox uncheck focus, toggles Space, and tracks keyboard active row cleanly', async () => {
    const f = createZoomLookupFixture();
    const cols = [
        { key: 'material', label: 'Material', type: 'text', filter_type: 'text' },
        { key: 'supplier', label: 'Supplier', type: 'text', filter_type: 'text' },
        { key: 'status', label: 'Status', type: 'text', filter_type: 'text' },
    ];
    let serverRows = [
        { value: 'S45C', cells: { material: 'S45C', supplier: 'PT Alfa', status: 'Active' } },
        { value: 'S45C', cells: { material: 'S45C', supplier: 'PT Beta', status: 'Active' } },
        { value: 'NAK80', cells: { material: 'NAK80', supplier: 'PT Gamma', status: 'Active' } },
    ];

    const session = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Requisition Lines',
        fieldKey: '__all__',
        doc: f.doc,
        win: {},
        fetchItems: async () => ({
            columns: cols,
            rows: serverRows.map((r) => ({ ...r, cells: { ...r.cells } })),
        }),
        onPick: () => {},
    });
    await flushMicrotasks();

    const getCheckboxes = () => f.tbodyEl.querySelectorAll('input[type="checkbox"]');

    // 1A. Select Row 0 (S45C / PT Alfa), then QBE filter supplier="Beta" -> Row 0 filtered out MUST NOT auto-check Row 1 (S45C / PT Beta)
    f.tbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(getCheckboxes()[0].checked, true);
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');

    const qbeSupplier = f.theadEl.querySelector('[data-zoom-qbe-col="supplier"]');
    qbeSupplier.value = 'Beta';
    qbeSupplier.dispatchEvent({ type: 'input', bubbles: true });
    assert.equal(f.tbodyEl.children.length, 1);
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true', 'Filtering out Row 0 must clear selection, not silently select duplicate-value Row 1');
    assert.equal(getCheckboxes()[0].checked, false, 'Duplicate-value Row 1 must remain unchecked');

    // Clear filter back to all 3 rows
    f.clearFiltersBtn.dispatchEvent({ type: 'click', bubbles: true });
    await flushMicrotasks();
    assert.equal(f.tbodyEl.children.length, 3);
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);

    // 1B. Select Row 1 (S45C / PT Beta), then Refresh -> stays checked on Row 1 (PT Beta), NOT jumping to Row 0 (PT Alfa)
    f.tbodyEl.children[1].dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(getCheckboxes()[1].checked, true);
    session.refresh();
    await flushMicrotasks();
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    assert.equal(getCheckboxes()[0].checked, false, 'Refresh must not jump duplicate-value selection to Row 0');
    assert.equal(getCheckboxes()[1].checked, true, 'Refresh must preserve exact Row 1 (PT Beta) selection');

    // 1C. Server deletes Row 1 (PT Beta) while Row 0 (PT Alfa) remains -> Refresh clears selection instead of hijacking PT Alfa
    serverRows = [
        { value: 'S45C', cells: { material: 'S45C', supplier: 'PT Alfa', status: 'Active' } },
        { value: 'NAK80', cells: { material: 'NAK80', supplier: 'PT Gamma', status: 'Active' } },
    ];
    session.refresh();
    await flushMicrotasks();
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true', 'Deleted duplicate-value row must clear selection on Refresh');
    assert.equal(getCheckboxes().every((cb) => cb.checked === false), true);

    // 1D. Unique value row (NAK80) whose non-key status changes on Refresh stays selected
    f.tbodyEl.children[1].dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(getCheckboxes()[1].checked, true);
    serverRows = [
        { value: 'S45C', cells: { material: 'S45C', supplier: 'PT Alfa', status: 'Active' } },
        { value: 'NAK80', cells: { material: 'NAK80', supplier: 'PT Gamma', status: 'Completed' } },
    ];
    session.refresh();
    await flushMicrotasks();
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');
    assert.equal(getCheckboxes()[1].checked, true, 'Unique-value row keeps selection when a non-key column updates on Refresh');

    // 1E. Keyboard Space toggles selection ON and OFF without requiring mouse or Tab to checkbox
    f.tbodyEl.children[1].focus();
    f.tbodyEl.children[1].dispatchEvent({ type: 'keydown', key: ' ', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true', 'Second Space on selected row must toggle selection off');
    assert.equal(getCheckboxes()[1].checked, false);
    assert.equal(f.doc.activeElement, f.tbodyEl.children[1], 'Space toggle off keeps focus on current row');
    f.tbodyEl.children[1].dispatchEvent({ type: 'keydown', key: ' ', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false', 'Space on unchecked row selects it');
    assert.equal(getCheckboxes()[1].checked, true);
    session.close();

    // 2 & 3. Multi-window keyboard navigation (.is-active + roving tabIndex) and checkbox uncheck focus preservation after Home
    const manyRows = Array.from({ length: 24 }, (_, idx) => ({
        value: `PO-${idx + 1}`,
        cells: { material: `PO-${idx + 1}`, supplier: `Sup ${idx + 1}`, status: 'Active' },
    }));
    const navSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Purchase Orders',
        fieldKey: '__all__',
        doc: f.doc,
        win: {},
        fetchItems: async () => ({ columns: cols, rows: manyRows }),
        onPick: () => {},
    });
    await flushMicrotasks();

    // QBE ArrowDown -> Row 0 focused & .is-active, zero checked, OK disabled
    const qbeMat = f.theadEl.querySelector('[data-zoom-qbe-col="material"]');
    qbeMat.focus();
    qbeMat.dispatchEvent({ type: 'keydown', key: 'ArrowDown', bubbles: true });
    assert.equal(f.doc.activeElement, f.tbodyEl.children[0]);
    assert.equal(f.tbodyEl.children[0].classList.contains('is-active'), true);
    assert.equal(f.tbodyEl.children[0].tabIndex, 0);
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');

    // ArrowDown -> Row 1 gets .is-active & tabIndex=0, Row 0 loses .is-active & tabIndex=-1
    f.tbodyEl.children[0].dispatchEvent({ type: 'keydown', key: 'ArrowDown', bubbles: true });
    assert.equal(f.doc.activeElement, f.tbodyEl.children[1]);
    assert.equal(f.tbodyEl.children[0].classList.contains('is-active'), false);
    assert.equal(f.tbodyEl.children[0].tabIndex, -1);
    assert.equal(f.tbodyEl.children[1].classList.contains('is-active'), true);
    assert.equal(f.tbodyEl.children[1].tabIndex, 0);

    // PageDown -> last row .is-active, then ArrowUp -> .is-active moves off last row to second-to-last row
    f.tbodyEl.children[1].dispatchEvent({ type: 'keydown', key: 'PageDown', bubbles: true });
    const lastIdx = f.tbodyEl.children.length - 1;
    assert.equal(f.doc.activeElement, f.tbodyEl.children[lastIdx]);
    assert.equal(f.tbodyEl.children[lastIdx].classList.contains('is-active'), true);

    f.tbodyEl.children[lastIdx].dispatchEvent({ type: 'keydown', key: 'ArrowUp', bubbles: true });
    assert.equal(f.doc.activeElement, f.tbodyEl.children[lastIdx - 1]);
    assert.equal(f.tbodyEl.children[lastIdx].classList.contains('is-active'), false, 'ArrowUp must clear .is-active from previous row');
    assert.equal(f.tbodyEl.children[lastIdx - 1].classList.contains('is-active'), true);
    assert.equal(f.tbodyEl.children[lastIdx - 1].tabIndex, 0);

    // Home -> Row 0 focused, ArrowUp -> back to QBE and clears .is-active from Row 0
    f.tbodyEl.children[lastIdx - 1].dispatchEvent({ type: 'keydown', key: 'Home', bubbles: true });
    assert.equal(f.doc.activeElement, f.tbodyEl.children[0]);
    f.tbodyEl.children[0].dispatchEvent({ type: 'keydown', key: 'ArrowUp', bubbles: true });
    assert.equal(f.doc.activeElement, qbeMat);
    assert.equal(f.tbodyEl.children[0].classList.contains('is-active'), false, 'Returning to QBE clears .is-active from unselected row');
    assert.equal(f.tbodyEl.children[0].tabIndex, 0, 'Row 0 remains tabbable entry point when no row is active');

    // Select Row 2 -> go to Last window -> press Home (activeIndex=0, Row 2 checked) -> uncheck Row 2's checkbox -> focus MUST stay on Row 2's checkbox!
    f.tbodyEl.children[2].dispatchEvent({ type: 'click', bubbles: true });
    const railLast = f.zoomDialogEl.querySelector('[data-lookup-rail-nav="last"]');
    railLast.dispatchEvent({ type: 'click', bubbles: true });
    f.tbodyEl.children[0].focus();
    f.tbodyEl.children[0].dispatchEvent({ type: 'keydown', key: 'Home', bubbles: true });
    assert.equal(f.tbodyEl.children[0].classList.contains('is-active'), true);
    assert.equal(f.tbodyEl.children[2].querySelector('input[type="checkbox"]').checked, true);

    const row2Cb = f.tbodyEl.children[2].querySelector('input[type="checkbox"]');
    row2Cb.focus();
    row2Cb.checked = false;
    row2Cb.dispatchEvent({ type: 'change', bubbles: true });
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(
        f.tbodyEl.children[2].contains(f.doc.activeElement),
        true,
        'Unchecking Row 2 checkbox after Home must preserve focus on Row 2 checkbox, not teleport to Row 0',
    );
    assert.equal(f.doc.activeElement, f.tbodyEl.children[2].querySelector('input[type="checkbox"]'));
    navSession.close();

    // 4. Non-filterable columns (no QBE inputs): initial focus lands on Row 0 (not disabled OK), with zero rows checked
    const noQbeSession = openSearchZoomModal({
        dialogEl: f.zoomDialogEl,
        title: 'Static Codes',
        fieldKey: 'code',
        doc: f.doc,
        win: {},
        fetchItems: async () => ({
            columns: [{ key: 'code', label: 'Code', filterable: false }],
            rows: [
                { value: 'A1', cells: { code: 'A1' } },
                { value: 'B2', cells: { code: 'B2' } },
            ],
        }),
        onPick: () => {},
    });
    await flushMicrotasks();
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'true');
    assert.equal(f.doc.activeElement, f.tbodyEl.children[0], 'Initial focus without QBE must land on first row, not disabled OK button');
    assert.equal(f.tbodyEl.querySelectorAll('input[type="checkbox"]').every((cb) => cb.checked === false), true);
    noQbeSession.close();
});
