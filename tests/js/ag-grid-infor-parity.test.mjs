import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createGridBulkController, SELECTION_COL_ID, buildSelectionColumnDef, isRowNodeSelectable } from '../../resources/js/grid/adasi-ag-bulk.js';
import { buildColumnDefs, stripDefaultPinnedColumns } from '../../resources/js/grid/adasi-ag-columns.js';
import { shouldDemoteLinkCell } from '../../resources/js/grid/adasi-ag-renderers.js';
import { classifyRowCommands } from '../../resources/js/grid/adasi-ag-row-commands.js';
import { createCornerFilterController } from '../../resources/js/grid/adasi-ag-corner-filter.js';
import { createRecordsController } from '../../resources/js/grid/adasi-ag-records.js';
import { createViewportScrollbar } from '../../resources/js/grid/adasi-ag-scrollbar.js';
import { clampWorkbenchRatio } from '../../resources/js/workbench-360.js';
import { matchPrLineFilter } from '../../resources/js/pr-infor-form.js';
import { applyFieldSelection, applyRangeSelection, buildLookupQueryUrl, isSafeLookupUrl } from '../../resources/js/lookup-modal.js';
import {
    buildLookupQbeCell,
    formatMultiSummary,
    renderLookupContextBar,
    renderLookupSortMenu,
    splitMultiTextTokens,
    syncSelectAllCheckbox,
} from '../../resources/js/lookup-modal-helpers.js';

function createFakeElement(tag = 'div') {
    const attrs = new Map();
    const listeners = new Map();
    const classes = new Set();
    const el = {
        tagName: tag.toUpperCase(),
        id: '',
        className: '',
        hidden: false,
        textContent: '',
        tabIndex: 0,
        type: '',
        dataset: {},
        children: [],
        style: {
            props: new Map(),
            setProperty(k, v) { this.props.set(k, v); },
            removeProperty(k) { this.props.delete(k); },
            getPropertyValue(k) { return this.props.get(k) || ''; },
        },
        classList: {
            add(...names) { names.forEach((n) => classes.add(n)); },
            remove(...names) { names.forEach((n) => classes.delete(n)); },
            toggle(name, force) {
                const next = force === undefined ? !classes.has(name) : Boolean(force);
                if (next) classes.add(name);
                else classes.delete(name);
                return next;
            },
            contains(name) { return classes.has(name); },
        },
        setAttribute(k, v) { attrs.set(k, String(v)); },
        getAttribute(k) { return attrs.has(k) ? attrs.get(k) : null; },
        removeAttribute(k) { attrs.delete(k); },
        hasAttribute(k) { return attrs.has(k); },
        appendChild(child) { this.children.push(child); child.parentNode = this; return child; },
        append(...nodes) { nodes.forEach((n) => this.appendChild(n)); },
        remove() {},
        replaceChildren(...nodes) { this.children = []; nodes.forEach((n) => this.appendChild(n)); },
        addEventListener(evt, fn) {
            if (!listeners.has(evt)) listeners.set(evt, []);
            listeners.get(evt).push(fn);
        },
        removeEventListener() {},
        dispatchEvent(evt) {
            (listeners.get(evt.type) || []).forEach((fn) => fn(evt));
            return true;
        },
        cloneNode() {
            const copy = createFakeElement(tag);
            copy.className = this.className;
            copy.hidden = this.hidden;
            attrs.forEach((v, k) => copy.setAttribute(k, v));
            this.classList && classes.forEach((c) => copy.classList.add(c));
            return copy;
        },
        querySelector(sel) {
            if (sel.includes('data-adasi-grid-corner-clear')) return this.children.find((c) => c.hasAttribute?.('data-adasi-grid-corner-clear')) || null;
            const tplMatch = /^template\[data-adasi-grid-icon="([^"]+)"\]$/.exec(sel);
            if (tplMatch) {
                return this.children.find((c) => c.tagName === 'TEMPLATE' && c.getAttribute('data-adasi-grid-icon') === tplMatch[1]) || null;
            }
            if (sel.startsWith('.')) {
                const cls = sel.slice(1);
                return this.children.find((c) => c.classList?.contains(cls) || String(c.className || '').split(/\s+/).includes(cls)) || null;
            }
            return null;
        },
        querySelectorAll(sel) {
            if (sel === '[data-records-nav]') {
                const out = [];
                const walk = (n) => {
                    if (n.hasAttribute?.('data-records-nav')) out.push(n);
                    (n.children || []).forEach(walk);
                };
                walk(this);
                return out;
            }
            return [];
        },
        getBoundingClientRect() { return { top: 0, left: 0, right: 800, bottom: 400, width: 800, height: 400 }; },
        closest() { return null; },
        showPopover() { this._popoverOpen = true; },
        hidePopover() { this._popoverOpen = false; },
        matches(sel) { return sel === ':popover-open' ? Boolean(this._popoverOpen) : false; },
    };
    return el;
}

function createFakeDoc() {
    return {
        createElement(tag) { return createFakeElement(tag); },
        documentElement: { clientHeight: 900 },
    };
}

test('buildSelectionColumnDef creates left-pinned Infor LN checkbox column', () => {
    const def = buildSelectionColumnDef();
    assert.equal(SELECTION_COL_ID, 'ag-Grid-SelectionColumn');
    assert.equal(def.pinned, 'left');
    assert.equal(def.lockPinned, true);
    assert.equal(def.lockPosition, 'left');
    assert.equal(def.width, 38);
});

