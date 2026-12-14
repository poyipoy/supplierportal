import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { bootGridRecordDetail, computeDetailPosition, splitRecordFields } from '../../resources/js/grid/record-detail-page.js';
import { getRecordDetailJob, putRecordDetailJob, updateRecordDetailIndex } from '../../resources/js/grid/record-detail-store.js';

function makeFakeElement(tag = 'div', attrs = {}, dataset = {}) {
    const listeners = new Map();
    const attrMap = new Map(Object.entries(attrs).map(([k, v]) => [k, String(v)]));
    const classSet = new Set();
    const el = {
        tagName: String(tag).toUpperCase(),
        children: [],
        dataset: { ...dataset },
        hidden: false,
        textContent: '',
        className: '',
        classList: {
            add: (...names) => names.forEach((n) => classSet.add(n)),
            remove: (...names) => names.forEach((n) => classSet.delete(n)),
            contains: (n) => classSet.has(n),
        },
        setAttribute(k, v) { attrMap.set(k, String(v)); },
        getAttribute(k) { return attrMap.has(k) ? attrMap.get(k) : null; },
        removeAttribute(k) { attrMap.delete(k); },
        toggleAttribute(k, force) {
            if (force) attrMap.set(k, '');
            else attrMap.delete(k);
        },
        appendChild(c) { this.children.push(c); return c; },
        append(...nodes) { nodes.forEach((n) => this.children.push(n)); },
        replaceChildren(...nodes) { this.children = [...nodes]; },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, []);
            listeners.get(type).push(fn);
        },
        dispatch(type, extra = {}) {
            const evt = {
                button: 0,
                ctrlKey: false,
                metaKey: false,
                shiftKey: false,
                altKey: false,
                defaultPrevented: false,
                preventDefault() { this.defaultPrevented = true; },
                ...extra,
            };
            for (const fn of listeners.get(type) || []) fn(evt);
            return evt;
        },
        closest() { return null; },
        focus() {},
    };
    return el;
}

function makeDetailEnv(entryPayload = null) {
    let seed = 1000;
    const storageMap = new Map();
    const docListeners = new Map();
    const win = {
        Map,
        Object,
        crypto: {
            getRandomValues(arr) {
                for (let i = 0; i < arr.length; i += 1) arr[i] = (seed += 7);
                return arr;
            },
        },
        sessionStorage: {
            getItem: (k) => (storageMap.has(k) ? storageMap.get(k) : null),
            setItem: (k, v) => storageMap.set(k, String(v)),
        },
        history: { back: () => {} },
    };
    win.top = win;
    win.self = win;

    const jobId = entryPayload ? putRecordDetailJob(win, entryPayload, { persistStandalone: true }) : 'invalidjobtoken0001';

    const loadingEl = makeFakeElement('div');
    const expiredEl = makeFakeElement('div');
    const bodyEl = makeFakeElement('div');
    const contextBarEl = makeFakeElement('aside');
    const titleEl = makeFakeElement('h1');
    const contextEl = makeFakeElement('span');
    const parentEl = makeFakeElement('span');
    const positionBoxEl = makeFakeElement('span');
    const counterEl = makeFakeElement('span', {}, { template: 'Record :current of :total' });
    const generalFieldsEl = makeFakeElement('dl');
    const secondaryGroupEl = makeFakeElement('section');
    const secondaryFieldsEl = makeFakeElement('dl');
    const columnsEl = makeFakeElement('div');
    const openFullBtn = makeFakeElement('a');
    const backBtn = makeFakeElement('button');
    const liveEl = makeFakeElement('div');
    const navBtns = ['first', 'previous', 'next', 'last'].map((dir) => makeFakeElement('button', {}, { recordDetailNav: dir }));

    const selectorMap = {
        '[data-record-detail-loading]': loadingEl,
        '[data-record-detail-expired]': expiredEl,
        '[data-record-detail-body]': bodyEl,
        '[data-record-detail-context-bar]': contextBarEl,
        '[data-record-detail-title]': titleEl,
        '[data-record-detail-context]': contextEl,
        '[data-record-detail-parent]': parentEl,
        '[data-record-detail-position-box]': positionBoxEl,
        '[data-record-detail-counter]': counterEl,
        '[data-record-detail-general-fields]': generalFieldsEl,
        '[data-record-detail-secondary-group]': secondaryGroupEl,
        '[data-record-detail-secondary-fields]': secondaryFieldsEl,
        '[data-record-detail-columns]': columnsEl,
        '[data-record-detail-open-full]': openFullBtn,
        '[data-record-detail-back]': backBtn,
        '[data-record-detail-live]': liveEl,
    };

    const host = makeFakeElement('div', {}, { recordJob: jobId });
    host.querySelector = (sel) => selectorMap[sel] || null;
    host.querySelectorAll = (sel) => (sel === '[data-record-detail-nav]' ? navBtns : []);

    const doc = {
        title: 'Record Detail - ADASI Portal',
        createElement: (tag) => makeFakeElement(tag),
        querySelector: (sel) => (sel === '[data-grid-record-detail]' ? host : null),
        addEventListener: (type, fn) => {
            if (!docListeners.has(type)) docListeners.set(type, []);
            docListeners.get(type).push(fn);
        },
        dispatch: (type, extra = {}) => {
            const evt = { ctrlKey: false, metaKey: false, altKey: false, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...extra };
            for (const fn of docListeners.get(type) || []) fn(evt);
            return evt;
        },
    };
    host.ownerDocument = doc;

    return {
        win,
        doc,
        host,
        jobId,
        els: { loadingEl, expiredEl, bodyEl, contextBarEl, titleEl, positionBoxEl, generalFieldsEl, secondaryFieldsEl, secondaryGroupEl, openFullBtn, navBtns },
    };
}

