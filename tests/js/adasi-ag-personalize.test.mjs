import test from 'node:test';
import assert from 'node:assert/strict';
import {
    MAX_PINNED_LEFT,
    attachGridPersonalization,
    buildAgColumnStateFromViewState,
    buildGridViewCacheKey,
    buildPersonalizeCatalog,
    captureGridViewState,
    clearCachedGridView,
    createPersonalizeDraft,
    draftToAgColumnState,
    gridFiltersToAgFilterModel,
    movePersonalizeColumn,
    readCachedGridView,
    reorderPersonalizeColumn,
    resetPersonalizeDraft,
    resolveInitialViewResolution,
    togglePersonalizePinLeft,
    togglePersonalizeVisibility,
    writeCachedGridView,
} from '../../resources/js/grid/adasi-ag-personalize.js';

const PO_COLUMNS = [
    { field: 'po_number', headerName: 'PO Number', type: 'link', pinned: 'left', lockPinned: true, required: true, width: 176 },
    { field: 'supplier_name', headerName: 'Supplier', type: 'text', width: 180 },
    { field: 'period_name', headerName: 'Period', type: 'text', width: 148 },
    { field: 'pr_reference', headerName: 'Reference PR', type: 'text', width: 168 },
    { field: 'remark', headerName: 'Remark', type: 'text', width: 180 },
    { field: 'total_idr', headerName: 'Total (IDR)', type: 'money', width: 172 },
    { field: 'status', headerName: 'Status', type: 'status', filter: 'select', width: 172 },
    { field: 'estimated_arrival', headerName: 'Estimated Arrival', type: 'date', filter: 'date', width: 152 },
    { field: 'actions', headerName: 'Action', type: 'actions', pinned: 'right', lockPinned: true, required: true, width: 144 },
];

function createMemoryStorage() {
    const map = new Map();
    return {
        get length() { return map.size; },
        key: (i) => [...map.keys()][i] ?? null,
        getItem: (k) => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => { map.set(k, String(v)); },
        removeItem: (k) => { map.delete(k); },
    };
}

