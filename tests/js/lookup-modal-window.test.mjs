import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import {
    buildLookupQbeCell,
    buildLookupQueryUrl,
    buildLookupSearchFields,
    renderLookupSearchChip,
} from '../../resources/js/lookup-modal-helpers.js';
import {
    clampLookupOffset,
    computeLookupWindowSize,
    createLookupRecordWindow,
    lookupOpensWorkspaceTab,
    lookupWheelTicks,
    openLookupUrl,
} from '../../resources/js/lookup-modal-window.js';

const fakeWin = ({ shell = null, crossOrigin = false } = {}) => {
    const assigned = [];
    const opened = [];
    const win = {
        location: { origin: 'https://portal.test', assign: (url) => assigned.push(url) },
        open: (...args) => opened.push(args),
    };
    win.parent = shell
        ? { get location() { if (crossOrigin) throw new Error('blocked'); return { origin: 'https://portal.test' }; }, AdasiWorkspaceShell: shell }
        : win;
    return { win, assigned, opened };
};

test('New/Open inside the workspace shell open a workspace tab, never a browser tab', () => {
    const calls = [];
    const shell = { openUrl: (url, options) => calls.push([url, options]) };
    const { win, assigned, opened } = fakeWin({ shell });
    assert.equal(openLookupUrl('/v2/ADASI_PRD/purchasing/import-suppliers/create', { label: 'New', win }), true);
    assert.deepEqual(calls, [['https://portal.test/v2/ADASI_PRD/purchasing/import-suppliers/create', { label: 'New' }]]);
    assert.equal(assigned.length, 0);
    assert.equal(opened.length, 0);
});

test('without the shell the same window navigates (unsaved-changes guard applies)', () => {
    const { win, assigned, opened } = fakeWin();
    assert.equal(openLookupUrl('/purchasing/import-suppliers', { win }), true);
    assert.deepEqual(assigned, ['https://portal.test/purchasing/import-suppliers']);
    assert.equal(opened.length, 0);
});

test('cross-origin parent is not trusted as a shell', () => {
    const shell = { openUrl: () => assert.fail('must not call a cross-origin shell') };
    const { win, assigned } = fakeWin({ shell, crossOrigin: true });
    openLookupUrl('/purchasing/periods', { win });
    assert.deepEqual(assigned, ['https://portal.test/purchasing/periods']);
});

test('unsafe or foreign URLs are refused', () => {
    const { win, assigned } = fakeWin();
    for (const bad of [
        'javascript:alert(1)',
        '//evil.test/x',
        '/\\evil.test/x',
        '/ui/lookups/suppliers\nX-Inject: 1',
        'https://evil.test/x',
        'https://user:pass@portal.test/x',
        'http://localhost/evil',
        '',
        null,
    ]) {
        assert.equal(openLookupUrl(bad, { win }), false, `must refuse ${String(bad)}`);
    }
    assert.equal(assigned.length, 0);

    // Same-origin absolute URL matching explicit win.location.origin is allowed
    assert.equal(openLookupUrl('https://portal.test/purchasing/periods', { win }), true);
    assert.deepEqual(assigned, ['https://portal.test/purchasing/periods']);
});

test('window size counts whole rows only, bounded 3..50', () => {
    assert.equal(computeLookupWindowSize(410, 41), 10);
    assert.equal(computeLookupWindowSize(409, 41), 9);
    assert.equal(computeLookupWindowSize(50, 41), 3);
    assert.equal(computeLookupWindowSize(10000, 20), 50);
    assert.equal(computeLookupWindowSize(0, 41), 0);
    assert.equal(clampLookupOffset(99, 45, 10), 35);
    assert.equal(clampLookupOffset(-4, 45, 10), 0);
});

