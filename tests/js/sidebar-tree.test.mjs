import test from 'node:test';
import assert from 'node:assert/strict';
import {
    computeFlyoutPanelPosition,
    createSidebarTreeState,
    isPointInAimTriangle,
    parsePersistedState,
    splitHighlightSegments,
} from '../../resources/js/sidebar-tree-core.js';

const SAMPLE_GROUPS = [
    { id: 'quick-access', level: 1, parentId: null },
    { id: 'purchasing-overview', level: 1, parentId: null },
    { id: 'purchasing-procurement', level: 1, parentId: null },
    { id: 'purchasing-sourcing', level: 2, parentId: 'purchasing-procurement' },
    { id: 'purchasing-logistics', level: 2, parentId: 'purchasing-procurement' },
    { id: 'purchasing-local', level: 1, parentId: null },
    { id: 'purchasing-drp', level: 2, parentId: 'purchasing-local' },
    { id: 'purchasing-master', level: 1, parentId: null },
];

test('expanding a group never collapses another open group at any level', () => {
    const state = createSidebarTreeState({
        groups: SAMPLE_GROUPS,
        initialExpandedIds: ['quick-access', 'purchasing-procurement', 'purchasing-sourcing'],
    });

    assert.equal(state.isExpanded('quick-access'), true);
    assert.equal(state.isExpanded('purchasing-procurement'), true);
    assert.equal(state.isExpanded('purchasing-sourcing'), true);

    // Sibling L2 sub-folders stay open together.
    state.toggleGroup('purchasing-logistics');
    assert.equal(state.isExpanded('purchasing-sourcing'), true);
    assert.equal(state.isExpanded('purchasing-logistics'), true);

    // Opening another L1 module keeps every module that was already open.
    state.toggleGroup('purchasing-local');
    state.toggleGroup('purchasing-master');
    for (const id of ['quick-access', 'purchasing-procurement', 'purchasing-sourcing', 'purchasing-logistics', 'purchasing-local', 'purchasing-master']) {
        assert.equal(state.isExpanded(id), true, `${id} should stay expanded`);
    }

    // Only the toggled group closes; its open children are remembered for the next expand.
    state.toggleGroup('purchasing-procurement');
    assert.equal(state.isExpanded('purchasing-procurement'), false);
    assert.equal(state.isExpanded('purchasing-local'), true);
    state.toggleGroup('purchasing-procurement');
    assert.equal(state.isExpanded('purchasing-sourcing'), true);
    assert.equal(state.isExpanded('purchasing-logistics'), true);
});

test('hydration keeps every persisted and active group open instead of reducing L1 modules to one', () => {
    const state = createSidebarTreeState({
        groups: SAMPLE_GROUPS,
        initialExpandedIds: ['purchasing-local'],
        persistedState: { v: 1, expanded: ['purchasing-overview', 'purchasing-master'] },
    });

    assert.equal(state.isExpanded('purchasing-overview'), true);
    assert.equal(state.isExpanded('purchasing-master'), true);
    assert.equal(state.isExpanded('purchasing-local'), true);
});

test('revealGroupChain expands the full ancestor chain without collapsing other modules', () => {
    const state = createSidebarTreeState({
        groups: SAMPLE_GROUPS,
        initialExpandedIds: ['purchasing-overview'],
    });

    state.revealGroupChain(['purchasing-local', 'purchasing-drp']);
    assert.equal(state.isExpanded('purchasing-overview'), true);
    assert.equal(state.isExpanded('purchasing-local'), true);
    assert.equal(state.isExpanded('purchasing-drp'), true);
});

test('search snapshots pre-search expanded state, opens all matching branches, and restores exact state on clear', () => {
    const state = createSidebarTreeState({
        groups: SAMPLE_GROUPS,
        initialExpandedIds: ['quick-access', 'purchasing-overview'],
    });

    // Begin search matching branches across multiple L1 groups simultaneously
    state.beginSearch('po', ['purchasing-procurement', 'purchasing-logistics', 'purchasing-local', 'purchasing-drp']);
    assert.equal(state.isSearching(), true);
    assert.equal(state.isExpanded('purchasing-procurement'), true);
    assert.equal(state.isExpanded('purchasing-logistics'), true);
    assert.equal(state.isExpanded('purchasing-local'), true);
    assert.equal(state.isExpanded('purchasing-drp'), true);
    assert.equal(state.isExpanded('purchasing-overview'), false);

    // Refining query does NOT overwrite original pre-search snapshot
    state.beginSearch('drp', ['purchasing-local', 'purchasing-drp']);
    assert.equal(state.isExpanded('purchasing-procurement'), false);
    assert.equal(state.isExpanded('purchasing-local'), true);

    // Clearing restores exact pre-search snapshot
    state.clearSearch();
    assert.equal(state.isSearching(), false);
    assert.equal(state.isExpanded('quick-access'), true);
    assert.equal(state.isExpanded('purchasing-overview'), true);
    assert.equal(state.isExpanded('purchasing-procurement'), false);
    assert.equal(state.isExpanded('purchasing-local'), false);
});

