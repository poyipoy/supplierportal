import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createAdasiAgGrid } from '../../resources/js/grid/adasi-ag-grid.js';
import { buildColumnDefs } from '../../resources/js/grid/adasi-ag-columns.js';
import { bindCellFocusDismiss, createSortFilterHandlers } from '../../resources/js/grid/adasi-ag-grid-events.js';
import { createInlineGuardDialog } from '../../resources/js/grid/adasi-ag-inline-dialog.js';
import { createInlineGridController } from '../../resources/js/grid/adasi-ag-inline-controller.js';
import { createInlineInputEditorClass, createInlineSelectEditorClass } from '../../resources/js/grid/adasi-ag-inline-editors.js';
import { syncHeaderEditableIndicators } from '../../resources/js/grid/adasi-ag-qbe-indicators.js';
import { createAgCellRendererClass } from '../../resources/js/grid/adasi-ag-renderers.js';

function createDomHarness() {
    class El {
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
            this.id = '';
            this.type = '';
            this.autocomplete = '';
            this.spellcheck = false;
            this.maxLength = 0;
            this.tabIndex = 0;
            this.hidden = false;
            this.disabled = false;
            this.open = false;
            this.style = { setProperty() {}, removeProperty() {} };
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
                    if (force === true) this.classList.add(name);
                    else if (force === false) this.classList.remove(name);
                    else if (this.classList.contains(name)) this.classList.remove(name);
                    else this.classList.add(name);
                },
                contains: (name) => this.className.split(/\s+/).includes(name),
            };
        }
        setAttribute(k, v) {
            this.attrs.set(String(k), String(v));
            if (k === 'id') this.id = String(v);
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                this.dataset[camel] = String(v);
            }
        }
        getAttribute(k) { return this.attrs.has(String(k)) ? this.attrs.get(String(k)) : null; }
        hasAttribute(k) { return this.attrs.has(String(k)); }
        removeAttribute(k) { this.attrs.delete(String(k)); }
        appendChild(child) { child.parentNode = this; this.children.push(child); return child; }
        insertBefore(child, ref) {
            if (child.parentNode === this) {
                const prev = this.children.indexOf(child);
                if (prev !== -1) this.children.splice(prev, 1);
            } else if (child.parentNode) {
                child.parentNode.removeChild(child);
            }
            child.parentNode = this;
            const idx = this.children.indexOf(ref);
            if (idx === -1) this.children.push(child);
            else this.children.splice(idx, 0, child);
            return child;
        }
        get nextElementSibling() {
            if (!this.parentNode) return null;
            const idx = this.parentNode.children.indexOf(this);
            return idx !== -1 && idx + 1 < this.parentNode.children.length ? this.parentNode.children[idx + 1] : null;
        }
        get isConnected() {
            let cur = this;
            while (cur) {
                if (cur === this.ownerDocument?.body) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        append(...nodes) { nodes.forEach((n) => this.appendChild(n)); }
        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx !== -1) this.children.splice(idx, 1);
            child.parentNode = null;
        }
        remove() { this.parentNode?.removeChild(this); }
        replaceChildren(...nodes) { this.children = []; nodes.forEach((n) => this.appendChild(n)); }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, []);
            this.listeners.get(type).push(fn);
        }
        removeEventListener(type, fn) {
            const list = this.listeners.get(type);
            if (list) this.listeners.set(type, list.filter((f) => f !== fn));
        }
        dispatchEvent(evt) {
            const eventObj = evt instanceof Event ? evt : { target: this, ...evt };
            let cur = this;
            let stopped = false;
            if (!(evt instanceof Event)) {
                const origStop = eventObj.stopPropagation;
                const origStopImm = eventObj.stopImmediatePropagation;
                eventObj.stopPropagation = () => { stopped = true; origStop?.call?.(eventObj); };
                eventObj.stopImmediatePropagation = () => { stopped = true; origStopImm?.call?.(eventObj); };
            }
            while (cur) {
                for (const fn of cur.listeners.get(eventObj.type) || []) {
                    fn(eventObj);
                    if (stopped) return true;
                }
                if (eventObj.bubbles === false) break;
                cur = cur.parentNode;
            }
            return true;
        }
        focus() { if (this.ownerDocument) this.ownerDocument.activeElement = this; }
        select() {}
        scrollIntoView() {}
        showPopover() {}
        hidePopover() {}
        showModal() { this.open = true; }
        close() { this.open = false; }
        getBoundingClientRect() { return { top: 40, left: 40, right: 240, bottom: 72, width: 200, height: 32 }; }
        matches(selector) {
            return selector.split(',').some((rawPart) => {
                const tokens = rawPart.trim().split(/\s+/).filter(Boolean);
                if (tokens.length === 0) return false;
                const matchSingle = (el, part) => {
                    if (!el) return false;
                    const sub = part.match(/^[a-zA-Z0-9_-]+|\.[a-zA-Z0-9_-]+|#[a-zA-Z0-9_-]+|\[[^\]]+\]/g);
                    if (!sub || sub.join('') !== part) return false;
                    return sub.every((tok) => {
                        if (tok.startsWith('[') && tok.endsWith(']')) {
                            const inner = tok.slice(1, -1);
                            const eq = inner.indexOf('=');
                            if (eq === -1) return el.hasAttribute(inner);
                            const k = inner.slice(0, eq);
                            const v = inner.slice(eq + 1).replace(/^["']|["']$/g, '');
                            return el.getAttribute(k) === v;
                        }
                        if (tok.startsWith('.')) return el.classList.contains(tok.slice(1));
                        if (tok.startsWith('#')) return el.id === tok.slice(1);
                        return el.tagName === tok.toUpperCase();
                    });
                };
                if (!matchSingle(this, tokens[tokens.length - 1])) return false;
                let cur = this.parentNode;
                for (let i = tokens.length - 2; i >= 0; i -= 1) {
                    while (cur && !matchSingle(cur, tokens[i])) cur = cur.parentNode;
                    if (!cur) return false;
                    cur = cur.parentNode;
                }
                return true;
            });
        }
        closest(selector) {
            let cur = this;
            while (cur) {
                if (cur.matches(selector)) return cur;
                cur = cur.parentNode;
            }
            return null;
        }
        contains(other) {
            let cur = other;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentNode;
            }
            return false;
        }
        querySelectorAll(selector) {
            const out = [];
            const walk = (node) => {
                for (const c of node.children) {
                    if (c.matches(selector)) out.push(c);
                    walk(c);
                }
            };
            walk(this);
            return out;
        }
        querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    }

    const rootEl = new El('html');
    rootEl.dataset.density = 'comfortable';
    rootEl.dataset.theme = 'light';
    const body = new El('body');
    const docListeners = new Map();
    const doc = {
        documentElement: rootEl,
        head: new El('head'),
        body,
        activeElement: null,
        createElement: (tag) => { const el = new El(tag); el.ownerDocument = doc; return el; },
        createTextNode: (txt) => ({ textContent: String(txt) }),
        querySelector: (sel) => body.querySelector(sel),
        querySelectorAll: (sel) => body.querySelectorAll(sel),
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        removeEventListener: (type, fn) => {
            docListeners.set(type, (docListeners.get(type) || []).filter((f) => f !== fn));
        },
    };
    return { doc, docListeners, body, rootEl, El };
}

