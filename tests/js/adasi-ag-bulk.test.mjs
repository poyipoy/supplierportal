import test from 'node:test';
import assert from 'node:assert/strict';
import {
    applyRangeSelection,
    buildBulkRowSelectionConfig,
    computeSelectionSummary,
    createGridBulkController,
    createOrderQtyCellElement,
    formatBulkTotalText,
    sumExactDecimalStrings,
} from '../../resources/js/grid/adasi-ag-bulk.js';
import {
    bindBulkFormSubmission,
    bindDrpTransferExport,
} from '../../resources/js/grid/adasi-ag-bulk-actions.js';

function createFakeDom() {
    class FakeEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.bubbles = Boolean(init.bubbles);
            this.cancelable = Boolean(init.cancelable);
            this.detail = init.detail;
            this.defaultPrevented = false;
            this.propagationStopped = false;
        }
        preventDefault() {
            if (this.cancelable) this.defaultPrevented = true;
        }
        stopPropagation() {
            this.propagationStopped = true;
        }
    }

    class FakeElement {
        constructor(tagName) {
            this.tagName = String(tagName).toUpperCase();
            this.attrs = new Map();
            this.dataset = {};
            this.children = [];
            this.parentNode = null;
            this.listeners = new Map();
            this.className = '';
            this.textContent = '';
            this.value = '';
            this.name = '';
            this.type = '';
            this.id = '';
            this.disabled = false;
            this.checked = false;
            this.hidden = false;
            this.isConnected = true;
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
                contains: (name) => this.className.split(/\s+/).includes(name),
            };
        }
        setAttribute(k, v) {
            const key = String(k);
            const val = String(v);
            this.attrs.set(key, val);
            if (key === 'name') this.name = val;
            if (key === 'type') this.type = val;
            if (key === 'id') this.id = val;
            if (key === 'value') this.value = val;
            if (key === 'hidden') this.hidden = true;
        }
        getAttribute(k) {
            const key = String(k);
            if (key === 'name' && this.name) return this.name;
            if (key === 'type' && this.type) return this.type;
            return this.attrs.has(key) ? this.attrs.get(key) : null;
        }
        hasAttribute(k) { return this.attrs.has(String(k)); }
        removeAttribute(k) {
            const key = String(k);
            this.attrs.delete(key);
            if (key === 'hidden') this.hidden = false;
        }
        appendChild(child) {
            child.parentNode = this;
            this.children.push(child);
            return child;
        }
        remove() {
            if (!this.parentNode) return;
            const idx = this.parentNode.children.indexOf(this);
            if (idx !== -1) this.parentNode.children.splice(idx, 1);
            this.parentNode = null;
        }
        contains(node) {
            let cur = node;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(fn);
        }
        removeEventListener(type, fn) {
            const arr = this.listeners.get(type) || [];
            this.listeners.set(type, arr.filter((f) => f !== fn));
        }
        dispatchEvent(evt) {
            for (const fn of [...(this.listeners.get(evt.type) || [])]) fn(evt);
            return !evt.defaultPrevented;
        }
        matchesSelector(selector) {
            const sel = selector.trim();
            if (sel === '[data-adasi-grid-bulk-bar]') return this.hasAttribute('data-adasi-grid-bulk-bar');
            if (sel === 'input[data-adasi-bulk-generated="1"]') {
                return this.tagName === 'INPUT' && this.getAttribute('data-adasi-bulk-generated') === '1';
            }
            if (sel === 'button, input:not([type="hidden"]), select, textarea') {
                return ['BUTTON', 'SELECT', 'TEXTAREA'].includes(this.tagName)
                    || (this.tagName === 'INPUT' && this.type !== 'hidden');
            }
            if (sel === 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]), select, textarea') {
                return ['SELECT', 'TEXTAREA'].includes(this.tagName)
                    || (this.tagName === 'INPUT' && !['hidden', 'submit', 'button'].includes(this.type));
            }
            if (sel === '.ag-row[row-index]') return this.classList.contains('ag-row') && this.hasAttribute('row-index');
            if (sel === '[data-order-qty-control]') return this.hasAttribute('data-order-qty-control');
            return false;
        }
        closest(selector) {
            const parts = selector.split(',').map((s) => s.trim());
            let cur = this;
            while (cur) {
                for (const part of parts) {
                    if (cur.matchesSelector(part)) return cur;
                    if (part.startsWith('.') && cur.classList.contains(part.slice(1))) return cur;
                }
                cur = cur.parentNode;
            }
            return null;
        }
        querySelectorAll(selector) {
            const out = [];
            const walk = (node) => {
                for (const child of node.children) {
                    if (child.matchesSelector(selector)) out.push(child);
                    walk(child);
                }
            };
            walk(this);
            return out;
        }
        querySelector(selector) {
            return this.querySelectorAll(selector)[0] || null;
        }
    }

    const metaTokens = { csrf: 'rotated-csrf-token-wave2b' };
    const doc = {
        createElement: (tag) => new FakeElement(tag),
        querySelector: (sel) => (sel === 'meta[name="csrf-token"]' ? { getAttribute: () => metaTokens.csrf } : null),
        body: new FakeElement('body'),
    };

    return { doc, FakeElement, FakeEvent, metaTokens };
}