test('persistent ID-keyed bulk selection survives record window shifts and syncs status bar', () => {
    const container = createFakeElement('section');
    const bulkBarEl = createFakeElement('div');
    const statusSelectionEl = createFakeElement('div');
    const countEl = createFakeElement('span');
    const totalEl = createFakeElement('span');
    let lastEventDetail = null;
    container.addEventListener('adasi:ag-grid:selection-change', (evt) => { lastEventDetail = evt.detail; });

    const row1 = { id: 'inv-1', cells: { invoice_amount: { raw: '1000.00', currency: 'IDR' } } };
    const row2 = { id: 'inv-2', cells: { invoice_amount: { raw: '2500.00', currency: 'IDR' } } };
    const row3 = { id: 'inv-3', cells: { invoice_amount: { raw: '500.00', currency: 'IDR' } } };

    let displayedNodes = [
        { data: row1, selected: true, isSelected() { return this.selected; }, setSelected(v) { this.selected = v; } },
        { data: row2, selected: false, isSelected() { return this.selected; }, setSelected(v) { this.selected = v; } },
    ];
    const gridApi = {
        getSelectedRows: () => displayedNodes.filter((n) => n.selected).map((n) => n.data),
        forEachNode: (cb) => displayedNodes.forEach(cb),
        deselectAll: () => displayedNodes.forEach((n) => { n.selected = false; }),
    };

    const ctrl = createGridBulkController({
        container,
        viewportEl: null,
        gridId: 'testGrid',
        bulkBarEl,
        statusSelectionEl,
        bulkCountEl: countEl,
        bulkTotalEl: totalEl,
        i18n: { selection: { selected_count: ':count selected', selected_total: 'Total: :amount' } },
        win: { CustomEvent },
        getGridApi: () => gridApi,
        persistAcrossWindows: true,
    });

    ctrl.sync({ emitEvent: true });
    assert.deepEqual(ctrl.getSelectionSummary().selectedIds, ['inv-1']);
    assert.equal(statusSelectionEl.hidden, false);
    assert.equal(bulkBarEl.hidden, false);
    assert.equal(lastEventDetail.count, 1);

    // Simulate scrolling to a new record window (row2 & row3 only); inv-1 remains stored!
    displayedNodes = [
        { data: row2, selected: false, isSelected() { return this.selected; }, setSelected(v) { this.selected = v; } },
        { data: row3, selected: false, isSelected() { return this.selected; }, setSelected(v) { this.selected = v; } },
    ];
    ctrl.rehydrateSelection();
    assert.deepEqual(ctrl.getSelectionSummary().selectedIds, ['inv-1']);

    // Select inv-3 in window 2 -> now 2 rows selected across windows!
    displayedNodes[1].selected = true;
    ctrl.sync({ emitEvent: false });
    assert.deepEqual(ctrl.getSelectionSummary().selectedIds.sort(), ['inv-1', 'inv-3']);

    // Scroll back to window 1 -> inv-1 checkbox is automatically re-checked!
    displayedNodes = [
        { data: row1, selected: false, isSelected() { return this.selected; }, setSelected(v) { this.selected = v; } },
        { data: row2, selected: false, isSelected() { return this.selected; }, setSelected(v) { this.selected = v; } },
    ];
    ctrl.rehydrateSelection();
    assert.equal(displayedNodes[0].selected, true);
    assert.equal(displayedNodes[1].selected, false);

    // Clear resets persistent map and hides inline bulk actions + status readout
    ctrl.resetOnDataReload();
    assert.deepEqual(ctrl.getSelectionSummary().selectedIds, []);
    assert.equal(statusSelectionEl.hidden, true);
    assert.equal(bulkBarEl.hidden, true);
});

test('shouldDemoteLinkCell demotes all grid link cells when demotePrimaryLink is true so navigation uses the arrow icon', () => {
    const rowData = {
        actions: [{ key: 'detail', url: '/purchasing/purchase-orders/abc', method: 'GET' }],
    };
    assert.equal(
        shouldDemoteLinkCell(
            { href: '/purchasing/purchase-orders/abc' },
            rowData,
            { demotePrimaryLink: true, drillKey: 'detail' },
        ),
        true,
    );
    assert.equal(
        shouldDemoteLinkCell(
            { href: '/attachments/po-doc-123' },
            rowData,
            { demotePrimaryLink: true, drillKey: 'detail' },
        ),
        true,
        'secondary grid column links must also demote to non-clickable text',
    );
    assert.equal(
        shouldDemoteLinkCell(
            { href: '/purchasing/purchase-orders/abc' },
            {},
            { demotePrimaryLink: true, drillKey: null },
        ),
        true,
        'grids using universal record-detail arrow without drillKey must also demote link cells',
    );
    assert.equal(
        shouldDemoteLinkCell(
            { href: '/purchasing/purchase-orders/abc' },
            rowData,
            { demotePrimaryLink: false, drillKey: 'detail' },
        ),
        false,
        'card surface keeps link clickable when demotePrimaryLink is false',
    );
});

test('buildColumnDefs hides actions column when hideActionsColumn is enabled', () => {
    const cols = [
        { field: 'pr_number', headerName: 'PR No', type: 'link' },
        { field: 'status', headerName: 'Status', type: 'status' },
        { field: 'actions', headerName: 'Action', type: 'actions' },
    ];
    const flushDefs = buildColumnDefs(cols, { hideActionsColumn: true });
    assert.equal(flushDefs.some((c) => c.field === 'actions'), false);

    const cardDefs = buildColumnDefs(cols, { hideActionsColumn: false });
    assert.equal(cardDefs.some((c) => c.field === 'actions'), true);
});