test('record-detail-store stores bounded jobs, rejects invalid IDs, and falls back to sessionStorage', () => {
    const env = makeDetailEnv(null);
    assert.equal(getRecordDetailJob(env.win, 'bad!'), null);

    const ids = [];
    for (let i = 0; i < 14; i += 1) {
        ids.push(putRecordDetailJob(env.win, {
            title: `Grid ${i}`,
            rows: [{ id: String(i), label: `Row ${i}`, fields: [{ id: 'code', label: 'Code', value: `R-${i}` }] }],
            currentIndex: 0,
        }, { persistStandalone: true }));
    }

    assert.equal(env.win.AdasiRecordDetails.size, 12, 'Map is capped at 12 LRU entries');
    // Oldest jobs still recover cleanly from sessionStorage when persisted for standalone tabs.
    assert.equal(getRecordDetailJob(env.win, ids[0]).title, 'Grid 0');

    const latestId = ids[ids.length - 1];
    updateRecordDetailIndex(env.win, latestId, 99);
    assert.equal(getRecordDetailJob(env.win, latestId).currentIndex, 0);
});

test('bootGridRecordDetail renders expired state cleanly when job is missing', () => {
    const env = makeDetailEnv(null);
    const result = bootGridRecordDetail(env.doc, env.win);
    assert.deepEqual(result, { isExpired: true });
    assert.equal(env.els.expiredEl.hidden, false);
    assert.equal(env.els.bodyEl.hidden, true);
    assert.equal(env.els.contextBarEl.hidden, true);
    assert.ok(env.els.navBtns.every((b) => b.getAttribute('aria-disabled') === 'true'));
});