function createFakeGridApi(rows) {
    const nodes = rows.map((row, idx) => ({
        rowIndex: idx,
        rowPinned: row.rowPinned || null,
        selectable: row.meta?.selectable !== false,
        data: row,
        _selected: false,
        isSelected() { return this._selected; },
        setSelected(val) {
            if (!this.selectable || this.rowPinned) return;
            this._selected = Boolean(val);
        },
    }));

    return {
        nodes,
        getDisplayedRowAtIndex: (idx) => nodes[idx] || null,
        getSelectedRows: () => nodes.filter((n) => n._selected).map((n) => n.data),
        deselectAll: () => nodes.forEach((n) => { n._selected = false; }),
    };
}

test('sumExactDecimalStrings and computeSelectionSummary use exact BigInt math with mixed-currency guard', () => {
    assert.equal(sumExactDecimalStrings(['0.10', '0.20'], 2), '0.30');
    assert.equal(
        sumExactDecimalStrings(['9007199254740993.25', '1000000000000000.75'], 2),
        '10007199254740994.00',
        'Large monetary strings must never drift past IEEE-754 MAX_SAFE_INTEGER',
    );

    const sameCurrency = computeSelectionSummary([
        { id: 'h1', meta: { amount_raw: '1250000.50', currency: 'IDR', weight_raw: '10.1250' } },
        { id: 'h2', meta: { amount_raw: '749999.50', currency: 'IDR', weight_raw: '5.3750' } },
        { id: '__adasi_totals__', meta: { amount_raw: '9999999.00', currency: 'IDR' } },
    ]);
    assert.equal(sameCurrency.count, 2);
    assert.deepEqual(sameCurrency.selectedIds, ['h1', 'h2']);
    assert.equal(sameCurrency.selectedTotalRaw, '2000000.00');
    assert.equal(sameCurrency.selectedCurrency, 'IDR');
    assert.equal(sameCurrency.mixedCurrencies, false);
    assert.equal(sameCurrency.selectedWeightRaw, '15.5000');
    assert.equal(formatBulkTotalText(sameCurrency, {}), 'Total: Rp 2.000.000');

    const mixed = computeSelectionSummary([
        { id: 'h1', meta: { amount_raw: '100.00', currency: 'USD' } },
        { id: 'h2', meta: { amount_raw: '200.00', currency: 'EUR' } },
    ]);
    assert.equal(mixed.mixedCurrencies, true);
    assert.equal(mixed.selectedTotalRaw, null);
    assert.equal(mixed.selectedCurrency, null);
    assert.equal(formatBulkTotalText(mixed, { selection: { mixed_currencies: 'Mata uang campuran' } }), 'Mata uang campuran');
});

test('buildBulkRowSelectionConfig and applyRangeSelection respect currentPage and non-selectable rows', () => {
    const cfg = buildBulkRowSelectionConfig();
    assert.equal(cfg.mode, 'multiRow');
    assert.equal(cfg.selectAll, 'currentPage');
    assert.equal(cfg.headerCheckbox, true);
    assert.equal(cfg.enableClickSelection, false);
    assert.equal(cfg.isRowSelectable({ data: { meta: { selectable: false } } }), false);
    assert.equal(cfg.isRowSelectable({ data: { meta: { selectable: true } } }), true);

    const api = createFakeGridApi([
        { id: 'r0', meta: { selectable: true } },
        { id: 'r1', meta: { selectable: false } },
        { id: 'r2', meta: { selectable: true } },
        { id: 'r3', meta: { selectable: true } },
        { id: 'r4', rowPinned: 'bottom', meta: { selectable: false } },
    ]);

    const changed = applyRangeSelection(api, 0, 4, true);
    assert.equal(changed, 3);
    assert.deepEqual(api.getSelectedRows().map((r) => r.id), ['r0', 'r2', 'r3']);
});

