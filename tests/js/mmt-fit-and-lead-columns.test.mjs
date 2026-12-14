import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    bindMmtSplitter,
    computeMmtFitRatio,
    isMmtFitRatio,
    MMT_DEFAULT_SPLIT_RATIO,
    MMT_FIT_RATIO,
    mmtVerticalHeightDvh,
} from '../../resources/js/splitter.js';
import { DRILL_COL_ID, SELECTION_COL_ID, withLeadColumnsFirst } from '../../resources/js/grid/adasi-ag-drill.js';
import { captureGridViewState } from '../../resources/js/grid/adasi-ag-personalize-state.js';
import { resolveMmtViewRatio } from '../../resources/js/grid/adasi-ag-interactions.js';

const PO_COLUMNS = [
    { key: 'po_number', label: 'PO', default: true },
    { key: 'supplier_name', label: 'Supplier', default: true },
];

function el({ rect = { top: 0, bottom: 0, height: 0 }, offsetHeight = 0, children = {} } = {}) {
    const listeners = new Map();
    const attrs = new Map();
    const styles = new Map();
    return {
        dataset: {},
        offsetHeight,
        rect,
        style: {
            setProperty: (name, value) => styles.set(name, value),
            getPropertyValue: (name) => styles.get(name) ?? '',
        },
        classList: { add() {}, remove() {}, toggle() {} },
        setAttribute: (name, value) => attrs.set(name, String(value)),
        getAttribute: (name) => attrs.get(name) ?? null,
        getBoundingClientRect() { return this.rect; },
        querySelector: (selector) => children[selector] ?? null,
        addEventListener: (type, fn) => listeners.set(type, fn),
        removeEventListener: (type) => listeners.delete(type),
        dispatch: (type, event = {}) => listeners.get(type)?.({ preventDefault() {}, ...event }),
        setPointerCapture() {},
        hasPointerCapture: () => false,
        releasePointerCapture() {},
    };
}

/** Embed page 652px tall: grid viewport starts at 47px, a 38px status bar and a 12px splitter follow it. */
function mmtFixture({ innerHeight = 652 } = {}) {
    const viewport = el({ rect: { top: 47, bottom: 327, height: 280 } });
    const master = el({ rect: { top: 0, bottom: 365, height: 365 }, children: { '.ui-ag-grid__viewport': viewport } });
    const splitter = el({ offsetHeight: 12 });
    const scrollingElement = { scrollTop: 0, scrollHeight: innerHeight, clientHeight: innerHeight };
    const workspace = el({ children: { '[data-mmt-master-pane]': master } });
    workspace.parentElement = null;
    const windowRef = {
        innerWidth: 1280,
        innerHeight,
        document: { scrollingElement, body: {}, documentElement: {} },
        getComputedStyle: () => ({ overflowY: 'visible' }),
        requestAnimationFrame: (cb) => cb(),
        addEventListener() {},
        removeEventListener() {},
    };
    return { workspace, splitter, windowRef };
}

test('lead columns: checkbox and drill arrow stay in front of columns a saved view pins left', () => {
    const api = { getColumn: (id) => (id === SELECTION_COL_ID || id === DRILL_COL_ID ? {} : null) };
    const params = withLeadColumnsFirst({
        state: [{ colId: 'po_number', pinned: 'left' }, { colId: 'supplier_name', pinned: null }],
        applyOrder: true,
    }, api);
    assert.deepEqual(params.state.map((s) => `${s.colId}:${s.pinned}`), [
        `${SELECTION_COL_ID}:left`,
        `${DRILL_COL_ID}:left`,
        'po_number:left',
        'supplier_name:null',
    ]);

    // Only present lead columns are added; unordered applies pass through untouched.
    const noDrill = { getColumn: (id) => (id === SELECTION_COL_ID ? {} : null) };
    assert.deepEqual(withLeadColumnsFirst({ state: [{ colId: 'po_number' }], applyOrder: true }, noDrill).state.map((s) => s.colId), [SELECTION_COL_ID, 'po_number']);
    const unordered = { state: [{ colId: 'po_number', pinned: 'left' }] };
    assert.equal(withLeadColumnsFirst(unordered, api), unordered);
});