test('record window composes offset windows from cached page blocks', async () => {
    const all = Array.from({ length: 45 }, (_, i) => ({ value: `r${i}` }));
    const fetched = [];
    const win = createLookupRecordWindow({
        blockSize: 20,
        fetchBlock: async (page) => {
            fetched.push(page);
            return { rows: all.slice((page - 1) * 20, page * 20), total: all.length, payload: { page } };
        },
    });

    const first = await win.load(0, 10);
    assert.deepEqual(first.rows.map((r) => r.value), all.slice(0, 10).map((r) => r.value));
    const spanning = await win.load(15, 10);
    assert.deepEqual(spanning.rows.map((r) => r.value), all.slice(15, 25).map((r) => r.value));
    const last = await win.load(999, 10);
    assert.equal(last.offset, 35);
    assert.deepEqual(last.rows.map((r) => r.value), all.slice(35, 45).map((r) => r.value));
    assert.deepEqual(fetched, [1, 2, 3], 'each block is fetched once');

    win.reset();
    await win.load(0, 10);
    assert.deepEqual(fetched, [1, 2, 3, 1], 'reset drops the cache for a new query');
});

test('a reset while loading discards the stale result', async () => {
    let release;
    const win = createLookupRecordWindow({
        blockSize: 20,
        fetchBlock: () => new Promise((resolve) => { release = () => resolve({ rows: [{ value: 'old' }], total: 1 }); }),
    });
    const pending = win.load(0, 10);
    win.reset();
    release();
    assert.equal(await pending, null);
});

test('wheel converts to whole ticks with trackpad carry', () => {
    assert.deepEqual(lookupWheelTicks({ deltaY: 100 }), { ticks: 1, carry: 0 });
    assert.deepEqual(lookupWheelTicks({ deltaY: 53 }), { ticks: 1, carry: 0 });
    assert.deepEqual(lookupWheelTicks({ deltaY: 30 }), { ticks: 0, carry: 30 });
    assert.deepEqual(lookupWheelTicks({ deltaY: 3, deltaMode: 1 }), { ticks: 1, carry: 20 });
});

