import test from 'node:test';
import assert from 'node:assert/strict';

import { createLookupSearchController } from '../../resources/js/lookup-modal-search.js';

function createLookupSearchDomFixture() {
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
            this.type = '';
            this.id = '';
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
                if (n.parentNode) n.parentNode.children = n.parentNode.children.filter((c) => c !== n);
                n.parentNode = this;
                this.children.push(n);
            }
            return this;
        }
        appendChild(node) { this.append(node); return node; }
        replaceChildren(...nodes) {
            this.children.forEach((c) => { c.parentNode = null; });
            this.children = [];
            this.append(...nodes);
        }
        cloneNode() { return new MockEl(this.ownerDocument, this.tagName, { class: this.className }); }
        contains(target) {
            if (target === this) return true;
            for (const c of this.walk()) if (c === target) return true;
            return false;
        }
        *walk() {
            for (const c of this.children) { yield c; yield* c.walk(); }
        }
        matches(selector) {
            return String(selector).split(',').map((s) => s.trim()).some((part) => {
                if (!part || part.includes(':popover-open')) return false;
                if (part === 'dialog[open]') return this.tagName === 'DIALOG' && Boolean(this.open);
                if (part === 'input[type="radio"][data-search-by-radio]') {
                    return this.tagName === 'INPUT' && this.type === 'radio' && this.hasAttribute('data-search-by-radio');
                }
                const attrEq = part.match(/^\[([^=\]]+)="([^"]*)"\]$/);
                if (attrEq) return this.getAttribute(attrEq[1]) === attrEq[2];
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
        getBoundingClientRect() { return { left: 100, right: 260, top: 80, bottom: 106, width: 160, height: 26 }; }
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
            while (cur) { if (cur.matches(selector)) return cur; cur = cur.parentNode; }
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

    const doc = {
        activeElement: null,
        body: null,
        documentElement: { lang: 'en', clientWidth: 1280, clientHeight: 800 },
        createElement: (tag) => new MockEl(doc, tag),
        createElementNS: (_ns, tag) => new MockEl(doc, tag),
        querySelector: (sel) => doc.body.querySelector(sel),
        addEventListener: () => {},
        removeEventListener: () => {},
    };
    doc.body = new MockEl(doc, 'body');

    const modalEl = new MockEl(doc, 'dialog', { id: 'adasiLookupModal' });
    const titleEl = new MockEl(doc, 'h2', {});
    titleEl.textContent = 'Suppliers';

    // Nested Search dialog
    const searchDialogEl = new MockEl(doc, 'dialog', { id: 'adasiLookupSearchDialog', 'data-adasi-search-dialog': '' });
    const searchTitleEl = new MockEl(doc, 'h3', { 'data-search-title': '' });
    const searchOkBtn = new MockEl(doc, 'button', { type: 'button', 'data-search-ok': '' });
    const searchClearBtn = new MockEl(doc, 'button', { type: 'button', 'data-search-clear': '' });
    const radioListEl = new MockEl(doc, 'div', { 'data-search-by-list': '' });
    const fieldLabelEl = new MockEl(doc, 'label', { 'data-search-field-label': '' });
    const zoomWrapEl = new MockEl(doc, 'div', { 'data-search-zoom-wrap': '' });
    const textInputEl = new MockEl(doc, 'input', { id: 'lookupSearchText', type: 'text', 'data-search-text-input': '' });
    const zoomBtnEl = new MockEl(doc, 'button', { type: 'button', 'data-search-zoom-btn': '' });
    zoomWrapEl.append(textInputEl, zoomBtnEl);
    const selectInputEl = new MockEl(doc, 'select', { id: 'lookupSearchSelect', 'data-search-select-input': '', hidden: '' });
    const exactCheckboxEl = new MockEl(doc, 'input', { type: 'checkbox', 'data-search-exact': '' });
    const exactHintEl = new MockEl(doc, 'p', { 'data-search-exact-hint': '' });
    searchDialogEl.append(
        searchTitleEl, searchOkBtn, searchClearBtn, radioListEl, fieldLabelEl,
        zoomWrapEl, selectInputEl, exactCheckboxEl, exactHintEl,
    );

    // Nested Zoom dialog
    const zoomDialogEl = new MockEl(doc, 'dialog', { id: 'adasiSearchZoomDialog', 'data-adasi-search-zoom-dialog': '' });
    const zoomTitleEl = new MockEl(doc, 'h2', { 'data-zoom-title': '' });
    const zoomOkBtn = new MockEl(doc, 'button', { 'data-zoom-ok': '', 'aria-disabled': 'true' });
    const zoomCancelBtn = new MockEl(doc, 'button', { 'data-zoom-cancel': '' });
    const zoomCloseBtn = new MockEl(doc, 'button', { 'data-zoom-close': '' });
    const zoomRefreshBtn = new MockEl(doc, 'button', { 'data-zoom-refresh': '' });
    const zoomClearFiltersBtn = new MockEl(doc, 'button', { 'data-zoom-clear-filters': '', 'aria-disabled': 'true' });
    const zoomGridWrap = new MockEl(doc, 'div', { 'data-zoom-grid-wrap': '' });
    const zoomTableScroll = new MockEl(doc, 'div', { 'data-zoom-scroll': '' });
    const zoomTableEl = new MockEl(doc, 'table', { 'data-zoom-table': '' });
    const zoomColgroupEl = new MockEl(doc, 'colgroup', { 'data-zoom-colgroup': '' });
    const zoomTheadEl = new MockEl(doc, 'thead', { 'data-zoom-thead': '' });
    const zoomTbodyEl = new MockEl(doc, 'tbody', { 'data-zoom-tbody': '' });
    zoomTableEl.append(zoomColgroupEl, zoomTheadEl, zoomTbodyEl);
    zoomTableScroll.append(zoomTableEl);
    zoomGridWrap.append(zoomTableScroll);
    const zoomSummaryEl = new MockEl(doc, 'span', { 'data-zoom-summary': '' });
    const zoomFieldTagEl = new MockEl(doc, 'span', { 'data-zoom-field-tag': '' });
    const zoomLiveEl = new MockEl(doc, 'span', { 'data-zoom-live': '' });
    const zoomI18nEl = new MockEl(doc, 'script', { 'data-search-zoom-i18n': '' });
    zoomI18nEl.textContent = JSON.stringify({
        title: ':field - Zoom',
        title_generic: 'Zoom',
        records_summary: 'Records :from-:to of :total',
        loading: 'Loading records...',
        empty: 'No matching records found.',
        error: 'Could not load values right now.',
        retry: 'Retry',
        clear_filters: 'Clear Filters',
        all_fields: 'All Fields (Keyword)',
    });
    zoomDialogEl.append(
        zoomTitleEl, zoomOkBtn, zoomCancelBtn, zoomCloseBtn, zoomRefreshBtn, zoomClearFiltersBtn,
        zoomGridWrap, zoomSummaryEl, zoomFieldTagEl, zoomLiveEl, zoomI18nEl,
    );

    doc.body.append(modalEl, searchDialogEl, zoomDialogEl);

    return {
        doc,
        modalEl,
        titleEl,
        searchDialogEl,
        searchOkBtn,
        radioListEl,
        textInputEl,
        zoomBtnEl,
        zoomDialogEl,
        zoomOkBtn,
        zoomCancelBtn,
        zoomTbodyEl,
        zoomSummaryEl,
    };
}

function flushMicrotasks() {
    return new Promise((r) => setTimeout(r, 0));
}

function withFakeWindow(winObj, fn) {
    const prevWin = globalThis.window;
    const prevFetch = globalThis.fetch;
    globalThis.window = winObj;
    globalThis.fetch = winObj?.fetch;
    return Promise.resolve()
        .then(fn)
        .finally(() => {
            globalThis.window = prevWin;
            globalThis.fetch = prevFetch;
        });
}

test('nested lookup Search Zoom returns valid rows[] (entity & export document lookup), honors per_page=50, and valid empty rows[] clears stale rows', async () => {
    const f = createLookupSearchDomFixture();
    const requestedUrls = [];

    const state = {
        url: '/ui/lookups/suppliers',
        context: 'local',
        valueKey: 'hash',
        exclude: 'exclHash',
        sortCol: 'name',
        sortDir: 'asc',
        columns: [
            { key: 'name', label: 'Supplier Name', filterable: true, filter_type: 'text' },
            { key: 'code', label: 'Code', filterable: true, filter_type: 'text' },
        ],
        rows: [
            { value: 'staleHash', label: 'Stale Parent Row', cells: { name: 'Stale Parent Row', code: 'STALE' } },
        ],
        filters: {},
        exactCols: new Set(),
        pendingOps: new Map(),
        lastSearchField: '__all__',
        search: '',
    };

    let responder = async () => ({
        ok: true,
        status: 200,
        json: async () => ({
            rows: [
                { value: 'h1', label: 'PT Alfa', cells: { name: 'PT Alfa', code: 'ALFA' } },
                { value: 'h2', label: 'PT Beta', cells: { name: 'PT Beta', code: 'BETA' } },
            ],
            pagination: { total: 2 },
        }),
    });

    await withFakeWindow({
        location: { origin: 'https://portal.test' },
        fetch: async (url, opts) => {
            requestedUrls.push({ url, opts });
            return responder(url, opts);
        },
    }, async () => {
        const ctrl = createLookupSearchController({
            modalEl: f.modalEl,
            searchDialogEl: f.searchDialogEl,
            titleEl: f.titleEl,
            state,
            i18n: { default_title: 'Browse' },
            renderHeader: () => {},
            syncToolbarAndStatus: () => {},
            reload: () => {},
        });

        ctrl.open();
        const nameRadio = f.radioListEl.querySelectorAll('input').find((r) => r.value === 'name');
        nameRadio.checked = true;
        f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: nameRadio });

        // Open nested Zoom
        f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
        await flushMicrotasks();

        assert.equal(requestedUrls.length, 1);
        const req = new URL(requestedUrls[0].url, 'https://portal.test');
        assert.equal(req.pathname, '/ui/lookups/suppliers');
        assert.equal(req.searchParams.get('per_page'), '50');
        assert.equal(req.searchParams.get('context'), 'local');
        assert.equal(req.searchParams.get('value_key'), 'hash');
        assert.equal(req.searchParams.get('exclude'), 'exclHash');

        assert.equal(f.zoomTbodyEl.children.length, 2);
        assert.equal(f.zoomSummaryEl.textContent, 'Records 1-2 of 2');
        assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'true');
        f.zoomTbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
        assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'false');
        f.zoomOkBtn.dispatchEvent({ type: 'click', bubbles: true });
        assert.equal(f.textInputEl.value, 'PT Alfa');

        // Switch to Export Document Lookup with valid empty rows[] -> must NOT display stale state.rows
        state.url = '/exports/document-lookup?export_key=purchasing.po';
        responder = async () => ({
            ok: true,
            status: 200,
            json: async () => ({ entity: 'export_documents', rows: [], pagination: { total: 0 } }),
        });

        f.textInputEl.value = '';
        f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
        await flushMicrotasks();

        assert.equal(f.zoomSummaryEl.textContent, 'Records 0-0 of 0');
        assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'true');
        assert.equal(f.zoomTbodyEl.querySelector('[data-zoom-state-action="retry"]'), null);
        assert.doesNotMatch(f.zoomTbodyEl.querySelector('.ui-lookup-modal__state')?.textContent || '', /Stale Parent Row/);
        f.zoomCancelBtn.dispatchEvent({ type: 'click', bubbles: true });

        ctrl.destroy();
    });
});