function createFakeElement(tagName, ownerDoc) {
    const attrs = new Map();
    const styles = new Map();
    const classes = new Set();
    const listeners = new Map();
    const children = [];
    const el = {
        tagName: tagName.toUpperCase(),
        ownerDocument: ownerDoc,
        dataset: {},
        children,
        parentNode: null,
        id: '',
        className: '',
        type: '',
        name: '',
        value: '',
        checked: false,
        disabled: false,
        hidden: false,
        open: false,
        returnValue: '',
        textContent: '',
        draggable: false,
        classList: {
            add: (...names) => names.forEach((n) => classes.add(n)),
            remove: (...names) => names.forEach((n) => classes.delete(n)),
            toggle: (n, force) => (force === undefined ? (classes.has(n) ? classes.delete(n) : classes.add(n)) : (force ? classes.add(n) : classes.delete(n))),
            contains: (n) => classes.has(n),
        },
        style: {
            setProperty: (k, v) => styles.set(k, String(v)),
            removeProperty: (k) => styles.delete(k),
            getPropertyValue: (k) => styles.get(k) ?? '',
        },
        setAttribute(k, v) {
            attrs.set(k, String(v));
            if (k === 'id') el.id = String(v);
            if (k === 'class') el.className = String(v);
        },
        getAttribute: (k) => attrs.get(k) ?? null,
        removeAttribute: (k) => attrs.delete(k),
        hasAttribute: (k) => attrs.has(k),
        appendChild(child) {
            if (!child) return child;
            child.parentNode = el;
            children.push(child);
            return child;
        },
        append(...nodes) {
            nodes.forEach((n) => el.appendChild(n));
        },
        replaceChildren(...nodes) {
            children.length = 0;
            nodes.forEach((n) => el.appendChild(n));
        },
        remove() {
            if (el.parentNode) {
                const idx = el.parentNode.children.indexOf(el);
                if (idx >= 0) el.parentNode.children.splice(idx, 1);
                el.parentNode = null;
            }
        },
        focus() { ownerDoc.activeElement = el; },
        showModal() { el.open = true; },
        close(val) {
            el.open = false;
            if (val !== undefined) el.returnValue = String(val);
            el.dispatch('close', {});
        },
        showPopover() { el.dispatch('toggle', { newState: 'open' }); },
        hidePopover() { el.dispatch('toggle', { newState: 'closed' }); },
        matches: (sel) => (sel === ':popover-open' ? Boolean(el._popoverOpen) : false),
        getBoundingClientRect: () => ({ top: 40, bottom: 72, left: 20, right: 160, width: 140, height: 32 }),
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        removeEventListener(type, fn) {
            const list = listeners.get(type) || [];
            listeners.set(type, list.filter((f) => f !== fn));
        },
        dispatch(type, event = {}) {
            if (type === 'toggle') el._popoverOpen = event.newState === 'open';
            const evt = {
                target: el,
                preventDefault() {},
                ...event,
            };
            for (const fn of [...(listeners.get(type) || [])]) {
                fn(evt);
            }
        },
        querySelector(sel) {
            return el.querySelectorAll(sel)[0] ?? null;
        },
        querySelectorAll(sel) {
            const results = [];
            const matchAttr = sel.match(/^\[([a-z0-9_-]+)(?:="([^"]*)")?\]$/i);
            const visit = (node) => {
                for (const child of node.children || []) {
                    let matched = false;
                    if (matchAttr) {
                        const [, attrName, expected] = matchAttr;
                        if (expected === undefined) matched = child.hasAttribute(attrName);
                        else matched = child.getAttribute(attrName) === expected;
                    } else if (sel.startsWith('meta[name="')) {
                        const nameVal = sel.slice(11, -2);
                        matched = child.tagName === 'META' && child.getAttribute('name') === nameVal;
                    }
                    if (matched) results.push(child);
                    visit(child);
                }
            };
            visit(el);
            return results;
        },
    };
    return el;
}

function createFakeDocument(meta = {}) {
    const doc = {
        activeElement: null,
        createElement: (tag) => createFakeElement(tag, doc),
        querySelector(sel) {
            if (sel === 'meta[name="user-id"]' && meta.userId) return { getAttribute: () => String(meta.userId) };
            if (sel === 'meta[name="portal-scope"]' && meta.portalScope) return { getAttribute: () => String(meta.portalScope) };
            if (sel === 'meta[name="csrf-token"]' && meta.csrf) return { getAttribute: () => String(meta.csrf) };
            return null;
        },
    };
    return doc;
}

test('per-user localStorage grid view cache isolates userId, portalScope, and tableKey', () => {
    const storage = createMemoryStorage();
    const keyA = buildGridViewCacheKey({ userId: 41, portalScope: 'import', tableKey: 'purchasing.purchase_orders' });
    const keyB = buildGridViewCacheKey({ userId: 42, portalScope: 'import', tableKey: 'purchasing.purchase_orders' });
    assert.equal(keyA, 'adasi:grid-view:41:import:purchasing.purchase_orders');
    assert.notEqual(keyA, keyB);
    assert.equal(buildGridViewCacheKey({ userId: 'abc', tableKey: 'purchasing.purchase_orders' }), null);

    writeCachedGridView(keyA, { activeViewId: 'vHash1', dirty: true, state: { page_length: 50 } }, storage);
    const loadedA = readCachedGridView(keyA, storage);
    assert.equal(loadedA.activeViewId, 'vHash1');
    assert.equal(loadedA.dirty, true);
    assert.equal(loadedA.state.page_length, 50);
    assert.equal(readCachedGridView(keyB, storage), null);

    clearCachedGridView(keyA, storage);
    assert.equal(readCachedGridView(keyA, storage), null);
});

test('personalize column draft reuses export-column-designer state machine, locks edges, and enforces max 2 pinned left', () => {
    const { catalog, metaMap } = buildPersonalizeCatalog(PO_COLUMNS);
    assert.equal(catalog.length, PO_COLUMNS.length);
    assert.equal(metaMap.get('po_number').lockedLeft, true);
    assert.equal(metaMap.get('actions').lockedRight, true);

    let draft = createPersonalizeDraft(PO_COLUMNS, []);
    assert.deepEqual([...draft.pinnedLeft], ['po_number']);

    // Required columns cannot be hidden
    assert.equal(togglePersonalizeVisibility(draft, 'po_number'), draft);
    assert.equal(togglePersonalizeVisibility(draft, 'actions'), draft);

    // Optional column hides and unhides cleanly
    draft = togglePersonalizeVisibility(draft, 'remark');
    assert.equal(draft.columnState.visible.includes('remark'), false);
    draft = togglePersonalizeVisibility(draft, 'remark');
    assert.equal(draft.columnState.visible.includes('remark'), true);

    // Reorder keeps lockedLeft first and lockedRight last
    draft = movePersonalizeColumn(draft, 'period_name', 'up');
    assert.equal(draft.columnState.order[0], 'po_number');
    assert.equal(draft.columnState.order[1], 'period_name');
    assert.equal(draft.columnState.order[2], 'supplier_name');
    assert.equal(draft.columnState.order.at(-1), 'actions');

    // Drag-drop reorder respects locked edges
    draft = reorderPersonalizeColumn(draft, 'status', 'supplier_name', 'before');
    assert.equal(draft.columnState.order.indexOf('status') < draft.columnState.order.indexOf('supplier_name'), true);
    assert.equal(draft.columnState.order.at(-1), 'actions');

    // Pin Left enforces max 2 (po_number + 1 extra) and rejects locked-right actions
    const pin1 = togglePersonalizePinLeft(draft, 'supplier_name');
    assert.equal(pin1.limitReached, false);
    assert.deepEqual([...pin1.draft.pinnedLeft], ['po_number', 'supplier_name']);

    const pin2 = togglePersonalizePinLeft(pin1.draft, 'status');
    assert.equal(pin2.limitReached, true);
    assert.equal(pin2.draft.pinnedLeft.length, MAX_PINNED_LEFT);

    const pinRight = togglePersonalizePinLeft(draft, 'actions');
    assert.equal(pinRight.draft.pinnedLeft.includes('actions'), false);

    // AG Grid column state projection preserves locked pins & order
    const agState = draftToAgColumnState(pin1.draft, []);
    assert.equal(agState[0].colId, 'po_number');
    assert.equal(agState[0].pinned, 'left');
    assert.equal(agState.find((c) => c.colId === 'supplier_name').pinned, 'left');
    assert.equal(agState.at(-1).colId, 'actions');
    assert.equal(agState.at(-1).pinned, 'right');

    // Reset restores defaults cleanly
    const reset = resetPersonalizeDraft(PO_COLUMNS);
    assert.deepEqual([...reset.pinnedLeft], ['po_number']);
    assert.equal(reset.columnState.order[1], 'supplier_name');
});

test('captureGridViewState, buildAgColumnStateFromViewState, gridFiltersToAgFilterModel, and initial view precedence', () => {
    const captured = captureGridViewState({
        columnState: [
            { colId: 'po_number', hide: false, pinned: 'left', width: 190 },
            { colId: 'total_idr', hide: false, pinned: 'left', width: 210 },
            { colId: 'remark', hide: true, pinned: null, width: 160 },
            { colId: 'actions', hide: false, pinned: 'right', width: 144 },
        ],
        columns: PO_COLUMNS,
        queryState: {
            perPage: 50,
            sort: [{ col: 'total_idr', dir: 'desc' }],
            filters: { status: { op: 'eq', val: 'overdue' } },
        },
        mmtState: { ratio: 65, orientation: 'horizontal' },
    });

    assert.equal(captured.page_length, 50);
    assert.deepEqual(captured.pinned_left, ['po_number', 'total_idr']);
    assert.equal(captured.columns_widths.po_number, 190);
    assert.equal(captured.mmt_split_ratio, 65);
    assert.equal(captured.mmt_orientation, 'horizontal');

    const rebuilt = buildAgColumnStateFromViewState(captured, PO_COLUMNS);
    assert.equal(rebuilt.find((c) => c.colId === 'remark').hide, true);
    assert.equal(rebuilt.find((c) => c.colId === 'total_idr').sort, 'desc');
    assert.equal(rebuilt.find((c) => c.colId === 'total_idr').pinned, 'left');

    const agModel = gridFiltersToAgFilterModel(
        {
            po_number: { op: 'contains', val: 'PO/2026' },
            total_idr: { op: 'gte', val: '1000000' },
            estimated_arrival: { op: 'between', val: '2026-08-01', val_to: '2026-08-31' },
        },
        Object.fromEntries(PO_COLUMNS.map((c) => [c.field, c])),
    );
    assert.deepEqual(agModel.po_number, { filterType: 'text', type: 'contains', filter: 'PO/2026' });
    assert.deepEqual(agModel.total_idr, { filterType: 'number', type: 'greaterThanOrEqual', filter: 1000000 });
    assert.deepEqual(agModel.estimated_arrival, {
        filterType: 'date',
        type: 'inRange',
        dateFrom: '2026-08-01 00:00:00',
        dateTo: '2026-08-31 00:00:00',
    });

    // SSR default applies immediately when cache is empty
    const fromSsr = resolveInitialViewResolution({
        initialView: { id: 'v1', updated_at: '2026-12-06T10:00:00Z', state: { page_length: 50 } },
        savedViews: [{ id: 'v1', updated_at: '2026-12-06T10:00:00Z', state: { page_length: 50 } }],
        cached: null,
    });
    assert.equal(fromSsr.source, 'ssr-default');
    assert.equal(fromSsr.state.page_length, 50);
});

test('attachGridPersonalization honors native dialog semantics, disclosure popover semantics, CSRF, and 419 session handoff', async () => {
    const doc = createFakeDocument({ userId: 41, portalScope: 'import', csrf: 'fresh-csrf-token' });
    const storage = createMemoryStorage();
    let sessionSyncCalled = 0;
    const win = {
        innerWidth: 1440,
        innerHeight: 900,
        localStorage: storage,
        CSS: { supports: () => true },
        AdasiSessionSync: { handleActionResponse: () => { sessionSyncCalled += 1; } },
        confirm: () => true,
    };

    const container = createFakeElement('section', doc);
    const viewsBtn = createFakeElement('button', doc);
    viewsBtn.setAttribute('data-adasi-grid-views-trigger', '');
    const viewsLabel = createFakeElement('span', doc);
    viewsLabel.setAttribute('data-adasi-grid-views-label', '');
    viewsBtn.appendChild(viewsLabel);
    const colsBtn = createFakeElement('button', doc);
    colsBtn.setAttribute('data-adasi-grid-columns-trigger', '');
    container.append(viewsBtn, colsBtn);

    const fetchCalls = [];
    let appliedColState = null;
    const fetchFn = async (url, init) => {
        fetchCalls.push({ url, init });
        if (fetchCalls.length === 1) {
            return {
                ok: true,
                status: 201,
                json: async () => ({
                    data: {
                        id: 'vNew',
                        name: 'Overdue Focus',
                        scope: 'personal',
                        is_default: true,
                        is_owner: true,
                        can_edit: true,
                        can_delete: true,
                        update_url: '/table-views/vNew',
                        delete_url: '/table-views/vNew',
                        state: { page_length: 50 },
                    },
                }),
            };
        }
        return { ok: false, status: 419, json: async () => ({}) };
    };

    const ctrl = attachGridPersonalization({
        container,
        gridId: 'poGrid',
        tableKey: 'purchasing.purchase_orders',
        viewsEndpoint: '/table-views/purchasing.purchase_orders',
        savedViews: [],
        canShareTeamViews: true,
        columns: PO_COLUMNS,
        i18n: {},
        doc,
        win,
        fetchFn,
        getColumnState: () => [],
        applyColumnState: (arg) => { appliedColState = arg; },
        captureCurrentState: () => ({ page_length: 50 }),
    });

    // Verify native <dialog> rules (no role="dialog" / aria-modal; resets returnValue on close)
    const dialog = container.querySelector('[data-adasi-grid-personalize-dialog]');
    assert.ok(dialog);
    assert.equal(dialog.getAttribute('role'), null);
    assert.equal(dialog.getAttribute('aria-modal'), null);
    const closeBtn = dialog.querySelector('[aria-label="Close"]');
    assert.ok(closeBtn, 'Personalize dialog close button must exist');
    const closeClasses = closeBtn.className.split(/\s+/).filter(Boolean);
    assert.equal(closeClasses.includes('ui-ag-personalize-dialog__close'), true, 'Personalize dialog close button must use defined .ui-ag-personalize-dialog__close class');
    assert.equal(closeClasses.includes('ui-icon-button--ghost'), false);
    assert.equal(closeClasses.includes('ui-icon-button--sm'), false);
    colsBtn.dispatch('click');
    assert.equal(dialog.open, true);
    dialog.returnValue = 'stale';
    dialog.querySelector('[data-personalize-apply]').dispatch('click');
    assert.equal(dialog.open, false);
    assert.equal(dialog.returnValue, '');
    assert.equal(appliedColState?.applyOrder, true);

    // Verify Saved Views disclosure popover (popover="auto", NO fake role="menu" or aria-haspopup="menu")
    const popover = container.querySelector('[data-adasi-grid-views-popover]');
    assert.equal(popover.getAttribute('popover'), 'auto');
    assert.notEqual(popover.getAttribute('role'), 'menu');
    assert.equal(viewsBtn.getAttribute('aria-haspopup'), null);

    // Submit Save View form -> sends fresh CSRF header and writes local cache
    const nameInput = popover.querySelector('[data-views-name-input]');
    nameInput.value = 'Overdue Focus';
    popover.querySelector('[data-views-default-checkbox]').checked = true;
    popover.querySelector('[data-views-save-form]').dispatch('submit');
    await new Promise((r) => setTimeout(r, 0));

    assert.equal(fetchCalls.length, 1);
    assert.equal(fetchCalls[0].init.method, 'POST');
    assert.equal(fetchCalls[0].init.headers['X-CSRF-TOKEN'], 'fresh-csrf-token');
    assert.equal(ctrl.getActiveViewId(), 'vNew');
    assert.ok(storage.getItem('adasi:grid-view:41:import:purchasing.purchase_orders'));

    // Second mutation returns 419 -> hands off to AdasiSessionSync.handleActionResponse
    popover.querySelector('[data-views-update-active]').dispatch('click');
    await new Promise((r) => setTimeout(r, 0));
    assert.equal(sessionSyncCalled, 1);

    ctrl.destroy();
});

test('personalize dialog Reset is draft-only, retains keyboard focus, shows locked-left badge, and prevents drag-select backdrop close', () => {
    const doc = createFakeDocument({ userId: 41, portalScope: 'import', csrf: 'tok' });
    const win = { innerWidth: 1440, innerHeight: 900, localStorage: createMemoryStorage(), CSS: { supports: () => true } };
    const container = createFakeElement('section', doc);
    const colsBtn = createFakeElement('button', doc);
    colsBtn.setAttribute('data-adasi-grid-columns-trigger', '');
    container.appendChild(colsBtn);

    let resetToDefaultCalls = 0;
    let appliedStates = [];
    const ctrl = attachGridPersonalization({
        container,
        gridId: 'poGrid',
        tableKey: 'purchasing.purchase_orders',
        columns: PO_COLUMNS,
        i18n: {
            personalize: {
                locked_left_badge: 'Pinned left',
                required_badge: 'Required',
            },
        },
        doc,
        win,
        getColumnState: () => [
            { colId: 'po_number', hide: false, pinned: 'left', width: 176 },
            { colId: 'remark', hide: true, pinned: null, width: 180 },
            { colId: 'supplier_name', hide: false, pinned: null, width: 180 },
            { colId: 'actions', hide: false, pinned: 'right', width: 144 },
        ],
        applyColumnState: (arg) => appliedStates.push(arg),
        resetToDefault: () => { resetToDefaultCalls += 1; },
    });

    colsBtn.dispatch('click');
    const dialog = container.querySelector('[data-adasi-grid-personalize-dialog]');
    assert.equal(dialog.open, true);

    // Locked-left badge is rendered for po_number
    const poRow = dialog.querySelector('[data-personalize-toggle="po_number"]').parentNode;
    const badgeTexts = poRow.querySelectorAll('.ui-ag-personalize-badge').length
        ? poRow.querySelectorAll('.ui-ag-personalize-badge').map((b) => b.textContent)
        : poRow.children[3].children.map((b) => b.textContent);
    assert.ok(badgeTexts.includes('Pinned left'));

    // Toggling checkbox restores focus to the re-rendered checkbox
    const remarkCheck = dialog.querySelector('[data-personalize-toggle="remark"]');
    remarkCheck.dispatch('change');
    assert.equal(doc.activeElement?.getAttribute('data-personalize-toggle'), 'remark');

    // Toggling pin restores focus to pin button
    const supPin = dialog.querySelector('[data-personalize-pin="supplier_name"]');
    supPin.dispatch('click');
    assert.equal(doc.activeElement?.getAttribute('data-personalize-pin'), 'supplier_name');

    // Moving a column to the top edge (where Up becomes disabled) falls back focus to Down button
    const secondColUp = dialog.querySelector('[data-personalize-up="period_name"]');
    secondColUp.dispatch('click');
    const activeAfterEdge = doc.activeElement;
    assert.ok(
        activeAfterEdge?.getAttribute('data-personalize-up') === 'period_name'
        || activeAfterEdge?.getAttribute('data-personalize-down') === 'period_name',
    );
    assert.equal(activeAfterEdge.disabled, false);

    // Drag-select ending on backdrop (pointerdown inside shell, click on dialog) MUST NOT close modal
    dialog.dispatch('pointerdown', { target: dialog.children[0] });
    dialog.dispatch('click', { target: dialog });
    assert.equal(dialog.open, true);

    // Clicking Reset inside modal updates ONLY draft (does NOT call resetToDefault or wipe filters/MMT)
    dialog.querySelector('[data-personalize-reset]').dispatch('click');
    assert.equal(resetToDefaultCalls, 0);
    assert.equal(appliedStates.length, 0);

    // Canceling leaves grid untouched
    dialog.querySelector('[data-personalize-cancel]').dispatch('click');
    assert.equal(dialog.open, false);
    assert.equal(appliedStates.length, 0);

    // Reopening, Reset, then Apply commits default column state cleanly
    colsBtn.dispatch('click');
    dialog.querySelector('[data-personalize-reset]').dispatch('click');
    dialog.querySelector('[data-personalize-apply]').dispatch('click');
    assert.equal(resetToDefaultCalls, 0);
    assert.equal(appliedStates.length, 1);
    assert.equal(appliedStates[0].state.find((c) => c.colId === 'remark').hide, false);

    ctrl.destroy();
});

test('saved views delete closes popover before AdasiAlert.confirmDanger with confirmText/cancelText, and non-anchor fallback repositions on scroll/resize', async () => {
    const doc = createFakeDocument({ userId: 41, portalScope: 'import', csrf: 'tok' });
    const winListeners = new Map();
    const confirmCalls = [];
    let popoverOpenDuringConfirm = null;
    const win = {
        innerWidth: 1024,
        innerHeight: 600,
        localStorage: createMemoryStorage(),
        CSS: { supports: () => false },
        addEventListener(type, fn) {
            (winListeners.get(type) ?? winListeners.set(type, []).get(type)).push(fn);
        },
        removeEventListener(type, fn) {
            winListeners.set(type, (winListeners.get(type) || []).filter((f) => f !== fn));
        },
        AdasiAlert: {
            confirmDanger: async (opts) => {
                popoverOpenDuringConfirm = popover.matches(':popover-open');
                confirmCalls.push(opts);
                return { isConfirmed: true };
            },
        },
    };

    const container = createFakeElement('section', doc);
    const viewsBtn = createFakeElement('button', doc);
    viewsBtn.setAttribute('data-adasi-grid-views-trigger', '');
    viewsBtn.getBoundingClientRect = () => ({ top: 100, bottom: 132, left: 700, right: 820, width: 120, height: 32 });
    container.appendChild(viewsBtn);

    let deletedUrl = null;
    const ctrl = attachGridPersonalization({
        container,
        gridId: 'poGrid',
        tableKey: 'purchasing.purchase_orders',
        viewsEndpoint: '/table-views/purchasing.purchase_orders',
        savedViews: [{
            id: 'v1',
            name: 'To Delete',
            scope: 'personal',
            is_default: false,
            is_owner: true,
            can_edit: true,
            can_delete: true,
            update_url: '/table-views/v1',
            delete_url: '/table-views/v1',
            state: { page_length: 25 },
        }],
        columns: PO_COLUMNS,
        i18n: {
            views: { delete_view: 'Delete View', delete_confirm_title: 'Delete Saved View' },
            confirm: { cancel_button: 'Cancel' },
        },
        doc,
        win,
        fetchFn: async (url, init) => {
            if (init.method === 'DELETE') deletedUrl = url;
            return { ok: true, status: 204 };
        },
    });

    const popover = container.querySelector('[data-adasi-grid-views-popover]');
    popover.getBoundingClientRect = () => ({ top: 0, bottom: 260, left: 0, right: 320, width: 320, height: 260 });

    // Open popover without CSS anchor support -> fixed fallback applied + resize/scroll listeners registered
    popover.showPopover();
    assert.equal(popover.style.position, 'fixed');
    assert.equal(popover.style.top, '138px');
    assert.equal((winListeners.get('scroll') || []).length, 1);
    assert.equal((winListeners.get('resize') || []).length, 1);

    // Simulate viewport scroll moving trigger -> fallback repositions
    viewsBtn.getBoundingClientRect = () => ({ top: 40, bottom: 72, left: 700, right: 820, width: 120, height: 32 });
    for (const fn of winListeners.get('scroll') || []) fn();
    assert.equal(popover.style.top, '78px');

    // Click Delete -> closes popover FIRST, passes confirmText/cancelText to AdasiAlert.confirmDanger
    popover.querySelector('[data-view-delete="v1"]').dispatch('click');
    await new Promise((r) => setTimeout(r, 0));

    assert.equal(popoverOpenDuringConfirm, false, 'Top-Layer popover MUST close before AdasiAlert confirm opens');
    assert.equal(confirmCalls.length, 1);
    assert.equal(confirmCalls[0].confirmText, 'Delete View');
    assert.equal(confirmCalls[0].cancelText, 'Cancel');
    assert.equal(deletedUrl, '/table-views/v1');
    assert.equal((winListeners.get('scroll') || []).length, 0, 'scroll listener cleaned up on popover close');

    // Single-value OP_IN maps to AG Grid equals filter and Array qbe_filters is safely ignored
    const singleIn = gridFiltersToAgFilterModel(
        { status: { op: 'in', values: ['overdue'] }, total_idr: { op: 'in', values: ['1600000'] } },
        Object.fromEntries(PO_COLUMNS.map((c) => [c.field, c])),
    );
    assert.deepEqual(singleIn.status, { filterType: 'text', type: 'equals', filter: 'overdue' });
    assert.deepEqual(singleIn.total_idr, { filterType: 'number', type: 'equals', filter: 1600000 });
    assert.deepEqual(gridFiltersToAgFilterModel([], {}), {});

    ctrl.destroy();
});

test('captureGridViewState persists columns_widths only for explicitly user-resized columns when userResizedCols is provided', () => {
    const captured = captureGridViewState({
        columnState: [
            { colId: 'po_number', width: 176, hide: false, pinned: 'left' },
            { colId: 'supplier_name', width: 420, hide: false, pinned: null },
            { colId: 'status', width: 185, hide: false, pinned: null },
            { colId: 'actions', width: 150, hide: false, pinned: 'right' },
        ],
        columns: PO_COLUMNS,
        queryState: { perPage: 25, sort: [], filters: {} },
        userResizedCols: new Set(['status']),
    });

    assert.deepEqual(captured.columns_widths, { status: 185 });
});

test('draftToAgColumnState preserves flex on auto-flex columns and buildAgColumnStateFromViewState clears flex only for persisted explicit widths', () => {
    const draft = createPersonalizeDraft(PO_COLUMNS, [
        { colId: 'po_number', width: 176, hide: false, pinned: 'left' },
        { colId: 'supplier_name', width: 320, flex: 1.2, hide: false, pinned: null },
        { colId: 'status', width: 172, hide: false, pinned: null },
        { colId: 'actions', width: 144, hide: false, pinned: 'right' },
    ]);

    const agState = draftToAgColumnState(draft, [
        { colId: 'po_number', width: 176, hide: false, pinned: 'left' },
        { colId: 'supplier_name', width: 320, flex: 1.2, hide: false, pinned: null },
        { colId: 'status', width: 172, hide: false, pinned: null },
        { colId: 'actions', width: 144, hide: false, pinned: 'right' },
    ]);

    const supplierEntry = agState.find((c) => c.colId === 'supplier_name');
    assert.equal(supplierEntry.flex, 1.2);
    assert.equal(supplierEntry.width, undefined, 'unresized flex column must not be frozen with fixed width');

    const rebuilt = buildAgColumnStateFromViewState({ columns_widths: { supplier_name: 210 } }, PO_COLUMNS);
    const resizedSupplier = rebuilt.find((c) => c.colId === 'supplier_name');
    assert.equal(resizedSupplier.width, 210);
    assert.equal(resizedSupplier.flex, null, 'explicitly user-resized width must clear flex so AG Grid honors the saved width');
});