test('classifyRowCommands splits server-authorized row actions into toolbar buckets', () => {
    const row = {
        id: 'pr-1',
        actions: [
            { key: 'detail', label: 'View', url: '/pr/1', method: 'GET' },
            { key: 'edit_draft', label: 'Edit Draft', url: '/pr/1/edit', method: 'GET' },
            { key: 'duplicate_pr', label: 'Duplicate', url: '/pr/create?duplicate=1', method: 'GET' },
            { key: 'delete', label: 'Delete', url: '/pr/1', method: 'DELETE', tone: 'danger' },
            { key: 'print_receipt', label: 'Print Receipt', url: '/pr/1/print', method: 'GET', icon: 'printer' },
            { key: 'submit_draft', label: 'Submit', url: '/pr/1/submit', method: 'PUT', primary: true },
        ],
        meta: {
            smart_panel_url: '/context-panel/import-pr/pr-1',
            items_preview_url: '/pr/1/items-preview',
        },
    };

    const classified = classifyRowCommands(row, { drillKey: 'detail' });
    assert.equal(classified.deleteAction?.key, 'delete');
    assert.equal(classified.duplicateAction?.key, 'duplicate_pr');
    assert.equal(classified.printActions.length, 1);
    assert.equal(classified.printActions[0].key, 'print_receipt');
    assert.equal(classified.smartPanelUrl, '/context-panel/import-pr/pr-1');
    assert.equal(classified.previewUrl, '/pr/1/items-preview');
    assert.equal(classified.menuActions.length, 6);
    assert.equal(classified.primaryAction?.key, 'detail');
});

test('corner filter toggle updates aria-pressed, toggles QBE on left-click, and syncs active filter dot', () => {
    const doc = createFakeDoc();
    const container = createFakeElement('section');
    for (const iconName of ['list-filter', 'list-filter-off', 'filter-x']) {
        const tpl = doc.createElement('template');
        tpl.setAttribute('data-adasi-grid-icon', iconName);
        const svg = doc.createElement('svg');
        svg.dataset = { iconName };
        tpl.content = { firstElementChild: svg };
        container.appendChild(tpl);
    }
    const viewportEl = createFakeElement('div');
    const state = { qbeVisible: false, filters: {} };
    let toggled = 0;
    let cleared = 0;
    const listen = (el, evt, fn) => el?.addEventListener?.(evt, fn);

    const ctrl = createCornerFilterController({
        container,
        viewportEl,
        state,
        i18n: { toolbar: { filter_row: 'Filter row', show_filter_row: 'Show Filter Row', hide_filter_row: 'Hide Filter Row' } },
        doc,
        win: {},
        listen,
        toggleQbe: () => { toggled++; state.qbeVisible = !state.qbeVisible; },
        clearAllFilters: () => { cleared++; state.filters = {}; },
        hasActiveFilters: () => Object.keys(state.filters).length > 0,
    });

    assert.ok(ctrl.buttonEl);
    assert.equal(ctrl.buttonEl.getAttribute('aria-pressed'), 'false');
    assert.equal(ctrl.buttonEl.getAttribute('data-ui-tooltip-placement'), 'left');
    assert.equal(ctrl.buttonEl.querySelector('.ui-filter-icon-on').hidden, true);
    assert.equal(ctrl.buttonEl.querySelector('.ui-filter-icon-off').hidden, false);

    ctrl.buttonEl.dispatchEvent({ type: 'click', preventDefault() {} });
    assert.equal(toggled, 1);
    assert.equal(ctrl.buttonEl.getAttribute('aria-pressed'), 'true');
    assert.equal(ctrl.buttonEl.querySelector('.ui-filter-icon-on').hidden, false);
    assert.equal(ctrl.buttonEl.querySelector('.ui-filter-icon-off').hidden, true);

    state.filters = { status: { op: 'eq', val: 'draft' } };
    ctrl.sync();
    assert.equal(ctrl.buttonEl.classList.contains('is-active'), true);

    const menuEl = viewportEl.children.find((c) => c.getAttribute('role') === 'menu');
    const clearBtn = menuEl.querySelector('[data-adasi-grid-corner-clear]');
    assert.equal(clearBtn.getAttribute('aria-disabled'), 'false');
    clearBtn.dispatchEvent({ type: 'click', preventDefault() {} });
    assert.equal(cleared, 1);
    assert.equal(ctrl.buttonEl.classList.contains('is-active'), false);
});

