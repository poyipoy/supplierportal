import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { expandGroupContaining, isExpanded, setGroupExpanded } from '../../resources/js/table-group-toggles.js';
import { itemsBetween } from '../../resources/js/checkbox-range-select.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

globalThis.CSS ??= { escape: (value) => String(value) };

/* Minimal DOM: one disclosure button per group body, field elements nested in a body. */
function groupDocument(ids) {
    const byId = new Map();
    const toggles = [];
    const doc = {
        getElementById: (id) => byId.get(id) ?? null,
        querySelector(selector) {
            const match = selector.match(/aria-controls~="([^"]+)"/);
            return toggles.find((toggle) => toggle.getAttribute('aria-controls').split(/\s+/).includes(match?.[1])) ?? null;
        },
    };
    const closestHiddenBody = (start) => {
        for (let node = start; node; node = node.parentElement) {
            if (node.isGroupBody && node.hidden) return node;
        }
        return null;
    };
    const groups = ids.map((id) => {
        const body = { id, hidden: false, isGroupBody: true, parentElement: null };
        body.closest = () => closestHiddenBody(body);
        byId.set(id, body);
        const attributes = new Map([['aria-expanded', 'true'], ['aria-controls', id]]);
        const toggle = {
            ownerDocument: doc,
            events: [],
            getAttribute: (name) => attributes.get(name) ?? null,
            setAttribute: (name, value) => attributes.set(name, String(value)),
            dispatchEvent(event) { this.events.push(event); return true; },
        };
        toggles.push(toggle);
        const field = { ownerDocument: doc, parentElement: body };
        field.closest = () => closestHiddenBody(field);
        return { body, toggle, field };
    });
    return { doc, groups };
}

test('setGroupExpanded mirrors aria-expanded onto the controlled body and reports changes once', () => {
    const { groups: [group] } = groupDocument(['poItemsGroup0']);

    assert.equal(isExpanded(group.toggle), true);
    assert.equal(setGroupExpanded(group.toggle, false), true);
    assert.equal(group.toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(group.body.hidden, true);
    assert.equal(group.toggle.events.length, 1);
    assert.equal(group.toggle.events[0].type, 'adasi:group-toggle');
    assert.equal(group.toggle.events[0].detail.expanded, false);

    assert.equal(setGroupExpanded(group.toggle, false), false, 'no change, no second event');
    assert.equal(group.toggle.events.length, 1);

    assert.equal(setGroupExpanded(group.toggle, true), true);
    assert.equal(group.body.hidden, false);
    assert.equal(group.toggle.getAttribute('aria-expanded'), 'true');
});

test('a missing aria-expanded reads as expanded, matching the server-rendered default', () => {
    assert.equal(isExpanded({ getAttribute: () => null }), true);
    assert.equal(isExpanded(null), true);
    assert.equal(setGroupExpanded(null, true), false);
});

test('expandGroupContaining opens only the collapsed group that holds the field', () => {
    const { groups: [first, second] } = groupDocument(['poGroupBody0', 'poGroupBody1']);
    setGroupExpanded(first.toggle, false);
    setGroupExpanded(second.toggle, false);

    assert.equal(expandGroupContaining(second.field), true);
    assert.equal(second.body.hidden, false);
    assert.equal(second.toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(first.body.hidden, true, 'other groups stay collapsed');

    assert.equal(expandGroupContaining(second.field), false, 'already open');
});

test('itemsBetween returns the rows strictly between anchor and target in either direction', () => {
    const items = ['a', 'b', 'c', 'd', 'e'];

    assert.deepEqual(itemsBetween(items, 'a', 'd'), ['b', 'c']);
    assert.deepEqual(itemsBetween(items, 'e', 'b'), ['c', 'd']);
    assert.deepEqual(itemsBetween(items, 'b', 'c'), []);
    assert.deepEqual(itemsBetween(items, 'c', 'c'), []);
    assert.deepEqual(itemsBetween(items, 'x', 'c'), [], 'a stale anchor selects nothing');
});

test('multi-PR PO detail banners are disclosures over their own item tbody', () => {
    const banner = read('resources/views/procurement/_po_group_banner_row.blade.php');
    assert.match(banner, /<button\s+type="button"[\s\S]*?data-group-toggle[\s\S]*?aria-expanded="true"[\s\S]*?aria-controls="\{\{ \$groupBodyId \}\}"/);
    assert.match(banner, /tw:group-aria-expanded:rotate-90/);
    assert.match(banner, /tw:motion-reduce:transition-none/);
    assert.match(banner, /procurement\.po_groups\.subtotal/);
    assert.equal((banner.match(/ui-tabular-nums/g) ?? []).length >= 3, true, 'count and both subtotals use tabular numerals');

    for (const view of ['resources/views/purchasing/po/show.blade.php', 'resources/views/supplier/po/show.blade.php']) {
        const source = read(view);
        assert.ok(source.includes('<tbody class="ui-po-group-banner">'), `${view} keeps the banner tbody`);
        assert.ok(source.includes("@include('procurement._po_group_banner_row'"), `${view} renders the shared banner`);
        assert.match(source, /<tbody @if\(\$isGrouped\) id="\{\{ \$groupBodyId \}\}" data-group-body @endif>/);
        // Rows and subtotal read one set of line figures, so they cannot drift apart.
        assert.match(source, /\$amount = \$groupLines\[\$item->id\]\['amount'\];/);
        assert.match(source, /'subtotal' => \$groupLines->sum\('amount'\)/);
    }
});

test('supplier progress checkboxes opt into Shift+Click range selection', () => {
    const source = read('resources/views/supplier/po/show.blade.php');
    assert.ok(source.includes('<tbody data-range-select=".bulk-progress-checkbox">'));
    assert.match(source, /class="ui-check tw:m-0 ui-focus-ring bulk-progress-checkbox"/);
    // The existing counter stays the single source of truth: it listens for change events.
    assert.match(source, /addEventListener\('change'/);
});

test('shipment allocation groups collapse per PO and expose quantity/weight as matrix cells', () => {
    const source = read('resources/views/supplier/shipments/create.blade.php');
    assert.match(source, /aria-controls="\{\{ \$poGroupBodyId \}\}"/);
    assert.match(source, /id="\{\{ \$poGroupBodyId \}\}" data-group-body/);
    assert.match(source, /<table class="[^"]*" data-adasi-matrix>/);
    assert.match(source, /class="[^"]*shipped-qty-input/);
    assert.match(source, /class="[^"]*actual-weight-input/);
    assert.match(source, /data-over-message="\{\{ __\('shipments\.guard_copy\.quantity_remaining'/);
    assert.match(source, /window\.AdasiMatrixGrid\?\.setCellError\(qtyInput/);
    assert.match(source, /window\.AdasiGroupToggles\?\.setExpanded\(groupToggle, true\)/);
    // The sticky allocation summary stays outside the collapsible groups.
    assert.ok(source.includes('sticky-summary-bar'));
});
