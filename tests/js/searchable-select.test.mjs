import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { searchableSelect } from '../../resources/js/searchable-select.js';

function createFakeNativeSelect({ name = 'search', filterName = 'search', form = null } = {}) {
    const addedOptions = [];
    const dispatched = [];
    return {
        name,
        dataset: { filterName },
        value: '',
        disabled: false,
        form,
        addedOptions,
        dispatched,
        querySelector(selector) {
            return addedOptions.find((opt) => selector.includes(`"${opt.value}"`)) || null;
        },
        add(opt) {
            addedOptions.push(opt);
        },
        dispatchEvent(evt) {
            dispatched.push(evt.type);
        },
    };
}

test('preloadOnOpen + exportFilterContext fetches low-priority contextual suggestions on open and preserves selectedValue', async () => {
    const originalFetch = globalThis.fetch;
    const originalOption = globalThis.Option;
    const calls = [];

    globalThis.Option = function FakeOption(text, value) {
        this.text = text;
        this.value = value;
    };
    globalThis.fetch = async (url, init) => {
        calls.push({ url, init });
        return {
            ok: true,
            json: async () => ({
                data: [
                    { value: 'PO/11/2026/010', label: 'PO/11/2026/010', sublabel: 'PT Alpha', badge: 'ACTIVE', badgeTone: 'success' },
                    { value: 'JIS G3141 SPCC-SD', label: 'JIS G3141 SPCC-SD', sublabel: 'Material', badge: 'MATERIAL', badgeTone: 'neutral' },
                ],
            }),
        };
    };

    try {
        const filterInputs = [
            { dataset: { filterName: 'search' }, value: 'OLD', disabled: false },
            { dataset: { filterName: 'supplier_id' }, value: 'supHash123', disabled: false },
            { dataset: { filterName: 'status' }, value: 'active', disabled: false },
            { dataset: { filterName: 'start_date' }, value: '2026-01-01', disabled: true },
        ];
        const namedInputs = new Map([
            ['[name="date_from"]', { value: '2026-10', disabled: false }],
            ['[name="date_to"]', { value: '2026-11', disabled: false }],
            ['[data-export-relative]', { checked: true }],
            ['[data-export-days]', { value: '30' }],
        ]);
        const form = {
            addEventListener() {},
            querySelectorAll(sel) {
                return sel === '[data-filter-name]' ? filterInputs : [];
            },
            querySelector(sel) {
                return namedInputs.get(sel) || null;
            },
        };

        const nativeSelect = createFakeNativeSelect({ name: 'search', filterName: 'search', form });
        const instance = searchableSelect({
            selectedValue: 'PO/CUSTOM/KEEP',
            options: [{ value: 'STALE/001', label: 'STALE/001', sublabel: null, badge: null, badgeTone: 'neutral', searchKeywords: 'stale/001' }],
            allowCustom: true,
            remoteSearch: true,
            preloadOnOpen: true,
            exportFilterContext: true,
            suggestionsUrl: 'https://portal.test/exports/search-suggestions?export_key=purchasing.po',
        });

        instance.$refs = {
            nativeSelect,
            triggerButton: { focus() {}, getBoundingClientRect: () => ({ top: 100, bottom: 132 }), closest: () => null },
            searchInput: { focus() {} },
            popover: { scrollIntoView() {} },
        };
        instance.$el = { closest: () => form };
        instance.$watch = () => {};
        instance.$nextTick = (fn) => fn();

        instance.init();
        instance.toggle();
        await new Promise(setImmediate);

        assert.equal(calls.length, 1);
        assert.equal(calls[0].init.priority, 'low');
        assert.equal(calls[0].init.credentials, 'same-origin');

        const parsed = new URL(calls[0].url);
        assert.equal(parsed.searchParams.get('export_key'), 'purchasing.po');
        assert.equal(parsed.searchParams.get('supplier_id'), 'supHash123');
        assert.equal(parsed.searchParams.get('status'), 'active');
        assert.equal(parsed.searchParams.get('start_date'), null, 'disabled inputs must be excluded');
        assert.equal(parsed.searchParams.get('search'), null, 'self search input must be excluded');
        assert.equal(parsed.searchParams.get('date_from'), '2026-10');
        assert.equal(parsed.searchParams.get('date_to'), '2026-11');
        assert.equal(parsed.searchParams.get('date_range[mode]'), 'relative');
        assert.equal(parsed.searchParams.get('date_range[days]'), '30');

        // Stale option was replaced, while active selectedValue was preserved at the top
        const values = instance.options.map((o) => o.value);
        assert.equal(values.includes('STALE/001'), false);
        assert.equal(values.includes('PO/11/2026/010'), true);
        assert.equal(values.includes('JIS G3141 SPCC-SD'), true);
        assert.equal(instance.selectedOption?.value, 'PO/CUSTOM/KEEP');
    } finally {
        globalThis.fetch = originalFetch;
        globalThis.Option = originalOption;
    }
});

