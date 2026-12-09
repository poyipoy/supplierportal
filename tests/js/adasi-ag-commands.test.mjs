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
        this.children = [];
        this.parentNode = null;
        this.listeners = [];
        this.value = '';
        const classes = new Set();
        this.classList = { contains: (c) => classes.has(c), add: (c) => classes.add(c), remove: (c) => classes.delete(c) };
        for (const [k, v] of Object.entries(attrs)) {
            if (k === 'class') String(v).split(/\s+/).filter(Boolean).forEach((c) => classes.add(c));
            else if (k === 'value') this.value = v;
            this.setAttribute(k, v);
        }
    }
    get id() { return this.getAttribute('id') || ''; }
    get hidden() { return this.hasAttribute('hidden'); }
    set hidden(v) { if (v) this.setAttribute('hidden', ''); else this.removeAttribute('hidden'); }
    setAttribute(k, v) { this.attrs.set(k, String(v)); }
    getAttribute(k) { return this.attrs.has(k) ? this.attrs.get(k) : null; }
    hasAttribute(k) { return this.attrs.has(k); }
    removeAttribute(k) { this.attrs.delete(k); }
    append(...nodes) { nodes.forEach((n) => { n.parentNode = this; this.children.push(n); }); return this; }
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

function buildGrid({ searchable = true, findValue = '', scope = null, commandBar = true } = {}) {
    const doc = { activeElement: null };
    const el = (tag, attrs) => new FakeElement(doc, tag, attrs);
    const container = el('section', { id: 'poGrid', 'data-adasi-ag-grid': '', ...(commandBar ? { 'data-grid-command-bar': '' } : {}) });
    const bar = el('div', { 'data-adasi-grid-commands': '' });
    const findToggle = searchable ? el('button', { 'data-adasi-grid-find-toggle': '', 'aria-expanded': findValue ? 'true' : 'false' }) : null;
    const find = el('search', { 'data-adasi-grid-find': '', ...(findValue ? {} : { hidden: '' }) });
    const input = searchable ? el('input', { type: 'search', name: 'search', 'data-adasi-grid-find-input': '', value: findValue }) : null;
    if (input) find.append(input);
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
    container.append(bar, strip);

    const changes = [];
    find.addEventListener('adasi:filter-bar:change', (e) => changes.push(e.detail.reason));
    const query = { filters: {}, search: findValue, extraParams: scope ? { [scope.name]: scope.value } : {} };
    const calls = { clear: 0, announced: [] };
    const controller = {
        getQueryState: () => ({ ...query, search: input ? input.value : query.search }),
        clearFilters: () => { calls.clear += 1; query.filters = {}; query.extraParams = {}; if (input) input.value = ''; if (scopeInput) scopeInput.value = ''; },
    };
    const destroy = bindGridCommands({
        container, controller, doc, win: { CustomEvent: FakeCustomEvent },
        i18n: { a11y: { filters_cleared: 'All filters cleared' } },
        announce: (msg) => calls.announced.push(msg),
    });
    return { doc, container, findToggle, find, input, clearAll, scopeInput, strip, chip, chipRemove, menuTrigger, item, changes, query, calls, destroy };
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

test('Find opens and focuses the field, closes when empty, and stays open while it filters', () => {
    const g = buildGrid();
    click(g.findToggle);
    assert.equal(g.find.hidden, false);
    assert.equal(g.findToggle.getAttribute('aria-expanded'), 'true');
    assert.equal(g.doc.activeElement, g.input);

    click(g.findToggle);
    assert.equal(g.find.hidden, true, 'empty field collapses back to the icon');
    assert.equal(g.findToggle.getAttribute('aria-expanded'), 'false');

    click(g.findToggle);
    g.input.value = '001';
    g.doc.activeElement = g.findToggle;
    click(g.findToggle);
    assert.equal(g.find.hidden, false, 'a field with a value stays open');
    assert.equal(g.doc.activeElement, g.input);
});

test('Find keys: Enter reloads at once, Escape clears first and closes second, focus returns to the icon', () => {
    const g = buildGrid({ findValue: 'abc' });
    assert.equal(g.find.hidden, false);

    const enter = key(g.input, 'Enter');
    assert.equal(enter.defaultPrevented, true);
    assert.deepEqual(g.changes, ['enter']);

    const esc1 = key(g.input, 'Escape');
    assert.equal(esc1.propagationStopped, true, 'Escape must not reach dialog/workspace handlers');
    assert.equal(g.input.value, '');
    assert.equal(g.find.hidden, false);
    assert.deepEqual(g.changes, ['enter', 'reset']);

    key(g.input, 'Escape');
    assert.equal(g.find.hidden, true);
    assert.equal(g.doc.activeElement, g.findToggle);
});

test('the "/" bridge event opens Find; an empty field closes when focus leaves the bar', () => {
    const g = buildGrid();
    g.container.dispatchEvent(new FakeCustomEvent('adasi:grid:open-find'));
    assert.equal(g.find.hidden, false);
    assert.equal(g.doc.activeElement, g.input);

    g.find.dispatchEvent(new FakeEvent('focusout', { relatedTarget: g.findToggle }));
    assert.equal(g.find.hidden, false, 'moving to the toggle lets the toggle decide');
    g.find.dispatchEvent(new FakeEvent('focusout', { relatedTarget: g.clearAll }));
    assert.equal(g.find.hidden, true);
});

test('Clear filters is aria-disabled without criteria and resets everything with an announcement', () => {
    const idle = buildGrid();
    assert.equal(idle.clearAll.getAttribute('aria-disabled'), 'true');
    click(idle.clearAll);
    assert.equal(idle.calls.clear, 0, 'a disabled command does nothing but keeps focus');

    const g = buildGrid({ findValue: '001', scope: { name: 'supplier_id', value: 'aB3x' } });
    assert.equal(g.clearAll.getAttribute('aria-disabled'), 'false');
    g.doc.activeElement = g.clearAll;
    click(g.clearAll);
    assert.equal(g.calls.clear, 1);
    assert.deepEqual(g.calls.announced, ['All filters cleared']);
    assert.equal(g.clearAll.getAttribute('aria-disabled'), 'true');
    assert.equal(g.strip.hidden, true, 'scope chip disappears with its input');
    assert.equal(g.find.hidden, true, 'empty Find collapses');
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
    assert.equal(legacy.find.hidden, true);

    const g = buildGrid();
    g.destroy();
    click(g.findToggle);
    assert.equal(g.find.hidden, true);
});
