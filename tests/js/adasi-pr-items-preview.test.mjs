import test from 'node:test';
import assert from 'node:assert/strict';
import { createPrItemsPreviewDrawer } from '../../resources/js/grid/adasi-pr-items-preview.js';

function createFakeDrawerDom() {
    class FakeEl {
        constructor(tagName, attrs = {}) {
            this.tagName = String(tagName).toUpperCase();
            this.attrs = new Map(Object.entries(attrs));
            this.children = [];
            this.listeners = new Map();
            this.className = '';
            this.textContent = '';
            this.hidden = false;
            this.open = false;
            this.isConnected = true;
            this.focused = false;
            this.classList = {
                toggle: (name, force) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    if (force) set.add(name); else set.delete(name);
                    this.className = [...set].join(' ');
                },
                contains: (name) => this.className.split(/\s+/).includes(name),
            };
        }
        setAttribute(k, v) { this.attrs.set(String(k), String(v)); }
        getAttribute(k) { return this.attrs.has(String(k)) ? this.attrs.get(String(k)) : null; }
        removeAttribute(k) { this.attrs.delete(String(k)); }
        appendChild(child) { this.children.push(child); return child; }
        replaceChildren(...nodes) { this.children = [...nodes]; }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(fn);
        }
        removeEventListener(type, fn) {
            const list = this.listeners.get(type);
            if (!list) return;
            this.listeners.set(type, list.filter((item) => item !== fn));
        }
        dispatch(type, evt = {}) {
            for (const fn of this.listeners.get(type) || []) fn(evt);
        }
        focus() { this.focused = true; }
        showModal() { this.open = true; }
        close() {
            this.open = false;
            this.dispatch('close', {});
        }
        findAll(predicate) {
            const out = [];
            const walk = (node) => {
                if (predicate(node)) out.push(node);
                for (const c of node.children) walk(c);
            };
            walk(this);
            return out;
        }
    }

    const slots = {
        '[data-pr-preview-title]': new FakeEl('h2'),
        '[data-pr-preview-subtitle]': new FakeEl('p'),
        '[data-pr-preview-status]': new FakeEl('div'),
        '[data-pr-preview-summary]': new FakeEl('div'),
        '[data-pr-preview-loading]': new FakeEl('div'),
        '[data-pr-preview-empty]': new FakeEl('div'),
        '[data-pr-preview-error]': new FakeEl('div'),
        '[data-pr-preview-error-message]': new FakeEl('p'),
        '[data-pr-preview-retry]': new FakeEl('button'),
        '[data-pr-preview-content]': new FakeEl('div'),
        '[data-pr-preview-detail-link]': new FakeEl('a'),
    };
    const closeBtn = new FakeEl('button');

    const dialog = new FakeEl('dialog', { 'data-pr-preview-grid-id': 'prGrid' });
    dialog.querySelector = (sel) => slots[sel] || null;
    dialog.querySelectorAll = (sel) => (sel === '[data-pr-preview-close]' ? [closeBtn] : []);

    const docListeners = new Map();
    const doc = {
        createElement: (tag) => new FakeEl(tag),
        querySelector: (sel) => {
            if (sel === 'script[data-adasi-grid-i18n]') {
                return { textContent: JSON.stringify({ pr_preview: { title: 'Requisition Items', summary_items: ':count items', summary_total_qty: 'Qty: :qty', summary_total_kg: 'Weight: :weight kg' } }) };
            }
            return null;
        },
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            const list = docListeners.get(type);
            if (!list) return;
            docListeners.set(type, list.filter((item) => item !== fn));
        },
        dispatch: (type, evt) => {
            for (const fn of docListeners.get(type) || []) fn(evt);
        },
    };

    return { FakeEl, dialog, slots, closeBtn, doc };
}

