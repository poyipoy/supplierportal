import test from 'node:test';
import assert from 'node:assert/strict';
import {
    buildContextualActionLabel,
    executeMutatingGridAction,
    isSafeGridUrl,
    normalizeStatusTone,
    renderTypedCellElement,
} from '../../resources/js/grid/adasi-ag-renderers.js';

function createFakeDom() {
    class FakeElement {
        constructor(tagName) {
            this.tagName = String(tagName).toUpperCase();
            this.attrs = new Map();
            this.children = [];
            this.parentNode = null;
            this.listeners = new Map();
            this.className = '';
            this.textContent = '';
            this.disabled = false;
            this.type = '';
            this.id = '';
            this.isConnected = true;
            this.classList = {
                add: (...names) => {
                    const current = new Set(this.className.split(/\s+/).filter(Boolean));
                    names.forEach((n) => current.add(n));
                    this.className = [...current].join(' ');
                },
                remove: (...names) => {
                    const current = new Set(this.className.split(/\s+/).filter(Boolean));
                    names.forEach((n) => current.delete(n));
                    this.className = [...current].join(' ');
                },
                contains: (name) => this.className.split(/\s+/).includes(name),
            };
        }
        setAttribute(k, v) { this.attrs.set(String(k), String(v)); }
        getAttribute(k) { return this.attrs.has(String(k)) ? this.attrs.get(String(k)) : null; }
        hasAttribute(k) { return this.attrs.has(String(k)); }
        removeAttribute(k) { this.attrs.delete(String(k)); }
        appendChild(child) { child.parentNode = this; this.children.push(child); return child; }
        closest(selector) {
            let cur = this;
            const attrMatch = selector.match(/^\[([^=\]]+)\]$/);
            while (cur) {
                if (attrMatch && cur.hasAttribute(attrMatch[1])) return cur;
                cur = cur.parentNode;
            }
            return null;
        }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(fn);
        }
        click() {
            const event = { preventDefault() {}, stopPropagation() {}, defaultPrevented: false, button: 0 };
            for (const fn of this.listeners.get('click') || []) fn(event);
        }
        cloneNode() {
            const copy = new FakeElement(this.tagName);
            copy.className = this.className;
            copy.textContent = this.textContent;
            for (const [k, v] of this.attrs.entries()) copy.setAttribute(k, v);
            return copy;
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

    const icons = new Map();
    for (const name of ['circle', 'info', 'circle-check', 'triangle-alert', 'circle-x', 'more-vertical', 'panel-right', 'truck', 'minus', 'trash-2', 'list', 'send']) {
        const svg = new FakeElement('svg');
        svg.setAttribute('data-icon-name', name);
        icons.set(name, { content: { firstElementChild: svg } });
    }

    const metaTokens = { csrf: 'rotated-csrf-token-999' };

    const doc = {
        createElement: (tag) => new FakeElement(tag),
        querySelector: (selector) => {
            if (selector === 'meta[name="csrf-token"]') {
                return { getAttribute: () => metaTokens.csrf };
            }
            const iconMatch = selector.match(/^template\[data-adasi-grid-icon="([^"]+)"\]$/);
            if (iconMatch) return icons.get(iconMatch[1]) || null;
            return null;
        },
    };

    return { doc, metaTokens };
}

test('isSafeGridUrl mirrors App\\Support\\Grid\\GridUrl and rejects XSS/obfuscated schemes', () => {
    const safeUrls = [
        '/purchasing/purchase-orders/x8kP2m',
        '/context-panel/purchase-order/x8kP2m?tab=items',
        'https://portal.adasi.co.id/purchasing/po/abc',
        'http://localhost:8000/grid/data?page=2',
    ];
    for (const url of safeUrls) {
        assert.equal(isSafeGridUrl(url), true, `Expected safe URL: ${url}`);
    }

    const unsafeUrls = [
        '',
        '   ',
        null,
        undefined,
        'javascript:alert(1)',
        'JAVASCRIPT:alert(1)',
        'java\tscript:alert(1)',
        'java\nscript:alert(1)',
        'data:text/html,<script>alert(1)</script>',
        'vbscript:msgbox(1)',
        'file:///etc/passwd',
        '//evil.example.com/phish',
        '/\\evil.example.com/phish',
        'https://trusted.com@evil.example.com/steal',
        'https://user:pass@example.com/x',
        '/path/with space',
        '/path/with\u0000null',
        '/path/with\u200Bzero-width',
        'ftp://example.com/file',
    ];
    for (const url of unsafeUrls) {
        assert.equal(isSafeGridUrl(url), false, `Expected unsafe URL rejected: ${String(url)}`);
    }
});