test('records scrollbar renders 6 Infor LN buttons with left tooltips and aria-disabled at boundaries', async () => {
    const doc = createFakeDoc();
    const container = createFakeElement('section');
    container.id = 'poGrid';
    const viewportEl = createFakeElement('div');
    const state = { total: 120, offset: 0, windowSize: 20, loading: false };
    const fetchedOffsets = [];
    const listen = (el, evt, fn) => el?.addEventListener?.(evt, fn);

    const ctrl = createRecordsController({
        container,
        viewportEl,
        config: { mode: 'records', dataUrl: '/grid' },
        state,
        i18n: {
            records: {
                first_record: 'First Record',
                previous_records: 'Previous Record(s)',
                previous_record: 'Previous Record',
                next_record: 'Next Record',
                next_records: 'Next Record(s)',
                last_record: 'Last Record',
            },
        },
        doc,
        win: { CustomEvent, setTimeout, clearTimeout, setInterval, clearInterval },
        getGridApi: () => ({ setGridOption() {}, getDisplayedRowCount: () => 20 }),
        transport: {
            fetchRecordWindow: async ({ offset }) => {
                fetchedOffsets.push(offset);
                state.offset = offset;
                return { ok: true };
            },
        },
        listen,
    });

    const buttons = viewportEl.querySelectorAll('[data-records-nav]');
    assert.equal(buttons.length, 6);
    assert.deepEqual(
        buttons.map((b) => b.getAttribute('data-records-nav')),
        ['first', 'prev-page', 'up', 'down', 'next-page', 'last'],
    );
    buttons.forEach((btn) => {
        assert.equal(btn.getAttribute('data-ui-tooltip-placement'), 'left');
        assert.ok(btn.getAttribute('data-ui-tooltip'));
        assert.equal(btn.hasAttribute('disabled'), false, 'must use aria-disabled instead of native disabled so tooltips still appear');
    });

    ctrl.sync({ total: 120, offset: 0, count: 20 });
    assert.equal(buttons[0].getAttribute('aria-disabled'), 'true');
    assert.equal(buttons[1].getAttribute('aria-disabled'), 'true');
    assert.equal(buttons[2].getAttribute('aria-disabled'), 'true');
    assert.equal(buttons[3].getAttribute('aria-disabled'), 'false');
    assert.equal(buttons[4].getAttribute('aria-disabled'), 'false');
    assert.equal(buttons[5].getAttribute('aria-disabled'), 'false');

    // Pointerdown on Last Record -> jumps directly to maxOffset (total - windowSize = 105) after step debounce
    buttons[5].dispatchEvent({ type: 'pointerdown', button: 0, preventDefault() {} });
    await new Promise((resolve) => setTimeout(resolve, 60));
    assert.equal(fetchedOffsets[0], state.total - state.windowSize);
    assert.equal(fetchedOffsets[0], 105);
});