test('setExternalValue syncs custom filter values silently on preset load and dispatches change when non-silent', () => {
    const originalOption = globalThis.Option;
    globalThis.Option = function FakeOption(text, value) {
        this.text = text;
        this.value = value;
    };

    try {
        const nativeSelect = createFakeNativeSelect({ name: 'search', filterName: 'search' });
        const instance = searchableSelect({
            selectedValue: '',
            options: [],
            allowCustom: true,
            remoteSearch: true,
        });
        instance.$refs = { nativeSelect };
        instance.$watch = () => {};

        instance.init();
        instance.setExternalValue('REQ/11/2026/999', true);

        assert.equal(instance.selectedValue, 'REQ/11/2026/999');
        assert.equal(instance.selectedOption?.label, 'REQ/11/2026/999');
        assert.equal(nativeSelect.value, 'REQ/11/2026/999');
        assert.deepEqual(nativeSelect.dispatched, []);

        instance.setExternalValue('', false);
        assert.equal(instance.selectedValue, '');
        assert.equal(instance.selectedOption, null);
        assert.deepEqual(nativeSelect.dispatched, ['change']);
    } finally {
        globalThis.Option = originalOption;
    }
});

test('selectHighlighted ignores Enter during IME composition (isComposing or keyCode 229)', () => {
    const originalOption = globalThis.Option;
    globalThis.Option = function FakeOption(text, value) {
        this.text = text;
        this.value = value;
    };

    try {
        const nativeSelect = createFakeNativeSelect({ name: 'search', filterName: 'search' });
        const instance = searchableSelect({
            selectedValue: '',
            options: [{ value: 'PO/001', label: 'PO/001', sublabel: null, badge: null, badgeTone: 'neutral', searchKeywords: 'po/001' }],
            allowCustom: true,
        });
        instance.$refs = { nativeSelect, triggerButton: { focus() {} } };
        instance.$watch = () => {};
        instance.$nextTick = (fn) => fn();

        instance.open = true;
        instance.search = 'PO/001';
        instance.highlightedIndex = 0;

        instance.selectHighlighted({ isComposing: true, keyCode: 13 });
        assert.equal(instance.open, true);
        assert.equal(instance.selectedValue, '');

        instance.selectHighlighted({ isComposing: false, keyCode: 229 });
        assert.equal(instance.open, true);
        assert.equal(instance.selectedValue, '');

        instance.selectHighlighted({ isComposing: false, keyCode: 13 });
        assert.equal(instance.open, false);
        assert.equal(instance.selectedValue, 'PO/001');
    } finally {
        globalThis.Option = originalOption;
    }
});

test('setExternalOptions replaces option list, syncs native select options, and respects silent flag', () => {
    const originalOption = globalThis.Option;
    globalThis.Option = function FakeOption(text, value) {
        this.text = text;
        this.value = value;
        this.dataset = {};
    };

    try {
        const nativeSelect = createFakeNativeSelect({ name: 'range', filterName: 'range' });
        let replaceChildrenCalls = 0;
        nativeSelect.options = [];
        nativeSelect.replaceChildren = () => {
            replaceChildrenCalls += 1;
            nativeSelect.options.length = 0;
        };
        nativeSelect.add = (opt) => nativeSelect.options.push(opt);

        const instance = searchableSelect({
            selectedValue: '3m',
            options: [{ value: '3m', label: '3 Months', searchKeywords: '3 months' }],
            clearable: false,
        });
        instance.$refs = { nativeSelect };
        instance.$watch = () => {};
        instance.init();

        instance.setExternalOptions(
            [
                { value: '1y', label: '1 Year', dataset: { period: 'yearly' } },
                { value: 'all', label: 'All Years' },
            ],
            { value: '1y', disabled: false, silent: true },
        );

        assert.equal(instance.options.length, 2);
        assert.equal(replaceChildrenCalls, 1);
        assert.equal(instance.selectedValue, '1y');
        assert.equal(nativeSelect.value, '1y');
        assert.equal(nativeSelect.options.length, 2);
        assert.equal(nativeSelect.options[0].dataset.period, 'yearly');
        assert.deepEqual(nativeSelect.dispatched, []);

        instance.setExternalOptions([{ value: 'all', label: 'All Years' }], { value: 'all', silent: false });
        assert.equal(replaceChildrenCalls, 2);
        assert.deepEqual(nativeSelect.dispatched, ['change']);
    } finally {
        globalThis.Option = originalOption;
    }
});