test('nested lookup Search Zoom rejects malformed HTTP 200 responses even when parent state.rows is populated, and recovers on Retry', async () => {
    const f = createLookupSearchDomFixture();
    const state = {
        url: '/ui/lookups/suppliers',
        context: 'all',
        valueKey: 'hash',
        exclude: '',
        sortCol: '',
        sortDir: 'asc',
        columns: [{ key: 'name', label: 'Supplier Name', filterable: true, filter_type: 'text' }],
        rows: [
            { value: 'stale1', label: 'STALE_SUPPLIER_DO_NOT_SHOW', cells: { name: 'STALE_SUPPLIER_DO_NOT_SHOW' } },
        ],
        filters: {},
        exactCols: new Set(),
        pendingOps: new Map(),
        lastSearchField: '__all__',
        search: '',
    };

    const malformedCases = [
        { name: 'corrupted JSON', responder: async () => ({ ok: true, status: 200, json: async () => { throw new SyntaxError('bad json'); } }) },
        { name: 'missing rows {}', responder: async () => ({ ok: true, status: 200, json: async () => ({}) }) },
        { name: 'AG Grid data[] key', responder: async () => ({ ok: true, status: 200, json: async () => ({ data: [{ cells: { name: 'Wrong Contract' } }] }) }) },
        { name: 'non-array rows (null)', responder: async () => ({ ok: true, status: 200, json: async () => ({ rows: null }) }) },
        { name: 'non-array rows (string)', responder: async () => ({ ok: true, status: 200, json: async () => ({ rows: 'oops' }) }) },
        { name: 'non-object row element [null]', responder: async () => ({ ok: true, status: 200, json: async () => ({ rows: [null] }) }) },
        { name: 'HTTP 500 server error', responder: async () => ({ ok: false, status: 500, json: async () => ({}) }) },
    ];

    for (const tc of malformedCases) {
        let attempt = 0;
        await withFakeWindow({
            location: { origin: 'https://portal.test' },
            fetch: async () => {
                attempt += 1;
                if (attempt === 1) return tc.responder();
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        rows: [{ value: 'ok1', label: 'PT Recovered', cells: { name: 'PT Recovered' } }],
                        pagination: { total: 1 },
                    }),
                };
            },
        }, async () => {
            const ctrl = createLookupSearchController({
                modalEl: f.modalEl,
                searchDialogEl: f.searchDialogEl,
                titleEl: f.titleEl,
                state,
                i18n: { default_title: 'Browse' },
                renderHeader: () => {},
                syncToolbarAndStatus: () => {},
                reload: () => {},
            });

            ctrl.open();
            const nameRadio = f.radioListEl.querySelectorAll('input').find((r) => r.value === 'name');
            nameRadio.checked = true;
            f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: nameRadio });

            f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
            await flushMicrotasks();

            const retryBtn = f.zoomTbodyEl.querySelector('[data-zoom-state-action="retry"]');
            assert.ok(retryBtn, `Case "${tc.name}" must render Retry instead of falling back to stale state.rows`);
            assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'true');
            const msg = f.zoomTbodyEl.querySelector('.ui-lookup-modal__state')?.textContent || '';
            assert.match(msg, /Could not load values right now\./);
            assert.doesNotMatch(msg, /STALE_SUPPLIER_DO_NOT_SHOW|Wrong Contract/);

            // Retry with valid rows[] succeeds
            retryBtn.dispatchEvent({ type: 'click', bubbles: true });
            await flushMicrotasks();
            assert.equal(f.zoomTbodyEl.querySelector('[data-zoom-state-action="retry"]'), null);
            assert.equal(f.zoomTbodyEl.children.length, 1);
            assert.equal(f.zoomSummaryEl.textContent, 'Records 1-1 of 1');
            assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'true');
            f.zoomTbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
            assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'false');
            f.zoomOkBtn.dispatchEvent({ type: 'click', bubbles: true });
            assert.equal(f.textInputEl.value, 'PT Recovered');

            f.textInputEl.value = '';
            ctrl.destroy();
        });
    }
});

