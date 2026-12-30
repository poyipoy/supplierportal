import assert from 'node:assert/strict';
import test from 'node:test';
import {
    createOfferCardElement,
    formatChangeLabel,
    formatDisplayValue,
    mountNegotiationComparison,
} from '../../resources/js/negotiation/compare.js';

function createMiniDom() {
    class MockNode {
        constructor(nodeType, tagName = '') {
            this.nodeType = nodeType;
            this.tagName = tagName.toUpperCase();
            this.ownerDocument = doc;
            this.parentNode = null;
            this.childNodes = [];
            this.dataset = {};
            this.attributes = new Map();
            this.listeners = new Map();
            this.className = '';
            this.hidden = false;
            this.disabled = false;
            this.checked = false;
            this.value = '';
            this.type = '';
            this.tabIndex = -1;
            this._text = '';
            this.classList = {
                add: (...cls) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    cls.forEach((c) => set.add(c));
                    this.className = [...set].join(' ');
                },
                remove: (...cls) => {
                    const set = new Set(this.className.split(/\s+/).filter(Boolean));
                    cls.forEach((c) => set.delete(c));
                    this.className = [...set].join(' ');
                },
                contains: (c) => this.className.split(/\s+/).includes(c),
            };
        }
        get children() {
            return this.childNodes.filter((n) => n.nodeType === 1);
        }
        get textContent() {
            if (this.nodeType === 3) return this._text;
            if (this.childNodes.length === 0) return this._text;
            return this.childNodes.map((n) => n.textContent).join('');
        }
        set textContent(val) {
            this.childNodes = [];
            this._text = String(val ?? '');
        }
        setAttribute(k, v) {
            const str = String(v);
            this.attributes.set(k, str);
            if (k === 'class') this.className = str;
            if (k === 'tabindex') this.tabIndex = Number(str);
            if (k === 'hidden') this.hidden = true;
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                this.dataset[camel] = str;
            }
        }
        getAttribute(k) {
            if (k === 'class') return this.className;
            return this.attributes.has(k) ? this.attributes.get(k) : null;
        }
        hasAttribute(k) {
            if (k === 'hidden') return this.hidden;
            return this.attributes.has(k);
        }
        removeAttribute(k) {
            this.attributes.delete(k);
            if (k === 'hidden') this.hidden = false;
        }
        append(...nodes) {
            for (const raw of nodes) {
                const node = typeof raw === 'string' ? doc.createTextNode(raw) : raw;
                if (!node) continue;
                node.parentNode = this;
                this.childNodes.push(node);
            }
        }
        replaceChildren(...nodes) {
            this.childNodes = [];
            this._text = '';
            this.append(...nodes);
        }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, new Set());
            this.listeners.get(type).add(fn);
        }
        removeEventListener(type, fn) {
            this.listeners.get(type)?.delete(fn);
        }
        dispatchEvent(evt) {
            const event = { target: this, currentTarget: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...evt };
            for (const fn of [...(this.listeners.get(event.type) || [])]) fn(event);
            return !event.defaultPrevented;
        }
        click() {
            this.dispatchEvent({ type: 'click' });
        }
        matchesSimple(sel) {
            let rest = sel.trim();
            const tagMatch = rest.match(/^[a-zA-Z0-9_-]+/);
            if (tagMatch) {
                if (this.tagName.toLowerCase() !== tagMatch[0].toLowerCase()) return false;
                rest = rest.slice(tagMatch[0].length);
            }
            for (const m of rest.matchAll(/\.([a-zA-Z0-9_-]+)/g)) {
                if (!this.classList.contains(m[1])) return false;
            }
            for (const m of rest.matchAll(/\[([^\]=]+)(?:=["']?([^\]"']*)["']?)?\]/g)) {
                const [, k, v] = m;
                if (v === undefined) {
                    if (!this.hasAttribute(k) && !(k.startsWith('data-') && k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase()) in this.dataset)) return false;
                } else if (this.getAttribute(k) !== v) {
                    return false;
                }
            }
            return true;
        }
        matchesSelector(sel) {
            const chain = sel.trim().split(/\s+/);
            if (!this.matchesSimple(chain[chain.length - 1])) return false;
            if (chain.length === 1) return true;
            let cur = this.parentNode;
            for (let i = chain.length - 2; i >= 0; i -= 1) {
                while (cur && !cur.matchesSimple?.(chain[i])) cur = cur.parentNode;
                if (!cur) return false;
                cur = cur.parentNode;
            }
            return true;
        }
        querySelectorAll(sel) {
            const parts = sel.split(',').map((s) => s.trim());
            const out = [];
            const walk = (node) => {
                for (const child of node.children) {
                    if (parts.some((p) => child.matchesSelector(p))) out.push(child);
                    walk(child);
                }
            };
            walk(this);
            return out;
        }
        querySelector(sel) {
            return this.querySelectorAll(sel)[0] ?? null;
        }
    }
    const doc = {
        baseURI: 'https://portal.example.test/',
        createElement: (tag) => new MockNode(1, tag),
        createTextNode: (text) => {
            const n = new MockNode(3);
            n._text = String(text ?? '');
            return n;
        },
        createDocumentFragment: () => new MockNode(11),
    };
    return doc;
}