test('createAdasiAgGrid mounts inline grid without TDZ crash and hydrates inline store before rowData renders', async () => {
    const { doc, docListeners, body } = createDomHarness();
    const section = doc.createElement('section');
    section.id = 'matGrid';
    section.setAttribute('data-adasi-ag-grid', '');
    section.setAttribute('data-grid-mode', 'paginated');

    const viewport = doc.createElement('div');
    viewport.setAttribute('data-adasi-ag-grid-viewport', '');
    const footer = doc.createElement('footer');
    footer.setAttribute('data-adasi-grid-footer', '');
    section.append(viewport, footer);
    body.appendChild(section);

    let readyEventFired = false;
    section.addEventListener('adasi:ag-grid:ready', () => { readyEventFired = true; });

    let capturedOptions = null;
    let editableRuleAtRowDataRender = null;
    let readonlyRuleAtRowDataRender = null;
    let clearedFocus = 0;
    let stoppedCancelArg = null;
    const rowsById = new Map();
    const fakeCreateGrid = (_el, opts) => {
        capturedOptions = opts;
        return {
            setGridOption(k, v) {
                if (k === 'rowData' && Array.isArray(v) && v.length > 0) {
                    v.forEach((r) => rowsById.set(String(r.id), { data: r, setData(next) { this.data = next; } }));
                    const colDef = opts.columnDefs.find((c) => c.colId === 'material_name');
                    const params = { node: { rowPinned: null }, data: v[0] };
                    editableRuleAtRowDataRender = colDef.cellClassRules['ui-ag-cell--editable'](params);
                    readonlyRuleAtRowDataRender = colDef.cellClassRules['ui-ag-cell--inline-readonly'](params);
                }
            },
            getRowNode: (id) => rowsById.get(String(id)) || null,
            refreshCells: () => {},
            getEditingCells: () => [{ rowIndex: 0 }],
            getFocusedCell: () => ({ rowIndex: 0 }),
            stopEditing: (cancel) => { stoppedCancelArg = cancel; },
            clearFocusedCell: () => { clearedFocus += 1; },
            getColumnState: () => [],
            applyColumnState: () => true,
            getFilterModel: () => ({}),
            setFilterModel: () => {},
            getSelectedRows: () => [],
            deselectAll: () => {},
            destroy: () => {},
        };
    };

    const fetched = [];
    const controller = createAdasiAgGrid(section, {
        doc,
        win: { requestAnimationFrame: (fn) => fn() },
        createGridImpl: fakeCreateGrid,
        themeBase: { withParams: (p) => ({ params: p }) },
        dataUrl: '/admin/material-hs-code/materials/grid-data',
        inlineEditUrl: '/admin/material-hs-code/materials/inline-edit',
        columns: [
            {
                field: 'material_name',
                headerName: 'Material Name',
                inline: { editable: true, editor: 'text', required: true },
            },
        ],
        fetchImpl: async (url) => {
            fetched.push(url);
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    data: [{
                        id: 'hash-1',
                        cells: { material_name: { raw: 'Steel Bolt', formatted: 'Steel Bolt' } },
                        meta: {
                            inline: {
                                editable: true,
                                version: 'v1',
                                values: { material_name: 'Steel Bolt' },
                                disabled_fields: [],
                            },
                        },
                    }],
                    pagination: { page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 },
                }),
            };
        },
    });

    assert.equal(readyEventFired, true);
    assert.ok(capturedOptions?.components?.adasiInlineText);
    assert.ok(capturedOptions?.components?.adasiInlineNumber);
    assert.ok(capturedOptions?.components?.adasiInlineSelect);
    assert.ok(capturedOptions?.components?.adasiInlineDate);

    await new Promise((resolve) => setTimeout(resolve, 15));
    assert.equal(fetched.length, 1);
    assert.equal(editableRuleAtRowDataRender, true);
    assert.equal(readonlyRuleAtRowDataRender, false);

    // Random click outside the grid cells commits inline edit and clears focus via wired controller
    for (const fn of docListeners.get('pointerdown') || []) {
        fn({ type: 'pointerdown', button: 0, target: body });
    }
    assert.equal(stoppedCancelArg, false);
    assert.equal(clearedFocus, 1);
    controller.destroy();
});