test('fit ratio sizes the master grid so the grid, its footer and the splitter end at the page bottom', () => {
    const { workspace, splitter, windowRef } = mmtFixture();
    const ratio = computeMmtFitRatio({ workspaceEl: workspace, splitterEl: splitter, windowRef });
    const gridPx = (mmtVerticalHeightDvh(ratio) / 100) * windowRef.innerHeight;
    const nextPx = (mmtVerticalHeightDvh(ratio + 1) / 100) * windowRef.innerHeight;
    const available = 652 - 47 - 38 - 12;
    assert.ok(gridPx <= available, `${gridPx} <= ${available}`);
    assert.ok(nextPx > available, 'the largest whole ratio that still fits');
    assert.equal(computeMmtFitRatio({ workspaceEl: el(), windowRef }), null, 'no grid yet => no fit');
});

test('bindMmtSplitter starts in fit mode, leaves it on a manual resize, and Enter returns to fit', () => {
    const { workspace, splitter, windowRef } = mmtFixture();
    const expected = computeMmtFitRatio({ workspaceEl: workspace, splitterEl: splitter, windowRef });
    const changes = [];
    const controller = bindMmtSplitter({
        workspaceEl: workspace,
        splitterEl: splitter,
        windowRef,
        initialRatio: MMT_FIT_RATIO,
        onChange: (next) => changes.push(next),
        resetAnnouncement: (ratio) => `reset ${ratio}`,
    });
    assert.equal(controller.getState().ratio, expected);
    assert.equal(controller.getState().fit, true);
    assert.equal(workspace.dataset.mmtFit, 'true');
    assert.equal(changes.length, 0, 'fitting is not a user change');

    splitter.dispatch('keydown', { key: 'ArrowUp' });
    assert.equal(controller.getState().fit, false);
    assert.equal(controller.getState().ratio, expected - 5);

    splitter.dispatch('keydown', { key: 'Enter' });
    assert.equal(controller.getState().fit, true);
    assert.equal(controller.getState().ratio, expected);

    controller.setState({ ratio: 40 });
    assert.equal(controller.getState().fit, false);
    controller.setState({ ratio: MMT_FIT_RATIO });
    assert.equal(controller.getState().ratio, expected);
    controller.destroy();
});

test('saved and cached ratios: absent or the old fixed default means fit; a chosen ratio is kept', () => {
    assert.equal(isMmtFitRatio(undefined), true);
    assert.equal(isMmtFitRatio('fit'), true);
    assert.equal(isMmtFitRatio(40), false);
    assert.equal(resolveMmtViewRatio(undefined), MMT_FIT_RATIO);
    assert.equal(resolveMmtViewRatio('fit'), MMT_FIT_RATIO);
    assert.equal(resolveMmtViewRatio(MMT_DEFAULT_SPLIT_RATIO), MMT_FIT_RATIO);
    assert.equal(resolveMmtViewRatio(70), 70);

    const fitted = captureGridViewState({ columns: PO_COLUMNS, mmtState: { ratio: 79, orientation: 'vertical', fit: true } });
    assert.equal('mmt_split_ratio' in fitted, false);
    assert.equal(fitted.mmt_orientation, 'vertical');
    const chosen = captureGridViewState({ columns: PO_COLUMNS, mmtState: { ratio: 70, orientation: 'vertical', fit: false } });
    assert.equal(chosen.mmt_split_ratio, 70);
});

test('CSS: MMT grip is a visible horizontal pill that the generic splitter rules cannot override; records rail is 25% narrower', () => {
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    const grip = css.match(/\.ui-mmt-splitter\.ui-splitter \.ui-splitter__grip \{([^}]*)\}/)?.[1] || '';
    assert.match(grip, /position:\s*static/);
    assert.match(grip, /transform:\s*none/);
    assert.match(grip, /opacity:\s*1/);
    assert.match(grip, /width:\s*2rem/);
    assert.match(grip, /height:\s*0\.25rem/);
    const line = css.match(/\.ui-mmt-splitter\.ui-splitter \.ui-splitter__line \{([^}]*)\}/)?.[1] || '';
    assert.match(line, /opacity:\s*1/);
    assert.doesNotMatch(css, /--ui-ag-records-gutter:\s*1\.5rem/);
    assert.match(css, /\.ui-ag-grid__viewport--records \{\s*--ui-ag-records-gutter:\s*1\.125rem;/);
});
