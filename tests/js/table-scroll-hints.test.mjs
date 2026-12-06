import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    syncStickyColumnOffsets,
    syncStickyScrollPadding,
    syncTableScrollElement,
    syncTableScrollState,
} from '../../resources/js/table-scroll-hints.js';

const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');

function makeNode(tag, { classes = [], attrs = {}, width = 0, height = 0, colSpan = 1, children = [], parent = null } = {}) {
    const classSet = new Set(classes);
    const attrMap = new Map(Object.entries(attrs));
    const styles = new Map();
    const node = {
        tagName: tag.toUpperCase(),
        parentElement: parent,
        dataset: {},
        colSpan,
        children,
        offsetWidth: width,
        offsetHeight: height,
        scrollWidth: width,
        clientWidth: width,
        scrollLeft: 0,
        classList: {
            add: (...names) => names.forEach((n) => classSet.add(n)),
            remove: (...names) => names.forEach((n) => classSet.delete(n)),
            contains: (name) => classSet.has(name),
        },
        getAttribute: (name) => (attrMap.has(name) ? attrMap.get(name) : null),
        setAttribute: (name, value) => attrMap.set(name, String(value)),
        removeAttribute: (name) => attrMap.delete(name),
        style: {
            getPropertyValue: (prop) => styles.get(prop) || '',
            setProperty: (prop, val) => styles.set(prop, String(val)),
            removeProperty: (prop) => styles.delete(prop),
            _map: styles,
        },
        getBoundingClientRect: () => ({ width, height }),
        querySelector: () => null,
        querySelectorAll: () => [],
    };
    children.forEach((child) => {
        child.parentElement = node;
    });
    return node;
}

test('syncTableScrollState toggles data-scroll-left and data-scroll-right on scrollport and frame across scroll positions', () => {
    const frame = makeNode('div', { classes: ['ui-data-table__scroll-frame'] });
    const scrollEl = makeNode('div', { classes: ['ui-data-table__scroll'], parent: frame });
    scrollEl.clientWidth = 600;
    scrollEl.scrollWidth = 600;
    scrollEl.scrollLeft = 0;

    // Non-overflowing table shows neither shadow.
    assert.deepEqual(syncTableScrollState(scrollEl), { canScrollLeft: false, canScrollRight: false });
    assert.equal(scrollEl.getAttribute('data-scroll-left'), null);
    assert.equal(scrollEl.getAttribute('data-scroll-right'), null);
    assert.equal(frame.getAttribute('data-scroll-right'), null);

    // Overflowing table at start shows right shadow only.
    scrollEl.scrollWidth = 1000;
    assert.deepEqual(syncTableScrollState(scrollEl), { canScrollLeft: false, canScrollRight: true });
    assert.equal(scrollEl.getAttribute('data-scroll-left'), null);
    assert.equal(scrollEl.getAttribute('data-scroll-right'), 'true');
    assert.equal(frame.getAttribute('data-scroll-right'), 'true');

    // Middle scroll position shows both shadows.
    scrollEl.scrollLeft = 180;
    assert.deepEqual(syncTableScrollState(scrollEl), { canScrollLeft: true, canScrollRight: true });
    assert.equal(scrollEl.getAttribute('data-scroll-left'), 'true');
    assert.equal(scrollEl.getAttribute('data-scroll-right'), 'true');
    assert.equal(frame.getAttribute('data-scroll-left'), 'true');
    assert.equal(frame.getAttribute('data-scroll-right'), 'true');

    // Right end shows left shadow only.
    scrollEl.scrollLeft = 400;
    assert.deepEqual(syncTableScrollState(scrollEl), { canScrollLeft: true, canScrollRight: false });
    assert.equal(scrollEl.getAttribute('data-scroll-left'), 'true');
    assert.equal(scrollEl.getAttribute('data-scroll-right'), null);
    assert.equal(frame.getAttribute('data-scroll-left'), 'true');
    assert.equal(frame.getAttribute('data-scroll-right'), null);
});

test('syncTableScrollElement ignores outer DataTables scroll hosts', () => {
    const outer = makeNode('div', { classes: ['ui-data-table__scroll'] });
    outer.dataset.dtScrollHost = 'true';
    outer.clientWidth = 500;
    outer.scrollWidth = 1200;

    assert.equal(syncTableScrollElement(outer), null);
    assert.equal(outer.getAttribute('data-scroll-right'), null);
});