test('formatChangeLabel maps BCMath server deltas to non-color text indicators', () => {
    assert.equal(formatChangeLabel({ change: 'same', delta: '0.0000', delta_percent: '0.0000' }), 'Unchanged');
    assert.equal(formatChangeLabel({ change: 'added', delta: null, delta_percent: null }), 'Added');
    assert.equal(formatChangeLabel({ change: 'removed', delta: null, delta_percent: null }), 'Removed');
    assert.equal(formatChangeLabel({ change: 'updated', delta: '25.0000', delta_percent: '2.5000' }), 'Up 2.5%');
    assert.equal(formatChangeLabel({ change: 'updated', delta: '-150.0000', delta_percent: '-12.5000' }), 'Down 12.5%');
    assert.equal(formatChangeLabel({ change: 'updated', delta: '50.0000', delta_percent: null }), 'Up 50.00');
    assert.equal(formatChangeLabel({ change: 'updated', delta: null, delta_percent: null }), 'Updated');
});

test('formatDisplayValue distinguishes null and unavailable from zero', () => {
    assert.equal(formatDisplayValue(null), 'Not set');
    assert.equal(formatDisplayValue('', { unavailable: true }), 'Not available');
    assert.equal(formatDisplayValue('0.0000', { numeric: true }), '0.00');
    assert.equal(formatDisplayValue('12400.5000', { numeric: true, currency: 'USD' }), 'USD 12,400.50');
});

test('createOfferCardElement renders offer card metadata, baseline label, and compare jump', () => {
    const doc = createMiniDom();
    let jumped = null;
    const v1 = {
        id: 101,
        offer_version: 1,
        party: 'SUPPLIER',
        kind: 'baseline',
        currency: 'USD',
        total_amount: '10000.0000',
        lines: [{ pr_item_id: 1, qty: 10, price_per_kg: '2.0000', amount: '10000.0000', is_available: true }],
    };
    const v2 = {
        id: 102,
        offer_version: 2,
        party: 'BUYER',
        kind: 'counter',
        basis_offer_version: 1,
        currency: 'USD',
        total_amount: '9500.0000',
        response_due_date: '2026-12-22',
        created_by_name: 'ADASI Buyer',
        lines: [{ pr_item_id: 1, qty: 10, price_per_kg: '1.9000', amount: '9500.0000', is_available: true }],
    };

    const baselineCard = createOfferCardElement(doc, { version: v1 });
    assert.match(baselineCard.textContent, /Starting offer when negotiation began/i);

    const counterCard = createOfferCardElement(doc, {
        version: v2,
        basisVersion: v1,
        onCompare: (from, to) => { jumped = [from, to]; },
    });
    assert.match(counterCard.textContent, /Counter v2/i);
    assert.match(counterCard.textContent, /USD 10,000\.00/);
    assert.match(counterCard.textContent, /USD 9,500\.00/);
    assert.match(counterCard.textContent, /1 line changed/i);
    assert.match(counterCard.textContent, /2026-12-22/);
    const jumpBtn = counterCard.querySelector('[data-negotiation-compare-jump]');
    assert.ok(jumpBtn);
    assert.equal(jumpBtn.classList.contains('ui-button'), true);
    assert.equal(jumpBtn.classList.contains('ui-button--outline-primary'), true);
    assert.equal(jumpBtn.classList.contains('ui-button--sm'), true);
    jumpBtn.click();
    assert.deepEqual(jumped, [1, 2]);
});

