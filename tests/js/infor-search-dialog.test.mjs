import test from 'node:test';
import assert from 'node:assert/strict';
import { createInforSearchDialog, normalizeSearchFields } from '../../resources/js/infor-search-dialog.js';

function createSearchModalFixture({ titleBase = 'Purchase Orders', initialSearch = '' } = {}) {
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
            this.type = '';
            this.name = '';
            this.id = '';
            this.tabIndex = -1;
            this.clientWidth = 800;
            this.clientHeight = 400;
            this.offsetHeight = 400;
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
                else if (k === 'type') this.type = String(v);
                else if (k === 'class') this.className = String(v);
                else if (k === 'hidden') this.hidden = true;
                this.setAttribute(k, v);
            }
        }
        get isConnected() { return true; }
        setAttribute(k, v) {
            this.attrs.set(String(k), String(v));
            if (k === 'id') this.id = String(v);
            if (k === 'type') this.type = String(v);
            if (k === 'name') this.name = String(v);
            if (k === 'hidden') this.hidden = true;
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
        }
        append(...nodes) {
            for (const n of nodes) {
                if (typeof n === 'string') continue;
                n.parentNode = this;
                this.children.push(n);
            }
            return this;
        }
        appendChild(node) {
            this.append(node);
            return node;
        }
        get parentElement() { return this.parentNode; }
        get firstElementChild() { return this.children[0] || null; }
        get lastElementChild() { return this.children[this.children.length - 1] || null; }
        replaceChildren(...nodes) {
            this.children = [];
            this.append(...nodes);
        }
        *walk() {
            for (const c of this.children) {
                yield c;
                yield* c.walk();
            }
        }
        get childElementCount() { return this.children.length; }
        contains(target) {
            if (target === this) return true;
            for (const c of this.walk()) if (c === target) return true;
            return false;
        }
        matches(selector) {
            return String(selector).split(',').map((s) => s.trim()).some((part) => {
                const tagAndClass = part.match(/^([a-z]+)\.([\w-]+)$/i);
                if (tagAndClass) return this.tagName === tagAndClass[1].toUpperCase() && this.classList.contains(tagAndClass[2]);
                if (part === 'input') return this.tagName === 'INPUT';
                if (part === 'input[type="radio"][data-search-by-radio]') {
                    return this.tagName === 'INPUT' && this.type === 'radio' && this.hasAttribute('data-search-by-radio');
                }
                if (part === 'input[type="text"]' || part === 'input[type="search"]') {
                    const wanted = part.match(/"([^"]+)"/)?.[1];
                    return this.tagName === 'INPUT' && this.type === wanted;
                }
                if (part === 'select') return this.tagName === 'SELECT';
                const attrMatch = part.match(/^\[([^\]]+)\]$/);
                if (attrMatch) return this.hasAttribute(attrMatch[1]);
                const classMatch = part.match(/^\.([\w-]+)$/);
                if (classMatch) return this.classList.contains(classMatch[1]);
                return false;
            });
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
            if (!event.target) {
                Object.defineProperty(event, 'target', { value: this, configurable: true });
            }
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
        close(reason = '') { this.returnValue = reason; this.open = false; this.removeAttribute('open'); }
    }

    const doc = {
        activeElement: null,
        body: null,
        createElement: (tag) => new MockEl(doc, tag),
        querySelector: (sel) => doc.body.querySelector(sel),
    };
    doc.body = new MockEl(doc, 'body');
    const dialogEl = new MockEl(doc, 'dialog', { id: 'testSearchDialog', 'data-adasi-search-dialog': '', 'data-search-title-base': titleBase });
    const titleEl = new MockEl(doc, 'h3', { 'data-search-title': '' });
    const okBtn = new MockEl(doc, 'button', { type: 'button', 'data-search-ok': '' });
    const clearBtn = new MockEl(doc, 'button', { type: 'button', 'data-search-clear': '' });
    const radioListEl = new MockEl(doc, 'div', { 'data-search-by-list': '' });
    const fieldLabelEl = new MockEl(doc, 'label', { 'data-search-field-label': '' });
    const zoomWrapEl = new MockEl(doc, 'div', { class: 'ui-browse-field ui-search-dialog__zoom-field', 'data-search-zoom-wrap': '' });
    const textInputEl = new MockEl(doc, 'input', { id: 'txt', type: 'text', value: initialSearch, 'data-search-text-input': '' });
    const zoomBtnEl = new MockEl(doc, 'button', { type: 'button', 'data-search-zoom-btn': '', hidden: '' });
    zoomBtnEl.disabled = true;
    zoomWrapEl.append(textInputEl, zoomBtnEl);
    const selectInputEl = new MockEl(doc, 'select', { id: 'sel', 'data-search-select-input': '', hidden: '' });
    const dateWrapEl = new MockEl(doc, 'div', { 'data-search-date-wrap': '', hidden: '' });
    const dateNativeInput = new MockEl(doc, 'input', { id: 'dt', type: 'text', 'data-calendar-native-input': '' });
    const dateTrigger = new MockEl(doc, 'button', { type: 'button', 'data-calendar-trigger': '' });
    dateWrapEl.append(dateNativeInput, dateTrigger);
    const exactCheckboxEl = new MockEl(doc, 'input', { id: 'exact', type: 'checkbox', 'data-search-exact': '' });
    const exactHintEl = new MockEl(doc, 'p', { 'data-search-exact-hint': '' });
    const i18nEl = new MockEl(doc, 'script', { type: 'application/json', 'data-search-i18n': '' });
    i18nEl.textContent = JSON.stringify({
        title: ':title - Search',
        title_generic: 'Search',
        all_fields: 'All Fields (Keyword)',
        any_option: 'All',
    });

    dialogEl.append(
        titleEl, okBtn, clearBtn, radioListEl, fieldLabelEl,
        zoomWrapEl, selectInputEl, dateWrapEl, exactCheckboxEl, exactHintEl, i18nEl,
    );

    const zoomDialogEl = new MockEl(doc, 'dialog', { id: 'adasiSearchZoomDialog', 'data-adasi-search-zoom-dialog': '' });
    const zoomTitleEl = new MockEl(doc, 'h2', { 'data-zoom-title': '' });
    const zoomOkBtn = new MockEl(doc, 'button', { type: 'button', 'data-zoom-ok': '', 'aria-disabled': 'true' });
    const zoomColgroupEl = new MockEl(doc, 'colgroup', { 'data-zoom-colgroup': '' });
    const zoomTheadEl = new MockEl(doc, 'thead', { 'data-zoom-thead': '' });
    const zoomTableEl = new MockEl(doc, 'table', { class: 'ui-lookup-modal__table', 'data-zoom-table': '' });
    const zoomTbodyEl = new MockEl(doc, 'tbody', { 'data-zoom-tbody': '' });
    zoomTableEl.append(zoomColgroupEl, zoomTheadEl, zoomTbodyEl);
    zoomDialogEl.append(zoomTitleEl, zoomOkBtn, zoomTableEl);
    doc.body.append(dialogEl, zoomDialogEl);

    const calendarCalls = { initialize: 0, reset: 0, closeActive: 0 };
    const win = {
        AdasiCalendar: {
            initialize: () => { calendarCalls.initialize += 1; },
            reset: () => { calendarCalls.reset += 1; },
            closeActive: () => { calendarCalls.closeActive += 1; },
        },
    };

    return {
        doc, win, dialogEl, titleEl, okBtn, clearBtn, radioListEl,
        fieldLabelEl, zoomWrapEl, textInputEl, zoomBtnEl, selectInputEl, dateWrapEl, dateNativeInput,
        exactCheckboxEl, exactHintEl, calendarCalls, zoomDialogEl, zoomTitleEl, zoomOkBtn, zoomTbodyEl,
    };
}