test('syncStickyColumnOffsets and syncStickyScrollPadding compute exact offsets and WCAG 2.4.11 scroll-padding', () => {
    const thNo = makeNode('th', { classes: ['ui-sticky-col'], width: 44 });
    const thMaterial = makeNode('th', { classes: ['ui-sticky-col'], width: 196 });
    const thHs = makeNode('th', { width: 120 });
    const thAction = makeNode('th', { classes: ['ui-sticky-col-right'], width: 140 });
    const headRow = makeNode('tr', { children: [thNo, thMaterial, thHs, thAction] });
    const thead = makeNode('thead', { height: 38, children: [headRow] });

    const tdNo = makeNode('td', { classes: ['ui-sticky-col'], width: 44 });
    const tdMaterial = makeNode('td', { classes: ['ui-sticky-col'], width: 196 });
    const tdHs = makeNode('td', { width: 120 });
    const tdAction = makeNode('td', { classes: ['ui-sticky-col-right'], width: 140 });
    const bodyRow = makeNode('tr', { children: [tdNo, tdMaterial, tdHs, tdAction] });
    const tbody = makeNode('tbody', { children: [bodyRow] });

    const tfSummary = makeNode('th', { classes: ['ui-sticky-col'], colSpan: 2, width: 240 });
    const tfTotal = makeNode('td', { width: 120 });
    const footRow = makeNode('tr', { children: [tfSummary, tfTotal] });
    const tfoot = makeNode('tfoot', { height: 34, children: [footRow] });

    const table = makeNode('table', { children: [thead, tbody, tfoot] });
    table.querySelector = (sel) => {
        if (sel === 'thead tr') return headRow;
        if (sel === 'thead') return thead;
        if (sel === 'tfoot') return tfoot;
        return null;
    };
    table.querySelectorAll = (sel) => (sel === 'thead tr, tbody tr, tfoot tr' ? [headRow, bodyRow, footRow] : []);

    const scrollEl = makeNode('div', { classes: ['ui-data-table__scroll', 'ui-table-sticky'], children: [table] });

    const geometry = syncStickyColumnOffsets(scrollEl);
    assert.deepEqual(geometry.offsets, [0, 44]);
    assert.equal(geometry.leftWidth, 240);
    assert.equal(geometry.rightWidth, 140);

    // Header and body cells get exact measured offsets; only last sticky-left cell carries data-sticky-edge="left".
    assert.equal(thNo.style.getPropertyValue('--ui-sticky-col-left'), '0px');
    assert.equal(thMaterial.style.getPropertyValue('--ui-sticky-col-left'), '44px');
    assert.equal(thNo.getAttribute('data-sticky-edge'), null);
    assert.equal(thMaterial.getAttribute('data-sticky-edge'), 'left');

    assert.equal(tdNo.style.getPropertyValue('--ui-sticky-col-left'), '0px');
    assert.equal(tdMaterial.style.getPropertyValue('--ui-sticky-col-left'), '44px');
    assert.equal(tdMaterial.getAttribute('data-sticky-edge'), 'left');

    // Colspan tfoot sticky summary stays anchored at 0px with edge marker.
    assert.equal(tfSummary.style.getPropertyValue('--ui-sticky-col-left'), '0px');
    assert.equal(tfSummary.getAttribute('data-sticky-edge'), 'left');

    // WCAG 2.4.11 scroll-padding matches sticky chrome + 4px focus clearance.
    syncStickyScrollPadding(scrollEl, geometry);
    assert.equal(scrollEl.style.getPropertyValue('--ui-table-sticky-scroll-pad-top'), '42px');
    assert.equal(scrollEl.style.getPropertyValue('--ui-table-sticky-scroll-pad-bottom'), '38px');
    assert.equal(scrollEl.style.getPropertyValue('--ui-table-sticky-scroll-pad-start'), '244px');
    assert.equal(scrollEl.style.getPropertyValue('--ui-table-sticky-scroll-pad-end'), '144px');
});

test('syncStickyColumnOffsets preserves inline --ui-sticky-col-left fallback when table is hidden (width 0)', () => {
    const thNo = makeNode('th', { classes: ['ui-sticky-col'], width: 0 });
    const thMaterial = makeNode('th', { classes: ['ui-sticky-col'], width: 0 });
    thNo.style.setProperty('--ui-sticky-col-left', '0');
    thMaterial.style.setProperty('--ui-sticky-col-left', '2.5rem');

    const headRow = makeNode('tr', { children: [thNo, thMaterial] });
    const thead = makeNode('thead', { height: 0, children: [headRow] });
    const table = makeNode('table', { children: [thead] });
    table.querySelector = (sel) => (sel === 'thead tr' ? headRow : null);
    table.querySelectorAll = (sel) => (sel === 'thead tr, tbody tr, tfoot tr' ? [headRow] : []);
    const scrollEl = makeNode('div', { classes: ['ui-data-table__scroll', 'ui-table-sticky'], children: [table] });

    syncStickyColumnOffsets(scrollEl);
    assert.equal(thMaterial.style.getPropertyValue('--ui-sticky-col-left'), '2.5rem', 'hidden table must not clobber inline fallback with 0px');
    assert.equal(thMaterial.getAttribute('data-sticky-edge'), 'left');
});