test('lookup modal headers link to the source page and never sort; no new-tab toolbar', () => {
    const js = readFileSync(new URL('../../resources/js/lookup-modal.js', import.meta.url), 'utf8');
    assert.match(js, /col\.source_url/);
    assert.doesNotMatch(js, /[▲▼]/, 'no sort triangle on headers');
    assert.doesNotMatch(js, /aria-sort/, 'headers no longer sort');
    assert.doesNotMatch(js, /openSafeTab|window\.open\(/, 'Open/New/Duplicate must not open browser tabs');
    assert.match(js, /bindLookupRecordInput/);
});

test('header source links skip the leave-page prompt only when they open a workspace tab', () => {
    assert.equal(lookupOpensWorkspaceTab(fakeWin({ shell: { openUrl() {} } }).win), true);
    assert.equal(lookupOpensWorkspaceTab(fakeWin().win), false, 'leaving the page keeps the unsaved guard');
    assert.equal(lookupOpensWorkspaceTab(fakeWin({ shell: { openUrl() {} }, crossOrigin: true }).win), false);
    const js = readFileSync(new URL('../../resources/js/lookup-modal.js', import.meta.url), 'utf8');
    assert.match(js, /if \(lookupOpensWorkspaceTab\(\)\) link\.dataset\.allowDirty = 'true'/);
    const guard = readFileSync(new URL('../../resources/js/unsaved-changes.js', import.meta.url), 'utf8');
    assert.match(guard, /\[data-allow-dirty="true"\]/, 'the guard honours data-allow-dirty');
});

test('buildLookupQueryUrl forwards non-empty exclude hashes and omits empty exclude', () => {
    const withExclude = new URL(buildLookupQueryUrl('/ui/lookups/departments', { exclude: 'AbC123' }));
    assert.equal(withExclude.searchParams.get('exclude'), 'AbC123');
    const withoutExclude = new URL(buildLookupQueryUrl('/ui/lookups/departments', { exclude: '' }));
    assert.equal(withoutExclude.searchParams.has('exclude'), false);
});


test('parseLookupColPx parses px, rem, and numeric widths safely', async () => {
    const { parseLookupColPx } = await import('../../resources/js/lookup-modal-helpers.js');
    assert.equal(parseLookupColPx('120px'), 120);
    assert.equal(parseLookupColPx('7.5rem'), 120);
    assert.equal(parseLookupColPx(145), 145);
    assert.equal(parseLookupColPx('', 160), 160);
    assert.equal(parseLookupColPx('auto', 160), 160);
    assert.equal(parseLookupColPx('0px', 30), 30);
});

test('computeLookupColumnLayout preserves fixed widths on overflow and grows only designated text columns', async () => {
    const { computeLookupColumnLayout } = await import('../../resources/js/lookup-modal-helpers.js');

    const overflowLayout = computeLookupColumnLayout(
        [{ width: '108px' }, { width: '180px', grow: true }, { width: '140px' }],
        360,
    );
    assert.deepEqual(overflowLayout.colWidths, [108, 180, 140]);
    assert.equal(overflowLayout.totalWidth, 494);
    assert.equal(overflowLayout.overflows, true);

    const wideLayout = computeLookupColumnLayout(
        [{ width: '108px' }, { width: '240px', grow: true }],
        760,
    );
    assert.deepEqual(wideLayout.colWidths, [108, 586]);
    assert.equal(wideLayout.totalWidth, 760);
    assert.equal(wideLayout.overflows, false);

    const noGrowLayout = computeLookupColumnLayout(
        [{ width: '108px' }, { width: '140px' }],
        760,
    );
    assert.deepEqual(noGrowLayout.colWidths, [108, 140]);
    assert.equal(noGrowLayout.totalWidth, 314);
    assert.equal(noGrowLayout.overflows, false);
});

test('syncLookupColumnGroup populates <colgroup> and syncLookupCellTitles toggles truncation tooltips', async () => {
    const { syncLookupCellTitles, syncLookupColumnGroup } = await import('../../resources/js/lookup-modal-helpers.js');
    const makeEl = (tag) => ({
        tagName: tag.toUpperCase(),
        className: '',
        style: {},
        dataset: {},
        children: [],
        attributes: {},
        classList: { contains: (c) => false },
        setAttribute(k, v) { this.attributes[k] = v; },
        removeAttribute(k) { delete this.attributes[k]; delete this[k]; },
        replaceChildren(...nodes) { this.children = nodes; },
    });
    const fakeDoc = { createElement: makeEl, defaultView: null };
    const colgroupEl = { ...makeEl('colgroup'), ownerDocument: fakeDoc };
    const tableEl = makeEl('table');

    let replaceCalls = 0;
    const origReplace = colgroupEl.replaceChildren.bind(colgroupEl);
    colgroupEl.replaceChildren = (...nodes) => {
        replaceCalls += 1;
        origReplace(...nodes);
    };

    const cols = [{ key: 'code', width: '108px' }, { key: 'name', width: '240px', grow: true }];
    syncLookupColumnGroup({ tableEl, colgroupEl, columns: cols, tableScroll: { clientWidth: 760 } });
    assert.equal(replaceCalls, 1);
    assert.equal(colgroupEl.children.length, 4);
    assert.deepEqual(colgroupEl.children.map((c) => c.style.width), ['30px', '36px', '108px', '586px']);
    assert.equal(tableEl.style.width, '760px');

    // Calling again with identical width & columns is a no-op
    syncLookupColumnGroup({ tableEl, colgroupEl, columns: cols, tableScroll: { clientWidth: 760 } });
    assert.equal(replaceCalls, 1);

    const longTd = {
        ...makeEl('td'),
        textContent: 'PT Nippon Steel Trading Indonesia Very Long Name',
        clientWidth: 140,
        scrollWidth: 280,
        classList: { contains: () => false },
    };
    const fitTd = {
        ...makeEl('td'),
        textContent: 'IDR',
        clientWidth: 108,
        scrollWidth: 42,
        title: 'stale',
        classList: { contains: () => false },
    };
    const checkTd = {
        ...makeEl('td'),
        textContent: '',
        clientWidth: 36,
        scrollWidth: 36,
        classList: { contains: (c) => c === 'ui-lookup-modal__col-check' },
    };
    syncLookupCellTitles({ querySelectorAll: () => [longTd, fitTd, checkTd] });
    assert.equal(longTd.title, 'PT Nippon Steel Trading Indonesia Very Long Name');
    assert.equal('title' in fitTd, false);
    assert.equal('title' in checkTd, false);
});

test('lookup modal CSS, Blade, and JS wire fixed table layout without overflowing 800 lines', () => {
    const blade = readFileSync(new URL('../../resources/views/components/ui/lookup-modal.blade.php', import.meta.url), 'utf8');
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    const js = readFileSync(new URL('../../resources/js/lookup-modal.js', import.meta.url), 'utf8');

    assert.match(blade, /<colgroup data-lookup-colgroup><\/colgroup>\s*<thead data-lookup-thead>/);
    assert.match(css, /\.ui-lookup-modal__table\s*\{[^}]*table-layout:\s*fixed;/);
    assert.match(css, /\.ui-lookup-modal__qbe-input\s*\{[^}]*flex:\s*1 1 0;[^}]*min-width:\s*0;/);
    assert.match(css, /\.ui-lookup-modal__row td:not\(\.ui-lookup-modal__col-pick\):not\(\.ui-lookup-modal__col-check\)\s*\{[^}]*overflow:\s*hidden;[^}]*text-overflow:\s*ellipsis;/);
    assert.match(js, /syncLookupColumnGroup/);
    assert.match(js, /syncLookupCellTitles/);
    assert.equal(js.split('\n').length < 800, true, 'lookup-modal.js must stay under 800 lines');
});