test('parsePersistedState sanitizes corrupt JSON, wrong version, and stale IDs across role/scope changes', () => {
    const validIds = new Set(SAMPLE_GROUPS.map((g) => g.id));
    assert.equal(parsePersistedState('not-json', validIds), null);
    assert.equal(parsePersistedState(JSON.stringify({ v: 99, expanded: ['purchasing-local'] }), validIds), null);

    const parsed = parsePersistedState(
        JSON.stringify({ v: 1, expanded: ['purchasing-local', 'finance-ap', 'purchasing-drp'] }),
        validIds,
    );
    assert.deepEqual(parsed, { v: 1, expanded: ['purchasing-local', 'purchasing-drp'] });
});

test('isPointInAimTriangle protects diagonal cursor motion toward an open cascading child panel', () => {
    const childRectRight = { left: 288, right: 528, top: 120, bottom: 360 };
    const origin = { x: 180, y: 150 };

    // Moving diagonally down-right toward the child panel stays inside the aim corridor.
    assert.equal(isPointInAimTriangle({ x: 240, y: 210 }, origin, childRectRight, 'right'), true);
    // Moving straight down or left leaves it.
    assert.equal(isPointInAimTriangle({ x: 175, y: 280 }, origin, childRectRight, 'right'), false);
    assert.equal(isPointInAimTriangle({ x: 120, y: 150 }, origin, childRectRight, 'right'), false);

    // A panel flipped to the left mirrors the corridor.
    const childRectLeft = { left: 100, right: 340, top: 120, bottom: 360 };
    const originLeft = { x: 450, y: 150 };
    assert.equal(isPointInAimTriangle({ x: 390, y: 210 }, originLeft, childRectLeft, 'left'), true);
    assert.equal(isPointInAimTriangle({ x: 460, y: 260 }, originLeft, childRectLeft, 'left'), false);
});

test('splitHighlightSegments performs XSS-safe case-insensitive substring splitting', () => {
    assert.deepEqual(splitHighlightSegments('Purchase Order', 'ord'), [
        { text: 'Purchase ', match: false },
        { text: 'Ord', match: true },
        { text: 'er', match: false },
    ]);
    assert.deepEqual(splitHighlightSegments('PO & GR (Local)', 'po'), [
        { text: 'PO', match: true },
        { text: ' & GR (Local)', match: false },
    ]);
    assert.deepEqual(splitHighlightSegments('Exchange Rates', ''), [
        { text: 'Exchange Rates', match: false },
    ]);
    assert.deepEqual(splitHighlightSegments('Exchange Rates', 'xyz'), [
        { text: 'Exchange Rates', match: false },
    ]);
});

test('computeFlyoutPanelPosition aligns flush edge-to-edge, clamps vertically, and auto-flips left at viewport edge', () => {
    // Depth 1 next to 64px rail with ample room
    const d1 = computeFlyoutPanelPosition({
        anchorRect: { left: 0, right: 64, top: 200, bottom: 238 },
        panelWidth: 240,
        panelHeight: 280,
        viewportWidth: 1440,
        viewportHeight: 900,
        depth: 1,
        preferredDirection: 'right',
    });
    assert.equal(d1.left, 64);
    assert.equal(d1.top, 200);
    assert.equal(d1.direction, 'right');

    // Depth 2 near bottom of viewport clamps top upward to keep 8px padding
    const d2Bottom = computeFlyoutPanelPosition({
        anchorRect: { left: 64, right: 304, top: 760, bottom: 794 },
        panelWidth: 240,
        panelHeight: 260,
        viewportWidth: 1440,
        viewportHeight: 900,
        depth: 2,
        preferredDirection: 'right',
    });
    assert.equal(d2Bottom.left, 303); // -1px overlap for seamless single border
    assert.equal(d2Bottom.top, 632); // 900 - 260 - 8
    assert.equal(d2Bottom.direction, 'right');

    // Depth 3 overflowing right viewport auto-flips left
    const d3Flip = computeFlyoutPanelPosition({
        anchorRect: { left: 820, right: 1060, top: 200, bottom: 234 },
        panelWidth: 240,
        panelHeight: 180,
        viewportWidth: 1200,
        viewportHeight: 900,
        depth: 3,
        preferredDirection: 'right',
    });
    assert.equal(d3Flip.direction, 'left');
    assert.equal(d3Flip.left, 581); // 820 - 240 + 1
});


