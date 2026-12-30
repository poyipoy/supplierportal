import assert from 'node:assert/strict';
import test from 'node:test';
import {
    clearTextHighlights,
    highlightElementText,
    mountNegotiationAttachments,
    mountNegotiationSearch,
} from '../../resources/js/negotiation/search.js';

function createSearchDom() {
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
            this.value = '';
            this.type = '';
            this.href = '';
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
        get children() { return this.childNodes.filter((n) => n.nodeType === 1); }
        get textContent() {
            if (this.nodeType === 3) return this._text;
            if (this.childNodes.length === 0) return this._text;
            return this.childNodes.map((n) => n.textContent).join('');
        }
        set textContent(v) {
            this.childNodes = [];
            this._text = String(v ?? '');
        }
        setAttribute(k, v) {
            const s = String(v);
            this.attributes.set(k, s);
            if (k === 'class') this.className = s;
            if (k === 'type') this.type = s;
            if (k === 'href') this.href = s;
            if (k === 'hidden') this.hidden = true;
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                this.dataset[camel] = s;
            }
        }
        getAttribute(k) { return this.attributes.has(k) ? this.attributes.get(k) : null; }
        hasAttribute(k) { return k === 'hidden' ? this.hidden : this.attributes.has(k); }
        removeAttribute(k) { this.attributes.delete(k); if (k === 'hidden') this.hidden = false; }
        append(...nodes) {
            for (const raw of nodes) {
                const node = typeof raw === 'string' ? doc.createTextNode(raw) : raw;
                if (!node) continue;
                if (node.nodeType === 11) {
                    for (const child of [...node.childNodes]) this.append(child);
                    continue;
                }
                node.parentNode = this;
                this.childNodes.push(node);
            }
        }
        replaceChildren(...nodes) { this.childNodes = []; this._text = ''; this.append(...nodes); }
        replaceWith(...nodes) {
            if (!this.parentNode) return;
            const idx = this.parentNode.childNodes.indexOf(this);
            if (idx === -1) return;
            const flat = [];
            for (const raw of nodes) {
                const n = typeof raw === 'string' ? doc.createTextNode(raw) : raw;
                if (n.nodeType === 11) flat.push(...n.childNodes);
                else flat.push(n);
            }
            flat.forEach((n) => { n.parentNode = this.parentNode; });
            this.parentNode.childNodes.splice(idx, 1, ...flat);
            this.parentNode = null;
        }
        normalize() {
            const merged = [];
            for (const child of this.childNodes) {
                if (child.nodeType === 3 && merged.length && merged[merged.length - 1].nodeType === 3) {
                    merged[merged.length - 1]._text += child._text;
                } else {
                    merged.push(child);
                }
            }
            this.childNodes = merged;
        }
        addEventListener(type, fn) {
            if (!this.listeners.has(type)) this.listeners.set(type, new Set());
            this.listeners.get(type).add(fn);
        }
        removeEventListener(type, fn) { this.listeners.get(type)?.delete(fn); }
        dispatchEvent(evt) {
            const event = { target: this, currentTarget: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...evt };
            for (const fn of [...(this.listeners.get(event.type) || [])]) fn(event);
            return !event.defaultPrevented;
        }
        click() { this.dispatchEvent({ type: 'click' }); }
        focus() { doc.activeElement = this; }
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
                    if (!this.hasAttribute(k)) return false;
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
        querySelector(sel) { return this.querySelectorAll(sel)[0] ?? null; }
    }

    const doc = {
        baseURI: 'https://portal.example.test/purchasing/conversations/conv1',
        activeElement: null,
        createElement: (tag) => new MockNode(1, tag),
        createTextNode: (text) => {
            const n = new MockNode(3);
            n._text = String(text ?? '');
            return n;
        },
        createDocumentFragment: () => new MockNode(11),
        createTreeWalker: (root) => {
            const textNodes = [];
            const walk = (node) => {
                for (const child of node.childNodes) {
                    if (child.nodeType === 3) textNodes.push(child);
                    else walk(child);
                }
            };
            walk(root);
            let idx = 0;
            return { nextNode: () => (idx < textNodes.length ? textNodes[idx++] : null) };
        },
    };
    return doc;
}

