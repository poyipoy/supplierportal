import test from 'node:test';
import assert from 'node:assert/strict';
import { bindGridCommands, chipFiltersFor, hasActiveCriteria } from '../../resources/js/grid/adasi-ag-commands.js';

// Minimal DOM: attribute/class/id compound selectors joined by descendant spaces.
function matchesCompound(el, compound) {
    const parts = compound.match(/(\[[^\]]+\]|\.[\w-]+|#[\w-]+|[\w-]+)/g) || [];
    return parts.every((part) => {
        if (part.startsWith('.')) return el.classList.contains(part.slice(1));
        if (part.startsWith('#')) return el.id === part.slice(1);
        if (part.startsWith('[')) {
            const m = part.slice(1, -1).match(/^([\w-]+)(?:="([^"]*)")?$/);
            if (!m) return false;
            if (!el.hasAttribute(m[1])) return false;
            return m[2] === undefined || el.getAttribute(m[1]) === m[2];
        }
        return el.tagName === part.toUpperCase();
    });
}

class FakeElement {
    constructor(doc, tag, attrs = {}) {
        this.ownerDocument = doc;
        this.tagName = tag.toUpperCase();
        this.attrs = new Map();
        this.dataset = {};
        this.children = [];
        this.parentNode = null;
        this.listeners = [];
        this.value = '';
        this.checked = false;
        this.disabled = false;
        this.open = false;
        this.type = '';
        this.textContent = '';
        const classes = new Set();
        this.classList = {
            contains: (c) => classes.has(c),
            add: (...names) => names.forEach((c) => classes.add(c)),
            remove: (...names) => names.forEach((c) => classes.delete(c)),
        };
        for (const [k, v] of Object.entries(attrs)) {
            if (k === 'class') String(v).split(/\s+/).filter(Boolean).forEach((c) => classes.add(c));
            else if (k === 'value') this.value = v;
            else if (k === 'type') this.type = String(v);
            this.setAttribute(k, v);
        }
    }
    get isConnected() { return true; }
    get id() { return this.getAttribute('id') || ''; }
    set id(v) { this.setAttribute('id', v); }
    get hidden() { return this.hasAttribute('hidden'); }
    set hidden(v) { if (v) this.setAttribute('hidden', ''); else this.removeAttribute('hidden'); }
    setAttribute(k, v) {
        this.attrs.set(k, String(v));
        if (k === 'type') this.type = String(v);
        if (k.startsWith('data-')) {
            const camel = k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
            this.dataset[camel] = String(v);
        }
    }
    getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
    hasAttribute(k) { return k === 'hidden' ? this.attrs.has('hidden') : this.attrs.has(k); }
    removeAttribute(k) { this.attrs.delete(k); }
    append(...nodes) { nodes.forEach((n) => { if (typeof n === 'string') return; n.parentNode = this; this.children.push(n); }); return this; }
    replaceChildren(...nodes) { this.children = []; return this.append(...nodes); }
    showModal() { this.open = true; this.setAttribute('open', ''); }
    close(reason = '') { this.returnValue = reason; this.open = false; this.removeAttribute('open'); }
    *descendants() { for (const c of this.children) { yield c; yield* c.descendants(); } }
    matches(selector) {
        return selector.split(',').map((s) => s.trim()).some((sel) => {
            const chain = sel.split(/\s+/);
            if (!matchesCompound(this, chain[chain.length - 1])) return false;
            let node = this.parentNode;
            for (let i = chain.length - 2; i >= 0; i -= 1) {
                while (node && !matchesCompound(node, chain[i])) node = node.parentNode;
                if (!node) return false;
                node = node.parentNode;
            }
            return true;
        });
    }
    querySelectorAll(selector) { return [...this.descendants()].filter((n) => n.matches(selector)); }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    closest(selector) { let n = this; while (n && n.matches) { if (n.matches(selector)) return n; n = n.parentNode; } return null; }
    contains(node) { let n = node; while (n) { if (n === this) return true; n = n.parentNode; } return false; }
    addEventListener(type, fn, opts) { this.listeners.push({ type, fn, capture: opts === true || Boolean(opts?.capture) }); }
    removeEventListener(type, fn) { this.listeners = this.listeners.filter((l) => !(l.type === type && l.fn === fn)); }
    dispatchEvent(event) {
        const path = [];
        for (let n = this; n; n = n.parentNode) path.push(n);
        event.target = event.target || this;
        const run = (node, capture) => node.listeners.filter((l) => l.type === event.type && l.capture === capture).forEach((l) => l.fn(event));
        [...path].reverse().forEach((node) => run(node, true));
        run(this, false);
        if (event.bubbles) path.slice(1).forEach((node) => run(node, false));
        return true;
    }
    focus() { this.ownerDocument.activeElement = this; }
}

class FakeEvent {
    constructor(type, init = {}) { Object.assign(this, { type, bubbles: false, defaultPrevented: false, propagationStopped: false }, init); }
    preventDefault() { this.defaultPrevented = true; }
    stopPropagation() { this.propagationStopped = true; }
}
class FakeCustomEvent extends FakeEvent {}

function buildGrid({ searchable = true, findValue = '', scope = null, commandBar = true, columns = [{ field: 'po_number', headerName: 'PO Number', filter: 'text' }] } = {}) {
    const doc = {
        activeElement: null,
        createElement: (tag) => new FakeElement(doc, tag),
    };
    const el = (tag, attrs) => new FakeElement(doc, tag, attrs);
    const container = el('section', { id: 'poGrid', 'data-adasi-ag-grid': '', ...(commandBar ? { 'data-grid-command-bar': '' } : {}) });
    const bar = el('div', { 'data-adasi-grid-commands': '' });
    const findToggle = searchable ? el('button', { 'data-adasi-grid-find-toggle': '', 'aria-haspopup': 'dialog', 'aria-controls': 'poGrid-search-dialog', 'aria-pressed': findValue ? 'true' : 'false' }) : null;
    const find = el('div', { 'data-adasi-grid-find': '', hidden: '' });
    const scopeInput = scope ? el('input', { type: 'hidden', name: scope.name, value: scope.value, 'data-adasi-grid-scope-input': '' }) : null;
    if (scopeInput) find.append(scopeInput);
    const clearAll = el('button', { 'data-adasi-grid-clear-all': '', 'aria-disabled': 'true' });
    const menuTrigger = el('button', { popovertarget: 'poGrid-commands', 'data-ui-dropdown-trigger': '' });
    const menu = el('ul', { id: 'poGrid-commands', 'data-ui-dropdown-menu': '', role: 'menu' });
    const item = el('button', { class: 'dropdown-item', role: 'menuitem' });
    menu.append(el('li', { role: 'none' }).append(item));
    const group = el('div');
    if (findToggle) group.append(findToggle);
    group.append(find, clearAll);
    bar.append(group, menuTrigger, menu);
    const strip = el('div', { 'data-adasi-grid-scope-chips': '' });
    let chip = null;
    let chipRemove = null;
    if (scope) {
        chip = el('span', { 'data-adasi-grid-scope-chip': scope.name });
        chipRemove = el('button', { 'data-adasi-grid-scope-remove': scope.name });
        chip.append(chipRemove);
        strip.append(chip);
    }

    const searchDialog = searchable ? el('dialog', { id: 'poGrid-search-dialog', 'data-adasi-search-dialog': '', 'data-search-title-base': 'Purchase Orders' }) : null;
    const dialogTitle = searchable ? el('h3', { 'data-search-title': '' }) : null;
    const okBtn = searchable ? el('button', { type: 'button', 'data-search-ok': '' }) : null;
    const clearFieldsBtn = searchable ? el('button', { type: 'button', 'data-search-clear': '' }) : null;
    const radioList = searchable ? el('div', { 'data-search-by-list': '' }) : null;
    const fieldLabel = searchable ? el('label', { 'data-search-field-label': '' }) : null;
    const input = searchable ? el('input', { type: 'search', name: 'search', 'data-adasi-grid-find-input': '', 'data-search-text-input': '', value: findValue }) : null;
    const selectInput = searchable ? el('select', { 'data-search-select-input': '', hidden: '' }) : null;
    const exactCheckbox = searchable ? el('input', { type: 'checkbox', 'data-search-exact': '' }) : null;
    const exactHint = searchable ? el('p', { 'data-search-exact-hint': '' }) : null;
    if (searchDialog) {
        searchDialog.append(dialogTitle, okBtn, clearFieldsBtn, radioList, fieldLabel, input, selectInput, exactCheckbox, exactHint);
    }

    container.append(bar, strip);
    if (searchDialog) container.append(searchDialog);

    const changes = [];
    find.addEventListener('adasi:filter-bar:change', (e) => changes.push(e.detail.reason));
    const query = { filters: {}, search: findValue, extraParams: scope ? { [scope.name]: scope.value } : {} };
    const calls = { clear: 0, searches: [], colFilters: [], announced: [] };
    const columnMetaMap = Object.fromEntries(columns.map((c) => [c.field, c]));
    const controller = {
        getQueryState: () => ({ ...query }),
        getSearchMeta: () => ({ columns, columnMetaMap }),
        setSearch: (term) => { query.search = term; calls.searches.push(term); if (input) input.value = term; },
        setColumnSearchFilter: (colKey, criterion) => {
            calls.colFilters.push([colKey, criterion]);
            if (criterion) query.filters[colKey] = criterion;
            else delete query.filters[colKey];
        },
        clearFilters: () => { calls.clear += 1; query.filters = {}; query.search = ''; query.extraParams = {}; if (input) input.value = ''; if (scopeInput) scopeInput.value = ''; },
    };
    const destroy = bindGridCommands({
        container, controller, doc, win: { CustomEvent: FakeCustomEvent },
        i18n: { a11y: { filters_cleared: 'All filters cleared' } },
        announce: (msg) => calls.announced.push(msg),
    });
    return {
        doc, container, findToggle, find, searchDialog, dialogTitle, okBtn, clearFieldsBtn,
        radioList, input, exactCheckbox, clearAll, scopeInput, strip, chip, chipRemove,
        menuTrigger, item, changes, query, calls, destroy,
    };
}

const click = (node) => node.dispatchEvent(new FakeEvent('click', { bubbles: true }));
const key = (node, k) => { const e = new FakeEvent('keydown', { key: k, bubbles: true }); node.dispatchEvent(e); return e; };

test('chipFiltersFor keeps legacy chips and limits command-bar chips to criteria the QBE row cannot show', () => {
    const legacy = { hasAttribute: () => false };
    const bar = { hasAttribute: (k) => k === 'data-grid-command-bar' };
    const filters = { status: { op: 'eq', val: 'active' }, remark: { op: 'contains', val: 'x' } };
    const gridApi = { getColumn: (k) => (k === 'status' ? { isVisible: () => true } : { isVisible: () => false }) };

    assert.deepEqual(chipFiltersFor({ container: legacy, state: { filters, qbeVisible: true }, gridApi }), filters);
    assert.deepEqual(chipFiltersFor({ container: bar, state: { filters, qbeVisible: false }, gridApi }), filters);
    assert.deepEqual(chipFiltersFor({ container: bar, state: { filters, qbeVisible: true }, gridApi }), { remark: filters.remark });
    assert.deepEqual(chipFiltersFor({ container: bar, state: { filters, qbeVisible: true }, gridApi: null }), {});
});

test('hasActiveCriteria counts filters, search and non-preserved scope params', () => {
    const preserved = { querySelectorAll: () => [{ getAttribute: () => 'tab' }] };
    assert.equal(hasActiveCriteria({ filters: {}, search: '', extraParams: {} }), false);
    assert.equal(hasActiveCriteria({ filters: { a: { op: 'eq', val: 1 } }, search: '', extraParams: {} }), true);
    assert.equal(hasActiveCriteria({ filters: {}, search: ' 001 ', extraParams: {} }), true);
    assert.equal(hasActiveCriteria({ filters: {}, search: '', extraParams: { tab: 'unpaid' } }, preserved), false);
    assert.equal(hasActiveCriteria({ filters: {}, search: '', extraParams: { tab: 'unpaid', supplier_id: 'aB' } }, preserved), true);
    assert.equal(hasActiveCriteria({ filters: {}, search: '', extraParams: { status: [] } }), false);
});

test('Find opens the Search modal, All Fields creates a removable Search chip and toggles aria-pressed', () => {
    const g = buildGrid();
    assert.equal(g.searchDialog.open, false);
    assert.equal(g.findToggle.getAttribute('aria-pressed'), 'false');

    click(g.findToggle);
    assert.equal(g.searchDialog.open, true);
    assert.equal(g.dialogTitle.textContent, 'Purchase Orders - Search');
    assert.equal(g.exactCheckbox.disabled, true, 'Exact Match disabled on All Fields');

    g.input.value = 'PO/05';
    click(g.okBtn);
    assert.equal(g.searchDialog.open, false);
    assert.deepEqual(g.calls.searches, ['PO/05']);
    assert.equal(g.findToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(g.strip.hidden, false);

    const searchChip = g.strip.querySelector('[data-adasi-grid-search-chip]');
    assert.equal(searchChip.hidden, false);
    assert.equal(searchChip.querySelector('[data-adasi-grid-search-chip-val]').textContent, 'PO/05');

    // Removing the Search chip clears search and returns focus to Find button
    click(searchChip.querySelector('[data-adasi-grid-search-remove]'));
    assert.deepEqual(g.calls.searches, ['PO/05', '']);
    assert.equal(g.findToggle.getAttribute('aria-pressed'), 'false');
    assert.equal(g.strip.hidden, true);
    assert.equal(g.doc.activeElement, g.findToggle);
});

test('Search modal column selection enables Exact Match and syncs grid column filter criteria', () => {
    const g = buildGrid();
    click(g.findToggle);

    const poRadio = g.radioList.querySelectorAll('input').find((r) => r.value === 'po_number');
    poRadio.checked = true;
    g.radioList.dispatchEvent(new FakeEvent('change', { bubbles: true, target: poRadio }));
    assert.equal(g.exactCheckbox.disabled, false);

    g.input.value = 'PO-900';
    g.exactCheckbox.checked = true;
    click(g.okBtn);

    assert.equal(g.searchDialog.open, false);
    assert.deepEqual(g.calls.colFilters, [['po_number', { op: 'eq', val: 'PO-900' }]]);
    assert.equal(g.findToggle.getAttribute('aria-pressed'), 'true');
});

test('the "/" bridge event opens the Search modal cleanly', () => {
    const g = buildGrid();
    g.container.dispatchEvent(new FakeCustomEvent('adasi:grid:open-find'));
    assert.equal(g.searchDialog.open, true);
});

test('Clear filters is aria-disabled without criteria and resets everything with an announcement', () => {
    const idle = buildGrid();
    assert.equal(idle.clearAll.getAttribute('aria-disabled'), 'true');
    click(idle.clearAll);
    assert.equal(idle.calls.clear, 0, 'a disabled command does nothing but keeps focus');

    const g = buildGrid({ findValue: '001', scope: { name: 'supplier_id', value: 'aB3x' } });
    assert.equal(g.clearAll.getAttribute('aria-disabled'), 'false');
    assert.equal(g.findToggle.getAttribute('aria-pressed'), 'true');
    g.doc.activeElement = g.clearAll;
    click(g.clearAll);
    assert.equal(g.calls.clear, 1);
    assert.deepEqual(g.calls.announced, ['All filters cleared']);
    assert.equal(g.clearAll.getAttribute('aria-disabled'), 'true');
    assert.equal(g.findToggle.getAttribute('aria-pressed'), 'false');
    assert.equal(g.strip.hidden, true, 'scope and search chips disappear together');
    assert.equal(g.doc.activeElement, g.clearAll, 'focus stays on the command');
});

test('the loaded event re-syncs Clear filters after column filters change', () => {
    const g = buildGrid();
    g.query.filters = { status: { op: 'eq', val: 'active' } };
    g.container.dispatchEvent(new FakeCustomEvent('adasi:ag-grid:loaded'));
    assert.equal(g.clearAll.getAttribute('aria-disabled'), 'false');
});

test('removing a scope chip clears its input, reloads, and moves focus to Find', () => {
    const g = buildGrid({ scope: { name: 'supplier_id', value: 'aB3x' } });
    assert.equal(g.strip.hidden, false);
    click(g.chipRemove);
    assert.equal(g.scopeInput.value, '');
    assert.equal(g.chip.hidden, true);
    assert.equal(g.strip.hidden, true);
    assert.deepEqual(g.changes, ['remove']);
    assert.equal(g.doc.activeElement, g.findToggle);
});

test('a menu item hands focus to its menu trigger before its action opens a dialog', () => {
    const g = buildGrid();
    let focusAtAction = null;
    g.item.addEventListener('click', () => { focusAtAction = g.doc.activeElement; });
    click(g.item);
    assert.equal(focusAtAction, g.menuTrigger);
});

test('legacy grids are not bound and destroy removes listeners', () => {
    const legacy = buildGrid({ commandBar: false });
    click(legacy.findToggle);
    assert.equal(legacy.searchDialog.open, false);

    const g = buildGrid();
    g.destroy();
    click(g.findToggle);
    assert.equal(g.searchDialog.open, false);
});
