import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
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
    assert.equal(f.tbodyEl.children.length, 2);
    assert.equal(f.filterStatusEl.hidden, false);
    assert.equal(f.cornerDot.hidden, false);
    assert.equal(f.summaryEl.textContent, 'Records 1-2 of 2');
    assert.equal(f.okBtn.getAttribute('aria-disabled'), 'false');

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

    fail = false;
    retryBtn.dispatchEvent({ type: 'click', bubbles: true });
    await Promise.resolve();
    await Promise.resolve();

    // Unmatched carried All Fields chip produces empty row with Clear Filters action.
    assert.equal(f.chipsEl.hidden, false);
    const clearStateBtn = f.tbodyEl.querySelector('[data-zoom-state-action="clear"]');
    assert.ok(clearStateBtn);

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
                            rows: [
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
                            rows: [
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