test('nested lookup Search Zoom preserves local path (no URL), network fallback, 401/419 handoff, and discards stale responses', async () => {
    const f = createLookupSearchDomFixture();
    let fetchCalls = 0;

    // 1. Local path (empty url) reads state.rows without invoking fetch
    const localState = {
        url: '',
        context: 'all',
        valueKey: 'hash',
        exclude: '',
        sortCol: '',
        sortDir: 'asc',
        columns: [{ key: 'name', label: 'Name', filterable: true, filter_type: 'text' }],
        rows: [{ value: 'l1', label: 'Local Item', cells: { name: 'Local Item' } }],
        filters: {},
        exactCols: new Set(),
        pendingOps: new Map(),
        lastSearchField: '__all__',
        search: '',
    };

    await withFakeWindow({
        location: { origin: 'https://portal.test' },
        fetch: async () => { fetchCalls += 1; throw new Error('must not fetch'); },
    }, async () => {
        const ctrl = createLookupSearchController({
            modalEl: f.modalEl,
            searchDialogEl: f.searchDialogEl,
            titleEl: f.titleEl,
            state: localState,
            i18n: {},
            renderHeader: () => {},
            syncToolbarAndStatus: () => {},
            reload: () => {},
        });
        ctrl.open();
        f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
        await flushMicrotasks();
        assert.equal(fetchCalls, 0);
        assert.equal(f.zoomTbodyEl.children.length, 1);
        assert.equal(f.zoomSummaryEl.textContent, 'Records 1-1 of 1');
        f.zoomCancelBtn.dispatchEvent({ type: 'click', bubbles: true });
        ctrl.destroy();
    });

    // 2. Network error preserves existing fallback when state.rows is non-empty, and throws when empty
    const netState = { ...localState, url: '/ui/lookups/suppliers' };
    await withFakeWindow({
        location: { origin: 'https://portal.test' },
        fetch: async () => { throw new TypeError('Failed to fetch'); },
    }, async () => {
        const ctrl = createLookupSearchController({
            modalEl: f.modalEl,
            searchDialogEl: f.searchDialogEl,
            titleEl: f.titleEl,
            state: netState,
            i18n: {},
            renderHeader: () => {},
            syncToolbarAndStatus: () => {},
            reload: () => {},
        });
        ctrl.open();
        f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
        await flushMicrotasks();
        assert.equal(f.zoomTbodyEl.children.length, 1);
        assert.equal(f.zoomSummaryEl.textContent, 'Records 1-1 of 1');
        f.zoomCancelBtn.dispatchEvent({ type: 'click', bubbles: true });

        netState.rows = [];
        f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
        await flushMicrotasks();
        assert.ok(f.zoomTbodyEl.querySelector('[data-zoom-state-action="retry"]'));
        f.zoomCancelBtn.dispatchEvent({ type: 'click', bubbles: true });
        ctrl.destroy();
    });

    // 3. 401/419 session handoff aborts cleanly
    const handled = [];
    const sessionState = { ...localState, url: '/ui/lookups/suppliers' };
    await withFakeWindow({
        location: { origin: 'https://portal.test' },
        AdasiSessionSync: { handleActionResponse: (res) => handled.push(res.status) },
        fetch: async () => ({ ok: false, status: 401, json: async () => ({}) }),
    }, async () => {
        const ctrl = createLookupSearchController({
            modalEl: f.modalEl,
            searchDialogEl: f.searchDialogEl,
            titleEl: f.titleEl,
            state: sessionState,
            i18n: {},
            renderHeader: () => {},
            syncToolbarAndStatus: () => {},
            reload: () => {},
        });
        ctrl.open();
        f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
        await flushMicrotasks();
        assert.deepEqual(handled, [401]);
        assert.equal(f.zoomTbodyEl.querySelector('[data-zoom-state-action="retry"]'), null);
        f.zoomCancelBtn.dispatchEvent({ type: 'click', bubbles: true });
        ctrl.destroy();
    });

    // 4. Stale slow response resolving after reopen never overwrites fresh results
    let releaseFirst;
    let call = 0;
    const raceState = { ...localState, url: '/ui/lookups/suppliers', rows: [] };
    await withFakeWindow({
        location: { origin: 'https://portal.test' },
        fetch: () => {
            call += 1;
            if (call === 1) {
                return new Promise((resolve) => {
                    releaseFirst = () => resolve({
                        ok: true,
                        status: 200,
                        json: async () => ({ rows: [{ value: 'old', label: 'OLD_STALE', cells: { name: 'OLD_STALE' } }] }),
                    });
                });
            }
            return Promise.resolve({
                ok: true,
                status: 200,
                json: async () => ({ rows: [{ value: 'new', label: 'FRESH_RESULT', cells: { name: 'FRESH_RESULT' } }] }),
            });
        },
    }, async () => {
        const ctrl = createLookupSearchController({
            modalEl: f.modalEl,
            searchDialogEl: f.searchDialogEl,
            titleEl: f.titleEl,
            state: raceState,
            i18n: {},
            renderHeader: () => {},
            syncToolbarAndStatus: () => {},
            reload: () => {},
        });
        ctrl.open();
        f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
        f.zoomCancelBtn.dispatchEvent({ type: 'click', bubbles: true });

        // Reopen immediately -> triggers request #2
        f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
        await flushMicrotasks();
        assert.equal(f.zoomSummaryEl.textContent, 'Records 1-1 of 1');

        // Late resolution of request #1 must not overwrite fresh result
        releaseFirst();
        await flushMicrotasks();
        assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'true');
        f.zoomTbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
        assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'false');
        f.zoomOkBtn.dispatchEvent({ type: 'click', bubbles: true });
        assert.equal(f.textInputEl.value, 'FRESH_RESULT');
        ctrl.destroy();
    });

    // 5. Unsafe/cross-origin/backslash lookup URLs are refused without invoking fetch or falling back to stale state.rows
    let unsafeFetchCalled = false;
    for (const badUrl of ['https://evil.test/ui/lookups/suppliers', '/\\evil.test/ui/lookups/suppliers', 'javascript:alert(1)']) {
        const unsafeState = { ...localState, url: badUrl };
        await withFakeWindow({
            location: { origin: 'https://portal.test' },
            fetch: async () => { unsafeFetchCalled = true; return { ok: true, status: 200, json: async () => ({ rows: [] }) }; },
        }, async () => {
            const ctrl = createLookupSearchController({
                modalEl: f.modalEl,
                searchDialogEl: f.searchDialogEl,
                titleEl: f.titleEl,
                state: unsafeState,
                i18n: {},
                renderHeader: () => {},
                syncToolbarAndStatus: () => {},
                reload: () => {},
            });
            ctrl.open();
            f.zoomBtnEl.dispatchEvent({ type: 'click', bubbles: true });
            await flushMicrotasks();
            assert.equal(unsafeFetchCalled, false, `must not fetch ${badUrl}`);
            assert.ok(f.zoomTbodyEl.querySelector('[data-zoom-state-action="retry"]'), `must show Retry for ${badUrl}`);
            f.zoomCancelBtn.dispatchEvent({ type: 'click', bubbles: true });
            ctrl.destroy();
        });
    }
});