test('renderTypedCellElement renders all PR-03 cell types via pure DOM with full text & overflow tooltip', () => {
    const { doc } = createFakeDom();

    // 1. Text cell with long text and subtitle — NEVER sliced in JS
    const longName = 'PT Astra Daido Steel Indonesia — High Carbon Special Tool Steel Division Extended Name';
    const textCell = renderTypedCellElement({
        type: 'text',
        cell: { type: 'text', raw: longName, formatted: longName, subtitle: 'Import Division' },
        doc,
    }).el;
    const textSpans = textCell.findAll((n) => n.tagName === 'SPAN');
    assert.equal(textSpans[0].textContent, longName);
    assert.equal(textSpans[0].getAttribute('data-ui-tooltip'), longName);
    assert.equal(textSpans[0].getAttribute('data-ui-tooltip-when'), 'overflow');
    assert.equal(textSpans[1].textContent, 'Import Division');

    // 2. Link cell — safe URL renders <a>; unsafe URL degrades to plain <span> (zero href!)
    const safeLink = renderTypedCellElement({
        type: 'link',
        cell: { type: 'link', raw: 'PO/2026/001', formatted: 'PO/2026/001', href: '/purchasing/po/hash1', target: '_blank' },
        doc,
    }).el;
    const anchor = safeLink.findAll((n) => n.tagName === 'A')[0];
    assert.ok(anchor);
    assert.equal(anchor.getAttribute('href'), '/purchasing/po/hash1');
    assert.equal(anchor.getAttribute('rel'), 'noopener noreferrer');

    const unsafeLink = renderTypedCellElement({
        type: 'link',
        cell: { type: 'link', raw: 'XSS', formatted: 'Click me', href: 'javascript:alert(1)' },
        doc,
    }).el;
    assert.equal(unsafeLink.findAll((n) => n.tagName === 'A').length, 0);
    assert.equal(unsafeLink.findAll((n) => n.tagName === 'SPAN')[0].textContent, 'Click me');

    // 3. Status cell — .ui-status-chip + normalized tone + cloned Lucide SVG (non-color cue)
    const statusEl = renderTypedCellElement({
        type: 'status',
        cell: { type: 'status', raw: 'active', label: 'Active', tone: 'primary', icon: 'truck' },
        doc,
    }).el;
    const chip = statusEl.findAll((n) => n.classList.contains('ui-status-chip'))[0];
    assert.ok(chip.classList.contains('ui-status-chip--info'));
    assert.equal(chip.findAll((n) => n.tagName === 'SVG')[0].getAttribute('data-icon-name'), 'truck');
    assert.equal(normalizeStatusTone('danger'), 'error');
    assert.equal(normalizeStatusTone('unknown'), 'neutral');

    // 4. Money cell — tabular nums + unavailable exchange rate uses full-contrast class, not opacity
    const unavailableMoney = renderTypedCellElement({
        type: 'money',
        cell: { type: 'money', raw: null, formatted: '—', unavailable: true },
        i18n: { states: { rate_unavailable: 'Exchange rate unavailable' } },
        doc,
    }).el;
    assert.ok(unavailableMoney.classList.contains('ui-tabular-nums'));
    assert.ok(unavailableMoney.classList.contains('ui-ag-cell--numeric'));
    const moneySpan = unavailableMoney.findAll((n) => n.tagName === 'SPAN')[0];
    assert.ok(moneySpan.classList.contains('ui-ag-cell--unavailable'));
    assert.equal(moneySpan.textContent, '—');
    assert.equal(moneySpan.getAttribute('data-ui-tooltip'), 'Exchange rate unavailable');

    // 5. DateTime cell — appends timezone label cleanly
    const dtEl = renderTypedCellElement({
        type: 'datetime',
        cell: { type: 'datetime', raw: '2026-12-06T03:00:00Z', formatted: '06 Dec 2026 10:00', tz: 'WIB' },
        doc,
    }).el;
    assert.equal(dtEl.findAll((n) => n.tagName === 'SPAN')[0].textContent, '06 Dec 2026 10:00 WIB');

    // 6. BadgeList & Boolean cells
    const badgesEl = renderTypedCellElement({
        type: 'badge_list',
        cell: { type: 'badge_list', items: [{ label: 'Invoice', tone: 'success' }, { label: 'BL', tone: 'warning' }] },
        doc,
    }).el;
    assert.equal(badgesEl.findAll((n) => n.classList.contains('ui-status-chip')).length, 2);

    const boolEl = renderTypedCellElement({
        type: 'boolean',
        cell: { type: 'boolean', raw: true, formatted: 'Yes' },
        doc,
    }).el;
    assert.equal(boolEl.findAll((n) => n.classList.contains('ui-status-chip--success')).length, 1);
});

