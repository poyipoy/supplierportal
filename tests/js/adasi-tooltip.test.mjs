import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { AdasiTooltip, bootAdasiTooltips } from '../../resources/js/adasi-tooltip.js';

function makeNode(tagName, { id = null, attrs = {}, parentElement = null } = {}) {
    const attrMap = new Map(Object.entries(attrs));
    const classSet = new Set();
    let popoverOpen = false;
    const node = {
        tagName: tagName.toUpperCase(),
        id,
        hidden: false,
        isConnected: true,
        parentElement,
        children: [],
        style: {},
        textContent: '',
        classList: {
            add: (...names) => names.forEach((n) => classSet.add(n)),
            remove: (...names) => names.forEach((n) => classSet.delete(n)),
            contains: (n) => classSet.has(n),
            toggle: (n, force) => (force === undefined ? (classSet.has(n) ? (classSet.delete(n), false) : (classSet.add(n), true)) : (force ? (classSet.add(n), true) : (classSet.delete(n), false))),
        },
        getAttribute: (name) => (attrMap.has(name) ? attrMap.get(name) : null),
        setAttribute: (name, val) => attrMap.set(name, String(val)),
        removeAttribute: (name) => attrMap.delete(name),
        hasAttribute: (name) => attrMap.has(name),
        appendChild(child) {
            child.parentElement = node;
            node.children.push(child);
            return child;
        },
        showPopover() { popoverOpen = true; },
        hidePopover() { popoverOpen = false; },
        matches(sel) {
            if (sel === ':popover-open') return popoverOpen;
            return false;
        },
        contains(target) {
            let cur = target;
            while (cur) {
                if (cur === this) return true;
                cur = cur.parentElement;
            }
            return false;
        },
        closest(selector) {
            let cur = this;
            while (cur) {
                const attrNames = [...selector.matchAll(/\[([\w-]+)\]/g)].map((match) => match[1]);
                if (attrNames.some((name) => cur.hasAttribute?.(name))) return cur;
                if (selector === '#adasiTooltipPopover' && cur.id === 'adasiTooltipPopover') return cur;
                cur = cur.parentElement;
            }
            return null;
        },
        getBoundingClientRect: () => ({ left: 20, right: 60, top: 100, bottom: 132, width: 40, height: 32 }),
        focus() {
            if (this.ownerDocument) this.ownerDocument.activeElement = this;
        },
    };
    return node;
}

function makeDoc({ sidebarCollapsed = 'false' } = {}) {
    const bubbleListeners = new Map();
    const captureListeners = new Map();
    const body = makeNode('BODY');
    const docEl = { dataset: { sidebarCollapsed } };
    const doc = {
        nodeType: 9,
        body,
        documentElement: docEl,
        activeElement: body,
        defaultView: {
            innerWidth: 1024,
            innerHeight: 768,
            CSS: { supports: () => false },
        },
        createElement: (tag) => {
            const el = makeNode(tag);
            el.ownerDocument = doc;
            return el;
        },
        getElementById: (id) => (body.children.find((c) => c.id === id) || null),
        addEventListener(type, fn, capture = false) {
            const store = capture ? captureListeners : bubbleListeners;
            if (!store.has(type)) store.set(type, new Set());
            store.get(type).add(fn);
        },
        dispatchEvent(evt) {
            for (const fn of [...(captureListeners.get(evt.type) || [])]) {
                fn(evt);
            }
            for (const fn of [...(bubbleListeners.get(evt.type) || [])]) {
                fn(evt);
            }
        },
    };
    body.ownerDocument = doc;
    return { doc, body, docEl };
}