function createMockElement(attrs = {}) {
    const attrMap = new Map(Object.entries(attrs));
    const classes = new Set();
    const listeners = new Map();
    return {
        isConnected: true,
        style: {},
        attrs: attrMap,
        classList: {
            add: (...items) => items.forEach((c) => classes.add(c)),
            remove: (...items) => items.forEach((c) => classes.delete(c)),
            contains: (c) => classes.has(c),
        },
        getAttribute(name) {
            return attrMap.has(name) ? attrMap.get(name) : null;
        },
        setAttribute(name, val) {
            attrMap.set(name, String(val));
        },
        removeAttribute(name) {
            attrMap.delete(name);
        },
        hasAttribute(name) {
            return attrMap.has(name);
        },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            listeners.get(type)?.delete(fn);
        },
        dispatchEvent(evt) {
            for (const fn of [...(listeners.get(evt.type) || [])]) {
                fn(evt);
            }
        },
    };
}

test('openPopover promotes Top-Layer popover with synchronous anchor markers and cleans up on toggle/select', () => {
    const originalCss = globalThis.CSS;
    const originalOption = globalThis.Option;
    const events = [];

    globalThis.CSS = { supports: (prop, val) => prop === 'position-area' && val === 'block-end', escape: (v) => String(v) };
    globalThis.Option = function FakeOption(text, value) {
        this.text = text;
        this.value = value;
    };

    try {
        const trigger = Object.assign(createMockElement(), {
            focusCalls: [],
            focus(opts) {
                this.focusCalls.push(opts || null);
            },
            getBoundingClientRect: () => ({ top: 140, bottom: 176, left: 40, right: 360, width: 320, height: 36 }),
        });
        let popoverOpen = false;
        const popover = Object.assign(createMockElement({ popover: 'auto' }), {
            matches: (sel) => sel === ':popover-open' && popoverOpen,
            showPopover() {
                events.push({
                    type: 'showPopover',
                    triggerMarked: trigger.getAttribute('data-ui-searchable-select-open'),
                    popoverMarked: popover.getAttribute('data-ui-searchable-select-open'),
                });
                popoverOpen = true;
            },
            hidePopover() {
                events.push({ type: 'hidePopover' });
                popoverOpen = false;
            },
        });
        const searchInput = { focus() { events.push({ type: 'focusSearch' }); } };
        const nativeSelect = createFakeNativeSelect({ name: 'head_employee_id', filterName: 'head_employee_id' });
        const instance = searchableSelect({
            selectedValue: '',
            options: [{ value: 'h1', label: 'Budi Santoso', searchKeywords: 'budi santoso' }],
        });
        instance.$refs = { nativeSelect, triggerButton: trigger, popover, searchInput, optionsList: { style: {} } };
        instance.$el = { closest: () => null };
        instance.$watch = () => {};
        instance.$nextTick = (fn) => fn();

        instance.init();
        instance.openPopover();

        assert.equal(instance.open, true);
        assert.equal(events[0].type, 'showPopover');
        assert.equal(events[0].triggerMarked, 'true');
        assert.equal(events[0].popoverMarked, 'true');
        assert.equal(popover.style.position, undefined, 'native CSS Anchor Positioning skips JS fixed positioning');

        // Re-clicking trigger while open uses pointerdown close + skips click reopen
        instance.onTriggerPointerDown({ button: 0 });
        assert.equal(instance.open, false);
        assert.equal(trigger.getAttribute('data-ui-searchable-select-open'), null);
        instance.onTriggerClick();
        assert.equal(instance.open, false);

        // Selecting an option hides popover and restores focus cleanly without scrolling
        instance.openPopover();
        assert.equal(instance.open, true);
        instance.select({ value: 'h1', label: 'Budi Santoso' });
        assert.equal(instance.open, false);
        assert.equal(popoverOpen, false);
        assert.deepEqual(trigger.focusCalls.at(-1), { preventScroll: true });

        // Browser light-dismiss toggle event syncs closed state cleanly
        instance.openPopover();
        assert.equal(instance.open, true);
        popoverOpen = false;
        instance.handlePopoverToggle({ newState: 'closed' });
        assert.equal(instance.open, false);
        assert.equal(trigger.getAttribute('data-ui-searchable-select-open'), null);
        assert.equal(popover.getAttribute('data-ui-searchable-select-open'), null);
    } finally {
        if (originalCss === undefined) delete globalThis.CSS;
        else globalThis.CSS = originalCss;
        globalThis.Option = originalOption;
    }
});