test('L1 trigger aria-haspopup follows rail mode only (expanded tree is plain disclosure)', async () => {
    const { readFile } = await import('node:fs/promises');
    const treeSource = await readFile(new URL('../../resources/js/sidebar-tree.js', import.meta.url), 'utf8');
    const groupSource = await readFile(new URL('../../resources/views/components/ui/sidebar-group.blade.php', import.meta.url), 'utf8');

    // The Blade trigger must not ship a static menu popup role; JS owns it.
    assert.doesNotMatch(groupSource, /^\s*aria-haspopup="menu"\s*$/m);
    assert.match(treeSource, /const isL1RailTrigger = isRailActive\(\) && groupEl\.getAttribute\('data-sidebar-level'\) === '1';/);
    assert.match(
        treeSource,
        /if \(isL1RailTrigger\) \{\s*triggerEl\.setAttribute\('aria-haspopup', 'menu'\);\s*\} else \{\s*triggerEl\.removeAttribute\('aria-haspopup'\);\s*\}/,
    );
});

test('collapsing the rail folds open branches with the width and unfolds them after it grows', async () => {
    const { readFile } = await import('node:fs/promises');
    const css = await readFile(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    const treeSource = await readFile(new URL('../../resources/js/sidebar-tree.js', import.meta.url), 'utf8');

    const ruleBody = (selector) => {
        const start = css.indexOf(`${selector} {`);
        assert.notEqual(start, -1, `missing rule ${selector}`);
        return css.slice(start, css.indexOf('}', start));
    };

    // Open branches must not snap away with display:none; they fold, fade, then leave the a11y tree.
    assert.doesNotMatch(css, /html\[data-sidebar-collapsed="true"\] \.sidebar \.sidebar-tree__panel,/);
    const railPanel = ruleBody('html[data-sidebar-collapsed="true"] .sidebar .sidebar-tree__panel');
    assert.match(railPanel, /grid-template-rows: 0fr;/);
    assert.match(railPanel, /opacity: 0;/);
    assert.match(railPanel, /visibility: hidden;/);
    assert.doesNotMatch(railPanel, /display:/);
    assert.match(railPanel, /grid-template-rows var\(--ui-sidebar-motion-duration\)/);
    assert.match(railPanel, /visibility 0s linear var\(--ui-sidebar-motion-duration\)/);

    // Leaving the rail: the unfold waits for the width, keyed by a marker owned by sidebar-tree.js.
    const unfold = ruleBody('.sidebar-menu[data-sidebar-rail-transition="expanding"] .sidebar-tree__panel');
    assert.match(unfold, /grid-template-rows var\(--ui-sidebar-motion-unfold-duration\) var\(--ui-easing-standard\) var\(--ui-sidebar-motion-unfold-delay\)/);
    assert.match(unfold, /visibility 0s linear var\(--ui-sidebar-motion-unfold-delay\)/);
    assert.match(css, /html\[data-sidebar-motion-ready="true"\] \{[^}]*--ui-sidebar-motion-unfold-delay: 140ms;/);
    assert.match(css, /prefers-reduced-motion: reduce\) \{\s*:root,\s*html\[data-sidebar-motion-ready="true"\] \{[^}]*--ui-sidebar-motion-unfold-duration: \.01ms;/);
    assert.match(css, /prefers-reduced-motion: reduce\) \{\s*\.sidebar-tree__panel,/);

    assert.match(treeSource, /navEl\.dataset\.sidebarRailTransition = 'expanding';/);
    assert.match(treeSource, /const syncRailPresentation = \(\) => \{\s*markRailTransition\(\);/);
    assert.match(treeSource, /if \(railActive \|\| prefersReducedMotion\(\) \|\| !navEl\.dataset\) \{/);
});