test('actions cell uses Top-Layer Popover API, enforces WCAG 2.5.3 Label in Name, and handles empty actions', () => {
    const { doc } = createFakeDom();

    // Empty actions (permission-restricted row)
    const emptyActions = renderTypedCellElement({
        type: 'actions',
        rowData: { id: 'r0', cells: {}, meta: {}, actions: [] },
        doc,
    }).el;
    assert.equal(emptyActions.findAll((n) => n.tagName === 'BUTTON').length, 0);
    assert.equal(emptyActions.findAll((n) => n.tagName === 'SPAN')[0].textContent, '—');

    // Primary visible + secondary & smart panel inside popover="auto" menu
    const rowData = {
        id: 'po-hash-1',
        cells: { po_number: { type: 'link', formatted: 'PO/2026/0142' } },
        meta: { mmt_ref: 'PO/2026/0142', smart_panel_url: '/context-panel/purchase-order/po-hash-1' },
        actions: [
            { key: 'view', label: 'Detail', url: '/purchasing/po/po-hash-1', method: 'GET', primary: true },
            { key: 'cancel', label: 'Cancel PO', url: '/purchasing/po/po-hash-1/cancel', method: 'POST', tone: 'danger', confirm: true },
            { key: 'evil', label: 'XSS', url: 'javascript:alert(1)', method: 'GET' },
        ],
    };

    const { el } = renderTypedCellElement({ type: 'actions', rowData, gridId: 'poGrid', doc });

    // Primary GET link visible with WCAG 2.5.3 Label in Name
    const primaryLink = el.findAll((n) => n.tagName === 'A')[0];
    assert.ok(primaryLink);
    assert.equal(primaryLink.getAttribute('aria-label'), 'Detail — PO/2026/0142');
    assert.ok(primaryLink.getAttribute('aria-label').startsWith('Detail'));

    // Kebab trigger uses Popover API + AdasiDropdown attributes
    const kebabBtn = el.findAll((n) => n.getAttribute('data-ui-dropdown-trigger') === 'true')[0];
    assert.ok(kebabBtn);
    const menuId = kebabBtn.getAttribute('popovertarget');
    assert.ok(menuId);
    assert.equal(kebabBtn.getAttribute('aria-controls'), menuId);

    const menu = el.findAll((n) => n.id === menuId)[0];
    assert.ok(menu);
    assert.equal(menu.getAttribute('popover'), 'auto');
    assert.equal(menu.getAttribute('data-ui-dropdown-menu'), 'true');
    assert.equal(menu.getAttribute('role'), 'menu');

    // Unsafe javascript: action was filtered out; Cancel PO + Smart Panel are present
    const menuItems = menu.findAll((n) => n.getAttribute('role') === 'menuitem');
    assert.equal(menuItems.length, 2);
    assert.equal(menuItems[0].getAttribute('aria-label'), 'Cancel PO — PO/2026/0142');
    assert.equal(menuItems[1].getAttribute('data-smart-panel-url'), '/context-panel/purchase-order/po-hash-1');

    // Label-in-name helper always starts with visible text even if template is reversed
    assert.equal(buildContextualActionLabel('Approve', 'INV-001', ':row :action'), 'Approve — INV-001');
});