test('createGridBulkController supports Shift+Click range, Shift+Space range, busy lock restoration, and reload reset', () => {
    const { FakeElement, FakeEvent } = createFakeDom();
    const container = new FakeElement('section');
    const viewport = new FakeElement('div');
    const bulkBar = new FakeElement('div');
    bulkBar.setAttribute('data-adasi-grid-bulk-bar', '1');
    const bulkCount = new FakeElement('span');
    const bulkTotal = new FakeElement('span');
    const activeBtn = new FakeElement('button');
    const preDisabledBtn = new FakeElement('button');
    preDisabledBtn.disabled = true;
    bulkBar.appendChild(activeBtn);
    bulkBar.appendChild(preDisabledBtn);
    container.appendChild(bulkBar);
    container.appendChild(viewport);

    const api = createFakeGridApi([
        { id: 'a', meta: { selectable: true, amount_raw: '1000.00', currency: 'IDR' } },
        { id: 'b', meta: { selectable: true, amount_raw: '2000.00', currency: 'IDR' } },
        { id: 'c', meta: { selectable: false, amount_raw: '9999.00', currency: 'IDR' } },
        { id: 'd', meta: { selectable: true, amount_raw: '3000.00', currency: 'IDR' } },
    ]);

    const events = [];
    container.addEventListener('adasi:ag-grid:selection-change', (evt) => events.push(evt.detail));

    const ctrl = createGridBulkController({
        container,
        viewportEl: viewport,
        gridId: 'testBulkGrid',
        bulkBarEl: bulkBar,
        bulkCountEl: bulkCount,
        bulkTotalEl: bulkTotal,
        getGridApi: () => api,
        win: { CustomEvent: FakeEvent },
    });

    // Anchor row 0 via checkbox click
    api.nodes[0].setSelected(true);
    ctrl.handleRowSelected({ api, node: api.nodes[0], rowIndex: 0, source: 'checkboxSelected', event: { shiftKey: false } });

    // Shift+Click row 3 -> selects 0, 1, 3 (skips non-selectable row 2)
    api.nodes[3].setSelected(true);
    ctrl.handleRowSelected({ api, node: api.nodes[3], rowIndex: 3, source: 'checkboxSelected', event: { shiftKey: true } });

    const summary = ctrl.sync({ emitEvent: true });
    assert.deepEqual(summary.selectedIds, ['a', 'b', 'd']);
    assert.equal(summary.selectedTotalRaw, '6000.00');
    assert.equal(bulkBar.hidden, false);
    assert.equal(bulkTotal.textContent, 'Total: Rp 6.000');
    assert.equal(events.at(-1).count, 3);

    // Shift+Space keyboard range deselect from anchor 3 back to row 1
    const rowEl = new FakeElement('div');
    rowEl.classList.add('ag-row');
    rowEl.setAttribute('row-index', '1');
    const cellEl = new FakeElement('div');
    rowEl.appendChild(cellEl);
    viewport.appendChild(rowEl);
    const keyEvt = { key: ' ', shiftKey: true, target: cellEl, preventDefault() { this.defaultPrevented = true; } };
    viewport.dispatchEvent({ ...keyEvt, type: 'keydown' });
    assert.deepEqual(api.getSelectedRows().map((r) => r.id), ['a']);

    // Idempotent busy lock & exact disabled-state restoration
    assert.equal(ctrl.setBulkBusy(true), true);
    assert.equal(ctrl.setBulkBusy(true), false, 'Second concurrent busy lock must fail closed');
    assert.equal(bulkBar.getAttribute('aria-busy'), 'true');
    assert.equal(activeBtn.disabled, true);
    assert.equal(preDisabledBtn.disabled, true);

    ctrl.setBulkBusy(false);
    assert.equal(bulkBar.hasAttribute('aria-busy'), false);
    assert.equal(activeBtn.disabled, false);
    assert.equal(preDisabledBtn.disabled, true, 'Previously disabled controls must remain disabled');

    // Data reload clears selection and emits empty selection event
    ctrl.resetOnDataReload();
    assert.equal(api.getSelectedRows().length, 0);
    assert.equal(events.at(-1).count, 0);
    assert.equal(bulkBar.hidden, true);
    ctrl.destroy();
});