test('mountNegotiationComparison loads paginated versions, defaults to only-changed, handles structural/null rows, and aborts stale requests', async () => {
    const doc = createMiniDom();
    const mount = doc.createElement('div');
    const calls = [];
    const abortedSignals = [];

    const fetchImpl = async (url, init = {}) => {
        calls.push(String(url));
        if (init.signal) {
            init.signal.addEventListener('abort', () => abortedSignals.push(String(url)));
        }
        const u = new URL(url, 'https://portal.example.test/');
        if (u.pathname.endsWith('/versions')) {
            const cursor = Number(u.searchParams.get('cursor') || '0');
            if (cursor === 0) {
                return {
                    ok: true,
                    json: async () => ({
                        versions: [{ offer_version: 1, party: 'SUPPLIER', kind: 'baseline', currency: 'USD', total_amount: '1000.0000' }],
                        has_more: true,
                        next_cursor: 1,
                    }),
                };
            }
            return {
                ok: true,
                json: async () => ({
                    versions: [{ offer_version: 2, party: 'BUYER', kind: 'counter', basis_offer_version: 1, currency: 'USD', total_amount: '950.0000' }],
                    has_more: false,
                    next_cursor: null,
                }),
            };
        }
        return {
            ok: true,
            json: async () => ({
                from: Number(u.searchParams.get('from')),
                to: Number(u.searchParams.get('to')),
                terms: {
                    currency: { from: 'USD', to: 'USD', change: 'same', delta: null, delta_percent: null },
                    payment_terms: { from: null, to: 'TT 45 days', change: 'added', delta: null, delta_percent: null },
                    total_amount: { from: '1000.0000', to: '950.0000', change: 'updated', delta: '-50.0000', delta_percent: '-5.0000' },
                },
                lines: [
                    {
                        pr_item_id: 1,
                        material_name: 'SKD11 <script>alert(1)</script>',
                        change: 'updated',
                        fields: {
                            is_available: { from: true, to: true, change: 'same', delta: null, delta_percent: null },
                            qty: { from: 10, to: 10, change: 'same', delta: '0.0000', delta_percent: '0.0000' },
                            price_per_kg: { from: '2.0000', to: '1.9000', change: 'updated', delta: '-0.1000', delta_percent: '-5.0000' },
                            amount: { from: '1000.0000', to: '950.0000', change: 'updated', delta: '-50.0000', delta_percent: '-5.0000' },
                        },
                    },
                    {
                        pr_item_id: 2,
                        material_name: 'S50C Plate',
                        change: 'same',
                        fields: {
                            is_available: { from: true, to: true, change: 'same', delta: null, delta_percent: null },
                            qty: { from: 5, to: 5, change: 'same', delta: '0.0000', delta_percent: '0.0000' },
                            price_per_kg: { from: '1.0000', to: '1.0000', change: 'same', delta: '0.0000', delta_percent: '0.0000' },
                            amount: { from: '250.0000', to: '250.0000', change: 'same', delta: '0.0000', delta_percent: '0.0000' },
                        },
                    },
                    {
                        pr_item_id: 3,
                        material_name: 'NAK80 Block',
                        change: 'added',
                        fields: {
                            is_available: { from: null, to: false, change: 'added', delta: null, delta_percent: null },
                            qty: { from: null, to: null, change: 'same', delta: null, delta_percent: null },
                            price_per_kg: { from: null, to: null, change: 'same', delta: null, delta_percent: null },
                            amount: { from: null, to: '0.0000', change: 'added', delta: null, delta_percent: null },
                        },
                    },
                    {
                        pr_item_id: 4,
                        material_name: 'DC53 Bar',
                        change: 'removed',
                        fields: {
                            is_available: { from: true, to: null, change: 'removed', delta: null, delta_percent: null },
                            qty: { from: 4, to: null, change: 'removed', delta: null, delta_percent: null },
                            price_per_kg: { from: '3.0000', to: null, change: 'removed', delta: null, delta_percent: null },
                            amount: { from: '600.0000', to: null, change: 'removed', delta: null, delta_percent: null },
                        },
                    },
                ],
            }),
        };
    };

    const controller = mountNegotiationComparison(mount, {
        versionsUrl: '/negotiations/abc/versions',
        compareUrl: '/negotiations/abc/versions/compare',
        fetchImpl,
        documentObj: doc,
    });

    await controller.refreshVersions();
    await controller.openComparison(1, 2);

    const heading = mount.querySelector('h2.neg-pane-header__title');
    assert.ok(heading, 'Comparison pane must preserve an H2 heading on mount');
    assert.equal(heading.textContent, 'Offer Version Comparison');

    const onlyChanged = mount.querySelector('[data-compare-only-changed]');
    assert.equal(onlyChanged.checked, true, 'Only-changed filter must default to active');

    const baselineNote = mount.querySelector('[data-compare-baseline-note]');
    assert.equal(baselineNote.hidden, false, 'Baseline explanation must be shown when v1 is baseline');

    const scrollRegion = mount.querySelector('.neg-table-scroll');
    assert.ok(scrollRegion);
    assert.equal(scrollRegion.getAttribute('role'), 'region');
    assert.equal(scrollRegion.getAttribute('tabindex'), '0');

    // Only changed active -> S50C Plate (same) is filtered out; updated, added (unavailable), removed remain.
    const visibleRows = mount.querySelectorAll('tbody tr[data-compare-line-row]');
    assert.equal(visibleRows.length, 3);
    assert.match(mount.textContent, /SKD11 <script>alert\(1\)<\/script>/);
    assert.equal(mount.querySelectorAll('script').length, 0, 'No script elements may ever be created from material names');
    assert.match(mount.textContent, /Down 5%/i);
    assert.match(mount.textContent, /Not available/i);
    assert.match(mount.textContent, /Not set/i);
    assert.match(mount.textContent, /Removed/i);
    assert.doesNotMatch(mount.textContent, /S50C Plate/);

    // Verify no red/green color utility classes on price delta cells.
    const deltaCells = mount.querySelectorAll('[data-compare-delta]');
    assert.ok(deltaCells.length > 0);
    for (const cell of deltaCells) {
        assert.doesNotMatch(cell.className, /\btw:text-(?:error|success|red|green|emerald|rose)\b/);
    }

    // Unchecking reveals unchanged S50C Plate row.
    onlyChanged.checked = false;
    onlyChanged.dispatchEvent({ type: 'change' });
    assert.equal(mount.querySelectorAll('tbody tr[data-compare-line-row]').length, 4);
    assert.match(mount.textContent, /S50C Plate/);

    controller.destroy();
});