test('executeMutatingGridAction confirms via AdasiAlert, sends rotated CSRF, prevents double-submit, and hands 401/419 to session-sync', async () => {
    const { doc, metaTokens } = createFakeDom();
    const button = doc.createElement('button');

    // 1. Cancelled confirmation does not send fetch
    let fetchCalls = 0;
    const cancelOutcome = await executeMutatingGridAction({
        action: { key: 'cancel', label: 'Cancel PO', url: '/purchasing/po/h1/cancel', method: 'POST', tone: 'danger', confirm: true },
        buttonEl: button,
        doc,
        win: { AdasiAlert: { confirm: async () => ({ isConfirmed: false }) } },
        fetchImpl: async () => { fetchCalls += 1; return { ok: true, status: 200 }; },
    });
    assert.equal(cancelOutcome.reason, 'cancelled');
    assert.equal(fetchCalls, 0);

    // 2. Confirmed POST sends rotated CSRF and disables button while in-flight
    metaTokens.csrf = 'fresh-rotated-token-abc';
    let releaseFetch;
    let capturedInit = null;
    const pendingFetch = new Promise((resolve) => { releaseFetch = resolve; });
    const toastMessages = [];
    let completedCount = 0;

    const win = {
        AdasiAlert: { confirm: async () => ({ isConfirmed: true }) },
        AdasiToast: { success: (m) => toastMessages.push(m), error: () => {} },
    };

    const firstRun = executeMutatingGridAction({
        action: { key: 'cancel', label: 'Cancel PO', url: '/purchasing/po/h1/cancel', method: 'DELETE', tone: 'danger', confirm: true },
        buttonEl: button,
        doc,
        win,
        onActionComplete: () => { completedCount += 1; },
        fetchImpl: async (_url, init) => {
            capturedInit = init;
            return pendingFetch;
        },
    });

    // Wait a microtask for confirm() to settle and enter in-flight state
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(button.disabled, true);
    assert.equal(button.getAttribute('aria-busy'), 'true');

    // Duplicate click while in-flight is rejected cleanly (idempotency)
    const dupRun = await executeMutatingGridAction({
        action: { key: 'cancel', label: 'Cancel PO', url: '/purchasing/po/h1/cancel', method: 'DELETE', confirm: false },
        buttonEl: button,
        doc,
        win,
        fetchImpl: async () => { throw new Error('Should not execute while in-flight'); },
    });
    assert.equal(dupRun.reason, 'in_flight');

    releaseFetch({
        ok: true,
        status: 200,
        headers: { get: () => 'application/json' },
        json: async () => ({ message: 'PO cancelled.' }),
    });

    const firstOutcome = await firstRun;
    assert.equal(firstOutcome.ok, true);
    assert.equal(capturedInit.method, 'DELETE');
    assert.equal(capturedInit.headers['X-CSRF-TOKEN'], 'fresh-rotated-token-abc');
    assert.equal(completedCount, 1);
    assert.deepEqual(toastMessages, ['PO cancelled.']);
    assert.equal(button.disabled, false);

    // 3. 419 / 401 hands off to window.AdasiSessionSync.handleActionResponse without generic error toast
    let sessionSyncCalls = 0;
    let errorToasts = 0;
    const expiredOutcome = await executeMutatingGridAction({
        action: { key: 'cancel', label: 'Cancel PO', url: '/purchasing/po/h1/cancel', method: 'POST', confirm: false },
        buttonEl: button,
        doc,
        win: {
            AdasiSessionSync: { handleActionResponse: () => { sessionSyncCalls += 1; } },
            AdasiToast: { error: () => { errorToasts += 1; } },
        },
        fetchImpl: async () => ({ ok: false, status: 419 }),
    });
    assert.equal(expiredOutcome.reason, 'session_expired');
    assert.equal(sessionSyncCalls, 1);
    assert.equal(errorToasts, 0);

    // 4. Danger actions invoke AdasiAlert.confirmDanger() so Cancel gets initial focus; non-danger uses confirm()
    const alertCalls = [];
    const dualWin = {
        AdasiAlert: {
            confirm: async (opts) => { alertCalls.push({ fn: 'confirm', opts }); return { isConfirmed: false }; },
            confirmDanger: async (opts) => { alertCalls.push({ fn: 'confirmDanger', opts }); return { isConfirmed: false }; },
        },
    };
    await executeMutatingGridAction({
        action: { key: 'delete', label: 'Delete PO', url: '/po/1/delete', method: 'DELETE', tone: 'danger', confirm: true },
        buttonEl: button,
        doc,
        win: dualWin,
    });
    await executeMutatingGridAction({
        action: { key: 'approve', label: 'Approve PO', url: '/po/1/approve', method: 'POST', tone: 'primary', confirm: true },
        buttonEl: button,
        doc,
        win: dualWin,
    });
    assert.equal(alertCalls[0].fn, 'confirmDanger');
    assert.equal(alertCalls[1].fn, 'confirm');
});