test('AdasiTooltip shows lazily per document, preserves existing aria-describedby error IDs, and dismisses cleanly on Esc', () => {
    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);

    const fieldBtn = makeNode('BUTTON', {
        attrs: {
            'data-ui-tooltip': 'Helpful explanation',
            'aria-describedby': 'rate-error-msg',
            title: 'Helpful explanation',
        },
        parentElement: body,
    });
    fieldBtn.ownerDocument = doc;
    fieldBtn.textContent = 'Rate';
    fieldBtn.focus();

    doc.dispatchEvent({ type: 'focusin', target: fieldBtn });

    const tip = doc.getElementById('adasiTooltipPopover');
    assert.ok(tip, 'tooltip element lazily created in active document body');
    assert.equal(tip.hidden, false);
    assert.equal(tip.textContent, 'Helpful explanation');
    assert.equal(tip.getAttribute('role'), 'tooltip');
    assert.equal(tip.getAttribute('popover'), 'manual');
    // Token preserved without losing rate-error-msg, and native title suppressed
    assert.equal(fieldBtn.getAttribute('aria-describedby'), 'rate-error-msg adasiTooltipPopover');
    assert.equal(fieldBtn.getAttribute('title'), '', 'an empty title also blocks an ancestor title');

    // live locale sync via refresh()
    fieldBtn.setAttribute('data-ui-tooltip', 'Penjelasan bermanfaat');
    AdasiTooltip.refresh(doc);
    assert.equal(tip.textContent, 'Penjelasan bermanfaat');

    // Escape dismisses tooltip without moving focus, restores original aria-describedby + title
    let stopped = false;
    doc.dispatchEvent({ type: 'keydown', key: 'Escape', stopPropagation() { stopped = true; } });
    assert.equal(stopped, true);
    assert.equal(tip.hidden, true);
    assert.equal(doc.activeElement, fieldBtn);
    assert.equal(fieldBtn.getAttribute('aria-describedby'), 'rate-error-msg');
    assert.equal(fieldBtn.getAttribute('title'), 'Helpful explanation');
});

test('AdasiTooltip gates sidebar tooltips strictly on data-sidebar-collapsed="true" and hides when expanded', () => {
    const { doc, body, docEl } = makeDoc({ sidebarCollapsed: 'false' });
    bootAdasiTooltips(doc);

    const sidebarItem = makeNode('A', {
        attrs: { 'data-sidebar-tooltip': '', 'data-ui-tooltip': 'Purchase Orders' },
        parentElement: body,
    });
    sidebarItem.ownerDocument = doc;

    doc.dispatchEvent({ type: 'focusin', target: sidebarItem });
    assert.equal(AdasiTooltip.getElement(doc), null, 'expanded sidebar must suppress sidebar tooltip');

    docEl.dataset.sidebarCollapsed = 'true';
    doc.dispatchEvent({ type: 'focusin', target: sidebarItem });
    const tip = AdasiTooltip.getElement(doc);
    assert.equal(tip.hidden, false);
    assert.equal(tip.classList.contains('sidebar-nav-tooltip'), true);
    assert.equal(tip.getAttribute('data-ui-placement'), 'right');

    docEl.dataset.sidebarCollapsed = 'false';
    AdasiTooltip.syncSidebarState(false, doc);
    assert.equal(tip.hidden, true);

    // Also guard legacy single-argument call passing Document directly
    docEl.dataset.sidebarCollapsed = 'true';
    doc.dispatchEvent({ type: 'focusin', target: sidebarItem });
    assert.equal(tip.hidden, false);
    docEl.dataset.sidebarCollapsed = 'false';
    AdasiTooltip.syncSidebarState(doc);
    assert.equal(tip.hidden, true);
});

test('AdasiTooltip aligns CSS anchor attribute, skips touch hover, deduplicates identical aria-label, and supports 4 placements', () => {
    const css = readFileSync(new URL('../../resources/css/tooltip.css', import.meta.url), 'utf8');
    assert.match(css, /\[data-ui-tooltip-open="true"\]\s*\{\s*anchor-name:\s*--adasi-active-tooltip-anchor;/s);
    assert.doesNotMatch(css, /\[data-ui-tooltip-active="true"\]/);
    assert.match(css, /\[data-ui-placement="bottom"\]:popover-open/);
    assert.match(css, /\[data-ui-placement="right"\]:popover-open/);
    assert.match(css, /\[data-ui-placement="left"\]:popover-open/);

    // Prevent vertical letter-wrapping regression (ensures width: max-content, span-all row, and anchor-center)
    assert.match(css, /\.ui-tooltip\[popover\]\s*\{[^}]*width:\s*max-content;/s);
    assert.match(css, /\.ui-tooltip\[popover\]\s*\{[^}]*max-width:\s*min\(18rem,\s*calc\(100vw\s*-\s*1rem\)\);/s);
    assert.match(css, /\.ui-tooltip\[popover\]\s*\{[^}]*overflow-wrap:\s*break-word;/s);
    assert.doesNotMatch(css, /\.ui-tooltip\[popover\]\s*\{[^}]*overflow-wrap:\s*anywhere;/s);
    assert.match(css, /position-area:\s*block-start;/);
    assert.match(css, /justify-self:\s*anchor-center;/);
    assert.match(css, /align-self:\s*anchor-center;/);
    assert.doesNotMatch(css, /position-area:\s*block-start\s+center;/);
    assert.doesNotMatch(css, /position-area:\s*block-end\s+center;/);

    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);

    const iconBtn = makeNode('BUTTON', {
        attrs: { 'data-ui-tooltip': 'Close dialog', 'aria-label': 'Close dialog' },
        parentElement: body,
    });
    iconBtn.ownerDocument = doc;

    // Touch pointerover must not open tooltip.
    doc.dispatchEvent({ type: 'pointerover', pointerType: 'touch', target: iconBtn });
    assert.equal(AdasiTooltip.getElement(doc), null);

    // Focus opens synchronously without duplicating identical aria-label into aria-describedby.
    doc.dispatchEvent({ type: 'focusin', target: iconBtn });
    const tip = AdasiTooltip.getElement(doc);
    assert.equal(tip.hidden, false);
    assert.equal(iconBtn.getAttribute('data-ui-tooltip-open'), 'true');
    assert.equal(iconBtn.getAttribute('aria-describedby'), null);
});