test('highlightElementText wraps XSS strings inside safe DOM <mark> elements with zero HTML parsing', () => {
    const doc = createSearchDom();
    const para = doc.createElement('p');
    para.append(doc.createTextNode('Payload <img onerror=alert(1)> matched here'));

    const hits = highlightElementText(para, '<img onerror=alert(1)>', doc);
    assert.equal(hits, 1);
    const marks = para.querySelectorAll('mark');
    assert.equal(marks.length, 1);
    assert.equal(marks[0].textContent, '<img onerror=alert(1)>');
    assert.equal(para.querySelectorAll('img').length, 0, 'Must never parse XSS string as HTML');
    assert.equal(para.textContent, 'Payload <img onerror=alert(1)> matched here');

    clearTextHighlights(para);
    assert.equal(para.querySelectorAll('mark').length, 0);
    assert.equal(para.textContent, 'Payload <img onerror=alert(1)> matched here');
});

test('mountNegotiationSearch debounces, aborts stale searches, navigates hits across cursors, respects 429 Retry-After, and keeps keyword out of URL', async () => {
    const doc = createSearchDom();
    const mount = doc.createElement('div');
    const timers = [];
    let now = 1000;
    const clock = {
        now: () => now,
        setTimeout: (fn, ms) => {
            const entry = { fn, ms, cancelled: false };
            timers.push(entry);
            return entry;
        },
        clearTimeout: (entry) => { if (entry) entry.cancelled = true; },
    };
    const historyCalls = [];
    const windowObj = {
        location: { href: 'https://portal.example.test/purchasing/conversations/conv1' },
        history: { replaceState: (...args) => historyCalls.push(args) },
    };

    const aborted = [];
    const jumped = [];
    const fetchUrls = [];
    let respond429 = false;

    const fetchImpl = async (url, init = {}) => {
        fetchUrls.push(String(url));
        if (init.signal) {
            init.signal.addEventListener('abort', () => aborted.push(String(url)));
        }
        if (respond429) {
            return {
                ok: false,
                status: 429,
                headers: { get: (h) => (h.toLowerCase() === 'retry-after' ? '5' : null) },
                json: async () => ({ message: 'Too many requests' }),
            };
        }
        const u = new URL(url, 'https://portal.example.test/');
        const cursor = u.searchParams.get('cursor');
        if (!cursor) {
            return {
                ok: true,
                status: 200,
                headers: { get: () => null },
                json: async () => ({
                    messages: [{ id: 50, body: 'SKD11 offer' }, { id: 40, body: 'SKD11 note' }],
                    total: 3,
                    has_more: true,
                    next_cursor: 40,
                }),
            };
        }
        return {
            ok: true,
            status: 200,
            headers: { get: () => null },
            json: async () => ({
                messages: [{ id: 12, body: 'SKD11 initial' }],
                total: 3,
                has_more: false,
                next_cursor: null,
            }),
        };
    };

    const ctrl = mountNegotiationSearch(mount, {
        searchUrl: '/conversations/conv1/messages/search',
        fetchImpl,
        clock,
        windowObj,
        documentObj: doc,
        onJumpToMessage: async (msgId) => { jumped.push(msgId); },
    });

    const input = mount.querySelector('input[type="search"]');
    input.value = 'SK';
    input.dispatchEvent({ type: 'input' });
    input.value = 'SKD11';
    input.dispatchEvent({ type: 'input' });

    // Only the latest 300ms debounce timer should remain active.
    assert.equal(timers[0].cancelled, true);
    assert.equal(timers[1].ms, 300);
    await timers[1].fn();

    assert.equal(historyCalls.length, 0, 'Search keyword must never be written to page URL');
    assert.equal(fetchUrls.length, 1);
    assert.match(mount.querySelector('[data-neg-search-count]').textContent, /1\s*\/\s*3/);
    assert.deepEqual(jumped, [50]);

    // Step Next -> 40 -> Step Next triggers cursor page load -> 12.
    const nextBtn = mount.querySelector('[data-neg-search-next]');
    nextBtn.click();
    await new Promise((r) => setTimeout(r, 5));
    assert.deepEqual(jumped, [50, 40]);

    nextBtn.click();
    await new Promise((r) => setTimeout(r, 10));
    assert.deepEqual(jumped, [50, 40, 12]);
    assert.match(fetchUrls[1], /cursor=40/);

    // Trigger 429 Retry-After=5s: next search before cooldown expires is suppressed.
    respond429 = true;
    input.value = 'rate-limit';
    input.dispatchEvent({ type: 'input' });
    await timers[timers.length - 1].fn();
    assert.match(mount.querySelector('[data-neg-search-status]').textContent, /5/);

    const callsAfter429 = fetchUrls.length;
    input.value = 'too-soon';
    input.dispatchEvent({ type: 'input' });
    await timers[timers.length - 1].fn();
    assert.equal(fetchUrls.length, callsAfter429, 'Must honor Retry-After cooldown before firing another request');

    // Once cooldown passes, requests resume.
    now += 6000;
    respond429 = false;
    input.value = 'allowed';
    input.dispatchEvent({ type: 'input' });
    await timers[timers.length - 1].fn();
    assert.equal(fetchUrls.length, callsAfter429 + 1);

    ctrl.destroy();
});