test('positionPopoverFallback escapes modal overflow, flips at viewport bottom, clamps width, and cleans up styles', () => {
    const originalCss = globalThis.CSS;
    const originalWindow = globalThis.window;
    const originalGetComputedStyle = globalThis.getComputedStyle;
    const windowListeners = new Map();

    globalThis.CSS = { supports: () => false, escape: (v) => String(v) };
    const fakeWin = {
        innerWidth: 500,
        innerHeight: 600,
        CSS: globalThis.CSS,
        addEventListener(type, fn) {
            if (!windowListeners.has(type)) windowListeners.set(type, new Set());
            windowListeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            windowListeners.get(type)?.delete(fn);
        },
    };
    globalThis.window = fakeWin;
    // Modal body computed style is overflow-y: auto and tight vertically; fallback must measure against viewport instead.
    globalThis.getComputedStyle = () => ({ overflowY: 'auto' });

    try {
        let triggerRect = { top: 470, bottom: 506, left: 260, right: 480, width: 220, height: 36 };
        const trigger = Object.assign(createMockElement(), {
            ownerDocument: { defaultView: fakeWin, querySelectorAll: () => [] },
            focus() {},
            getBoundingClientRect: () => triggerRect,
        });
        let popoverOpen = false;
        const popover = Object.assign(createMockElement({ popover: 'auto' }), {
            ownerDocument: trigger.ownerDocument,
            matches: (sel) => sel === ':popover-open' && popoverOpen,
            showPopover() {
                popoverOpen = true;
            },
            hidePopover() {
                popoverOpen = false;
            },
            getBoundingClientRect: () => ({ width: 280, height: 220 }),
        });
        const listEl = { style: {} };
        const searchCallbacks = [];
        const instance = searchableSelect({
            selectedValue: '',
            options: [{ value: '1', label: 'Head One', searchKeywords: 'head one' }],
        });
        instance.$refs = {
            nativeSelect: createFakeNativeSelect({ name: 'head_employee_id', filterName: 'head_employee_id' }),
            triggerButton: trigger,
            popover,
            searchInput: { focus() {} },
            optionsList: listEl,
        };
        instance.$el = { closest: () => null };
        instance.$watch = (prop, cb) => {
            if (prop === 'search') searchCallbacks.push(cb);
        };
        instance.$nextTick = (fn) => fn();

        instance.init();
        instance.openPopover();

        // Trigger at y=470..506 near vw=500, vh=600 -> flips upwards above trigger & clamps width within viewport
        assert.equal(popover.style.position, 'fixed');
        assert.equal(instance.openUpwards, true);
        assert.ok(parseInt(popover.style.top, 10) < 470, `expected top < 470, got ${popover.style.top}`);
        assert.ok(parseInt(popover.style.left, 10) + 280 <= 500 - 8, `expected right edge clamped, left=${popover.style.left}`);
        assert.equal(popover.style.width, '224px');
        assert.equal(windowListeners.get('scroll')?.size, 1);
        assert.equal(windowListeners.get('resize')?.size, 1);

        // Move trigger near top via simulated scroll + trigger search callback -> flips downwards dynamically
        triggerRect = { top: 60, bottom: 96, left: 40, right: 320, width: 280, height: 36 };
        searchCallbacks.forEach((cb) => cb('head'));
        assert.equal(instance.openUpwards, false);
        assert.equal(popover.style.top, '102px');
        assert.equal(popover.style.left, '40px');
        assert.equal(popover.style.width, '280px');

        instance.close(false);
        assert.equal(popover.style.position, '');
        assert.equal(popover.style.top, '');
        assert.equal(popover.style.width, '');
        assert.equal(listEl.style.maxHeight, '');
        assert.equal(windowListeners.get('scroll')?.size, 0);
        assert.equal(windowListeners.get('resize')?.size, 0);
    } finally {
        if (originalCss === undefined) delete globalThis.CSS;
        else globalThis.CSS = originalCss;
        if (originalWindow === undefined) delete globalThis.window;
        else globalThis.window = originalWindow;
        if (originalGetComputedStyle === undefined) delete globalThis.getComputedStyle;
        else globalThis.getComputedStyle = originalGetComputedStyle;
    }
});