test('AdasiTooltip overflow-gated triggers show only while their label is truncated', () => {
    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);

    const row = makeNode('A', {
        attrs: {
            'data-ui-tooltip': 'Master Data Local PO & GR',
            'data-ui-tooltip-when': 'overflow',
            'data-ui-tooltip-placement': 'top',
        },
        parentElement: body,
    });
    row.ownerDocument = doc;

    // Label fits: no tooltip, because it would only repeat readable text.
    row.scrollWidth = 180;
    row.clientWidth = 180;
    doc.dispatchEvent({ type: 'focusin', target: row });
    assert.equal(AdasiTooltip.getElement(doc)?.hidden ?? true, true);

    // Label cut off by an ellipsis: the full name appears above the row.
    row.scrollWidth = 260;
    doc.dispatchEvent({ type: 'focusin', target: row });
    const tip = AdasiTooltip.getElement(doc);
    assert.equal(tip.hidden, false);
    assert.equal(tip.textContent, 'Master Data Local PO & GR');
    assert.equal(tip.getAttribute('data-ui-placement'), 'top');
});

test('AdasiTooltip adds tabindex="0" to truncated non-interactive elements, removes it when fitting, and skips interactive elements', () => {
    const { doc, body } = makeDoc();
    const allNodes = [];
    const register = (node) => {
        node.ownerDocument = doc;
        allNodes.push(node);
        return node;
    };
    doc.querySelectorAll = (selector) => allNodes.filter((n) => {
        if (selector.includes('[data-ui-tooltip-when="overflow"]') && n.getAttribute('data-ui-tooltip-when') === 'overflow') return true;
        if (selector.includes('[data-ui-overflow-tabindex]') && n.hasAttribute('data-ui-overflow-tabindex')) return true;
        return false;
    });

    const spanLabel = register(makeNode('SPAN', {
        attrs: {
            'data-ui-tooltip': 'Very long supplier filename.pdf',
            'data-ui-tooltip-when': 'overflow',
        },
        parentElement: body,
    }));
    spanLabel.scrollWidth = 100;
    spanLabel.clientWidth = 100;

    const btn = register(makeNode('BUTTON', {
        attrs: {
            'data-ui-tooltip': 'Selected long option',
            'data-ui-tooltip-when': 'overflow',
        },
        parentElement: body,
    }));
    btn.scrollWidth = 240;
    btn.clientWidth = 100;

    const nestedSpan = register(makeNode('SPAN', {
        attrs: {
            'data-ui-tooltip': 'Inner span',
            'data-ui-tooltip-when': 'overflow',
        },
        parentElement: btn,
    }));
    nestedSpan.scrollWidth = 240;
    nestedSpan.clientWidth = 100;
    btn.closest = (sel) => (sel.includes('button') ? btn : null);

    bootAdasiTooltips(doc);

    assert.equal(spanLabel.getAttribute('tabindex'), null);
    assert.equal(spanLabel.getAttribute('data-ui-overflow-tabindex'), null);
    assert.equal(btn.getAttribute('data-ui-overflow-tabindex'), null);
    assert.equal(nestedSpan.getAttribute('tabindex'), null);

    // Truncate -> gains tabindex="0" and marker; hover/focus opens tooltip
    spanLabel.scrollWidth = 220;
    AdasiTooltip.refresh(doc);
    assert.equal(spanLabel.getAttribute('tabindex'), '0');
    assert.equal(spanLabel.getAttribute('data-ui-overflow-tabindex'), 'true');
    doc.dispatchEvent({ type: 'focusin', target: spanLabel });
    assert.equal(AdasiTooltip.getElement(doc).hidden, false);

    // Un-truncate -> removes tabindex="0" and hides tooltip on refresh
    spanLabel.scrollWidth = 100;
    AdasiTooltip.refresh(doc);
    assert.equal(spanLabel.getAttribute('tabindex'), null);
    assert.equal(spanLabel.getAttribute('data-ui-overflow-tabindex'), null);
    assert.equal(AdasiTooltip.getElement(doc).hidden, true);
});

