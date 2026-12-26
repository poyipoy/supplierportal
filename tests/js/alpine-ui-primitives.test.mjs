import test from 'node:test';
import assert from 'node:assert/strict';
import { readAlpineConfig } from '../../resources/js/alpine/config-reader.js';
import {
    adasiPasswordToggle,
    adasiDisclosure,
    adasiDismissible,
    adasiTabSwitcher,
    adasiCharCounter,
    adasiHybridViewMode,
    adasiDialog,
    adasiDrawer,
    adasiBranchHeaderPicker,
    adasiMultiSelect,
} from '../../resources/js/alpine/ui-primitives.js';

function withMockEl(config, extra = {}) {
    const mockDoc = {
        activeElement: extra.activeElement ?? null,
        body: {
            classList: {
                added: [],
                removed: [],
                add(cls) { this.added.push(cls); },
                remove(cls) { this.removed.push(cls); },
            },
        },
        defaultView: extra.win ?? {
            location: { origin: 'https://portal.test' },
            CustomEvent: class CustomEvent { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
            dispatchEvent(evt) { (extra.dispatched ?? []).push(evt); },
            requestAnimationFrame: (fn) => fn(),
            matchMedia: () => ({ matches: false }),
        },
    };
    const el = {
        dataset: { alpineConfig: JSON.stringify(config) },
        ownerDocument: mockDoc,
        children: [],
        getAttribute(name) {
            return name === 'data-alpine-config' ? this.dataset.alpineConfig : null;
        },
    };
    return { el, doc: mockDoc, win: mockDoc.defaultView };
}

test('readAlpineConfig reads inline attribute, script by id, and direct child script safely', () => {
    const inline = { dataset: { alpineConfig: '{"open":true,"name":"demo"}' }, children: [] };
    assert.deepEqual(readAlpineConfig(inline), { open: true, name: 'demo' });

    const byId = {
        dataset: { alpineConfigId: 'cfg-1' },
        ownerDocument: {
            getElementById: (id) => (id === 'cfg-1' ? { textContent: '{"count":3}' } : null),
        },
        children: [],
    };
    assert.deepEqual(readAlpineConfig(byId), { count: 3 });

    const direct = {
        dataset: {},
        children: [
            {
                tagName: 'SCRIPT',
                getAttribute: (name) => (name === 'type' ? 'application/json' : null),
                hasAttribute: (name) => name === 'data-alpine-config',
                textContent: '{"mode":"table"}',
            },
        ],
    };
    assert.deepEqual(readAlpineConfig(direct), { mode: 'table' });

    const bad = { dataset: { alpineConfig: '{bad-json' }, children: [] };
    assert.deepEqual(readAlpineConfig(bad, { ok: false }), { ok: false });
});

test('adasiPasswordToggle swaps type, aria-pressed, and localized label', () => {
    const { el } = withMockEl({ visible: false, showLabel: 'Show password', hideLabel: 'Hide password' });
    const cmp = adasiPasswordToggle();
    cmp.$el = el;
    cmp.init();

    assert.equal(cmp.inputType, 'password');
    assert.equal(cmp.toggleLabel, 'Show password');
    assert.equal(cmp.pressedState, 'false');

    cmp.toggle();
    assert.equal(cmp.inputType, 'text');
    assert.equal(cmp.toggleLabel, 'Hide password');
    assert.equal(cmp.pressedState, 'true');
});

test('adasiDisclosure, adasiDismissible, adasiTabSwitcher, adasiCharCounter, adasiHybridViewMode', () => {
    const d = adasiDisclosure();
    d.$el = withMockEl({ open: false }).el;
    d.init();
    assert.equal(d.expandedAttr, 'false');
    d.toggle();
    assert.equal(d.expandedAttr, 'true');

    const alert = adasiDismissible();
    alert.$el = withMockEl({ visible: true }).el;
    alert.init();
    assert.equal(alert.visible, true);
    alert.dismiss();
    assert.equal(alert.visible, false);

    const tabs = adasiTabSwitcher();
    tabs.$el = withMockEl({ tab: 'access' }).el;
    tabs.init();
    assert.equal(tabs.isTab('access'), true);
    assert.equal(tabs.tabSelectedAttr('register'), 'false');
    tabs.selectTab('register');
    assert.equal(tabs.tabSelectedAttr('register'), 'true');

    const counter = adasiCharCounter();
    counter.$el = withMockEl({ initial: 'Hello', max: 100 }).el;
    counter.init();
    assert.equal(counter.counterText, '5/100');

    const hybrid = adasiHybridViewMode();
    hybrid.$el = withMockEl({ mode: 'cards', cardsLabel: 'Cards', tableLabel: 'Table' }).el;
    hybrid.init();
    assert.equal(hybrid.modeLabel, 'Cards');
    assert.match(hybrid.scrollFrameClass, /tw:hidden/);
    hybrid.showTable();
    assert.equal(hybrid.modeLabel, 'Table');
    assert.equal(hybrid.scrollFrameClass, '');
});

test('adasiDialog opens, handles Escape, restores focus, and emits close event', () => {
    const focused = [];
    const dispatched = [];
    const triggerBtn = { isConnected: true, focus: () => focused.push('trigger') };
    const firstItem = { offsetParent: {}, focus: () => focused.push('first') };
    const lastItem = { offsetParent: {}, focus: () => focused.push('last') };
    const { el, doc } = withMockEl({ name: 'test-dlg', show: false, closeOnBackdrop: true }, {
        activeElement: triggerBtn,
        dispatched,
    });

    const dlg = adasiDialog();
    dlg.$el = el;
    dlg.$root = el;
    dlg.$nextTick = (fn) => fn();
    dlg.$refs = {
        panel: {
            querySelector: () => null,
            querySelectorAll: () => [firstItem, lastItem],
            contains: (node) => node === firstItem || node === lastItem,
            focus: () => focused.push('panel'),
        },
    };
    dlg.init();
    dlg.handleOpenEvent({ detail: 'test-dlg' });

    assert.equal(dlg.open, true);
    assert.equal(focused.includes('first'), true);

    doc.activeElement = lastItem;
    let prevented = false;
    dlg.trapFocus({ shiftKey: false, preventDefault: () => { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(focused.at(-1), 'first');

    dlg.handleEscape();
    assert.equal(dlg.open, false);
    assert.equal(focused.at(-1), 'trigger');
    assert.equal(dispatched.length, 1);
    assert.equal(dispatched[0].type, 'close-ui-dialog');
});

test('adasiDrawer opens on matching event and restores focus on close', () => {
    const focused = [];
    const triggerBtn = { isConnected: true, focus: () => focused.push('trigger') };
    const firstItem = { offsetParent: {}, focus: () => focused.push('first') };
    const { el } = withMockEl({ name: 'nav-drawer', show: false }, { activeElement: triggerBtn });

    const drawer = adasiDrawer();
    drawer.$el = el;
    drawer.$root = el;
    drawer.$nextTick = (fn) => fn();
    drawer.$refs = {
        panel: {
            querySelectorAll: () => [firstItem],
            contains: () => true,
            focus: () => focused.push('panel'),
        },
    };
    drawer.init();
    drawer.handleOpenEvent({ detail: { name: 'nav-drawer' } });
    assert.equal(drawer.open, true);
    drawer.handleCloseEvent({ detail: { name: 'nav-drawer' } });
    assert.equal(drawer.open, false);
    assert.equal(focused.at(-1), 'trigger');

    drawer.$refs.panel.querySelectorAll = () => [];
    let prevented = false;
    drawer.trapFocus({ shiftKey: false, preventDefault: () => { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(focused.at(-1), 'panel');
});

test('adasiBranchHeaderPicker builds branch and format query URLs cleanly', () => {
    const { el } = withMockEl({
        branch: 'deltamas',
        printBase: '/finance/vouchers/abc/print',
        downloadBase: '/finance/vouchers/abc/print',
        format: 'nominative',
    });
    const picker = adasiBranchHeaderPicker();
    picker.$el = el;
    picker.init();

    assert.equal(picker.printHref, '/finance/vouchers/abc/print?branch=deltamas&format=nominative');
    assert.equal(picker.downloadHref, '/finance/vouchers/abc/print?branch=deltamas&format=nominative&download=1');
    picker.branch = 'tangerang';
    assert.equal(picker.printHref, '/finance/vouchers/abc/print?branch=tangerang&format=nominative');
});

test('adasiMultiSelect filters, selects, enforces summary text, and builds status announcement', () => {
    const { el } = withMockEl({
        id: 'gr-select',
        selectedValues: ['1'],
        options: [
            { value: '1', label: 'GR-001', amount: 150000, searchKeywords: 'gr-001' },
            { value: '2', label: 'GR-002', amount: 250000, searchKeywords: 'gr-002' },
        ],
        disabled: false,
        hasError: false,
        placeholder: 'Choose GR',
        disabledPlaceholder: 'Choose PO first',
        describedBy: 'gr-help',
        selectedStateText: 'Selected',
        selectedCountTemplate: ':count GR selected',
        selectedWord: 'Selected',
        ofWord: 'of',
    });
    el.dataset.unitLabel = 'GR';
    el.dataset.currencyPrefix = 'Rp';

    const ms = adasiMultiSelect();
    ms.$el = el;
    ms.$root = el;
    ms.$refs = { nativeMultiSelect: null };
    ms.init();

    assert.equal(ms.summaryBadgeText, '1 GR');
    assert.equal(ms.summaryText, 'GR-001');
    ms.toggleOption(ms.options[1]);
    assert.equal(ms.selectedCount, 2);
    assert.equal(ms.summaryBadgeText, '2 GR');
    assert.equal(ms.selectedFooterText, '2 GR selected');
    ms.open = true;
    assert.equal(ms.statusAnnouncement, 'Selected 2 of 2');
});