test('createOrderQtyCellElement renders pure DOM controls, live delta, accept_spec, and dispatches change event', () => {
    const { doc, FakeElement, FakeEvent } = createFakeDom();
    const hostEl = new FakeElement('section');
    const changes = [];
    hostEl.addEventListener('adasi:ag-grid:order-qty-change', (evt) => changes.push(evt.detail));

    const cell = {
        type: 'order_qty',
        pr_item_id: 42,
        material: 'Steel Plate',
        requested: 10,
        offered: 12,
        value: 10,
        hint_template: 'Req 10 / Off 12 (Δ __DELTA__)',
        spec_different: true,
        spec_accepted: false,
        accept_spec_label: 'Accept offered spec',
        accept_spec_detail: 'Req 10mm vs Off 12mm',
    };

    const { el } = createOrderQtyCellElement({
        cell,
        rowData: { id: 'awHash42' },
        hostEl,
        gridId: 'consolidateAwardsGrid',
        doc,
        win: { CustomEvent: FakeEvent },
    });

    const input = el.children[0];
    const hint = el.children[1];
    const specLabel = el.children[2];
    const specCheck = specLabel.children[0];

    assert.equal(input.tagName, 'INPUT');
    assert.equal(input.getAttribute('max'), '12');
    assert.equal(hint.textContent, 'Req 10 / Off 12 (Δ 0)');

    input.value = '12';
    input.dispatchEvent(new FakeEvent('input'));
    assert.equal(hint.textContent, 'Req 10 / Off 12 (Δ +2)');
    assert.equal(changes.at(-1).orderQty, '12');
    assert.equal(changes.at(-1).acceptSpec, false);

    specCheck.checked = true;
    specCheck.dispatchEvent(new FakeEvent('change'));
    assert.equal(changes.at(-1).acceptSpec, true);

    // Persisted state survives cell re-render
    const rerendered = createOrderQtyCellElement({
        cell,
        rowData: { id: 'awHash42' },
        hostEl,
        gridId: 'consolidateAwardsGrid',
        doc,
        win: { CustomEvent: FakeEvent },
    });
    assert.equal(rerendered.el.children[0].value, '12');
    assert.equal(rerendered.el.children[2].children[0].checked, true);
});

test('bindDrpTransferExport handles CSRF, 419 session sync, single-flight lock, and localStorage pending job', async () => {
    const { doc, FakeElement, FakeEvent } = createFakeDom();
    const gridEl = new FakeElement('section');
    const btn = new FakeElement('button');
    let busy = false;
    let reloaded = false;
    let cleared = false;
    const storageMap = new Map();
    const sessionExpiredCalls = [];
    const toasts = [];
    const fetchCalls = [];

    const controller = {
        getSelectedRows: () => [{ id: 'batchHash1' }, { id: 'batchHash2' }],
        registerBulkBusyControl: () => () => {},
        isBulkBusy: () => busy,
        setBulkBusy: (val) => {
            if (val && busy) return false;
            busy = Boolean(val);
            return true;
        },
        clearSelection: () => { cleared = true; },
        reload: () => { reloaded = true; },
    };

    const win = {
        CustomEvent: FakeEvent,
        AdasiAlert: { confirm: async () => ({ isConfirmed: true }) },
        AdasiToast: {
            success: (msg) => toasts.push(['success', msg]),
            error: (msg) => toasts.push(['error', msg]),
        },
        AdasiSessionSync: { handleActionResponse: (res) => sessionExpiredCalls.push(res.status) },
        localStorage: {
            getItem: (k) => storageMap.get(k) ?? null,
            setItem: (k, v) => storageMap.set(k, v),
        },
    };

    const cleanup = bindDrpTransferExport({
        gridEl,
        controller,
        buttonEl: btn,
        endpointUrl: '/finance/drp/export-transfer',
        doc,
        win,
        fetchImpl: async (url, init) => {
            fetchCalls.push({ url, init });
            return {
                ok: true,
                status: 202,
                json: async () => ({
                    message: 'Queued',
                    export_job_id: 'expHash99',
                    exports_url: '/exports',
                    cancel_url: '/exports/expHash99/cancel',
                }),
            };
        },
    });

    btn.dispatchEvent(new FakeEvent('click'));
    await new Promise((r) => setTimeout(r, 20));

    assert.equal(fetchCalls.length, 1);
    assert.equal(fetchCalls[0].init.headers['X-CSRF-TOKEN'], 'rotated-csrf-token-wave2b');
    assert.deepEqual(JSON.parse(fetchCalls[0].init.body), { batch_ids: ['batchHash1', 'batchHash2'] });
    assert.equal(cleared, true);
    assert.equal(reloaded, true);
    assert.equal(toasts[0][0], 'success');
    const savedJobs = JSON.parse(storageMap.get('adasi:pending-export-jobs:v1'));
    assert.equal(savedJobs[0].exportJobId, 'expHash99');
    cleanup();

    // Verify 419 handoff to AdasiSessionSync
    const btn419 = new FakeElement('button');
    const cleanup419 = bindDrpTransferExport({
        gridEl,
        controller,
        buttonEl: btn419,
        endpointUrl: '/finance/drp/export-transfer',
        doc,
        win,
        fetchImpl: async () => ({ ok: false, status: 419, json: async () => ({}) }),
    });
    btn419.dispatchEvent(new FakeEvent('click'));
    await new Promise((r) => setTimeout(r, 20));
    assert.deepEqual(sessionExpiredCalls, [419]);
    cleanup419();
});