test('bootGridRecordDetail renders 2-column fields and transitions First/Previous/Next/Last buttons', () => {
    const makeFields = (n) => [
        { id: 'f1', label: 'Number', value: `NUM-${n}` },
        { id: 'f2', label: 'Vendor', value: `Vendor ${n}` },
        { id: 'f3', label: 'Qty', value: `${n}`, numeric: true },
        { id: 'f4', label: 'Unit Price', value: `Rp ${n}0.000`, numeric: true },
        { id: 'f5', label: 'Total', value: `Rp ${n}00.000`, numeric: true },
    ];
    const env = makeDetailEnv({
        title: 'Overpayments',
        parentTitle: 'Supplier Overpayments',
        sourceUrl: '/finance/overpayments',
        rows: [
            { id: '1', label: 'INV-001', fields: makeFields(1), detailUrl: '/finance/invoices/aaa' },
            { id: '2', label: 'INV-002', fields: makeFields(2) },
        ],
        currentIndex: 0,
        serverWindow: { offset: 10, total: 25 },
    });

    assert.deepEqual(computeDetailPosition(0, 2, { offset: 10, total: 25 }), { current: 11, total: 25 });
    assert.equal(splitRecordFields(makeFields(1)).primary.length, 3);
    assert.equal(splitRecordFields(makeFields(1)).secondary.length, 2);

    const api = bootGridRecordDetail(env.doc, env.win);
    assert.equal(api.getIndex(), 0);
    assert.equal(env.els.contextBarEl.hidden, false);
    assert.equal(env.els.titleEl.textContent, 'INV-001');
    assert.equal(env.els.positionBoxEl.textContent, '11/25');
    assert.equal(env.els.generalFieldsEl.children.length, 3);
    assert.equal(env.els.secondaryFieldsEl.children.length, 2);
    assert.equal(env.els.openFullBtn.hidden, false);
    assert.equal(env.els.openFullBtn.getAttribute('href'), '/finance/invoices/aaa');
    assert.equal(env.els.navBtns[0].getAttribute('aria-disabled'), 'true');
    assert.equal(env.els.navBtns[1].getAttribute('aria-disabled'), 'true');
    assert.equal(env.els.navBtns[2].getAttribute('aria-disabled'), 'false');

    env.els.navBtns[2].dispatch('click');
    assert.equal(api.getIndex(), 1);
    assert.equal(env.els.titleEl.textContent, 'INV-002');
    assert.equal(env.els.positionBoxEl.textContent, '12/25');
    assert.equal(env.els.openFullBtn.hidden, true);
    assert.equal(env.els.navBtns[1].getAttribute('aria-disabled'), 'false');
    assert.equal(env.els.navBtns[2].getAttribute('aria-disabled'), 'true');

    env.doc.dispatch('keydown', { key: 'Home' });
    assert.equal(api.getIndex(), 0);
    assert.equal(env.els.titleEl.textContent, 'INV-001');
});

test('record detail rejects protocol-relative or cross-origin URLs and syncs active tab title to parent workspace shell', () => {
    const ORIGIN = 'http://adasi_portal_supplier.test';
    const synced = [];
    const env = makeDetailEnv({
        title: 'Overpayments',
        parentTitle: 'Supplier Overpayments',
        sourceUrl: 'https://evil.example/phish',
        rows: [
            { id: '1', label: 'INV-001', fields: [{ id: 'f1', label: 'No', value: '1' }], detailUrl: '//evil.example/hijack' },
            { id: '2', label: 'INV-002', fields: [{ id: 'f1', label: 'No', value: '2' }], detailUrl: '/finance/invoices/bbb' },
        ],
        currentIndex: 0,
    });

    assert.equal(getRecordDetailJob(env.win, env.jobId).sourceUrl, '');
    assert.equal(getRecordDetailJob(env.win, env.jobId).rows[0].detailUrl, null);

    env.win.location = { origin: ORIGIN, href: `${ORIGIN}/grid/record-detail/${env.jobId}?_embed=1` };
    env.win.parent = {
        location: { origin: ORIGIN },
        AdasiWorkspaceShell: {
            notifyEmbedNavigated: (frameWin, cleanUrl, title, mode) => synced.push({ frameWin, cleanUrl, title, mode }),
        },
    };
    env.win.top = env.win.parent;

    bootGridRecordDetail(env.doc, env.win);
    assert.equal(env.els.openFullBtn.hidden, true, 'protocol-relative detailUrl must stay blocked');
    assert.equal(synced.length, 1);
    assert.equal(synced[0].title, 'INV-001');
    assert.equal(synced[0].cleanUrl, `${ORIGIN}/grid/record-detail/${env.jobId}`);

    env.els.navBtns[2].dispatch('click');
    assert.equal(env.doc.title, 'INV-002 - ADASI Portal');
    assert.equal(synced.length, 2);
    assert.equal(synced[1].title, 'INV-002');
    assert.equal(synced[1].mode, 'replace');
    assert.equal(env.els.openFullBtn.hidden, false);
    assert.equal(env.els.openFullBtn.getAttribute('href'), '/finance/invoices/bbb');
});

test('record detail modules contain strictly zero innerHTML', () => {
    for (const file of ['resources/js/grid/record-detail-store.js', 'resources/js/grid/record-detail-page.js']) {
        const src = readFileSync(new URL(`../../${file}`, import.meta.url), 'utf8');
        const cleaned = src.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
        assert.equal(/\.innerHTML\b|outerHTML\b|insertAdjacentHTML/.test(cleaned), false, `${file} must never touch HTML sinks`);
    }
});