test('normalizeSearchFields prepends All Fields and normalizes column types cleanly', () => {
    const out = normalizeSearchFields([
        { key: 'po_number', label: 'PO Number', type: 'text' },
        { key: 'po_number', label: 'Duplicate skipped', type: 'text' },
        { key: 'status', label: 'Status', type: 'select', options: [{ value: 'open', label: 'Open' }] },
        { key: 'po_date', label: 'PO Date', type: 'date' },
        { key: 'total', label: 'Total', type: 'money' },
    ], 'All Fields (Keyword)');

    assert.deepEqual(out.map((f) => [f.key, f.type, f.supportsExact]), [
        ['__all__', 'text', false],
        ['po_number', 'text', true],
        ['status', 'select', true],
        ['po_date', 'date', true],
        ['total', 'number', true],
    ]);
});

test('createInforSearchDialog toggles Exact Match with All Fields vs column radios, swaps controls, Clear Fields keeps open, and OK applies', () => {
    const f = createSearchModalFixture({ titleBase: 'Purchase Orders' });
    const applied = [];
    const ctrl = createInforSearchDialog({
        dialogEl: f.dialogEl,
        doc: f.doc,
        win: f.win,
        getFields: () => [
            { key: 'po_number', label: 'PO Number', type: 'text' },
            { key: 'status', label: 'Status', type: 'select', options: [{ value: 'waiting_qc', label: 'Waiting QC' }] },
            { key: 'po_date', label: 'PO Date', type: 'date' },
        ],
        getInitialState: () => ({ field: '__all__', value: 'PO/05', exact: true }),
        onApply: (payload) => applied.push(payload),
    });

    ctrl.open();
    assert.equal(f.dialogEl.open, true);
    assert.equal(f.titleEl.textContent, 'Purchase Orders - Search');
    assert.equal(f.textInputEl.value, 'PO/05');
    assert.equal(f.exactCheckboxEl.disabled, true, 'Exact Match disabled under All Fields');
    assert.equal(f.exactCheckboxEl.checked, false, 'Exact Match forced unchecked under All Fields');
    assert.equal(f.exactHintEl.hidden, false);

    // Switch to PO Number column -> Exact Match enabled, draft carried cleanly
    const poRadio = f.radioListEl.querySelectorAll('input').find((r) => r.value === 'po_number');
    poRadio.checked = true;
    f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: poRadio });
    assert.equal(f.exactCheckboxEl.disabled, false);
    assert.equal(f.exactHintEl.hidden, true);
    assert.equal(f.textInputEl.value, 'PO/05');

    // Clear Fields resets modal input + Exact Match inside dialog only (stays open & keeps focus)
    f.exactCheckboxEl.checked = true;
    f.clearBtn.dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.dialogEl.open, true);
    assert.equal(applied.length, 0);
    assert.equal(f.textInputEl.value, '');
    assert.equal(f.exactCheckboxEl.checked, false);
    assert.equal(f.doc.activeElement, f.textInputEl);

    // Switch to Status select and apply
    const statusRadio = f.radioListEl.querySelectorAll('input').find((r) => r.value === 'status');
    statusRadio.checked = true;
    f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: statusRadio });
    assert.equal(f.selectInputEl.hidden, false);
    assert.equal(f.textInputEl.hidden, true);
    assert.equal(f.selectInputEl.children.length, 2);

    // Switch to Date column -> initializes AdasiCalendar popup cleanly
    const dateRadio = f.radioListEl.querySelectorAll('input').find((r) => r.value === 'po_date');
    dateRadio.checked = true;
    f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: dateRadio });
    assert.equal(f.dateWrapEl.hidden, false);
    assert.ok(f.calendarCalls.initialize >= 1);

    // Back to PO Number, enter value & press Enter -> applies exact=true & closes
    poRadio.checked = true;
    f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: poRadio });
    f.textInputEl.value = 'PO/05/2026/001';
    f.exactCheckboxEl.checked = true;
    f.textInputEl.dispatchEvent({ type: 'keydown', key: 'Enter', bubbles: true });
    assert.equal(f.dialogEl.open, false);
    assert.deepEqual(applied.map(({ field, value, exact }) => ({ field, value, exact })), [
        { field: 'po_number', value: 'PO/05/2026/001', exact: true },
    ]);

    ctrl.destroy();
});