test('actions cell supports confirm_title, cancelable adasi:ag-grid:action guard, and PR items preview trigger', async () => {
    const { doc } = createFakeDom();
    const dispatched = [];
    const hostEl = {
        querySelector: (selector) => doc.querySelector(selector),
        dispatchEvent(evt) {
            dispatched.push({ type: evt.type, detail: evt.detail, cancelable: evt.cancelable });
            if (evt.type === 'adasi:ag-grid:action' && evt.detail?.rowData?.meta?.invoice_missing === true) {
                evt.preventDefault();
                return false;
            }
            return true;
        },
    };

    let fetchCount = 0;
    const alertTitles = [];
    const win = {
        CustomEvent: class FakeCustomEvent {
            constructor(type, init = {}) {
                this.type = type;
                this.detail = init.detail;
                this.cancelable = Boolean(init.cancelable);
                this.defaultPrevented = false;
            }
            preventDefault() {
                this.defaultPrevented = true;
            }
        },
        AdasiAlert: {
            confirm: async (opts) => {
                alertTitles.push(opts.title);
                return { isConfirmed: false };
            },
        },
    };

    // 1. Cancelable adasi:ag-grid:action blocks mutating fetch when listener calls preventDefault (invoice_missing guard)
    const blockedRow = {
        id: 'shp-1',
        cells: { shipment_number: { type: 'link', formatted: 'SHP/2026/001' } },
        meta: { mmt_ref: 'SHP/2026/001', invoice_missing: true },
        actions: [
            {
                key: 'submit_draft',
                label: 'Submit',
                url: '/supplier/shipments/shp-1/submit',
                method: 'POST',
                primary: true,
                confirm: true,
                confirm_title: 'Submit Shipment Delivery?',
                confirm_message: 'Ready to submit?',
                icon: 'send',
            },
        ],
    };

    const { el: blockedEl } = renderTypedCellElement({
        type: 'actions',
        rowData: blockedRow,
        hostEl,
        gridId: 'supplierShipmentsGrid',
        doc,
        win,
        fetchImpl: async () => { fetchCount += 1; return { ok: true, status: 200 }; },
    });

    const submitBtn = blockedEl.findAll((n) => n.getAttribute('data-ag-action-key') === 'submit_draft')[0];
    assert.ok(submitBtn);
    submitBtn.click();
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(fetchCount, 0);
    assert.equal(alertTitles.length, 0);
    assert.equal(dispatched[0].type, 'adasi:ag-grid:action');
    assert.equal(dispatched[0].cancelable, true);

    // 2. When not prevented, confirm_title overrides action.label in AdasiAlert.confirm
    const allowedRow = {
        ...blockedRow,
        meta: { mmt_ref: 'SHP/2026/001', invoice_missing: false },
    };
    const { el: allowedEl } = renderTypedCellElement({
        type: 'actions',
        rowData: allowedRow,
        hostEl,
        gridId: 'supplierShipmentsGrid',
        doc,
        win,
        fetchImpl: async () => { fetchCount += 1; return { ok: true, status: 200 }; },
    });
    allowedEl.findAll((n) => n.getAttribute('data-ag-action-key') === 'submit_draft')[0].click();
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(alertTitles, ['Submit Shipment Delivery?']);

    // 3. items_preview_url renders accessible preview button (safe URLs only) and dispatches adasi:ag-grid:preview
    const prRow = {
        id: 'pr-hash-1',
        cells: { pr_number: { type: 'link', formatted: 'REQ/12/2026/001' } },
        meta: { mmt_ref: 'REQ/12/2026/001', items_preview_url: '/purchasing/requisitions/pr-hash-1/items-preview' },
        actions: [{ key: 'detail', label: 'Details', url: '/purchasing/requisitions/pr-hash-1', method: 'GET', primary: true }],
    };
    const { el: prEl } = renderTypedCellElement({
        type: 'actions',
        rowData: prRow,
        hostEl,
        gridId: 'prGrid',
        i18n: { pr_preview: { trigger_label: 'Preview Items' } },
        doc,
        win,
    });
    const previewBtn = prEl.findAll((n) => n.getAttribute('data-ag-preview-trigger') === 'true')[0];
    assert.ok(previewBtn);
    assert.equal(previewBtn.getAttribute('aria-haspopup'), 'dialog');
    assert.equal(previewBtn.getAttribute('aria-label'), 'Preview Items — REQ/12/2026/001');
    previewBtn.click();
    const previewEvent = dispatched.find((d) => d.type === 'adasi:ag-grid:preview');
    assert.ok(previewEvent);
    assert.equal(previewEvent.detail.url, '/purchasing/requisitions/pr-hash-1/items-preview');
    assert.equal(previewEvent.detail.gridId, 'prGrid');

    // Unsafe javascript: items_preview_url is never rendered
    const evilPrRow = {
        ...prRow,
        meta: { mmt_ref: 'REQ/12/2026/001', items_preview_url: 'javascript:alert(1)' },
    };
    const { el: evilPrEl } = renderTypedCellElement({ type: 'actions', rowData: evilPrRow, hostEl, gridId: 'prGrid', doc, win });
    assert.equal(evilPrEl.findAll((n) => n.getAttribute('data-ag-preview-trigger') === 'true').length, 0);

    // 4. Clicking a kebab menu action closes the enclosing popover before dispatching adasi:ag-grid:action
    const eventsOrder = [];
    const orderedHostEl = {
        querySelector: (selector) => doc.querySelector(selector),
        dispatchEvent(evt) {
            eventsOrder.push(evt.type);
            evt.preventDefault();
            return false;
        },
    };
    const menuWin = {
        ...win,
        AdasiDropdown: {
            hide: () => { eventsOrder.push('popover-hide'); },
        },
    };
    const kebabRow = {
        id: 'gr-1',
        cells: {},
        meta: { mmt_ref: 'GR-001' },
        actions: [
            { key: 'view', label: 'View', url: '/gr/1', method: 'GET', primary: true },
            { key: 'edit_gr', label: 'Edit GR', url: '/gr/1', method: 'PUT', primary: false },
            { key: 'cancel_gr', label: 'Cancel GR', url: '/gr/1/cancel', method: 'POST', primary: false },
        ],
    };
    const { el: kebabEl } = renderTypedCellElement({
        type: 'actions',
        rowData: kebabRow,
        hostEl: orderedHostEl,
        gridId: 'grGrid',
        doc,
        win: menuWin,
    });
    const menuItem = kebabEl.findAll((n) => n.getAttribute('data-ag-action-key') === 'edit_gr')[0];
    assert.ok(menuItem);
    menuItem.click();
    assert.deepEqual(eventsOrder, ['popover-hide', 'adasi:ag-grid:action']);
});