test('PR items preview drawer renders loaded items via pure DOM, escapes payloads as textContent, supports empty/error/retry, and aborts superseded requests', async () => {
    const { FakeEl, dialog, slots, closeBtn, doc } = createFakeDrawerDom();

    const signals = [];
    let fetchAttempt = 0;
    const fetchImpl = async (url, init) => {
        signals.push(init.signal);
        fetchAttempt += 1;

        if (url.includes('error-pr')) {
            return {
                ok: false,
                status: 500,
                json: async () => ({ message: 'Temporary preview error' }),
            };
        }

        if (url.includes('empty-pr')) {
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    pr_number: 'REQ/12/2026/EMPTY',
                    period_label: 'December 2026 (12/2026)',
                    creator_name: 'Buyer One',
                    status_label: 'Draft',
                    status_tone: 'neutral',
                    detail_url: '/purchasing/requisitions/empty-pr',
                    summary: { item_count: 0, total_qty_formatted: '0', total_weight_kg_formatted: '0' },
                    items: [],
                }),
            };
        }

        if (url.includes('slow-pr')) {
            return new Promise((_resolve, reject) => {
                init.signal.addEventListener('abort', () => {
                    const abortErr = new Error('Aborted');
                    abortErr.name = 'AbortError';
                    reject(abortErr);
                });
            });
        }

        return {
            ok: true,
            status: 200,
            json: async () => ({
                pr_number: 'REQ/12/2026/007',
                period_label: 'December 2026 (12/2026)',
                creator_name: 'Buyer One',
                status_label: 'Submitted',
                status_tone: 'info',
                detail_url: '/purchasing/requisitions/hash7',
                summary: { item_count: 1, total_qty_formatted: '5', total_weight_kg_formatted: '125.5' },
                items: [
                    {
                        line_no: 1,
                        material_name: 'SKD11 <script>alert(1)</script>',
                        hs_code: '7228.30.10',
                        shape_label: 'Flat',
                        dimension_label: '20 × 100 × 500',
                        quantity_formatted: '5',
                        unit_weight_kg_formatted: '25.1 kg',
                        total_weight_kg_formatted: '125.5 kg',
                        remark: 'Priority',
                    },
                ],
            }),
        };
    };

    const drawer = createPrItemsPreviewDrawer(dialog, { doc, win: { AbortController }, fetchImpl });
    const triggerEl = new FakeEl('button');

    // 1. Slow request is aborted when a new preview request arrives
    doc.dispatch('adasi:ag-grid:preview', { detail: { url: '/purchasing/requisitions/slow-pr/items-preview', gridId: 'prGrid', triggerEl } });
    assert.equal(dialog.open, true);
    assert.equal(signals[0].aborted, false);

    doc.dispatch('adasi:ag-grid:preview', { detail: { url: '/purchasing/requisitions/hash7/items-preview', gridId: 'prGrid', triggerEl } });
    assert.equal(signals[0].aborted, true);

    await new Promise((r) => setTimeout(r, 0));
    assert.equal(slots['[data-pr-preview-title]'].textContent, 'REQ/12/2026/007');
    assert.equal(slots['[data-pr-preview-content]'].hidden, false);
    assert.equal(slots['[data-pr-preview-detail-link]'].getAttribute('href'), '/purchasing/requisitions/hash7');

    const cells = slots['[data-pr-preview-content]'].findAll((n) => n.tagName === 'TD');
    assert.equal(cells.length, 8);
    assert.equal(cells[1].children[0].textContent, 'SKD11 <script>alert(1)</script>');
    assert.equal(cells[6].textContent, '125.5 kg');

    // 2. Empty state hides summary bar cleanly
    doc.dispatch('adasi:ag-grid:preview', { detail: { url: '/purchasing/requisitions/empty-pr/items-preview', gridId: 'prGrid' } });
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(slots['[data-pr-preview-empty]'].hidden, false);
    assert.equal(slots['[data-pr-preview-content]'].hidden, true);
    assert.equal(slots['[data-pr-preview-summary]'].hidden, true);

    // 3. Error state + Retry button preserves row header context & detail link
    const prevAttempts = fetchAttempt;
    const errorRowData = {
        meta: { mmt_ref: 'REQ/12/2026/ERR' },
        cells: {
            pr_number: { formatted: 'REQ/12/2026/ERR', href: '/purchasing/requisitions/err-hash' },
            period_name: { formatted: 'December 2026 (12/2026)' },
            creator_name: { formatted: 'Buyer Two' },
            status: { label: 'Submitted', tone: 'info' },
        },
    };
    doc.dispatch('adasi:ag-grid:preview', {
        detail: {
            url: '/purchasing/requisitions/error-pr/items-preview',
            gridId: 'prGrid',
            rowData: errorRowData,
        },
    });
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(slots['[data-pr-preview-error]'].hidden, false);
    assert.equal(slots['[data-pr-preview-error-message]'].textContent, 'Temporary preview error');
    assert.equal(slots['[data-pr-preview-title]'].textContent, 'REQ/12/2026/ERR');
    assert.equal(slots['[data-pr-preview-detail-link]'].getAttribute('href'), '/purchasing/requisitions/err-hash');
    slots['[data-pr-preview-retry]'].dispatch('click');
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(fetchAttempt, prevAttempts + 2);
    assert.equal(slots['[data-pr-preview-title]'].textContent, 'REQ/12/2026/ERR');
    assert.equal(slots['[data-pr-preview-subtitle]'].textContent, 'December 2026 (12/2026) • Buyer Two');
    assert.equal(slots['[data-pr-preview-detail-link]'].getAttribute('href'), '/purchasing/requisitions/err-hash');

    // 4. Close restores focus to triggerEl and resets dialog.returnValue
    drawer.open({ url: '/purchasing/requisitions/hash7/items-preview', triggerEl });
    await new Promise((r) => setTimeout(r, 0));
    dialog.returnValue = 'stale';
    closeBtn.dispatch('click');
    assert.equal(dialog.open, false);
    assert.equal(dialog.returnValue, '');
    assert.equal(triggerEl.focused, true);

    drawer.destroy();
});

test('PR items preview drawer hands 401/419 to AdasiSessionSync and rejects unsafe URLs', async () => {
    const { dialog, doc } = createFakeDrawerDom();
    let sessionSyncCalls = 0;
    let fetchCalls = 0;

    const drawer = createPrItemsPreviewDrawer(dialog, {
        doc,
        win: {
            AbortController,
            AdasiSessionSync: { handleActionResponse: () => { sessionSyncCalls += 1; } },
        },
        fetchImpl: async () => {
            fetchCalls += 1;
            return { ok: false, status: 419 };
        },
    });

    // Unsafe URL ignored completely
    drawer.open({ url: 'javascript:alert(1)' });
    assert.equal(dialog.open, false);
    assert.equal(fetchCalls, 0);

    // 419 closes drawer and invokes AdasiSessionSync
    drawer.open({ url: '/purchasing/requisitions/hash7/items-preview' });
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(sessionSyncCalls, 1);
    assert.equal(dialog.open, false);

    drawer.destroy();
});