test('createInforSearchDialog shows inline Zoom only on freetext fields, supports Ctrl+B and pick keeping Search dialog open', async () => {
    const f = createSearchModalFixture({ titleBase: 'Purchase Orders' });
    const ctrl = createInforSearchDialog({
        dialogEl: f.dialogEl,
        doc: f.doc,
        win: f.win,
        getFields: () => [
            { key: 'po_number', label: 'PO Number', type: 'text' },
            { key: 'status', label: 'Status', type: 'select', options: [{ value: 'open', label: 'Open' }] },
            { key: 'po_date', label: 'PO Date', type: 'date' },
            { key: 'total', label: 'Total', type: 'number' },
        ],
        getZoomItems: async ({ field }) => (field === 'total'
            ? [{ value: '50000', context: 'PO/05/2026/001' }]
            : [{ value: 'PO/05/2026/001', context: 'PT Adasi Steel' }]),
    });

    ctrl.open();
    // All Fields (__all__) is freetext -> zoom button visible.
    assert.equal(f.zoomBtnEl.hidden, false);
    assert.equal(f.zoomBtnEl.disabled, false);
    assert.equal(f.zoomWrapEl.classList.contains('has-zoom'), true);

    // Status (select) and PO Date (date) hide zoom button cleanly.
    const statusRadio = f.radioListEl.querySelectorAll('input').find((r) => r.value === 'status');
    statusRadio.checked = true;
    f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: statusRadio });
    assert.equal(f.zoomBtnEl.hidden, true);
    assert.equal(f.zoomBtnEl.disabled, true);

    const dateRadio = f.radioListEl.querySelectorAll('input').find((r) => r.value === 'po_date');
    dateRadio.checked = true;
    f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: dateRadio });
    assert.equal(f.zoomBtnEl.hidden, true);

    // Numeric field shows zoom button & Ctrl+B opens Zoom, picking populates input & keeps Search open.
    const totalRadio = f.radioListEl.querySelectorAll('input').find((r) => r.value === 'total');
    totalRadio.checked = true;
    f.radioListEl.dispatchEvent({ type: 'change', bubbles: true, target: totalRadio });
    assert.equal(f.zoomBtnEl.hidden, false);

    f.textInputEl.dispatchEvent({ type: 'keydown', key: 'b', ctrlKey: true, bubbles: true });
    assert.equal(f.zoomDialogEl.open, true);
    assert.equal(f.zoomTitleEl.textContent, 'Total - Zoom');

    await Promise.resolve();
    await Promise.resolve();

    assert.equal(f.zoomTbodyEl.children.length, 1);
    assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'true');
    f.zoomTbodyEl.children[0].dispatchEvent({ type: 'click', bubbles: true });
    assert.equal(f.zoomOkBtn.getAttribute('aria-disabled'), 'false');
    f.zoomOkBtn.dispatchEvent({ type: 'click', bubbles: true });

    assert.equal(f.zoomDialogEl.open, false);
    assert.equal(f.dialogEl.open, true, 'Search dialog remains open after Zoom selection');
    assert.equal(f.textInputEl.value, '50000');
    assert.equal(f.doc.activeElement, f.textInputEl);

    ctrl.destroy();
});