test('AdasiTooltip skips virtualized AG Grid cells during refresh sweeps to avoid scroll reflow storms', () => {
    const { doc, body } = makeDoc();
    let gridCellReadCount = 0;
    const gridCellSpan = makeNode('SPAN', {
        attrs: {
            'data-ui-tooltip': 'Long Supplier Name Inside Virtualized Cell',
            'data-ui-tooltip-when': 'overflow',
        },
        parentElement: body,
    });
    gridCellSpan.ownerDocument = doc;
    Object.defineProperty(gridCellSpan, 'scrollWidth', {
        get() {
            gridCellReadCount += 1;
            return 300;
        },
    });
    gridCellSpan.clientWidth = 120;
    gridCellSpan.closest = (sel) => {
        if (sel.includes('.ag-cell')) return {};
        if (sel.includes('data-ui-tooltip')) return gridCellSpan;
        return null;
    };

    doc.querySelectorAll = () => [gridCellSpan];
    bootAdasiTooltips(doc);
    AdasiTooltip.refresh(doc);

    assert.equal(gridCellReadCount, 0, 'eager overflow sweeps must never measure scrollWidth inside .ui-ag-grid .ag-cell');
    assert.equal(gridCellSpan.getAttribute('tabindex'), null);

    // Lazy hover/focus still evaluates overflow on demand
    doc.dispatchEvent({ type: 'focusin', target: gridCellSpan });
    assert.ok(gridCellReadCount >= 1, 'lazy focusin must still evaluate truncation on demand');
    assert.equal(AdasiTooltip.getElement(doc).hidden, false);
});

test('AdasiTooltip dismisses on pointerdown/dropdown open, suppresses click-focus reopen, and avoids CSS anchor collision', () => {
    const css = readFileSync(new URL('../../resources/css/tooltip.css', import.meta.url), 'utf8');
    assert.match(
        css,
        /\[data-ui-dropdown-open="true"\]\[data-ui-dropdown-trigger\]\[data-ui-tooltip-open="true"\]\s*\{\s*anchor-name:\s*--adasi-active-dropdown-anchor,\s*--adasi-active-tooltip-anchor;/s,
    );

    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);

    const gearBtn = makeNode('BUTTON', {
        attrs: {
            'data-ui-dropdown-trigger': '',
            'data-ui-tooltip': 'Table settings',
            'aria-label': 'Table settings',
        },
        parentElement: body,
    });
    gearBtn.ownerDocument = doc;

    // Show via keyboard focus first, then simulate pointerdown + click-focus
    doc.dispatchEvent({ type: 'focusin', target: gearBtn });
    const tip = AdasiTooltip.getElement(doc);
    assert.equal(tip.hidden, false);
    assert.equal(gearBtn.getAttribute('data-ui-tooltip-open'), 'true');

    doc.dispatchEvent({ type: 'pointerdown', target: gearBtn });
    assert.equal(tip.hidden, true);
    assert.equal(gearBtn.getAttribute('data-ui-tooltip-open'), null);

    // Browser focusin right after pointerdown must not re-open the tooltip
    doc.dispatchEvent({ type: 'focusin', target: gearBtn });
    assert.equal(tip.hidden, true);

    // Keyboard interaction clears pointer suppression; open dropdown still blocks tooltip
    doc.dispatchEvent({ type: 'keydown', key: 'Enter' });
    gearBtn.setAttribute('data-ui-dropdown-open', 'true');
    doc.dispatchEvent({ type: 'adasi:dropdown-show', target: gearBtn });
    doc.dispatchEvent({ type: 'focusin', target: gearBtn });
    assert.equal(tip.hidden, true);

    // Once dropdown closes, keyboard focus shows tooltip normally again
    gearBtn.removeAttribute('data-ui-dropdown-open');
    doc.dispatchEvent({ type: 'focusin', target: gearBtn });
    assert.equal(tip.hidden, false);
});

const hover = (doc, target, relatedTarget = null) => {
    doc.dispatchEvent({ type: 'pointerover', pointerType: 'mouse', target, relatedTarget });
};
const leave = (doc, target, relatedTarget = null) => {
    doc.dispatchEvent({ type: 'pointerout', pointerType: 'mouse', target, relatedTarget });
};
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

