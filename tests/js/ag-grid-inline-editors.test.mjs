import test from 'node:test';
import assert from 'node:assert/strict';
import {
    createInlineDateEditorClass,
    createInlineInputEditorClass,
    createInlineSelectEditorClass,
    findSiblingEditableColumn,
    shouldAllowEditorStartKey,
} from '../../resources/js/grid/adasi-ag-inline-editors.js';

function createFakeElement(tag = 'div') {
    const attrs = new Map();
    const listeners = new Map();
    const classes = new Set();
    return {
        tagName: tag.toUpperCase(),
        id: '',
        type: '',
        value: '',
        placeholder: '',
        autocomplete: '',
        spellcheck: false,
        maxLength: 0,
        tabIndex: 0,
        hidden: false,
        disabled: false,
        children: [],
        style: { setProperty() {}, removeProperty() {} },
        classList: {
            add(...n) { n.forEach((c) => classes.add(c)); },
            remove(...n) { n.forEach((c) => classes.delete(c)); },
            contains(c) { return classes.has(c); },
            toggle(c, f) { if (f === undefined ? !classes.has(c) : Boolean(f)) classes.add(c); else classes.delete(c); },
        },
        get className() { return [...classes].join(' '); },
        set className(v) { classes.clear(); String(v || '').split(/\s+/).filter(Boolean).forEach((c) => classes.add(c)); },
        setAttribute(k, v) { attrs.set(k, String(v)); },
        getAttribute(k) { return attrs.has(k) ? attrs.get(k) : null; },
        appendChild(c) { this.children.push(c); c.parentNode = this; return c; },
        append(...n) { n.forEach((c) => this.appendChild(c)); },
        replaceChildren(...n) { this.children = []; n.forEach((c) => this.appendChild(c)); },
        remove() {},
        addEventListener(evt, fn) { if (!listeners.has(evt)) listeners.set(evt, []); listeners.get(evt).push(fn); },
        removeEventListener() {},
        dispatchEvent(evt) { (listeners.get(evt.type) || []).forEach((fn) => fn(evt)); return true; },
        focus() { this._focused = true; },
        select() { this._selected = true; },
        scrollIntoView() {},
        showPopover() { this._popoverOpen = true; },
        hidePopover() { this._popoverOpen = false; },
        matches(sel) { return sel === ':popover-open' ? Boolean(this._popoverOpen) : false; },
        contains() { return false; },
        closest(sel) {
            if (sel === '[data-option-index]' && attrs.has('data-option-index')) return this;
            if (sel === '[data-calendar-day]' && attrs.has('data-calendar-day')) return this;
            return null;
        },
        querySelector(sel) {
            if (sel.startsWith('[data-option-index="')) {
                return this.children.find((c) => `[data-option-index="${c.getAttribute('data-option-index')}"]` === sel) || null;
            }
            return null;
        },
        getBoundingClientRect() { return { top: 40, left: 40, right: 240, bottom: 72, width: 200, height: 32 }; },
    };
}

function createFakeDoc() {
    const body = createFakeElement('body');
    return {
        body,
        createElement(tag) { return createFakeElement(tag); },
        createTextNode(txt) { return { textContent: String(txt) }; },
    };
}

test('shouldAllowEditorStartKey permits DoubleClick, Enter, F2, and Tab while blocking printable command keys', () => {
    assert.equal(shouldAllowEditorStartKey(null), true);
    assert.equal(shouldAllowEditorStartKey(undefined), true);
    assert.equal(shouldAllowEditorStartKey('Enter'), true);
    assert.equal(shouldAllowEditorStartKey('F2'), true);
    assert.equal(shouldAllowEditorStartKey('Tab'), true);
    assert.equal(shouldAllowEditorStartKey('s'), false);
    assert.equal(shouldAllowEditorStartKey('j'), false);
    assert.equal(shouldAllowEditorStartKey('Backspace'), false);
});