test('a single overflow action renders as its real button; the kebab appears only for two or more', () => {
    const { doc } = createFakeDom();
    const hostEl = { querySelector: (selector) => doc.querySelector(selector), dispatchEvent: () => true };
    const isKebab = (n) => String(n.className || '').includes('ui-ag-kebab-btn');

    // One secondary action with an icon: a direct icon button named by its label (WCAG 2.5.3), tooltip = label.
    const printRow = {
        id: 'pv-1',
        cells: {},
        meta: { mmt_ref: 'PV/12/2026/001' },
        actions: [
            { key: 'detail', label: 'Details', url: '/payment-vouchers/pv-1', method: 'GET', primary: true },
            { key: 'print', label: 'Print', url: '/payment-vouchers/pv-1/print', method: 'GET', primary: false, icon: 'list' },
        ],
    };
    const { el: printEl } = renderTypedCellElement({ type: 'actions', rowData: printRow, hostEl, gridId: 'pvGrid', doc, win: {} });
    assert.equal(printEl.findAll(isKebab).length, 0, 'no kebab for a single option');
    const printBtn = printEl.findAll((n) => n.getAttribute('data-ag-action-key') === 'print')[0];
    assert.ok(printBtn, 'the print action is rendered directly');
    assert.equal(printBtn.getAttribute('data-ag-row-direct-action'), 'true');
    assert.ok(String(printBtn.className).includes('ui-ag-row-icon-btn'));
    assert.match(String(printBtn.getAttribute('aria-label') || ''), /^Print/);
    assert.equal(printBtn.getAttribute('data-ui-tooltip'), 'Print');

    // Without an icon template the same action still renders directly, as a labelled button.
    const plainRow = { ...printRow, actions: [printRow.actions[0], { ...printRow.actions[1], icon: 'no-such-icon' }] };
    const { el: plainEl } = renderTypedCellElement({ type: 'actions', rowData: plainRow, hostEl, gridId: 'pvGrid', doc, win: {} });
    assert.equal(plainEl.findAll(isKebab).length, 0);
    const plainBtn = plainEl.findAll((n) => n.getAttribute('data-ag-action-key') === 'print')[0];
    assert.ok(plainBtn);
    assert.equal(plainBtn.getAttribute('data-ag-row-direct-action'), null);

    // Two secondary actions keep the kebab menu.
    const twoRow = {
        ...printRow,
        actions: [...printRow.actions, { key: 'cancel', label: 'Cancel', url: '/payment-vouchers/pv-1/cancel', method: 'POST', primary: false }],
    };
    const { el: twoEl } = renderTypedCellElement({ type: 'actions', rowData: twoRow, hostEl, gridId: 'pvGrid', doc, win: {} });
    assert.equal(twoEl.findAll(isKebab).length, 1);
    assert.equal(twoEl.findAll((n) => n.getAttribute('data-ag-row-direct-action') === 'true').length, 0);
});