test('mountNegotiationAttachments renders safe download links, format-checked label, and jumps to message position', async () => {
    const doc = createSearchDom();
    const mount = doc.createElement('div');
    let jumpedMessageId = null;

    const ctrl = mountNegotiationAttachments(mount, {
        attachmentsUrl: '/conversations/conv1/attachments',
        documentObj: doc,
        onJumpToMessage: (id) => { jumpedMessageId = id; },
        fetchImpl: async () => ({
            ok: true,
            status: 200,
            json: async () => ({
                attachments: [
                    {
                        id: 'att-1',
                        name: 'quote-sheet.pdf',
                        type: 'application/pdf',
                        size: 20480,
                        sender: 'Supplier User',
                        created_at: '2026-12-18T02:00:00Z',
                        created_at_display: 'Fri, 18/12/2026, 09:00 WIB',
                        message_id: 77,
                        url: '/attachments/att-1',
                        format_checked: true,
                    },
                    {
                        id: 'att-bad',
                        name: 'evil.pdf',
                        type: 'application/pdf',
                        size: 1024,
                        sender: 'Bad',
                        created_at: '2026-12-18T02:01:00Z',
                        message_id: 78,
                        url: 'javascript:alert(1)',
                        format_checked: false,
                    },
                ],
                has_more: false,
                next_cursor: null,
            }),
        }),
    });

    await ctrl.load();
    const links = mount.querySelectorAll('a[data-neg-att-download]');
    assert.equal(links.length, 1, 'Unsafe javascript: URL must be rejected');
    assert.match(links[0].href, /\/attachments\/att-1$/);
    assert.equal(links[0].classList.contains('ui-data-action'), true);
    assert.equal(links[0].classList.contains('ui-data-action--primary'), true);
    assert.equal(links[0].getAttribute('aria-label'), 'Download: quote-sheet.pdf');
    assert.match(mount.textContent, /File format inspected/i);
    assert.match(mount.textContent, /Fri, 18\/12\/2026, 09:00 WIB/);
    assert.doesNotMatch(mount.textContent, /2026-12-18T02:00:00Z/, 'Must render localized created_at_display instead of raw ISO');
    assert.doesNotMatch(mount.textContent, /virus[- ]?free/i);

    const actionsTh = mount.querySelector('th.neg-att__actions-col');
    assert.ok(actionsTh);
    assert.equal(actionsTh.getAttribute('scope'), 'col');
    assert.equal(actionsTh.classList.contains('tw:text-right'), true);

    // <td> must remain a table-cell (.neg-att__actions-cell) wrapping an inner .neg-att__actions flex container.
    const actionsTd = mount.querySelector('td.neg-att__actions-cell');
    assert.ok(actionsTd);
    assert.equal(actionsTd.classList.contains('neg-att__actions'), false, 'Do not apply display:flex .neg-att__actions directly to <td>');
    assert.ok(actionsTd.querySelector('div.neg-att__actions'));

    const jumpBtn = mount.querySelector('[data-neg-att-jump]');
    assert.ok(jumpBtn);
    assert.equal(jumpBtn.classList.contains('ui-data-action'), true);
    assert.equal(jumpBtn.getAttribute('aria-label'), 'View in conversation: quote-sheet.pdf');
    jumpBtn.click();
    assert.equal(jumpedMessageId, 77);

    ctrl.destroy();
});