test('buildLookupQueryUrl forwards exact_cols[] and helpers extract Search fields, QBE "=" cue, and keyword chips', () => {
    const withExact = new URL(buildLookupQueryUrl('/ui/lookups/materials', {
        filters: { code: 'NAK80', grade: 'Alloy' },
        exactCols: new Set(['code', 'grade', 'unused']),
    }), 'https://portal.test');
    assert.deepEqual(withExact.searchParams.getAll('exact_cols[]'), ['code', 'grade']);

    const searchFields = buildLookupSearchFields([
        { key: 'code', label: 'Code', filterable: true, filter_type: 'text' },
        { key: 'status', label: 'Status', filterable: true, filter_type: 'select', filter_options: [{ value: 'active', label: 'Active' }] },
        { key: 'readonly_col', label: 'RO', filterable: false },
    ]);
    assert.deepEqual(searchFields.map((f) => [f.key, f.type]), [
        ['code', 'text'],
        ['status', 'select'],
    ]);

    const prevDoc = globalThis.document;
    const makeEl = (tag) => ({
        tagName: tag.toUpperCase(),
        className: '',
        textContent: '',
        type: '',
        value: '',
        title: '',
        placeholder: '',
        dataset: {},
        attrs: new Map(),
        children: [],
        listeners: new Map(),
        setAttribute(k, v) { this.attrs.set(k, String(v)); },
        append(...nodes) { this.children.push(...nodes); },
        appendChild(node) { this.children.push(node); return node; },
        addEventListener(type, fn) { this.listeners.set(type, fn); },
        replaceChildren(...nodes) { this.children = nodes; },
    });
    try {
        globalThis.document = { createElement: makeEl };
        const qbeExact = buildLookupQbeCell({ key: 'code', label: 'Code', exact: true }, 'NAK80', {}, {});
        assert.equal(qbeExact.children[0].textContent, '=');
        const qbePartial = buildLookupQbeCell({ key: 'code', label: 'Code', exact: false }, 'NAK80', {}, {});
        assert.equal(qbePartial.children[0].textContent, '[A]');

        let cleared = false;
        const host = { hidden: true, children: [], replaceChildren(...n) { this.children = n; }, ownerDocument: globalThis.document };
        renderLookupSearchChip(host, 'Alloy', { search_chip_key: 'Search', clear_active_search: 'Clear active search: :value' }, () => { cleared = true; });
        assert.equal(host.hidden, false);
        assert.equal(host.children[0].children[0].textContent, 'Search:');
        assert.equal(host.children[0].children[1].textContent, 'Alloy');
        host.children[0].children[2].listeners.get('click')();
        assert.equal(cleared, true);
    } finally {
        globalThis.document = prevDoc;
    }
});