test('renderTypedCellElement renders optional subtitle, subtitle_tone, and extra badges on typed cells via pure DOM', () => {
    const { doc } = createFakeDom();

    // Link cell with subtitle + inline PDF/receipt badge
    const linkEl = renderTypedCellElement({
        type: 'link',
        cell: {
            type: 'link',
            raw: 'INV-001',
            formatted: 'INV-001',
            href: '/finance/invoices/hash1',
            subtitle: 'PO: PO-001 · SUB-001',
            badges: [{ label: 'REC-001', tone: 'info', icon: 'info' }],
        },
        doc,
    }).el;
    assert.equal(linkEl.findAll((n) => n.tagName === 'A')[0].textContent, 'INV-001');
    assert.equal(linkEl.findAll((n) => n.classList.contains('ui-ag-cell__subtitle'))[0].textContent, 'PO: PO-001 · SUB-001');
    assert.equal(linkEl.findAll((n) => n.classList.contains('ui-status-chip--info')).length, 1);

    // Money cell with PPN subtitle
    const moneyEl = renderTypedCellElement({
        type: 'money',
        cell: { type: 'money', raw: '1000000.00', formatted: 'Rp 1.000.000', subtitle: 'PPN: Rp 110.000' },
        doc,
    }).el;
    assert.ok(moneyEl.classList.contains('ui-ag-cell--stacked'));
    assert.equal(moneyEl.findAll((n) => n.classList.contains('ui-ag-cell__subtitle'))[0].textContent, 'PPN: Rp 110.000');

    // Date cell with error-toned overdue subtitle
    const dateEl = renderTypedCellElement({
        type: 'date',
        cell: { type: 'date', raw: '2026-10-01', formatted: '01 Oct 2026', subtitle: 'Overdue 5 days', subtitle_tone: 'error' },
        doc,
    }).el;
    const overdueSub = dateEl.findAll((n) => n.classList.contains('ui-ag-cell__subtitle'))[0];
    assert.equal(overdueSub.textContent, 'Overdue 5 days');
    assert.ok(overdueSub.classList.contains('ui-ag-cell__subtitle--error'));

    // DateTime cell with empty tz (viewer system UTC) + time subtitle
    const dtUtcEl = renderTypedCellElement({
        type: 'datetime',
        cell: { type: 'datetime', raw: '2026-10-14T02:00:00Z', formatted: '14 Oct 2026', tz: '', subtitle: '02:00' },
        doc,
    }).el;
    const dtSpans = dtUtcEl.findAll((n) => n.tagName === 'SPAN');
    assert.equal(dtSpans[0].textContent, '14 Oct 2026');
    assert.equal(dtSpans[1].textContent, '02:00');

    // Status cell with overpayment refund extra badge
    const statusEl = renderTypedCellElement({
        type: 'status',
        cell: {
            type: 'status',
            raw: 'PAID',
            label: 'Paid',
            tone: 'success',
            badges: [{ label: 'Refund Open', tone: 'warning', icon: 'triangle-alert' }],
        },
        doc,
    }).el;
    assert.equal(statusEl.findAll((n) => n.classList.contains('ui-status-chip')).length, 2);
    assert.equal(statusEl.findAll((n) => n.classList.contains('ui-status-chip--warning')).length, 1);
});