test('createSortFilterHandlers QBE dirty-guard Cancel restores AG Grid raw filter model instead of ADASI filter object', async () => {
    const rawBolt = { material_name: { filterType: 'text', type: 'contains', filter: 'bolt' } };
    const rawScrew = { material_name: { filterType: 'text', type: 'contains', filter: 'screw' } };
    let currentFilterModel = rawBolt;
    const setFilterCalls = [];
    const api = {
        getFilterModel: () => currentFilterModel,
        setFilterModel: (m) => { setFilterCalls.push(m); currentFilterModel = m || {}; },
    };

    const state = { filters: {}, sort: [], page: 1, qbeVisible: true };
    let dirty = false;
    let guardedCancel = null;
    const handlers = createSortFilterHandlers({
        state,
        mode: 'paginated',
        i18n: {},
        columnLabels: { material_name: 'Material Name' },
        columnMetaMap: { material_name: { field: 'material_name', filter: 'text' } },
        pendingOperators: new Map(),
        transport: { scheduleDebouncedReload() {}, abortInfiniteGeneration() {}, reload() {} },
        announce() {},
        syncEmptyState() {},
        syncQbeChips() {},
        persistViewLayout() {},
        autoSizer: { schedule() {} },
        isApplyingViewState: () => false,
        setApplyingViewState: () => {},
        isFilterChangeSuppressed: () => false,
        setFilterChangeSuppressed: () => {},
        getGridApi: () => api,
        inlineController: {
            isDirty: () => dirty,
            guardTransition: (_fn, opts) => { guardedCancel = opts?.onCancel; return Promise.resolve('cancel'); },
        },
    });

    handlers.onFilterChanged({ api });
    assert.deepEqual(state.filters, { material_name: { op: 'contains', val: 'bolt' } });

    dirty = true;
    currentFilterModel = rawScrew;
    handlers.onFilterChanged({ api });
    assert.equal(typeof guardedCancel, 'function');
    guardedCancel();

    assert.deepEqual(setFilterCalls.at(-1), rawBolt);
});