test('workbench-360 and pr-infor-form helpers clamp ratios, filter PR lines, and stay free of unsafe sinks', () => {
    assert.equal(clampWorkbenchRatio(10, 20, 65, 38), 20);
    assert.equal(clampWorkbenchRatio(90, 20, 65, 38), 65);
    assert.equal(clampWorkbenchRatio('invalid', 20, 65, 38), 38);

    const sampleRow = {
        line: '2',
        material: 'SKD11 Plate',
        hs_code: '7228.50.00',
        grade: 'Tool Steel',
        shape: 'Plate',
        remark: 'UT test required',
    };
    assert.equal(matchPrLineFilter(sampleRow, { material: 'skd11' }), true);
    assert.equal(matchPrLineFilter(sampleRow, { shape: 'Round Bar' }), false);
    assert.equal(matchPrLineFilter(sampleRow, { global: '7228.50' }), true);

    const forbidden = /\.(?:innerHTML|outerHTML)\s*=|insertAdjacentHTML\s*\(|document\.write\s*\(|\beval\s*\(|['"]#[0-9a-fA-F]{3,8}['"]/;
    for (const rel of ['resources/js/workbench-360.js', 'resources/js/pr-infor-form.js', 'resources/js/lookup-modal.js', 'resources/js/lookup-modal-helpers.js', 'resources/js/grid/adasi-ag-scrollbar.js']) {
        const src = readFileSync(new URL(`../../${rel}`, import.meta.url), 'utf8');
        assert.equal(forbidden.test(src), false, `${rel} must contain zero unsafe DOM sinks or raw hex colors`);
    }
});

test('non-bulk Flush rows stay selectable when enforceRowSelectable is false, while explicit bulk grids enforce meta.selectable', () => {
    const readOnlyNode = { data: { id: 'po-1', meta: { selectable: false } } };
    const eligibleNode = { data: { id: 'po-2', meta: { selectable: true } } };

    assert.equal(isRowNodeSelectable(readOnlyNode, { enforceRowSelectable: false }), true);
    assert.equal(isRowNodeSelectable(readOnlyNode, { enforceRowSelectable: true }), false);
    assert.equal(isRowNodeSelectable(eligibleNode, { enforceRowSelectable: true }), true);
    assert.equal(isRowNodeSelectable({ data: null }, { enforceRowSelectable: false }), false);
});

test('stripDefaultPinnedColumns unpins primary data columns while preserving lead checkbox and drill pins', () => {
    const defs = [
        { colId: 'ag-Grid-SelectionColumn', pinned: 'left', lockPinned: true },
        { colId: '__drill', pinned: 'left', lockPinned: true },
        { field: 'po_number', pinned: 'left', lockPinned: false },
        { field: 'supplier', pinned: null },
        { field: 'actions', pinned: 'right', lockPinned: true },
    ];
    const stripped = stripDefaultPinnedColumns(defs);
    assert.equal(stripped[0].pinned, 'left');
    assert.equal(stripped[1].pinned, 'left');
    assert.equal(stripped[2].pinned ?? null, null);
    assert.equal(stripped[3].pinned ?? null, null);
    assert.equal(stripped[4].pinned, 'right');
});

test('createViewportScrollbar mounts 6-button Infor LN rail for paginated and local Flush grids', () => {
    const doc = createFakeDoc();
    const container = createFakeElement('section');
    for (const iconName of ['list-filter', 'list-filter-off', 'filter-x']) {
        const tpl = doc.createElement('template');
        tpl.setAttribute('data-adasi-grid-icon', iconName);
        const svg = doc.createElement('svg');
        svg.dataset = { iconName };
        tpl.content = { firstElementChild: svg };
        container.appendChild(tpl);
    }
    const viewportEl = createFakeElement('div');
    const listen = (el, evt, fn) => el?.addEventListener?.(evt, fn);
    const ctrl = createViewportScrollbar({
        container,
        viewportEl,
        state: { page: 1, lastPage: 3 },
        i18n: {
            records: {
                first_record: 'First Record',
                previous_records: 'Previous Record(s)',
                previous_record: 'Previous Record',
                next_record: 'Next Record',
                next_records: 'Next Record(s)',
                last_record: 'Last Record',
            },
        },
        doc,
        win: {},
        listen,
        goToPage: () => {},
    });

    assert.ok(ctrl.railEl);
    const navButtons = [];
    const walk = (n) => {
        if (n.hasAttribute?.('data-records-nav')) navButtons.push(n);
        (n.children || []).forEach(walk);
    };
    walk(ctrl.railEl);
    assert.equal(navButtons.length, 6);
    assert.deepEqual(
        navButtons.map((b) => b.getAttribute('data-records-nav')),
        ['first', 'prev-page', 'up', 'down', 'next-page', 'last'],
    );
    navButtons.forEach((btn) => {
        assert.equal(btn.getAttribute('data-ui-tooltip-placement'), 'left');
        assert.ok(btn.getAttribute('data-ui-tooltip'));
    });
});

test('buildLookupQueryUrl encodes entity filters, sorting, context, and valueKey cleanly', () => {
    const url = buildLookupQueryUrl('/ui/lookups/suppliers', {
        search: 'Astra',
        filters: { name: 'Daido', empty: '   ' },
        sortCol: 'name',
        sortDir: 'desc',
        page: 2,
        perPage: 25,
        context: 'local',
        valueKey: 'hash',
    });
    const parsed = new URL(url);
    assert.equal(parsed.pathname, '/ui/lookups/suppliers');
    assert.equal(parsed.searchParams.get('search'), 'Astra');
    assert.equal(parsed.searchParams.get('filters[name]'), 'Daido');
    assert.equal(parsed.searchParams.get('filters[empty]'), null);
    assert.equal(parsed.searchParams.get('sort_col'), 'name');
    assert.equal(parsed.searchParams.get('sort_dir'), 'desc');
    assert.equal(parsed.searchParams.get('page'), '2');
    assert.equal(parsed.searchParams.get('per_page'), '25');
    assert.equal(parsed.searchParams.get('context'), 'local');
    assert.equal(parsed.searchParams.get('value_key'), 'hash');
});

test('lookup modal enforces Infor LN toolbar, pick icon, hairline status bar, and safe URL checks', () => {
    assert.equal(isSafeLookupUrl('/purchasing/requisitions/abc'), true);
    assert.equal(isSafeLookupUrl('javascript:alert(1)'), false);
    assert.equal(isSafeLookupUrl('//evil.test/phish'), false);
    assert.equal(isSafeLookupUrl('https://evil.test/x'), false);

    const blade = readFileSync(new URL('../../resources/views/components/ui/lookup-modal.blade.php', import.meta.url), 'utf8');
    for (const marker of [
        'data-lookup-ok',
        'data-lookup-cancel',
        'data-lookup-clear-selection',
        'data-lookup-sort-trigger',
        'data-lookup-search-toggle',
        'data-lookup-open',
        'data-lookup-new',
        'data-lookup-duplicate',
        'data-lookup-print',
        'adasiLookupHelpBtn',
        'adasiLookupSettingsBtn',
        'data-lookup-corner-filter',
        'data-lookup-rail-nav',
        'data-lookup-pick-icon',
        'data-lookup-filter-status',
        'data-lookup-scope-tag',
    ]) {
        assert.equal(blade.includes(marker), true, `lookup-modal.blade.php must render ${marker}`);
    }
    assert.equal(blade.includes('data-lookup-page'), false, 'lookup-modal.blade.php must omit legacy boxed footer pager');
    assert.equal(blade.includes('data-lookup-sort-select'), false, 'lookup-modal.blade.php must use AdasiDropdown menu instead of bordered native select');

    const browseFieldBlade = readFileSync(new URL('../../resources/views/components/ui/browse-field.blade.php', import.meta.url), 'utf8');
    assert.equal(browseFieldBlade.includes('data-ui-browse-hidden-bag'), true, 'browse-field must render hidden input bag for named multi-select fields');
    assert.equal(browseFieldBlade.includes('data-lookup-multi-pick="true"'), true, 'browse-field must support multi-pick on text mode fields');

    const js = readFileSync(new URL('../../resources/js/lookup-modal.js', import.meta.url), 'utf8');
    const helpers = readFileSync(new URL('../../resources/js/lookup-modal-helpers.js', import.meta.url), 'utf8');
    assert.equal(js.split('\n').length < 800, true, 'lookup-modal.js must remain under 800 lines');
    assert.equal(helpers.split('\n').length < 800, true, 'lookup-modal-helpers.js must remain under 800 lines');
    assert.equal(js.includes('showPickCol'), false, 'lookup-modal.js must render the left-triangle quick-pick column in multi-select mode too');
});

test('lookup modal multi-select helpers handle range selection, summary formatting, and zero-clear cleanly', () => {
    const rows = [
        { value: 'h1', label: 'PT Alpha', code: 'H1' },
        { value: 'h2', label: 'PT Beta', code: 'H2' },
        { value: 'h3', label: 'PT Gamma', code: 'H3' },
        { value: 'h4', label: 'PT Delta', code: 'H4' },
    ];
    const selectedMap = new Map();
    applyRangeSelection(rows, selectedMap, 1, 3, true);
    assert.deepEqual([...selectedMap.keys()], ['h2', 'h3', 'h4']);
    applyRangeSelection(rows, selectedMap, 3, 2, false);
    assert.deepEqual([...selectedMap.keys()], ['h2']);

    assert.deepEqual(splitMultiTextTokens('INV-001, PO-002, INV-001, '), ['INV-001', 'PO-002']);

    assert.deepEqual(formatMultiSummary([], {}, ':first (+:count more)'), { summaryText: '', fullTooltip: '' });
    assert.deepEqual(formatMultiSummary([rows[0]], {}, ':first (+:count more)'), { summaryText: 'PT Alpha', fullTooltip: '' });
    assert.deepEqual(formatMultiSummary([rows[0], rows[1], rows[2]], {}, ':first (+:count more)'), {
        summaryText: 'PT Alpha (+2 more)',
        fullTooltip: 'PT Alpha, PT Beta, PT Gamma',
    });

    const headerBox = { checked: false, indeterminate: false };
    const thead = { querySelector: (sel) => (sel === '[data-lookup-select-all]' ? headerBox : null) };
    syncSelectAllCheckbox(thead, rows, selectedMap);
    assert.equal(headerBox.checked, false);
    assert.equal(headerBox.indeterminate, true);

    applyRangeSelection(rows, selectedMap, 0, 3, true);
    syncSelectAllCheckbox(thead, rows, selectedMap);
    assert.equal(headerBox.checked, true);
    assert.equal(headerBox.indeterminate, false);

    // Confirming empty in multi-text clears text input & hides clear button
    const prevDoc = globalThis.document;
    const prevEvt = globalThis.Event;
    const prevCustom = globalThis.CustomEvent;
    const prevWin = globalThis.window;
    try {
        globalThis.Event = class { constructor(t, init = {}) { this.type = t; this.bubbles = Boolean(init.bubbles); } };
        globalThis.CustomEvent = class extends globalThis.Event { constructor(t, init = {}) { super(t, init); this.detail = init.detail; } };
        globalThis.document = {
            createElement: (tag) => ({
                tagName: tag.toUpperCase(),
                attributes: new Map(),
                setAttribute(k, v) { this.attributes.set(k, String(v)); },
            }),
            querySelector: () => null,
        };
        globalThis.window = { location: { origin: 'http://localhost' } };

        const hiddenNodes = [];
        const bagEl = { replaceChildren: (...nodes) => { hiddenNodes.splice(0, hiddenNodes.length, ...nodes); } };
        const dispEl = {
            value: '',
            title: '',
            attrs: new Map(),
            setAttribute(k, v) { this.attrs.set(k, String(v)); },
            removeAttribute(k) { this.attrs.delete(k); },
            dispatchEvent: () => true,
        };
        const clearBtn = { hidden: true };
        const fieldEl = {
            dataset: {
                lookupEntity: 'suppliers',
                lookupMode: 'multi',
                uiBrowseMultiName: 'supplier[]',
                lookupMultiValues: '[]',
                lookupMultiLabels: '{}',
            },
            classList: { contains: () => false },
            closest: () => null,
            dispatchEvent: () => true,
            querySelector(sel) {
                if (sel === '[data-ui-browse-hidden-bag]') return bagEl;
                if (sel === '[data-ui-browse-display]') return dispEl;
                if (sel === '[data-ui-browse-clear]') return clearBtn;
                return null;
            },
        };

        applyFieldSelection(fieldEl, [rows[0], rows[2]], 'multi', { selected_summary_more: ':first (+:count more)' });
        assert.equal(hiddenNodes.length, 2);
        assert.equal(hiddenNodes[0].name, 'supplier[]');
        assert.equal(hiddenNodes[0].value, 'h1');
        assert.equal(hiddenNodes[1].value, 'h3');
        assert.equal(dispEl.value, 'PT Alpha (+1 more)');
        assert.equal(dispEl.attrs.get('data-ui-tooltip'), 'PT Alpha, PT Gamma');
        assert.equal(clearBtn.hidden, false);

        applyFieldSelection(fieldEl, [], 'multi', { selected_summary_more: ':first (+:count more)' });
        assert.equal(hiddenNodes.length, 0);
        assert.equal(dispEl.value, '');
        assert.equal(clearBtn.hidden, true);

        const textVal = {
            value: '',
            title: '',
            attrs: new Map(),
            setAttribute(k, v) { this.attrs.set(k, String(v)); },
            removeAttribute(k) { this.attrs.delete(k); },
            dispatchEvent: () => true,
        };
        const textField = {
            dataset: { lookupEntity: 'source_documents', lookupMode: 'text', lookupMultiPick: 'true' },
            closest: () => null,
            dispatchEvent: () => true,
            querySelector(sel) {
                if (sel === '[data-ui-browse-value]' || sel === '[data-ui-browse-display]') return textVal;
                return null;
            },
        };
        applyFieldSelection(textField, [{ value: 'PO-001' }, { value: 'INV-002' }], 'text');
        assert.equal(textVal.value, 'PO-001, INV-002');
        assert.equal(textVal.attrs.get('data-ui-tooltip'), 'PO-001, INV-002');
    } finally {
        globalThis.document = prevDoc;
        globalThis.Event = prevEvt;
        globalThis.CustomEvent = prevCustom;
        globalThis.window = prevWin;
    }
});

test('lookup modal context bar, select QBE cells, and unlabeled-column sort menu stay pure DOM and accessible', () => {
    const prevDoc = globalThis.document;
    try {
        globalThis.document = createFakeDoc();

        const contextBarEl = createFakeElement('div');
        contextBarEl.hidden = true;
        renderLookupContextBar(contextBarEl, { label: 'Unit Set', code: '001', name: 'Standard Unit Set' });
        assert.equal(contextBarEl.hidden, false);
        assert.equal(contextBarEl.children.length, 3);
        assert.equal(contextBarEl.children[0].textContent, 'Unit Set:');
        assert.equal(contextBarEl.children[1].textContent, '001');
        assert.equal(contextBarEl.children[2].textContent, 'Standard Unit Set');

        renderLookupContextBar(contextBarEl, null);
        assert.equal(contextBarEl.hidden, true);
        assert.equal(contextBarEl.children.length, 0);

        let triggeredVal = null;
        const selectQbe = buildLookupQbeCell(
            {
                key: 'inventory',
                label: 'Inventory',
                filterable: true,
                filter_type: 'select',
                filter_options: [{ value: 'Yes', label: 'Yes' }, { value: 'No', label: 'No' }],
            },
            'Yes',
            { all_option: 'All' },
            { onInput: () => {}, onEnter: (v) => { triggeredVal = v; } },
        );
        assert.equal(selectQbe.children[0].textContent, '=');
        const selEl = selectQbe.children[1];
        assert.equal(selEl.tagName, 'SELECT');
        assert.equal(selEl.children.length, 3);
        selEl.value = 'No';
        selEl.dispatchEvent({ type: 'change' });
        assert.equal(triggeredVal, 'No');

        const unlabeledTextQbe = buildLookupQbeCell(
            { key: 'description', label: '', aria_label: 'Description', filterable: true },
            '',
            {},
            { onInput: () => {}, onEnter: () => {} },
        );
        assert.equal(unlabeledTextQbe.children[1].getAttribute('aria-label'), 'Description filter');

        const sortMenu = createFakeElement('ul');
        renderLookupSortMenu({
            sortMenu,
            sortTrigger: createFakeElement('button'),
            columns: [{ key: 'description', label: '', aria_label: 'Description', sortable: true }],
            sortCol: 'description',
            sortDir: 'asc',
            checkTemplate: null,
            i18n: { sort_asc: ':column (A-Z)', sort_desc: ':column (Z-A)' },
            onPick: () => {},
        });
        assert.equal(sortMenu.children.length, 2);
        assert.equal(sortMenu.children[0].children[0].children[1].textContent, 'Description (A-Z)');
    } finally {
        globalThis.document = prevDoc;
    }
});

test('corner filter spans full .ag-header height (header + filter row) and updates on resize/toggle', () => {
    const doc = createFakeDoc();
    const container = createFakeElement('section');
    for (const iconName of ['list-filter', 'list-filter-off', 'filter-x']) {
        const tpl = doc.createElement('template');
        tpl.setAttribute('data-adasi-grid-icon', iconName);
        const svg = doc.createElement('svg');
        svg.dataset = { iconName };
        tpl.content = { firstElementChild: svg };
        container.appendChild(tpl);
    }
    const viewportEl = createFakeElement('div');
    const props = new Map();
    viewportEl.style = { setProperty: (k, v) => props.set(k, v) };

    const agHeader = createFakeElement('div');
    agHeader.className = 'ag-header';
    agHeader.classList.add('ag-header');
    agHeader.offsetHeight = 68;
    agHeader.offsetTop = 1;
    const headerRow = createFakeElement('div');
    headerRow.className = 'ag-header-row-column';
    headerRow.classList.add('ag-header-row-column');
    headerRow.offsetHeight = 34;
    agHeader.appendChild(headerRow);
    viewportEl.appendChild(agHeader);
    viewportEl.querySelector = (sel) => (sel === '.ag-header' ? agHeader : (sel === '.ag-header-row-column' ? headerRow : null));

    let observerCb = null;
    class FakeResizeObserver {
        constructor(cb) { observerCb = cb; }
        observe() {}
        disconnect() {}
    }

    let resizedCount = 0;
    const state = { qbeVisible: true, filters: {}, isEmpty: true };
    const ctrl = createCornerFilterController({
        container,
        viewportEl,
        state,
        i18n: { toolbar: { filter_row: 'Filter row', show_filter_row: 'Show Filter Row', hide_filter_row: 'Hide Filter Row' } },
        doc,
        win: { ResizeObserver: FakeResizeObserver },
        listen: (el, evt, fn) => el?.addEventListener?.(evt, fn),
        toggleQbe: () => { state.qbeVisible = !state.qbeVisible; },
        clearAllFilters: () => {},
        hasActiveFilters: () => false,
        onHeaderResize: () => { resizedCount += 1; },
    });

    assert.equal(props.get('--ui-ag-corner-header-height'), '69px');
    ctrl.buttonEl.dispatchEvent({ type: 'click', preventDefault() {} });
    assert.equal(state.qbeVisible, false);
    assert.equal(ctrl.buttonEl.getAttribute('aria-pressed'), 'false');

    agHeader.offsetHeight = 34;
    observerCb?.();
    assert.equal(props.get('--ui-ag-corner-header-height'), '35px');
    assert.equal(resizedCount, 1);

    ctrl.destroy();
});

test('an empty grid is measured again once its horizontal scrollbar has a height', () => {
    const header = Object.assign(createFakeElement('div'), { offsetHeight: 57, offsetTop: 0 });
    header.classList.add('ag-header');
    const scrollbar = Object.assign(createFakeElement('div'), { offsetHeight: 0 });
    const viewportEl = createFakeElement('div');
    viewportEl.querySelector = (sel) => ({ '.ag-header': header, '.ag-body-horizontal-scroll': scrollbar })[sel] ?? null;

    const observed = [];
    let resized = null;
    let measurements = 0;
    const ctrl = createCornerFilterController({
        container: createFakeElement('section'),
        viewportEl,
        state: { qbeVisible: true, filters: {}, isEmpty: true },
        doc: createFakeDoc(),
        win: {
            ResizeObserver: class {
                constructor(callback) { resized = callback; }
                observe(el) { observed.push(el); }
                disconnect() {}
            },
        },
        listen: () => {},
        onHeaderResize: () => { measurements += 1; },
    });
    assert.deepEqual(observed, [header, scrollbar]);

    resized();
    assert.equal(measurements, 0, 'nothing has changed size yet');

    scrollbar.offsetHeight = 16;
    resized();
    assert.equal(measurements, 1);

    ctrl.destroy();
});

test('lookup modal QBE cell preserves operator button, active filter icon, and structured URL params', () => {
    const prevDoc = globalThis.document;
    try {
        globalThis.document = createFakeElement('document');
        globalThis.document.createElement = (tag) => createFakeElement(tag);

        let lastInput = null;
        const textCell = buildLookupQbeCell(
            { key: 'material_code', label: 'Code', filterable: true },
            { op: 'starts', val: 'SKD' },
            { qbe: { operators: { starts: 'Starts with' } } },
            {
                onInput: (v) => { lastInput = v; },
                onEnter: () => {},
            },
        );
        assert.equal(textCell.children[0].tagName, 'BUTTON');
        assert.equal(textCell.children[0].textContent, '[A');
        assert.equal(textCell.children[0].getAttribute('data-zoom-op-btn'), 'material_code');
        assert.equal(textCell.children[1].value, 'SKD');
        assert.equal(textCell.children[2].hidden, false);

        // Typing does NOT reset `[A` back to `[A]`
        textCell.children[1].value = 'SKD11';
        textCell.children[1].dispatchEvent({ type: 'input' });
        assert.equal(lastInput, 'SKD11');
        assert.equal(textCell.children[0].textContent, '[A');

        // Structured operators serialize accurately alongside backward-compatible scalars
        const url = new URL(buildLookupQueryUrl('/ui/lookups/materials', {
            filters: {
                material_code: { op: 'starts', val: 'SKD' },
                raw_category: { op: 'empty' },
                year: { op: 'between', val: '2025', val_to: '2026' },
            },
        }));
        assert.equal(url.searchParams.get('filters[material_code][op]'), 'starts');
        assert.equal(url.searchParams.get('filters[material_code][val]'), 'SKD');
        assert.equal(url.searchParams.get('filters[raw_category][op]'), 'empty');
        assert.equal(url.searchParams.get('filters[year][op]'), 'between');
        assert.equal(url.searchParams.get('filters[year][val]'), '2025');
        assert.equal(url.searchParams.get('filters[year][val_to]'), '2026');
    } finally {
        globalThis.document = prevDoc;
    }
});

test('Zoom modal CSS enforces uniform QBE height across operator pills, inputs, date triggers, status triggers, and enhanced selects', () => {
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(
        css,
        /dialog:is\(\.ui-search-zoom-dialog,\s*\.ui-lookup-modal\)\s+\.ui-lookup-modal__qbe-cell\s+\.ui-custom-select\s*>\s*\.ui-custom-select__trigger/,
        'QBE enhanced selects inside both Zoom dialogs must override default 40px adasi-select height',
    );
    assert.match(
        css,
        /max-height:\s*var\(--ui-density-ag-qbe-min,\s*1\.625rem\)/,
        'All Zoom QBE controls must share the same max-height token so none renders taller',
    );
});

test('AG Grid bookmark and favorite toggle buttons fill their SVG icons when aria-pressed="true"', () => {
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(
        css,
        /:is\(\[data-adasi-grid-bookmark\],\s*\[data-adasi-grid-favorite\]\)\[aria-pressed="true"\]\s+svg,\s*:is\(\[data-adasi-grid-bookmark\],\s*\[data-adasi-grid-favorite\]\)\[aria-pressed="true"\]\s+svg\s+:is\(path,\s*polygon\)\s*\{\s*fill:\s*currentColor;/,
        'Pressed bookmark and favorite toolbar buttons must fill their SVG icons via currentColor',
    );
    assert.match(
        css,
        /@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{[\s\S]*?:is\(\[data-adasi-grid-bookmark\],\s*\[data-adasi-grid-favorite\]\)\s+svg\s*\{\s*transition:\s*none;/,
        'Bookmark and favorite SVG transitions must honor prefers-reduced-motion: reduce',
    );
});