test('search preserves input focus during debounce and stepping, handles IME-safe Enter/Shift+Enter/Escape, and clears highlights cleanly', async () => {
    const doc = createSearchDom();
    const mount = doc.createElement('div');
    const timers = [];
    const clock = {
        now: () => 5000,
        setTimeout: (fn, ms) => {
            const entry = { fn, ms, cancelled: false };
            timers.push(entry);
            return entry;
        },
        clearTimeout: (entry) => { if (entry) entry.cancelled = true; },
    };

    const jumps = [];
    const queries = [];
    let fetchCount = 0;

    const ctrl = mountNegotiationSearch(mount, {
        searchUrl: '/conversations/conv1/messages/search',
        clock,
        documentObj: doc,
        onQueryApplied: (q) => queries.push(q),
        onJumpToMessage: async (msgId, _msg, _q, opts) => {
            jumps.push({ msgId, focusMessage: opts?.focusMessage });
        },
        fetchImpl: async () => {
            fetchCount += 1;
            return {
                ok: true,
                status: 200,
                headers: { get: () => null },
                json: async () => ({
                    messages: [{ id: 50, body: 'test one' }, { id: 40, body: 'test two' }],
                    total: 2,
                    has_more: false,
                    next_cursor: null,
                }),
            };
        },
    });

    const input = mount.querySelector('[data-neg-search-input]');
    input.focus();
    assert.equal(doc.activeElement, input);

    input.value = 'test';
    input.dispatchEvent({ type: 'input' });
    await timers[timers.length - 1].fn();

    assert.equal(fetchCount, 1);
    assert.deepEqual(jumps, [{ msgId: 50, focusMessage: false }]);
    assert.equal(doc.activeElement, input, 'Debounced search must never steal focus from search input');

    // IME composition Enter must not trigger stepping or re-fetching.
    input.dispatchEvent({ type: 'keydown', key: 'Enter', isComposing: true, keyCode: 13 });
    input.dispatchEvent({ type: 'keydown', key: 'Enter', isComposing: false, keyCode: 229 });
    assert.equal(jumps.length, 1);
    assert.equal(fetchCount, 1);

    // Enter with unchanged query advances to next hit without re-fetching.
    input.dispatchEvent({ type: 'keydown', key: 'Enter', shiftKey: false, isComposing: false, keyCode: 13 });
    await new Promise((r) => setTimeout(r, 5));
    assert.equal(fetchCount, 1);
    assert.deepEqual(jumps[1], { msgId: 40, focusMessage: false });
    assert.equal(doc.activeElement, input);

    // Shift+Enter steps back to previous hit without losing focus.
    input.dispatchEvent({ type: 'keydown', key: 'Enter', shiftKey: true, isComposing: false, keyCode: 13 });
    await new Promise((r) => setTimeout(r, 5));
    assert.deepEqual(jumps[2], { msgId: 50, focusMessage: false });
    assert.equal(doc.activeElement, input);

    // Escape clears search query & highlights while retaining focus in the input.
    input.dispatchEvent({ type: 'keydown', key: 'Escape' });
    assert.equal(input.value, '');
    assert.equal(mount.querySelector('[data-neg-search-count]').textContent, '');
    assert.equal(queries[queries.length - 1], '');
    assert.equal(doc.activeElement, input);

    ctrl.destroy();
});

test('mountNegotiationAttachments displays error and retry state on failure and requests explicit focusMessage on jump', async () => {
    const doc = createSearchDom();
    const mount = doc.createElement('div');
    const jumpCalls = [];
    let failOnce = true;

    const ctrl = mountNegotiationAttachments(mount, {
        attachmentsUrl: '/conversations/conv1/attachments',
        documentObj: doc,
        onJumpToMessage: (id, opts) => { jumpCalls.push({ id, opts }); },
        fetchImpl: async () => {
            if (failOnce) {
                failOnce = false;
                return { ok: false, status: 500, json: async () => ({}) };
            }
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    attachments: [{
                        id: 'att-9',
                        name: 'drawing.pdf',
                        type: 'application/pdf',
                        size: 4096,
                        sender: 'Buyer',
                        created_at: '2026-12-18T02:00:00Z',
                        message_id: 91,
                        url: '/attachments/att-9',
                        format_checked: true,
                    }],
                    has_more: false,
                    next_cursor: null,
                }),
            };
        },
    });

    await ctrl.load();
    const stateEl = mount.querySelector('[data-neg-att-state]');
    assert.ok(stateEl && !stateEl.hidden);
    assert.equal(stateEl.getAttribute('role'), 'alert');
    const retryBtn = mount.querySelector('[data-neg-att-retry]');
    assert.ok(retryBtn, 'Failed attachments load must expose an inline Retry button');

    retryBtn.click();
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(stateEl.hidden, true);

    const jumpBtn = mount.querySelector('[data-neg-att-jump]');
    assert.ok(jumpBtn);
    jumpBtn.click();
    assert.deepEqual(jumpCalls, [{ id: 91, opts: { focusMessage: true } }]);

    ctrl.destroy();
});