test('select editor respects nullLabel & sublabel, decimal editor honors precision, and guard dialog uses token button classes', () => {
    const { doc } = createDomHarness();
    const SelectEditor = createInlineSelectEditorClass({ doc, win: { innerWidth: 1200, innerHeight: 800 } });
    const selectEd = new SelectEditor();
    selectEd.init({
        eventKey: 'Enter',
        node: { data: { id: 'dept-1' } },
        column: { getColId: () => 'head_employee_id' },
        colDef: {
            colId: 'head_employee_id',
            headerName: 'Department Head',
            inline: {
                editable: true,
                editor: 'select',
                nullable: true,
                nullLabel: '(No Head)',
                options: [{ value: '10', label: 'Budi', sublabel: 'IT' }],
            },
        },
        getInitialEditValue: () => '',
        api: { stopEditing() {}, setFocusedCell() {} },
    });

    assert.equal(selectEd.allOptions[0].label, '(No Head)');
    assert.equal(selectEd.allOptions[1].subtitle, 'IT');
    assert.equal(selectEd.triggerText.textContent, '(No Head)');

    const NumEditor = createInlineInputEditorClass({ numeric: true, doc, win: { innerWidth: 1200, innerHeight: 800 } });
    const numEd = new NumEditor();
    numEd.init({
        eventKey: 'F2',
        node: { data: { id: 'gr-1' } },
        column: { getColId: () => 'qty' },
        colDef: {
            colId: 'qty',
            headerName: 'Qty',
            inline: { editable: true, editor: 'decimal', precision: 3 },
        },
        getInitialEditValue: () => '12.500',
        api: { stopEditing() {}, setFocusedCell() {} },
    });
    assert.equal(numEd.input.getAttribute('inputmode'), 'decimal');

    const dlg = createInlineGuardDialog({ doc, i18n: {} });
    dlg.promptChoice({ statusText: '1 cell' });
    const dialogEl = doc.body.querySelector('dialog[data-adasi-ag-inline-guard="true"]');
    const saveBtn = dialogEl.querySelector('.ui-ag-inline-guard-dialog__actions [data-inline-guard-choice="save"]');
    const discardBtn = dialogEl.querySelector('.ui-ag-inline-guard-dialog__actions [data-inline-guard-choice="discard"]');
    const cancelBtn = dialogEl.querySelector('.ui-ag-inline-guard-dialog__actions [data-inline-guard-choice="cancel"]');
    assert.equal(saveBtn.classList.contains('ui-ag-inline-guard-dialog__btn'), true);
    assert.equal(saveBtn.classList.contains('ui-ag-inline-guard-dialog__btn--primary'), true);
    assert.equal(discardBtn.classList.contains('ui-ag-inline-guard-dialog__btn--danger'), true);
    assert.equal(cancelBtn.classList.contains('ui-ag-inline-guard-dialog__btn--ghost'), true);
    assert.equal(saveBtn.classList.contains('ui-btn'), false);
});