test('AdasiTooltip takes over a native title on hover and gives it back on leave', async () => {
    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);
    const badge = makeNode('SPAN', { attrs: { title: 'Rate unavailable' }, parentElement: body });
    badge.ownerDocument = doc;
    badge.textContent = '-';

    hover(doc, badge);
    assert.equal(badge.getAttribute('title'), '', 'blanked immediately, before the browser delay elapses');
    await wait(380);
    const tip = AdasiTooltip.getElement(doc);
    assert.equal(tip.hidden, false);
    assert.equal(tip.textContent, 'Rate unavailable');

    doc.dispatchEvent({ type: 'keydown', key: 'Escape', target: badge });
    assert.equal(tip.hidden, true);
    assert.equal(badge.getAttribute('title'), '', 'still hovered, so the browser tooltip must stay suppressed');

    leave(doc, badge);
    assert.equal(badge.getAttribute('title'), 'Rate unavailable');
    assert.equal(badge.hasAttribute('data-ui-stashed-title'), false);
});

test('AdasiTooltip shows a title that repeats the visible text only when that text is cut off', async () => {
    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);
    const cell = makeNode('TD', { attrs: { title: 'PT Alpha  Beta' }, parentElement: body });
    cell.ownerDocument = doc;
    cell.textContent = 'PT Alpha Beta';
    cell.clientWidth = 200;
    cell.scrollWidth = 200;

    hover(doc, cell);
    await wait(380);
    assert.equal(AdasiTooltip.getElement(doc), null, 'fully readable text needs no tooltip');
    assert.equal(cell.getAttribute('title'), '', 'the browser tooltip is suppressed as well');
    leave(doc, cell);

    cell.scrollWidth = 320;
    hover(doc, cell);
    await wait(380);
    assert.equal(AdasiTooltip.getElement(doc).textContent, 'PT Alpha  Beta');
    AdasiTooltip.hide(doc);
    leave(doc, cell);
});

test('AdasiTooltip keeps the accessible name of a control named only by its title', () => {
    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);
    const link = makeNode('A', { attrs: { title: 'Open evidence' }, parentElement: body });
    link.ownerDocument = doc;

    hover(doc, link);
    assert.equal(link.getAttribute('aria-label'), 'Open evidence');
    leave(doc, link);
    assert.equal(link.getAttribute('aria-label'), null);
    assert.equal(link.getAttribute('title'), 'Open evidence');
    AdasiTooltip.hide(doc);
});

test('AdasiTooltip leaves iframe titles alone', () => {
    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);
    const frame = makeNode('IFRAME', { attrs: { title: 'PDF preview' }, parentElement: body });
    frame.ownerDocument = doc;
    hover(doc, frame);
    assert.equal(frame.getAttribute('title'), 'PDF preview');
});

test('the auth bundle ships the same tooltip as the portal', () => {
    const read = (path) => readFileSync(new URL(`../../resources/${path}`, import.meta.url), 'utf8');
    for (const entry of ['css/app.css', 'css/auth.css']) assert.match(read(entry), /@import "\.\/tooltip\.css";/);
    assert.match(read('js/auth.js'), /import\('\.\/adasi-tooltip'\)/);
});

test('AdasiTooltip displays block reason on keyboard focus of a disabled link-button while preserving aria-describedby', async () => {
    const { doc, body } = makeDoc();
    bootAdasiTooltips(doc);
    const link = makeNode('A', {
        attrs: {
            role: 'link',
            'aria-disabled': 'true',
            tabindex: '0',
            title: 'Submit invoice is blocked until the overdue audit is completed.',
            'aria-describedby': 'supplierAuditInvoiceBlockMessage',
        },
        parentElement: body,
    });
    link.ownerDocument = doc;
    link.textContent = 'Submit Invoice';
    link.matches = (sel) => sel === ':focus-visible';

    doc.dispatchEvent({ type: 'focusin', target: link });
    const tip = AdasiTooltip.getElement(doc);
    assert.ok(tip, 'tooltip element must mount on keyboard :focus-visible focusin');
    assert.equal(tip.hidden, false);
    assert.equal(tip.textContent, 'Submit invoice is blocked until the overdue audit is completed.');
    assert.equal(link.getAttribute('aria-describedby'), 'supplierAuditInvoiceBlockMessage adasiTooltipPopover');

    doc.dispatchEvent({ type: 'focusout', target: link, relatedTarget: body });
    await wait(150);
    assert.equal(tip.hidden, true);
    assert.equal(link.getAttribute('aria-describedby'), 'supplierAuditInvoiceBlockMessage');
    assert.equal(link.getAttribute('title'), 'Submit invoice is blocked until the overdue audit is completed.');
});