test('inline text editor enforces IME-safe Enter, Escape cancel, and Ctrl+S save shortcut', () => {
    const doc = createFakeDoc();
    let saved = 0;
    const stopCalls = [];
    const Editor = createInlineInputEditorClass({
        numeric: false,
        doc,
        win: { innerWidth: 1200, innerHeight: 800 },
        onSaveShortcut: () => { saved += 1; },
    });

    const ed = new Editor();
    ed.init({
        eventKey: 'F2',
        rowIndex: 0,
        node: { data: { id: 'r1' } },
        column: { getColId: () => 'name' },
        colDef: { colId: 'name', headerName: 'Name', inline: { editable: true, editor: 'text', required: true } },
        getInitialEditValue: () => 'Original',
        api: {
            stopEditing: (cancel) => stopCalls.push(Boolean(cancel)),
            setFocusedCell: () => {},
        },
    });

    assert.equal(ed.isCancelBeforeStart(), false);
    assert.equal(ed.input.value, 'Original');

    // IME composing Enter must NOT stop editing!
    ed.input.dispatchEvent({ type: 'keydown', key: 'Enter', isComposing: true, preventDefault() {}, stopPropagation() {} });
    ed.input.dispatchEvent({ type: 'keydown', key: 'Enter', keyCode: 229, preventDefault() {}, stopPropagation() {} });
    assert.equal(stopCalls.length, 0);

    // Ctrl+S triggers save shortcut cleanly.
    ed.input.dispatchEvent({ type: 'keydown', key: 's', ctrlKey: true, preventDefault() {}, stopPropagation() {} });
    assert.equal(saved, 1);

    // Regular Enter commits (cancel=false).
    ed.input.value = 'Changed';
    ed.input.dispatchEvent({ type: 'keydown', key: 'Enter', preventDefault() {}, stopPropagation() {} });
    assert.equal(ed.isCancelAfterEnd(), false);
    assert.equal(ed.getValue(), 'Changed');
    assert.deepEqual(stopCalls, [false]);

    // Escape cancels (cancel=true).
    ed.input.dispatchEvent({ type: 'keydown', key: 'Escape', preventDefault() {}, stopPropagation() {} });
    assert.equal(ed.isCancelAfterEnd(), true);
    assert.deepEqual(stopCalls, [false, true]);
});

test('inline select editor opens popup with ag-custom-component-popup, filters options, and picks on click', () => {
    const doc = createFakeDoc();
    let stoppedCancel = null;
    const Editor = createInlineSelectEditorClass({
        doc,
        win: { innerWidth: 1200, innerHeight: 800 },
    });
    const ed = new Editor();
    ed.init({
        eventKey: 'Enter',
        rowIndex: 0,
        node: { data: { id: 'r1' } },
        column: { getColId: () => 'country' },
        colDef: {
            colId: 'country',
            headerName: 'Country',
            inline: {
                editable: true,
                editor: 'select',
                searchable: true,
                options: [
                    { value: 'ID', label: 'Indonesia' },
                    { value: 'JP', label: 'Japan' },
                    { value: 'DE', label: 'Germany' },
                ],
            },
        },
        getInitialEditValue: () => 'ID',
        api: {
            stopEditing: (cancel) => { stoppedCancel = Boolean(cancel); },
            setFocusedCell: () => {},
        },
    });
    ed.afterGuiAttached();

    assert.equal(ed.popover.classList.contains('ag-custom-component-popup'), true);
    assert.equal(ed.popover._popoverOpen, true);
    assert.equal(ed.popover.style.top, '76px');
    assert.equal(ed.popover.style.left, '40px');
    assert.equal(ed.popover.style.width, '200px');

    ed.searchInput.value = 'jap';
    ed.searchInput.dispatchEvent({ type: 'input' });
    assert.equal(ed.filteredOptions.length, 1);
    assert.equal(ed.filteredOptions[0].value, 'JP');

    ed.listbox.dispatchEvent({ type: 'click', target: ed.listbox.children[0], preventDefault() {}, stopPropagation() {} });
    assert.equal(ed.getValue(), 'JP');
    assert.equal(stoppedCancel, false);
    assert.equal(ed.isCancelAfterEnd(), false);
});