test('inline UI polish: header pencil badge, select cursor rule, cell-corner dirty triangle, select checkmarks, guard dialog modal header/focus-trap, status icon, and banner dismiss', async () => {
    const { doc, docListeners, body } = createDomHarness();

    // 1. Editable header pencil decoration without disturbing filter indicators
    const viewport = doc.createElement('div');
    const hdrRow = doc.createElement('div');
    hdrRow.className = 'ag-header-row-column';
    const editableHdr = doc.createElement('div');
    editableHdr.className = 'ag-header-cell ui-ag-header--inline-editable';
    editableHdr.setAttribute('col-id', 'material_name');
    const lbl = doc.createElement('div');
    lbl.className = 'ag-header-cell-label';
    const txt = doc.createElement('span');
    txt.className = 'ag-header-cell-text';
    txt.textContent = 'Material Name';
    const qbeIcon = doc.createElement('span');
    qbeIcon.className = 'ui-ag-header-filter-indicator';
    lbl.append(txt, qbeIcon);
    editableHdr.appendChild(lbl);

    const readonlyHdr = doc.createElement('div');
    readonlyHdr.className = 'ag-header-cell';
    readonlyHdr.setAttribute('col-id', 'updated_at');
    const roLbl = doc.createElement('div');
    roLbl.className = 'ag-header-cell-label';
    readonlyHdr.appendChild(roLbl);

    hdrRow.append(editableHdr, readonlyHdr);
    viewport.appendChild(hdrRow);

    syncHeaderEditableIndicators(viewport, {
        columnMetaMap: { material_name: { inline: { editable: true } }, updated_at: {} },
        doc,
    });
    const pencilBadge = editableHdr.querySelector('.ui-ag-header-edit-icon');
    assert.ok(pencilBadge);
    assert.equal(pencilBadge.getAttribute('aria-hidden'), 'true');
    assert.equal(lbl.children.indexOf(pencilBadge) < lbl.children.indexOf(qbeIcon), true);
    assert.equal(readonlyHdr.querySelector('.ui-ag-header-edit-icon'), null);

    // 2. Editable select column emits .ui-ag-cell--editable-select and renderer drops inner dirty mark inside padded host
    const stubCtrl = {
        isCellEditable: () => true,
        isCellDirty: () => true,
        getCellError: () => null,
        getRowErrors: () => null,
        getValue: () => 'A',
        getBaselineMeta: () => null,
        buildDraftCellOverlay: (_id, _col, cell) => ({ cell: { ...cell, raw: 'A', formatted: 'Alpha' }, dirty: true, error: null, rowError: null }),
    };
    const colDefs = buildColumnDefs([{
        field: 'category',
        headerName: 'Category',
        inline: { editable: true, editor: 'select', options: [{ value: 'A', label: 'Alpha' }] },
    }], { doc, inlineController: stubCtrl });
    assert.equal(colDefs[0].cellClassRules['ui-ag-cell--editable-select']({ node: { rowPinned: null }, data: { id: 'r1' } }), true);

    const RendererClass = createAgCellRendererClass({ type: 'text', field: 'category', doc, inlineController: stubCtrl });
    const r = new RendererClass();
    r.init({ data: { id: 'r1', cells: { category: { raw: 'A', formatted: 'Alpha' } } } });
    assert.equal(r.getGui().getAttribute('data-inline-dirty'), 'true');
    assert.equal(r.getGui().querySelector('.ui-ag-inline-dirty-mark'), null);

    // 3. Select editor wraps chevron cleanly and marks selected option with check element
    const SelectEditor = createInlineSelectEditorClass({ doc, win: { innerWidth: 1200, innerHeight: 800 } });
    const sel = new SelectEditor();
    sel.init({
        eventKey: 'Enter',
        node: { data: { id: 'r1' } },
        column: { getColId: () => 'category' },
        colDef: {
            colId: 'category',
            headerName: 'Category',
            inline: {
                editable: true,
                editor: 'select',
                options: [
                    { value: 'A', label: 'Alpha' },
                    { value: 'B', label: 'Beta' },
                ],
            },
        },
        getInitialEditValue: () => 'A',
        api: { stopEditing() {}, setFocusedCell() {} },
    });
    assert.ok(sel.trigger.querySelector('.ui-ag-inline-editor__select-chev'));
    assert.ok(sel.listbox.querySelector('.ui-ag-inline-select-popover__option.is-selected .ui-ag-inline-select-popover__check'));

    // 4. Guard dialog modal header, close button, Escape, and focus trap
    const opener = doc.createElement('button');
    body.appendChild(opener);
    opener.focus();
    const dlg = createInlineGuardDialog({ doc, i18n: { inline: { guard_title: 'Unsaved' } } });
    const choicePromise = dlg.promptChoice({ statusText: 'Modify' });
    const dialogEl = doc.body.querySelector('dialog[data-adasi-ag-inline-guard="true"]');
    assert.ok(dialogEl.querySelector('.ui-ag-inline-guard-dialog__header'));
    const closeBtn = dialogEl.querySelector('.ui-ag-inline-guard-dialog__close');
    assert.equal(closeBtn.getAttribute('data-inline-guard-choice'), 'cancel');
    closeBtn.dispatchEvent({ type: 'click', target: closeBtn });
    assert.equal(await choicePromise, 'cancel');
    assert.equal(doc.activeElement, opener);

    // 5. Controller sets data-grid-inline-enabled, structured statusbar text, and dismissible error banner
    const section = doc.createElement('section');
    const saveBtn = doc.createElement('button');
    saveBtn.setAttribute('data-adasi-grid-save', '');
    const statusEl = doc.createElement('span');
    statusEl.setAttribute('data-adasi-grid-inline-status', '');
    statusEl.hidden = true;
    const bannerEl = doc.createElement('div');
    bannerEl.setAttribute('data-adasi-grid-inline-banner', '');
    bannerEl.hidden = true;
    section.append(saveBtn, statusEl, bannerEl);
    body.appendChild(section);

    const gridRow = {
        id: 'mat-1',
        cells: { material_name: { raw: 'Bolt', formatted: 'Bolt' } },
        meta: { inline: { editable: true, version: 'v1', values: { material_name: 'Bolt' }, disabled_fields: [] } },
    };
    const inlineCtrl = createInlineGridController({
        container: section,
        viewportEl: viewport,
        gridId: 'testGrid',
        config: { inlineEditUrl: '/inline-save', initialRows: [gridRow] },
        columns: [{ field: 'material_name', headerName: 'Material Name', inline: { editable: true, editor: 'text' } }],
        doc,
        win: { CustomEvent: class { constructor(t, o) { this.type = t; this.detail = o?.detail; } } },
        fetchFn: async () => ({
            ok: false,
            status: 500,
            json: async () => { throw new Error('boom'); },
        }),
        getGridApi: () => ({ getRowNode: () => null, refreshCells: () => {} }),
        listen: (el, type, fn, opts) => el?.addEventListener?.(type, fn, opts),
    });

    assert.equal(section.dataset.gridInlineEnabled, 'true');
    inlineCtrl.onCellValueCommitted({ rowId: 'mat-1', colKey: 'material_name', newValue: 'Nut' });
    assert.equal(section.dataset.gridInlineDirty, 'true');
    assert.match(statusEl.querySelector('.ui-ag-statusbar__inline-text')?.textContent || '', /1 unsaved cell/i);

    await inlineCtrl.save();
    assert.equal(bannerEl.hidden, false);
    const dismissBtn = bannerEl.querySelector('[data-inline-banner-dismiss="true"]');
    assert.ok(dismissBtn);
    dismissBtn.dispatchEvent({ type: 'click', target: dismissBtn });
    assert.equal(bannerEl.hidden, true);

    // 6. CSS craft invariants check (corner dirty triangle on .ag-cell, 13px editor font, neutral toolbar save/revert, hoverless cell borders, zero transition:all)
    const appCss = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    const flushCss = readFileSync(new URL('../../resources/css/flush/grid.css', import.meta.url), 'utf8');
    assert.match(appCss, /\.ui-ag-grid \.ag-cell\.ui-ag-cell--dirty::after\s*\{[^}]*inset-block-start:\s*0;\s*inset-inline-start:\s*0;/s);
    assert.match(appCss, /\.ui-ag-inline-editor__input\s*\{[^}]*font-size:\s*0\.8125rem;/s);
    assert.match(appCss, /\.ui-ag-inline-editor__select-trigger\s*\{[^}]*font-size:\s*0\.8125rem;/s);
    assert.equal(/\[data-adasi-grid-save\][^{]*\{[^}]*background-color:\s*var\(--md-primary\)/s.test(flushCss), false);
    assert.equal(/\[data-adasi-grid-save-exit\][^{]*border-color:\s*var\(--ui-input-border\)/s.test(flushCss), false);
    assert.match(appCss, /\.ui-ag-grid \.ag-cell\.ui-ag-cell--editable:not\(\.ag-cell-inline-editing\):hover\s*\{\s*cursor:\s*text;\s*\}/s);
    assert.equal(/\.ui-ag-cell--(?:editable|dirty):not\(\.ag-cell-inline-editing\):hover\s*\{[^}]*(?:box-shadow|outline|border|background-color)\s*:/s.test(appCss), false);
    assert.equal(/transition\s*:\s*all\b|will-change\s*:\s*all\b/i.test(appCss.slice(appCss.indexOf('Quick Inline Editing'))), false);
});

test('cell focus highlight stays hidden on 1-click pointer focus, visible for edit/keyboard, and clears on random click outside', () => {
    const appCss = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

    assert.match(appCss, /\.ui-ag-grid \.ag-cell\s*\{[^}]*--ag-range-selection-border-color:\s*transparent;/s);
    assert.match(appCss, /\.ui-ag-grid \.ag-cell\.ag-cell-focus:not\(\.ag-cell-inline-editing\):not\(:focus-visible\)\s*\{[^}]*border-width:\s*0;\s*outline:\s*none;/s);
    assert.match(appCss, /\.ui-ag-grid \.ag-cell\.ag-cell-focus:focus-visible,\s*\.ui-ag-grid \.ag-header-cell:focus-visible\s*\{[^}]*outline:\s*2px solid var\(--md-primary\);/s);
    assert.match(appCss, /\.ui-ag-grid \.ag-cell\.ag-cell-focus:focus-visible,\s*\.ui-ag-grid \.ag-cell\.ag-cell-inline-editing,\s*\.ui-ag-grid \.ag-header-cell:focus-visible/s);
    assert.match(appCss, /\.ui-ag-grid \.ag-cell\.ag-cell-inline-editing,\s*\.ui-ag-grid \.ag-cell\.ag-cell-inline-editing:focus-within\s*\{/s);

    const { doc, docListeners, body } = createDomHarness();
    const viewport = doc.createElement('div');
    viewport.className = 'ui-ag-grid__viewport';
    const editingCell = doc.createElement('div');
    editingCell.className = 'ag-cell ag-cell-focus ag-cell-inline-editing';
    const editInput = doc.createElement('input');
    editingCell.appendChild(editInput);

    const plainCell = doc.createElement('div');
    plainCell.className = 'ag-cell';
    const checkboxWrap = doc.createElement('div');
    checkboxWrap.className = 'ag-checkbox-input-wrapper';
    plainCell.appendChild(checkboxWrap);

    const qbeInput = doc.createElement('input');
    qbeInput.className = 'ag-input-field-input';
    const headerRow = doc.createElement('div');
    headerRow.className = 'ag-header';
    headerRow.appendChild(qbeInput);

    const blankArea = doc.createElement('div');
    blankArea.className = 'ag-body-viewport-empty';
    viewport.append(headerRow, editingCell, plainCell, blankArea);

    const selectPopover = doc.createElement('div');
    selectPopover.className = 'ui-ag-inline-select-popover ag-custom-component-popup';
    const optionBtn = doc.createElement('button');
    selectPopover.appendChild(optionBtn);

    const outerPage = doc.createElement('main');
    body.append(viewport, selectPopover, outerPage);

    let editing = true;
    let focused = { rowIndex: 0, column: { getColId: () => 'name' } };
    const calls = [];
    const api = {
        getEditingCells: () => (editing ? [{ rowIndex: 0 }] : []),
        getFocusedCell: () => focused,
        stopEditing: (cancel) => {
            calls.push(['stopEditing', cancel]);
            editing = false;
            editingCell.classList.remove('ag-cell-inline-editing');
        },
        clearFocusedCell: () => {
            calls.push(['clearFocusedCell']);
            focused = null;
        },
    };

    const cleanups = [];
    bindCellFocusDismiss({
        doc,
        viewportEl: viewport,
        listen: (el, type, fn, opts) => {
            el.addEventListener(type, fn, opts);
            cleanups.push(() => el.removeEventListener(type, fn, opts));
        },
        getGridApi: () => api,
    });

    const firePointerDown = (target, extra = {}) => {
        for (const fn of docListeners.get('pointerdown') || []) {
            fn({ type: 'pointerdown', button: 0, target, ...extra });
        }
    };

    // 1. Clicking inside active editor input or its popup keeps editing open
    editInput.focus();
    firePointerDown(editInput);
    firePointerDown(optionBtn);
    assert.deepEqual(calls, []);

    // 2. Right-click outside is ignored
    firePointerDown(outerPage, { button: 2 });
    assert.deepEqual(calls, []);

    // 3. Clicking random area outside cells commits inline edit (false) and clears cell focus + DOM blur
    let blurred = 0;
    editInput.blur = () => { blurred += 1; if (doc.activeElement === editInput) doc.activeElement = body; };
    firePointerDown(outerPage);
    assert.deepEqual(calls, [['stopEditing', false], ['clearFocusedCell']]);
    assert.equal(blurred, 1);

    // 4. Clicking empty viewport space below rows when cell focus is still active clears it too
    calls.length = 0;
    focused = { rowIndex: 1, column: { getColId: () => 'hs_code' } };
    plainCell.focus();
    let plainBlurred = 0;
    plainCell.blur = () => { plainBlurred += 1; doc.activeElement = body; };
    firePointerDown(blankArea);
    assert.deepEqual(calls, [['clearFocusedCell']]);
    assert.equal(plainBlurred, 1);

    // 5. Single-clicking the currently focused plain cell blurs it first to reset pointer focus modality
    calls.length = 0;
    focused = { rowIndex: 1, column: { getColId: () => 'hs_code' } };
    plainCell.focus();
    plainBlurred = 0;
    firePointerDown(plainCell);
    assert.equal(plainBlurred, 1);
    assert.deepEqual(calls, []);

    // 6. Clicking a sibling selection checkbox while editing commits the active edit cleanly
    calls.length = 0;
    editing = true;
    editingCell.classList.add('ag-cell-inline-editing');
    firePointerDown(checkboxWrap);
    assert.deepEqual(calls, [['stopEditing', false]]);

    // 7. Clicking outside while QBE header filter input is focused (no cell focused) does not blur QBE input
    calls.length = 0;
    editing = false;
    focused = null;
    qbeInput.focus();
    let qbeBlurred = 0;
    qbeInput.blur = () => { qbeBlurred += 1; };
    firePointerDown(blankArea);
    assert.equal(qbeBlurred, 0);
    assert.deepEqual(calls, []);

    cleanups.forEach((fn) => fn());
});

test('inline select and date popovers override UA popover inset/margin centering and preserve open visibility & keyboard highlight', () => {
    const appCss = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

    // 1. Select inline popover must reset UA [popover] inset:0 + margin:auto and scope flex display to open states
    assert.match(
        appCss,
        /\.ui-ag-inline-select-popover,\s*\.ui-ag-inline-select-popover\[popover\]\s*\{[^}]*position:\s*fixed;\s*inset:\s*auto;\s*margin:\s*0;/s,
    );
    assert.match(
        appCss,
        /\.ui-ag-inline-select-popover:not\(\[popover\]\),\s*\.ui-ag-inline-select-popover:is\(:popover-open,\s*\.\\:popover-open,\s*\.is-open\)\s*\{[^}]*display:\s*flex;\s*flex-direction:\s*column;/s,
    );
    assert.match(
        appCss,
        /\.ui-ag-inline-select-popover__option:hover,\s*\.ui-ag-inline-select-popover__option\.is-highlighted\b/s,
    );

    // 2. Calendar popover ([popover]="manual" in inline date editor) must reset UA inset/margin and stay visible when :popover-open
    assert.match(
        appCss,
        /\.ui-calendar-panel\[popover\]\s*\{[^}]*position:\s*fixed;\s*inset:\s*auto;\s*margin:\s*0;/s,
    );
    assert.match(
        appCss,
        /\.ui-calendar-panel\.is-open,\s*\.ui-calendar-panel\[popover\]:popover-open\s*\{[^}]*opacity:\s*1;\s*transform:\s*translateY\(0\);/s,
    );
});