test('bindBulkFormSubmission injects hidden IDs, mirrors notes before busy-lock, and blocks empty/double submit', () => {
    const { doc, FakeElement, FakeEvent } = createFakeDom();
    const gridEl = new FakeElement('section');
    const bulkBar = new FakeElement('div');
    bulkBar.setAttribute('data-adasi-grid-bulk-bar', '1');
    const formEl = new FakeElement('form');
    const notesInput = new FakeElement('input');
    notesInput.setAttribute('type', 'text');
    notesInput.setAttribute('name', 'notes');
    notesInput.value = 'Priority payment';
    const submitBtn = new FakeElement('button');
    formEl.appendChild(notesInput);
    formEl.appendChild(submitBtn);
    bulkBar.appendChild(formEl);
    gridEl.appendChild(bulkBar);

    let selected = [];
    let busy = false;
    const controller = {
        getSelectedRows: () => selected,
        registerBulkBusyControl: () => () => {},
        isBulkBusy: () => busy,
        setBulkBusy: (val) => { busy = Boolean(val); return true; },
    };

    const warnings = [];
    const cleanup = bindBulkFormSubmission({
        gridEl,
        controller,
        formEl,
        inputName: 'invoice_ids[]',
        submitBtnEl: submitBtn,
        emptyMessage: 'Select a row',
        extraHiddenBuilder: (rows, appendHidden) => appendHidden('extra_count', rows.length),
        doc,
        win: { AdasiToast: { warning: (m) => warnings.push(m) } },
    });

    // Empty submit prevented with warning
    const emptySubmit = new FakeEvent('submit', { cancelable: true });
    formEl.dispatchEvent(emptySubmit);
    assert.equal(emptySubmit.defaultPrevented, true);
    assert.deepEqual(warnings, ['Select a row']);

    // Populated submit injects Hashid hidden inputs + mirrored notes + extra hidden + engages busy lock
    selected = [{ id: 'invHash1' }, { id: 'invHash2' }];
    const realSubmit = new FakeEvent('submit', { cancelable: true });
    formEl.dispatchEvent(realSubmit);
    assert.equal(realSubmit.defaultPrevented, false);
    assert.equal(busy, true);

    const hiddenInputs = formEl.querySelectorAll('input[data-adasi-bulk-generated="1"]');
    const pairs = hiddenInputs.map((i) => [i.name, i.value]);
    assert.deepEqual(pairs, [
        ['invoice_ids[]', 'invHash1'],
        ['invoice_ids[]', 'invHash2'],
        ['notes', 'Priority payment'],
        ['extra_count', '2'],
    ]);

    // Second submit while busy is prevented (idempotent lock)
    const doubleSubmit = new FakeEvent('submit', { cancelable: true });
    formEl.dispatchEvent(doubleSubmit);
    assert.equal(doubleSubmit.defaultPrevented, true);
    cleanup();
});