test('inline select editor search handles nullable empty option, missing subtitle, and subtitle matching without TypeError', () => {
    const doc = createFakeDoc();
    const Editor = createInlineSelectEditorClass({
        doc,
        win: { innerWidth: 1200, innerHeight: 800 },
    });
    const ed = new Editor();
    ed.init({
        eventKey: null,
        rowIndex: 0,
        node: { data: { id: 'dept-1' } },
        column: { getColId: () => 'head_name' },
        colDef: {
            colId: 'head_name',
            headerName: 'Department Head',
            inline: {
                editable: true,
                editor: 'select',
                searchable: true,
                nullable: true,
                nullLabel: 'No head assigned',
                options: [
                    { value: 'e1', label: 'ABDUR RAHMAN AL FAAIZ', sublabel: 'LOGISTIC & WAREHOUSE' },
                    { value: 'e2', label: 'JESSICA PAUNE' },
                ],
            },
        },
        getInitialEditValue: () => '',
        api: { stopEditing: () => {}, setFocusedCell: () => {} },
    });
    ed.afterGuiAttached();

    assert.equal(ed.popover.tabIndex, -1);
    assert.equal(ed.filteredOptions.length, 3);

    ed.searchInput.value = 'abdur';
    ed.searchInput.dispatchEvent({ type: 'input' });
    assert.deepEqual(ed.filteredOptions.map((o) => o.value), ['e1']);

    ed.searchInput.value = 'paune';
    ed.searchInput.dispatchEvent({ type: 'input' });
    assert.deepEqual(ed.filteredOptions.map((o) => o.value), ['e2']);

    ed.searchInput.value = 'logistic';
    ed.searchInput.dispatchEvent({ type: 'input' });
    assert.deepEqual(ed.filteredOptions.map((o) => o.value), ['e1']);

    ed.searchInput.value = '';
    ed.searchInput.dispatchEvent({ type: 'input' });
    assert.equal(ed.filteredOptions.length, 3);
});

test('inline date editor reuses ADASI calendar without native date input', () => {
    const doc = createFakeDoc();
    let stoppedCancel = null;
    const Editor = createInlineDateEditorClass({
        doc,
        win: { innerWidth: 1200, innerHeight: 800 },
    });
    const ed = new Editor();
    ed.init({
        eventKey: null,
        rowIndex: 0,
        node: { data: { id: 'gr1' } },
        column: { getColId: () => 'gr_date' },
        colDef: {
            colId: 'gr_date',
            headerName: 'GR Date',
            inline: { editable: true, editor: 'date', required: true, nullable: false },
        },
        getInitialEditValue: () => '2026-12-10',
        api: {
            stopEditing: (cancel) => { stoppedCancel = Boolean(cancel); },
            setFocusedCell: () => {},
        },
    });
    ed.afterGuiAttached();

    assert.equal(ed.input.type, 'text');
    assert.equal(ed.panel.classList.contains('ag-custom-component-popup'), true);
    assert.equal(ed.panel.classList.contains('ui-calendar-panel--single'), true);
    assert.equal(ed.panel.classList.contains('is-open'), true);
    assert.equal(ed.panel.hidden, false);
    assert.equal(ed.footerClearBtn.hidden, true);

    // Close button hides calendar panel while returning focus to text input; calBtn toggles it back open
    ed.closeBtn.dispatchEvent({ type: 'click', stopPropagation() {} });
    assert.equal(ed.panel.classList.contains('is-open'), false);
    assert.equal(ed.panel.hidden, true);
    assert.equal(ed.input._focused, true);

    ed.calBtn.dispatchEvent({ type: 'click', preventDefault() {}, stopPropagation() {} });
    assert.equal(ed.panel.classList.contains('is-open'), true);
    assert.equal(ed.panel.hidden, false);

    ed.commitIso('2026-12-16');
    assert.equal(ed.getValue(), '2026-12-16');
    assert.equal(stoppedCancel, false);
});

test('findSiblingEditableColumn skips read-only columns forwards and backwards', () => {
    const cols = [
        { getColId: () => '__drill', isCellEditable: () => false },
        { getColId: () => 'name', isCellEditable: () => true },
        { getColId: () => 'members', isCellEditable: () => false },
        { getColId: () => 'status', isCellEditable: () => true },
    ];
    const api = { getAllDisplayedColumns: () => cols };
    const node = { data: { id: 'r1' } };

    assert.equal(findSiblingEditableColumn(api, node, cols[1], false)?.getColId(), 'status');
    assert.equal(findSiblingEditableColumn(api, node, cols[3], true)?.getColId(), 'name');
    assert.equal(findSiblingEditableColumn(api, node, cols[3], false), null);
    assert.equal(findSiblingEditableColumn(api, node, cols[1], true), null);
});