test('syncStickyScrollPadding applies horizontal clearance on non-vertical-sticky scrollports with right-pinned columns', () => {
    const thDoc = makeNode('th', { width: 200 });
    const thAction = makeNode('th', { classes: ['ui-sticky-col-right'], width: 120 });
    const headRow = makeNode('tr', { children: [thDoc, thAction] });
    const thead = makeNode('thead', { height: 36, children: [headRow] });
    const table = makeNode('table', { children: [thead] });
    table.querySelector = (sel) => {
        if (sel === 'thead tr') return headRow;
        if (sel === 'thead') return thead;
        return null;
    };
    table.querySelectorAll = (sel) => (sel === 'thead tr, tbody tr, tfoot tr' ? [headRow] : []);
    const scrollEl = makeNode('div', { classes: ['ui-data-table__scroll'], children: [table] });

    syncStickyScrollPadding(scrollEl);
    assert.equal(scrollEl.style.getPropertyValue('--ui-table-sticky-scroll-pad-top'), '');
    assert.equal(scrollEl.style.getPropertyValue('--ui-table-sticky-scroll-pad-end'), '124px');
});

test('app.css enforces WCAG 2.4.11 scroll-padding, scroll-state shadows, compact density, and DT3 footer isolation', () => {
    // Light & dark scroll shadow tokens (scrim-based shadow, not opaque fade).
    const lightBlock = css.slice(css.indexOf(':root {'), css.indexOf(':root[data-theme="dark"] {'));
    const darkStart = css.indexOf(':root[data-theme="dark"] {');
    const darkBlock = css.slice(darkStart, css.indexOf('}', darkStart));
    assert.match(lightBlock, /--ui-table-scroll-shadow:\s*rgba\(var\(--md-scrim-rgb\)/);
    assert.match(darkBlock, /--ui-table-scroll-shadow:\s*rgba\(var\(--md-scrim-rgb\)/);

    // WCAG 2.4.11 scroll-padding on .ui-table-sticky.
    const stickyStart = css.indexOf('\n.ui-table-sticky {');
    const stickyBody = css.slice(css.indexOf('{', stickyStart) + 1, css.indexOf('}', stickyStart));
    assert.match(stickyBody, /scroll-padding-top:/);
    assert.match(stickyBody, /scroll-padding-inline-start:/);
    assert.match(stickyBody, /scroll-padding-inline-end:/);

    // DataTables 3.1.5 sticky & scrollport neutralization.
    assert.match(css, /\.ui-data-table__scroll\[data-dt-scroll-host="true"\]/);
    assert.match(css, /\.ui-table-sticky:has\(>\s*\.dt-container\)\s*>\s*\.dt-container\s*>\s*\.dt-layout-table\s*>\s*\.dt-layout-full/);

    // Progressive @container scroll-state(scrollable) + reduced motion + no transition:all / will-change:all.
    assert.match(css, /@supports\s*\(container-type:\s*scroll-state\)/);
    assert.match(css, /@container\s+scroll-state\(scrollable:\s*left\)/);
    assert.match(css, /@container\s+scroll-state\(scrollable:\s*right\)/);
    const scrollHintsStart = css.indexOf('Horizontal scrollability affordance shadows');
    assert.ok(scrollHintsStart > 0, 'scroll-hints CSS section must exist');
    const scrollHintsEnd = css.indexOf('.ui-quotation-readonly', scrollHintsStart);
    assert.ok(scrollHintsEnd > scrollHintsStart, 'scroll-hints CSS section end marker must follow start');
    const scrollHintsSection = css.slice(scrollHintsStart, scrollHintsEnd);
    assert.doesNotMatch(scrollHintsSection, /transition:\s*all\b|will-change:\s*all\b/);
    assert.doesNotMatch(scrollHintsSection, /linear-gradient\([^)]*--md-surface\b/, 'use crisp shadows, never opaque surface fades');
    assert.match(scrollHintsSection, /@media\s*\(prefers-reduced-motion:\s*reduce\)/);

    // Genuine .ui-table--compact CSS rules that never loosen user "dense" density.
    assert.match(css, /:root:not\(\[data-density="dense"\]\)\s*:is\(\.ui-data-table\.ui-table--compact,\s*\.ui-table\.ui-table--compact\)\s*\{[^}]*--ui-table-cell-block:\s*0\.375rem;[^}]*--ui-density-row-min:\s*2rem;/s);

    // DataTables top control row does not override footer row when pageLength sits in bottomStart.
    assert.match(css, /\.dt-container\s*>\s*\.dt-layout-row:has\(\.dt-length,\s*\.dt-search\):not\(:has\(\.dt-info,\s*\.dt-paging\)\)/);
    assert.match(css, /\.dt-container\s*>\s*\.dt-layout-row:has\(\.dt-info,\s*\.dt-paging\)\s*:is\(\.dt-info,\s*\.dt-paging,\s*\.dt-length\)/);

    // Sticky scroll shadows compose through CSS custom properties so hover and later base rules never clobber them.
    assert.match(css, /var\(--ui-sticky-scroll-shadow-left,\s*0 0 0 transparent\)/);
    assert.match(css, /var\(--ui-sticky-scroll-shadow-right,\s*0 0 0 transparent\)/);
    assert.match(css, /\.ui-table-sticky\s*>\s*table\s*>\s*thead\s*:is\(\.ui-sticky-col,\s*\.ui-table-sticky-col,\s*\.ui-sticky-col-right\)/);
});