test('enclosing dialog close and adasi:modal-hide automatically close open searchable-select popover', () => {
    const dialog = Object.assign(createMockElement(), { tagName: 'DIALOG', showModal() {} });
    const trigger = createMockElement();
    const popover = createMockElement({ popover: 'auto' });

    const instance = searchableSelect({
        selectedValue: '',
        options: [{ value: '1', label: 'Head One', searchKeywords: 'head one' }],
    });
    instance.$refs = {
        nativeSelect: createFakeNativeSelect({ name: 'head_employee_id', filterName: 'head_employee_id' }),
        triggerButton: trigger,
        popover,
        searchInput: { focus() {} },
        optionsList: { style: {} },
    };
    instance.$el = { closest: (sel) => (sel === 'dialog' ? dialog : null) };
    instance.$watch = () => {};
    instance.$nextTick = (fn) => fn();

    instance.init();
    instance.openPopover();
    assert.equal(instance.open, true);

    dialog.dispatchEvent(new Event('adasi:modal-hide'));
    assert.equal(instance.open, false);

    instance.openPopover();
    assert.equal(instance.open, true);
    dialog.dispatchEvent(new Event('close'));
    assert.equal(instance.open, false);

    instance.destroy();
});

test('searchable-select Blade, CSS, and AdasiModal preserve Top-Layer popover and accessibility contracts', () => {
    const blade = readFileSync(new URL('../../resources/views/components/ui/searchable-select.blade.php', import.meta.url), 'utf8');
    const css = readFileSync(new URL('../../resources/css/adasi-select.css', import.meta.url), 'utf8');
    const js = readFileSync(new URL('../../resources/js/searchable-select.js', import.meta.url), 'utf8');
    const modalJs = readFileSync(new URL('../../resources/js/adasi-modal.js', import.meta.url), 'utf8');

    assert.match(blade, /popover="auto"/);
    assert.match(blade, /data-adasi-searchable-select-popover/);
    assert.match(blade, /ui-searchable-select__trigger/);
    assert.match(blade, /ui-searchable-select__popover/);
    assert.match(blade, /role="status"[\s\S]*aria-live="polite"/);
    assert.doesNotMatch(blade, /style="background-color:\s*var\(--ui-menu-bg\)/);

    assert.match(css, /anchor-name:\s*--adasi-active-searchable-select-anchor/);
    assert.match(css, /@supports\s*\(position-area:\s*block-end\)[\s\S]*?\.ui-searchable-select__popover\[popover\]:popover-open/);
    assert.match(
        css,
        /\.ui-custom-select__popover\s*\{[\s\S]*?flex-direction:\s*column;[\s\S]*?pointer-events:\s*none;[\s\S]*?transition-duration:\s*0ms;/,
        'adasi-select popover base rule must enforce column layout and 0ms exit duration'
    );
    assert.match(
        css,
        /\.ui-searchable-select__popover\[popover\]\s*\{[\s\S]*?flex-direction:\s*column;[\s\S]*?pointer-events:\s*none;[\s\S]*?transition-duration:\s*0ms;/,
        'searchable-select popover base rule must enforce column layout and 0ms exit duration'
    );
    assert.doesNotMatch(css, /\u2014/);
    assert.doesNotMatch(js, /\u2014/);
    assert.doesNotMatch(js, /\.innerHTML\s*=|insertAdjacentHTML/);
    assert.match(modalJs, /\.ui-searchable-select__popover\[data-ui-searchable-select-open="true"\]/);
});

test('caches contextual suggestions across reopens, deduplicates modal prefetch, and filters locally when exhaustive', async () => {
    const originalFetch = globalThis.fetch;
    const originalOption = globalThis.Option;
    const calls = [];

    globalThis.Option = function FakeOption(text, value) {
        this.text = text;
        this.value = value;
    };
    globalThis.fetch = async (url, init) => {
        calls.push({ url, init });
        return {
            ok: true,
            json: async () => ({
                data: [
                    { value: 'CLM-2026-001', label: 'CLM-2026-001', sublabel: 'PV-001 · Budi', badge: 'OPEN', badgeTone: 'warning' },
                    { value: 'Budi Santoso', label: 'Budi Santoso', sublabel: 'Employee', badge: 'EMPLOYEE', badgeTone: 'neutral' },
                ],
                meta: { exhaustive: true },
            }),
        };
    };

    try {
        const dialog = Object.assign(createMockElement(), { tagName: 'DIALOG', showModal() {} });
        const form = {
            addEventListener() {},
            querySelectorAll: () => [],
            querySelector: () => null,
        };
        const nativeSelect = createFakeNativeSelect({ name: 'q', filterName: 'q', form });
        const searchWatchers = [];
        const instance = searchableSelect({
            selectedValue: '',
            options: [],
            allowCustom: true,
            remoteSearch: true,
            preloadOnOpen: true,
            exportFilterContext: true,
            suggestionsUrl: 'https://portal.test/exports/search-suggestions?export_key=finance.ga-advances',
        });
        instance.$refs = {
            nativeSelect,
            triggerButton: Object.assign(createMockElement(), { focus() {}, getBoundingClientRect: () => ({ top: 100, bottom: 132 }) }),
            searchInput: { focus() {} },
            popover: createMockElement({ popover: 'auto' }),
        };
        instance.$el = { closest: (sel) => (sel === 'dialog' ? dialog : form) };
        instance.$watch = (prop, cb) => {
            if (prop === 'search') searchWatchers.push(cb);
        };
        instance.$nextTick = (fn) => fn();

        instance.init();

        // Modal open dispatches background suggestion prefetch
        dialog.dispatchEvent(new CustomEvent('adasi:export-prefetch-suggestions'));
        await new Promise(setImmediate);
        assert.equal(calls.length, 1);

        // Opening popover hits warm cache -> 0 extra fetches and options immediately ready
        instance.openPopover();
        assert.equal(calls.length, 1);
        assert.equal(instance.options.length, 2);
        assert.equal(instance.loadingSuggestions, false);

        // Typing inside an exhaustive context filters locally with 0 additional fetches
        instance.search = 'Budi';
        searchWatchers.forEach((cb) => cb('Budi'));
        assert.equal(calls.length, 1);
        assert.equal(instance.filteredOptions.length, 2);

        // Closing and reopening still uses cache (still 1 total fetch)
        instance.close(false);
        instance.openPopover();
        assert.equal(calls.length, 1);

        instance.destroy();
    } finally {
        globalThis.fetch = originalFetch;
        globalThis.Option = originalOption;
    }
});

test('prevents native select activation on nativeSelect element and focuses trigger button cleanly', () => {
    const listeners = new Map();
    let triggerFocused = 0;
    const nativeSelect = {
        name: 'supplier_id',
        dataset: {},
        value: '',
        disabled: false,
        form: null,
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            listeners.get(type)?.delete(fn);
        },
        dispatchEvent(evt) {
            for (const fn of [...(listeners.get(evt.type) || [])]) {
                fn(evt);
            }
        },
    };

    const instance = searchableSelect({ selectedValue: '', options: [] });
    instance.$refs = {
        nativeSelect,
        triggerButton: { focus() { triggerFocused += 1; } },
        searchInput: { focus() {} },
        popover: { scrollIntoView() {} },
    };
    instance.$el = { closest: () => null };
    instance.$watch = () => {};
    instance.$nextTick = (fn) => fn();

    instance.init();

    const makeEvt = (type) => ({
        type,
        cancelable: true,
        defaultPrevented: false,
        preventDefault() {
            this.defaultPrevented = true;
        },
    });

    const md = makeEvt('mousedown');
    nativeSelect.dispatchEvent(md);
    assert.equal(md.defaultPrevented, true);

    const clk = makeEvt('click');
    nativeSelect.dispatchEvent(clk);
    assert.equal(clk.defaultPrevented, true);
    assert.equal(triggerFocused, 1);

    instance.destroy();
    const afterDestroy = makeEvt('click');
    nativeSelect.dispatchEvent(afterDestroy);
    assert.equal(afterDestroy.defaultPrevented, false);
});