test('pinned bottom totals rows never render stray neutral status chips on empty status/badge/boolean cells', () => {
    const { doc } = createFakeDom();

    for (const colType of ['status', 'badge_list', 'boolean', 'date', 'text']) {
        const emptyTotalsCell = renderTypedCellElement({
            type: colType,
            cell: null,
            isPinnedTotals: true,
            doc,
        }).el;
        assert.ok(emptyTotalsCell.classList.contains('ui-ag-cell--totals-empty'));
        assert.equal(emptyTotalsCell.findAll((n) => n.classList.contains('ui-status-chip')).length, 0);
        assert.equal(emptyTotalsCell.textContent, '');
    }

    const emptyStatusPayload = renderTypedCellElement({
        type: 'status',
        cell: { type: 'status', raw: null, label: '—', tone: 'neutral' },
        isPinnedTotals: true,
        doc,
    }).el;
    assert.equal(emptyStatusPayload.findAll((n) => n.classList.contains('ui-status-chip')).length, 0);

    // Populated totals cells still render normally
    const totalMoney = renderTypedCellElement({
        type: 'money',
        cell: { type: 'money', raw: '30000000.00', formatted: 'Rp 30.000.000', subtitle: 'PPN: Rp 3.300.000' },
        isPinnedTotals: true,
        doc,
    }).el;
    assert.equal(totalMoney.findAll((n) => n.tagName === 'SPAN')[0].textContent, 'Rp 30.000.000');
});
