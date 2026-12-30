import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFile } from 'node:fs/promises';
import {
    normalizeTargetLocale,
    applySegmentedButtonState,
    morphDomTree,
    bootLocaleSwitcher,
} from '../../resources/js/locale-switcher.js';

function makeClassList(initial = []) {
    const set = new Set(initial);
    return {
        add: (...tokens) => tokens.forEach((t) => set.add(t)),
        remove: (...tokens) => tokens.forEach((t) => set.delete(t)),
        contains: (token) => set.has(token),
        toggle: (token, force) => {
            const shouldAdd = force === undefined ? !set.has(token) : Boolean(force);
            if (shouldAdd) set.add(token);
            else set.delete(token);
            return shouldAdd;
        },
        toArray: () => [...set],
    };
}

function makeTextNode(text) {
    return {
        nodeType: 3,
        nodeValue: text,
        get textContent() {
            return this.nodeValue;
        },
        set textContent(val) {
            this.nodeValue = val;
        },
    };
}

function makeElement(tagName, { attrs = {}, classes = [], children = [], dataset = {}, value = '', checked = false, files = null } = {}) {
    const attrMap = new Map(Object.entries(attrs).map(([k, v]) => [k, String(v)]));
    const el = {
        nodeType: 1,
        tagName: tagName.toUpperCase(),
        dataset: { ...dataset },
        classList: makeClassList(classes),
        childNodes: children,
        value,
        checked,
        files,
        disabled: attrMap.has('disabled'),
        focused: false,
        focus() {
            this.focused = true;
        },
        getAttribute(name) {
            return attrMap.has(name) ? attrMap.get(name) : null;
        },
        setAttribute(name, val) {
            attrMap.set(name, String(val));
            if (name === 'disabled') this.disabled = true;
        },
        removeAttribute(name) {
            attrMap.delete(name);
            if (name === 'disabled') this.disabled = false;
        },
        hasAttribute(name) {
            return attrMap.has(name);
        },
        matches(selector) {
            if (selector.includes(',')) {
                return selector.split(',').some((s) => this.matches(s.trim()));
            }
            if (selector === '[data-locale-ignore]') return attrMap.has('data-locale-ignore') || Boolean(this.dataset.localeIgnore);
            if (selector === '.lang-toggle-track') return this.classList.contains('lang-toggle-track');
            if (selector === '.lang-pill-btn') return this.classList.contains('lang-pill-btn');
            return this.tagName.toLowerCase() === selector.toLowerCase();
        },
        get textContent() {
            return this.childNodes.map((c) => c.textContent ?? c.nodeValue ?? '').join('');
        },
        set textContent(val) {
            this.childNodes = [makeTextNode(String(val))];
        },
        querySelectorAll(selector) {
            const results = [];
            const visit = (node) => {
                if (!node || node.nodeType !== 1) return;
                if (selector === '.lang-toggle-track' && node.classList?.contains('lang-toggle-track')) results.push(node);
                if (selector === '.lang-pill-btn' && node.classList?.contains('lang-pill-btn')) results.push(node);
                if (selector === 'option' && node.tagName === 'OPTION') results.push(node);
                if (selector === 'select' && node.tagName === 'SELECT') results.push(node);
                (node.childNodes || []).forEach(visit);
            };
            visit(this);
            return results;
        },
        querySelector(selector) {
            return this.querySelectorAll(selector)[0] ?? null;
        },
    };
    return el;
}

test('normalizeTargetLocale strictly allowlists id and en', () => {
    assert.equal(normalizeTargetLocale('id'), 'id');
    assert.equal(normalizeTargetLocale('ID'), 'id');
    assert.equal(normalizeTargetLocale('en'), 'en');
    assert.equal(normalizeTargetLocale('EN'), 'en');
    assert.equal(normalizeTargetLocale('fr'), 'en');
    assert.equal(normalizeTargetLocale('<script>'), 'en');
    assert.equal(normalizeTargetLocale(null), 'en');
    assert.equal(normalizeTargetLocale(undefined), 'en');
});

test('adasi-i18n runtime supports hot-swapping dictionary payload without losing function references', async () => {
    const scriptText = await readFile(new URL('../../public/assets/js/adasi-i18n.js', import.meta.url), 'utf8');
    const scriptNode = {
        textContent: JSON.stringify({
            locale: 'en',
            messages: {
                'js.toast.completed': 'Completed',
                'js.notification.unread_count': { zero: 'No unread', one: ':count unread item', other: ':count unread items' },
            },
        }),
    };
    const windowRef = {};
    const documentRef = {
        getElementById: (id) => (id === 'adasi-i18n' ? scriptNode : null),
    };

    vm.runInNewContext(scriptText, { window: windowRef, document: documentRef });

    const { t, choice } = windowRef.AdasiI18n;
    assert.equal(windowRef.AdasiI18n.locale, 'en');
    assert.equal(t('js.toast.completed'), 'Completed');
    assert.equal(choice('js.notification.unread_count', 2), '2 unread items');

    windowRef.AdasiI18n.setPayload({
        locale: 'id',
        messages: {
            'js.toast.completed': 'Selesai',
            'js.notification.unread_count': { zero: 'Tidak ada', one: ':count belum dibaca', other: ':count belum dibaca' },
        },
    });

    assert.equal(windowRef.AdasiI18n.locale, 'id');
    assert.equal(t('js.toast.completed'), 'Selesai');
    assert.equal(choice('js.notification.unread_count', 2), '2 belum dibaca');
    assert.equal(JSON.parse(scriptNode.textContent).locale, 'id');
});

test('applySegmentedButtonState switches active pill classes, aria-pressed, aria-disabled, aria-busy, and keeps pills focusable', () => {
    const btnId = makeElement('button', {
        attrs: { value: 'id', 'aria-pressed': 'false', 'aria-disabled': 'false' },
        classes: ['lang-pill-btn', 'tw:border-transparent', 'tw:text-on-surface-variant'],
        dataset: { localeOption: 'id' },
    });
    const btnEn = makeElement('button', {
        attrs: { value: 'en', 'aria-pressed': 'true', 'aria-disabled': 'true', disabled: 'disabled' },
        classes: ['lang-pill-btn', 'is-active', 'tw:bg-surface', 'tw:text-primary', 'tw:font-bold', 'tw:border', 'tw:border-outline'],
        dataset: { localeOption: 'en' },
    });
    const track = makeElement('form', {
        classes: ['lang-toggle-track'],
        children: [btnId, btnEn],
    });
    const root = makeElement('div', { children: [track] });

    applySegmentedButtonState(root, 'id', true);
    assert.equal(track.getAttribute('aria-busy'), 'true');
    assert.equal(btnId.classList.contains('is-active'), true);
    assert.equal(btnId.getAttribute('aria-pressed'), 'true');
    assert.equal(btnId.getAttribute('aria-disabled'), 'true');
    assert.equal(btnId.disabled, false, 'active pill stays focusable (no native disabled)');
    assert.equal(btnEn.classList.contains('is-active'), false);
    assert.equal(btnEn.getAttribute('aria-pressed'), 'false');
    assert.equal(btnEn.getAttribute('aria-disabled'), 'false');
    assert.equal(btnEn.disabled, false, 'inactive pill remains clickable during busy for rapid toggle cancellation');

    applySegmentedButtonState(root, 'id', false);
    assert.equal(track.getAttribute('aria-busy'), null);
    assert.equal(btnId.getAttribute('aria-disabled'), 'true');
    assert.equal(btnEn.getAttribute('aria-disabled'), 'false');
    assert.equal(btnId.disabled, false);
    assert.equal(btnEn.disabled, false);
});

test('morphDomTree updates server text and translated attributes while preserving live input values and file selections', () => {
    const fileStub = { name: 'nib.pdf', size: 10240 };
    const liveTitle = makeElement('h2', { children: [makeTextNode('Account & Company Profile')] });
    const liveTextInput = makeElement('input', {
        attrs: { type: 'text', name: 'company_name', placeholder: 'Enter company name', 'aria-label': 'Company Name' },
        value: 'PT Maju Jaya',
    });
    const liveFileInput = makeElement('input', {
        attrs: { type: 'file', name: 'nib_file', 'aria-label': 'Upload NIB' },
        files: [fileStub],
    });
    const liveOpt1 = makeElement('option', { attrs: { value: 'general' }, children: [makeTextNode('General')] });
    const liveOpt2 = makeElement('option', { attrs: { value: 'raw_material' }, children: [makeTextNode('Raw Material')] });
    const liveSelect = makeElement('select', {
        attrs: { name: 'category', 'aria-label': 'Vendor Category' },
        value: 'raw_material',
        children: [liveOpt1, liveOpt2],
    });
    const liveRoot = makeElement('main', {
        children: [liveTitle, liveTextInput, liveFileInput, liveSelect],
    });

    const serverTitle = makeElement('h2', { children: [makeTextNode('Akun & Profil Perusahaan')] });
    const serverTextInput = makeElement('input', {
        attrs: { type: 'text', name: 'company_name', placeholder: 'Masukkan nama perusahaan', 'aria-label': 'Nama Perusahaan' },
        value: '',
    });
    const serverFileInput = makeElement('input', {
        attrs: { type: 'file', name: 'nib_file', 'aria-label': 'Unggah NIB' },
        files: [],
    });
    const serverOpt1 = makeElement('option', { attrs: { value: 'general' }, children: [makeTextNode('Umum')] });
    const serverOpt2 = makeElement('option', { attrs: { value: 'raw_material' }, children: [makeTextNode('Bahan Baku')] });
    const serverSelect = makeElement('select', {
        attrs: { name: 'category', 'aria-label': 'Kategori Vendor' },
        value: 'general',
        children: [serverOpt1, serverOpt2],
    });
    const serverRoot = makeElement('main', {
        children: [serverTitle, serverTextInput, serverFileInput, serverSelect],
    });

    morphDomTree(liveRoot, serverRoot);

    // Text and translated attributes updated to Indonesian
    assert.equal(liveTitle.textContent, 'Akun & Profil Perusahaan');
    assert.equal(liveTextInput.getAttribute('placeholder'), 'Masukkan nama perusahaan');
    assert.equal(liveTextInput.getAttribute('aria-label'), 'Nama Perusahaan');
    assert.equal(liveFileInput.getAttribute('aria-label'), 'Unggah NIB');
    assert.equal(liveSelect.getAttribute('aria-label'), 'Kategori Vendor');
    assert.equal(liveOpt1.textContent, 'Umum');
    assert.equal(liveOpt2.textContent, 'Bahan Baku');

    // User-entered values and selected files are 100% preserved
    assert.equal(liveTextInput.value, 'PT Maju Jaya');
    assert.deepEqual(liveFileInput.files, [fileStub]);
    assert.equal(liveSelect.value, 'raw_material');
});

test('morphDomTree updates enhanced select options without replacing the control or its selected value', () => {
    const option = makeElement('option', { attrs: { value: 'PT' }, children: [makeTextNode('PT (Limited Liability Company)')] });
    const select = makeElement('select', { attrs: { id: 'legal_form' }, value: 'PT', children: [option] });
    const trigger = makeElement('button');
    const wrapper = makeElement('span', { attrs: { 'data-adasi-select': '' }, children: [select, trigger] });
    const live = makeElement('div', { children: [wrapper] });
    const server = makeElement('div', { children: [makeElement('select', {
        attrs: { id: 'legal_form' },
        children: [makeElement('option', { attrs: { value: 'PT' }, children: [makeTextNode('PT (Perseroan Terbatas)')] })],
    })] });

    morphDomTree(live, server);

    assert.equal(option.textContent, 'PT (Perseroan Terbatas)');
    assert.equal(select.value, 'PT');
    assert.equal(live.childNodes[0], wrapper);
    assert.equal(wrapper.childNodes[1], trigger);
});

test('prepared localization paints labels before the preference request completes and rolls back on failure', async () => {
    const heading = makeTextNode('Purchase Orders');
    const input = makeElement('input', { value: 'draft data' });
    const liveRegion = makeElement('main', { children: [heading, input] });
    const serverRegion = makeElement('main', { children: [makeTextNode('Pesanan Pembelian'), makeElement('input')] });
    const localizedDocument = {
        documentElement: { lang: 'id' },
        querySelector: (selector) => selector === '#main-content' ? serverRegion : null,
    };
    const doc = {
        documentElement: { lang: 'en', dataset: { localePreview: 'true' } },
        querySelector: (selector) => selector === '#main-content' ? liveRegion : null,
        querySelectorAll: () => [],
    };
    const requests = [];
    let resolvePost;
    const win = {
        location: { href: 'https://portal.example.test/orders', origin: 'https://portal.example.test', pathname: '/orders' },
        DOMParser: class { parseFromString() { return localizedDocument; } },
        fetch: async (_url, init) => {
            requests.push(init.method || 'GET');
            if (init.method === 'POST') return new Promise((resolve) => { resolvePost = resolve; });
            return { ok: true, headers: { get: () => 'id' }, text: async () => '<html lang="id"></html>' };
        },
    };
    const switcher = bootLocaleSwitcher(win, doc);
    assert.ok(await switcher.prepareLocale('id'));
    const switching = switcher.switchLocale('id');
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(heading.nodeValue, 'Pesanan Pembelian');
    assert.equal(input.value, 'draft data');
    assert.deepEqual(requests, ['GET', 'POST']);
    resolvePost({ ok: false, status: 500 });
    assert.equal(await switching, false);
    assert.equal(heading.nodeValue, 'Purchase Orders');
    assert.equal(input.value, 'draft data');

    await switcher.prepareLocale('id');
    const confirmed = switcher.switchLocale('id');
    await new Promise((resolve) => setImmediate(resolve));
    resolvePost({ ok: true, json: async () => ({ locale: 'id' }) });
    assert.equal(await confirmed, true);
    const reverse = switcher.switchLocale('en');
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(heading.nodeValue, 'Purchase Orders', 'rapid reverse must paint without waiting for another preview');
    resolvePost({ ok: false, status: 500 });
    assert.equal(await reverse, false);
    assert.equal(heading.nodeValue, 'Pesanan Pembelian', 'failed reverse must restore the last confirmed visual locale');
});

test('bootLocaleSwitcher rolls back optimistic pill state and shows toast error when POST /locale fails', async () => {
    const btnId = makeElement('button', {
        attrs: { value: 'id', 'aria-pressed': 'false' },
        classes: ['lang-pill-btn'],
        dataset: { localeOption: 'id' },
    });
    const btnEn = makeElement('button', {
        attrs: { value: 'en', 'aria-pressed': 'true', disabled: 'disabled' },
        classes: ['lang-pill-btn', 'is-active'],
        dataset: { localeOption: 'en' },
    });
    const track = makeElement('form', {
        attrs: { action: 'https://portal.example.test/locale', method: 'POST', 'data-locale-switcher': '' },
        classes: ['lang-toggle-track'],
        children: [btnId, btnEn],
    });

    const toasts = [];
    const doc = Object.assign(new EventTarget(), {
        documentElement: { lang: 'en' },
        title: 'Dashboard',
        querySelector: (sel) => {
            if (sel === 'meta[name="csrf-token"]') return { content: 'csrf-123' };
            if (sel === 'form[data-locale-switcher]') return track;
            return null;
        },
        querySelectorAll: (sel) => {
            if (sel === '.lang-toggle-track') return [track];
            if (sel === '.lang-pill-btn') return [btnId, btnEn];
            return [];
        },
    });
    const win = Object.assign(new EventTarget(), {
        location: {
            href: 'https://portal.example.test/purchasing/dashboard',
            origin: 'https://portal.example.test',
            pathname: '/purchasing/dashboard',
            search: '',
        },
        fetch: async () => ({ ok: false, status: 500, json: async () => ({}) }),
        AdasiToast: { error: (msg) => toasts.push(msg) },
        AdasiI18n: { locale: 'en', t: (k) => k },
    });

    const switcher = bootLocaleSwitcher(win, doc);
    const result = await switcher.switchLocale('id');

    assert.equal(result, false);
    assert.equal(doc.documentElement.lang, 'en');
    assert.equal(btnEn.classList.contains('is-active'), true, 'rolled back to EN');
    assert.equal(btnId.classList.contains('is-active'), false);
    assert.equal(track.getAttribute('aria-busy'), null);
    assert.equal(toasts.length, 1);
});

test('bootLocaleSwitcher completes full server-side switch, morphs DOM regions, invalidates caches, and emits adasi:locale-changed', async () => {
    const btnId = makeElement('button', {
        attrs: { value: 'id', 'aria-pressed': 'false' },
        classes: ['lang-pill-btn'],
        dataset: { localeOption: 'id' },
    });
    const btnEn = makeElement('button', {
        attrs: { value: 'en', 'aria-pressed': 'true', disabled: 'disabled' },
        classes: ['lang-pill-btn', 'is-active'],
        dataset: { localeOption: 'en' },
    });
    const track = makeElement('form', {
        attrs: { action: 'https://portal.example.test/locale', method: 'POST', 'data-locale-switcher': '' },
        classes: ['lang-toggle-track'],
        children: [btnId, btnEn],
    });

    const liveHeading = makeElement('h1', { children: [makeTextNode('Purchase Orders')] });
    const liveMain = makeElement('main', { attrs: { id: 'main-content' }, children: [liveHeading] });
    const serverHeading = makeElement('h1', { children: [makeTextNode('Pesanan Pembelian')] });
    const serverMain = makeElement('main', { attrs: { id: 'main-content' }, children: [serverHeading] });

    let cacheInvalidated = false;
    let snapshotReset = false;
    let i18nUpdated = null;
    const events = [];

    const doc = Object.assign(new EventTarget(), {
        documentElement: { lang: 'en' },
        title: 'Purchase Orders - ADASI',
        querySelector: (sel) => {
            if (sel === 'meta[name="csrf-token"]') return { content: 'csrf-456' };
            if (sel === 'form[data-locale-switcher]') return track;
            if (sel === '#main-content') return liveMain;
            if (sel.includes('.lang-pill-btn[data-locale-option="id"]')) return btnId;
            return null;
        },
        querySelectorAll: (sel) => {
            if (sel === '.lang-toggle-track') return [track];
            if (sel === '.lang-pill-btn') return [btnId, btnEn];
            return [];
        },
    });

    const win = Object.assign(new EventTarget(), {
        CustomEvent: class {
            constructor(type, init) {
                this.type = type;
                this.detail = init?.detail;
            }
        },
        DOMParser: class {
            parseFromString() {
                return {
                    title: 'Pesanan Pembelian - ADASI',
                    querySelector: (sel) => (sel === '#main-content' ? serverMain : null),
                };
            }
        },
        location: {
            href: 'https://portal.example.test/purchasing/orders',
            origin: 'https://portal.example.test',
            pathname: '/purchasing/orders',
            search: '',
        },
        fetch: async (url, init) => {
            if (init?.method === 'POST') {
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        status: 'success',
                        locale: 'id',
                        i18n: { locale: 'id', messages: { 'js.toast.completed': 'Selesai' } },
                        datatables: { search: 'Cari:' },
                        session_copy: { restored: 'Dipulihkan', failed: 'Gagal' },
                    }),
                };
            }
            return {
                ok: true,
                status: 200,
                url: 'https://portal.example.test/purchasing/orders',
                text: async () => '<html></html>',
            };
        },
        AdasiI18n: {
            locale: 'en',
            t: (k) => k,
            setPayload: (p) => { i18nUpdated = p; },
        },
        AdasiServerTabs: {
            invalidateCache: () => { cacheInvalidated = true; },
        },
        AdasiUnsaved: {
            isDirty: () => false,
            resetSnapshot: () => { snapshotReset = true; },
        },
        AdasiSession: {
            copy: { restored: 'Restored', failed: 'Failed' },
        },
    });
    win.dispatchEvent = (evt) => events.push(evt);

    const switcher = bootLocaleSwitcher(win, doc);
    const ok = await switcher.switchLocale('id', { triggerElement: btnId });

    assert.equal(ok, true);
    assert.equal(doc.documentElement.lang, 'id');
    assert.equal(doc.title, 'Pesanan Pembelian - ADASI');
    assert.equal(liveHeading.textContent, 'Pesanan Pembelian');
    assert.equal(cacheInvalidated, true);
    assert.equal(snapshotReset, true);
    assert.equal(i18nUpdated?.locale, 'id');
    assert.equal(win.AdasiSession.copy.restored, 'Dipulihkan');
    assert.equal(btnId.classList.contains('is-active'), true);
    assert.equal(btnId.focused, true);
    assert.equal(events.length, 1);
    assert.equal(events[0].type, 'adasi:locale-changed');
    assert.equal(events[0].detail.locale, 'id');
});

test('syncLocaleInPlace morphs .workspace-sessionbar chrome while leaving data-locale-ignore sessionlist intact', async () => {
    const shortcutsText = makeElement('span', {
        classes: ['workspace-session__label'],
        children: [makeTextNode('Shortcuts')],
    });
    const liveDynamicTabText = makeElement('span', {
        classes: ['workspace-session__label'],
        children: [makeTextNode('DYNAMIC-KEEP')],
    });
    const liveTablist = makeElement('div', {
        attrs: { 'data-workspace-sessionlist': '', 'data-locale-ignore': '' },
        children: [liveDynamicTabText],
    });
    const liveTabbar = makeElement('div', {
        classes: ['workspace-sessionbar'],
        children: [shortcutsText, liveTablist],
    });

    const serverShortcutsText = makeElement('span', {
        classes: ['workspace-session__label'],
        children: [makeTextNode('Pintasan')],
    });
    const serverEmptyTablist = makeElement('div', {
        attrs: { 'data-workspace-sessionlist': '', 'data-locale-ignore': '' },
        children: [makeElement('span', { classes: ['workspace-session__label'], children: [makeTextNode('SHOULD-IGNORE')] })],
    });
    const serverTabbar = makeElement('div', {
        classes: ['workspace-sessionbar'],
        children: [serverShortcutsText, serverEmptyTablist],
    });

    let capturedDetail = null;
    const doc = Object.assign(new EventTarget(), {
        documentElement: { lang: 'en' },
        title: 'Dashboard - ADASI',
        querySelector: (sel) => (sel === '.workspace-sessionbar' ? liveTabbar : null),
        querySelectorAll: () => [],
    });
    const win = Object.assign(new EventTarget(), {
        CustomEvent: class {
            constructor(type, init) {
                this.type = type;
                this.detail = init?.detail;
            }
        },
        DOMParser: class {
            parseFromString() {
                return {
                    title: 'Dasbor - ADASI',
                    querySelector: (sel) => (sel === '.workspace-sessionbar' ? serverTabbar : null),
                };
            }
        },
        location: {
            href: 'https://portal.example.test/purchasing/dashboard?_embed=1',
            origin: 'https://portal.example.test',
        },
        fetch: async (_url, init) => {
            assert.equal(init?.cache, 'no-store');
            return {
                ok: true,
                status: 200,
                url: 'https://portal.example.test/purchasing/dashboard?_embed=1',
                text: async () => '<html></html>',
            };
        },
    });
    win.dispatchEvent = (evt) => {
        if (evt.type === 'adasi:locale-changed') capturedDetail = evt.detail;
    };

    const switcher = bootLocaleSwitcher(win, doc);
    const result = await switcher.syncLocaleInPlace({ locale: 'id' });

    assert.equal(result.ok, true);
    assert.equal(doc.documentElement.lang, 'id');
    assert.equal(shortcutsText.textContent, 'Pintasan');
    assert.equal(liveDynamicTabText.textContent, 'DYNAMIC-KEEP');
    assert.equal(capturedDetail?.locale, 'id');
});

test('syncLocaleInPlace propagates data-pagination-label, invalidates AdasiServerTabs cache, and emits adasi:locale-changed', async () => {
    let invalidated = 0;
    let capturedDetail = null;
    const doc = Object.assign(new EventTarget(), {
        documentElement: { lang: 'en', dataset: { paginationLabel: 'Pagination Navigation' } },
        title: 'PR List',
        querySelector: () => null,
        querySelectorAll: () => [],
    });
    const win = Object.assign(new EventTarget(), {
        AdasiServerTabs: { invalidateCache: () => { invalidated += 1; } },
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
        DOMParser: class {
            parseFromString() {
                return {
                    title: 'Daftar PR',
                    documentElement: { dataset: { paginationLabel: 'Navigasi Halaman' } },
                    querySelector: () => null,
                };
            }
        },
        location: { href: 'https://portal.example.test/purchasing/requisitions', origin: 'https://portal.example.test' },
        fetch: async () => ({
            ok: true,
            status: 200,
            url: 'https://portal.example.test/purchasing/requisitions',
            text: async () => '<html></html>',
        }),
    });
    win.dispatchEvent = (evt) => {
        if (evt.type === 'adasi:locale-changed') capturedDetail = evt.detail;
    };

    const switcher = bootLocaleSwitcher(win, doc);
    await switcher.syncLocaleInPlace({ locale: 'id' });

    assert.equal(invalidated, 1);
    assert.equal(doc.documentElement.dataset.paginationLabel, 'Navigasi Halaman');
    assert.equal(capturedDetail?.locale, 'id');
});

test('switchLocale and syncLocaleInPlace never reassign read-only browser HTMLElement.dataset getter', async () => {
    const backingAttrs = new Map([['data-pagination-label', 'Pagination Navigation']]);
    const backingDataset = { paginationLabel: 'Pagination Navigation' };
    const docEl = {
        lang: 'en',
        setAttribute(name, val) {
            backingAttrs.set(name, String(val));
            if (name === 'data-pagination-label') backingDataset.paginationLabel = String(val);
        },
        getAttribute(name) {
            return backingAttrs.has(name) ? backingAttrs.get(name) : null;
        },
    };
    Object.defineProperty(docEl, 'dataset', {
        get() {
            return backingDataset;
        },
        configurable: true,
    });

    const toasts = [];
    const doc = Object.assign(new EventTarget(), {
        documentElement: docEl,
        title: 'Dashboard',
        querySelector: () => null,
        querySelectorAll: () => [],
    });
    const win = Object.assign(new EventTarget(), {
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
        DOMParser: class {
            parseFromString() {
                return {
                    title: 'Dasbor',
                    documentElement: {
                        dataset: { paginationLabel: 'Navigasi Halaman' },
                        getAttribute: (n) => (n === 'data-pagination-label' ? 'Navigasi Halaman' : null),
                    },
                    querySelector: () => null,
                };
            }
        },
        location: {
            href: 'https://portal.example.test/purchasing/dashboard',
            origin: 'https://portal.example.test',
            pathname: '/purchasing/dashboard',
            search: '',
        },
        AdasiToast: { error: (msg) => toasts.push(msg) },
        fetch: async (_url, init) => {
            if (init?.method === 'POST') {
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        status: 'success',
                        locale: 'id',
                        pagination_label: 'Navigasi Halaman',
                        i18n: { locale: 'id', messages: {} },
                    }),
                };
            }
            return {
                ok: true,
                status: 200,
                url: 'https://portal.example.test/purchasing/dashboard',
                text: async () => '<html data-pagination-label="Navigasi Halaman"></html>',
            };
        },
    });
    win.dispatchEvent = () => true;

    const switcher = bootLocaleSwitcher(win, doc);
    const ok = await switcher.switchLocale('id');

    assert.equal(ok, true, 'must succeed without throwing TypeError on getter-only dataset');
    assert.equal(toasts.length, 0, 'must never emit error toast on getter-only dataset');
    assert.equal(docEl.getAttribute('data-pagination-label'), 'Navigasi Halaman');
    assert.equal(docEl.dataset.paginationLabel, 'Navigasi Halaman');

    const syncRes = await switcher.syncLocaleInPlace({
        locale: 'en',
        pagination_label: 'Pagination Navigation',
    });
    assert.equal(syncRes.ok, true);
    assert.equal(docEl.getAttribute('data-pagination-label'), 'Pagination Navigation');
});

test('switchLocale uses single-RTT shell_html and workspace_config in Workspace Shell without second GET fetch', async () => {
    const fetchCalls = [];
    const liveSidebarLabel = makeElement('span', { children: [makeTextNode('Dashboard')] });
    const liveSidebar = makeElement('aside', { attrs: { id: 'sidebar' }, children: [liveSidebarLabel] });
    const serverSidebarLabel = makeElement('span', { children: [makeTextNode('Dasbor')] });
    const serverSidebar = makeElement('aside', { attrs: { id: 'sidebar' }, children: [serverSidebarLabel] });

    const docEl = {
        lang: 'en',
        dataset: { workspaceShell: 'true', paginationLabel: 'Pagination Navigation' },
        setAttribute(name, val) {
            if (name === 'data-pagination-label') this.dataset.paginationLabel = String(val);
        },
        getAttribute(name) {
            if (name === 'data-workspace-shell') return 'true';
            return null;
        },
    };
    const doc = Object.assign(new EventTarget(), {
        documentElement: docEl,
        title: 'Purchase Orders - ADASI',
        querySelector: (sel) => (sel === '#sidebar' ? liveSidebar : null),
        querySelectorAll: () => [],
    });
    const events = [];
    const win = Object.assign(new EventTarget(), {
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
        DOMParser: class {
            parseFromString(html) {
                assert.equal(html, '<aside id="sidebar"><span>Dasbor</span></aside>');
                return {
                    title: '',
                    documentElement: { dataset: {} },
                    querySelector: (sel) => (sel === '#sidebar' ? serverSidebar : null),
                };
            }
        },
        location: {
            href: 'https://portal.example.test/purchasing/orders',
            origin: 'https://portal.example.test',
            pathname: '/purchasing/orders',
            search: '',
        },
        fetch: async (url, init) => {
            fetchCalls.push({ url, method: init?.method || 'GET', body: init?.body ? JSON.parse(init.body) : null });
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    status: 'success',
                    locale: 'id',
                    pagination_label: 'Navigasi Halaman',
                    shell_html: '<aside id="sidebar"><span>Dasbor</span></aside>',
                    workspace_config: { i18n: { shortcuts: 'Pintasan' }, menuPathTitles: { '/purchasing/orders': 'Pesanan Pembelian' } },
                    i18n: { locale: 'id', messages: {} },
                }),
            };
        },
    });
    win.dispatchEvent = (evt) => events.push(evt);

    const switcher = bootLocaleSwitcher(win, doc);
    const ok = await switcher.switchLocale('id');

    assert.equal(ok, true);
    assert.equal(fetchCalls.length, 1, 'Workspace Shell must complete in a single POST round-trip');
    assert.equal(fetchCalls[0].method, 'POST');
    assert.equal(fetchCalls[0].body.include_shell, true);
    assert.equal(liveSidebarLabel.textContent, 'Dasbor');
    assert.equal(doc.title, 'Purchase Orders - ADASI', 'empty fragment title must not wipe active shell tab title');
    assert.equal(events.length, 1);
    assert.equal(events[0].detail.workspace_config?.i18n?.shortcuts, 'Pintasan');
    assert.equal(events[0].detail.pagination_label, 'Navigasi Halaman');
});

test('switchLocale scopes focus, serializes rapid locale writes, and handles 401/419 vs 500 cleanly', async () => {
    const desktopId = makeElement('button', { attrs: { value: 'id', 'aria-pressed': 'false', 'aria-disabled': 'false' }, classes: ['lang-pill-btn'], dataset: { localeOption: 'id' } });
    const desktopEn = makeElement('button', { attrs: { value: 'en', 'aria-pressed': 'true', 'aria-disabled': 'true' }, classes: ['lang-pill-btn', 'is-active'], dataset: { localeOption: 'en' } });
    const desktopTrack = makeElement('form', { classes: ['lang-toggle-track'], children: [desktopId, desktopEn] });

    const mobileId = makeElement('button', { attrs: { value: 'id', 'aria-pressed': 'false', 'aria-disabled': 'false' }, classes: ['lang-pill-btn'], dataset: { localeOption: 'id' } });
    const mobileEn = makeElement('button', { attrs: { value: 'en', 'aria-pressed': 'true', 'aria-disabled': 'true' }, classes: ['lang-pill-btn', 'is-active'], dataset: { localeOption: 'en' } });
    const mobileTrack = makeElement('form', { classes: ['lang-toggle-track'], children: [mobileId, mobileEn] });
    mobileTrack.querySelector = (sel) => (sel.includes('"id"') ? mobileId : mobileEn);
    mobileId.closest = (sel) => (sel === '.lang-toggle-track' ? mobileTrack : null);
    desktopTrack.querySelector = (sel) => (sel.includes('"id"') ? desktopId : desktopEn);
    desktopId.closest = (sel) => (sel === '.lang-toggle-track' ? desktopTrack : null);

    const announcements = [];
    const toasts = [];
    const doc = Object.assign(new EventTarget(), {
        documentElement: { lang: 'en', dataset: {} },
        title: 'Home',
        ariaNotify: (msg, opts) => announcements.push({ msg, opts }),
        querySelector: (sel) => {
            if (sel.includes('.lang-pill-btn[data-locale-option="id"]')) return desktopId;
            return null;
        },
        querySelectorAll: (sel) => {
            if (sel === '.lang-toggle-track') return [desktopTrack, mobileTrack];
            if (sel === '.lang-pill-btn') return [desktopId, desktopEn, mobileId, mobileEn];
            return [];
        },
    });

    const writes = [];
    let finishWrite;
    let fetchMode = 'ok';
    const win = Object.assign(new EventTarget(), {
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init?.detail; } },
        location: { href: 'https://portal.example.test/home', origin: 'https://portal.example.test', pathname: '/home', search: '' },
        AdasiToast: { error: (msg) => toasts.push(msg) },
        AdasiSessionSync: { isSessionExpired: () => false },
        AdasiI18n: {
            locale: 'en',
            messages: {
                'js.locale.switched': 'Bahasa diubah ke :language.',
                'js.locale.switch_failed': 'Could not switch language. Please try again.',
            },
            t(key, rep = {}) {
                let text = this.messages[key] ?? key;
                for (const [k, v] of Object.entries(rep)) text = text.replace(`:${k}`, String(v));
                return text;
            },
            setPayload(p) { this.locale = p.locale; },
        },
        fetch: async (_url, init) => {
            const locale = JSON.parse(init.body).locale;
            writes.push(locale);
            if (fetchMode === 'hang') {
                return new Promise((resolve) => {
                    finishWrite = () => resolve({ ok: true, json: async () => ({ locale }) });
                });
            }
            if (fetchMode === '419') return { ok: false, status: 419 };
            if (fetchMode === '500') return { ok: false, status: 500 };
            return {
                ok: true,
                status: 200,
                json: async () => ({ status: 'success', locale: JSON.parse(init.body).locale }),
            };
        },
    });
    win.dispatchEvent = () => true;

    const prevWindow = globalThis.window;
    globalThis.window = win;
    try {
        const switcher = bootLocaleSwitcher(win, doc);

        // 1. Scoped focus + polite ariaNotify announcement
        const ok = await switcher.switchLocale('id', { triggerElement: mobileId });
        assert.equal(ok, true);
        assert.equal(mobileId.focused, true, 'focus must stay in the activated mobile track');
        assert.equal(desktopId.focused, false, 'focus must not jump to desktop track');
        assert.equal(announcements.length, 1);
        assert.equal(announcements[0].msg, 'Bahasa diubah ke Bahasa Indonesia.');
        assert.equal(announcements[0].opts?.priority, 'normal');

        // 2. A committed write cannot be undone by aborting fetch; latest intent must be written last.
        fetchMode = 'hang';
        const firstSwitch = switcher.switchLocale('en');
        await new Promise((resolve) => setImmediate(resolve));
        const duplicateClick = await switcher.switchLocale('en');
        assert.equal(duplicateClick, true);
        assert.deepEqual(writes, ['id', 'en']);
        fetchMode = 'ok';
        const rapidBack = switcher.switchLocale('id');
        await new Promise((resolve) => setImmediate(resolve));
        assert.deepEqual(writes, ['id', 'en'], 'write must wait for previous mutation');
        finishWrite();
        const firstOutcome = await firstSwitch;
        assert.equal(firstOutcome, false);
        assert.equal(await rapidBack, true);
        assert.deepEqual(writes, ['id', 'en', 'id']);
        assert.equal(toasts.length, 0);

        // 3. 419 with AdasiSessionSync suppresses duplicate toast
        fetchMode = '419';
        const expiredOk = await switcher.switchLocale('en');
        assert.equal(expiredOk, false);
        assert.equal(toasts.length, 0, '401/419 must defer to AdasiSessionSync without duplicate toast');

        // 4. 500 displays dedicated js.locale.switch_failed error copy
        fetchMode = '500';
        const errOk = await switcher.switchLocale('en');
        assert.equal(errOk, false);
        assert.equal(toasts.length, 1);
        assert.equal(toasts[0], 'Could not switch language. Please try again.');
    } finally {
        globalThis.window = prevWindow;
    }
});

test('morphDomTree syncs data-ui-stashed-title, extended translated attributes, and ignores live unread badges', () => {
    const liveTip = makeElement('button', {
        attrs: {
            'data-ui-tooltip': 'Close',
            'data-ui-stashed-title': 'Close',
            'data-empty-text': 'No results',
            'data-expand-label': 'Expand',
        },
        children: [makeTextNode('Close')],
    });
    const liveBadge = makeElement('span', {
        attrs: { 'data-locale-ignore': '' },
        classes: ['notif-badge'],
        children: [makeTextNode('7')],
    });
    const liveWrap = makeElement('div', { children: [liveTip, liveBadge] });

    const serverTip = makeElement('button', {
        attrs: {
            title: 'Tutup',
            'data-empty-text': 'Tidak ada hasil',
            'data-expand-label': 'Perluas',
        },
        children: [makeTextNode('Tutup')],
    });
    const serverBadge = makeElement('span', {
        attrs: { 'data-locale-ignore': '' },
        classes: ['notif-badge'],
        children: [makeTextNode('0')],
    });
    const serverWrap = makeElement('div', { children: [serverTip, serverBadge] });

    morphDomTree(liveWrap, serverWrap);

    assert.equal(liveTip.getAttribute('data-ui-tooltip'), 'Tutup');
    assert.equal(liveTip.getAttribute('data-ui-stashed-title'), 'Tutup');
    assert.equal(liveTip.getAttribute('data-empty-text'), 'Tidak ada hasil');
    assert.equal(liveTip.getAttribute('data-expand-label'), 'Perluas');
    assert.equal(liveBadge.textContent, '7', 'data-locale-ignore badge count must not be overwritten by SSR 0');
});

test('toast-center resolves default toast titles dynamically after runtime locale switch', async () => {
    const { registerToastCenter } = await import('../../resources/js/toast-center.js');
    const prevWindow = globalThis.window;
    const prevDocument = globalThis.document;

    let currentMessages = {
        'js.toast.completed': 'Completed',
        'js.toast.failed': 'Action could not be completed',
        'js.toast.attention': 'Attention required',
        'js.toast.update': 'Update',
        'js.toast.message': 'New message',
        'js.processing': 'Processing',
        'js.progress': 'Progress',
    };
    const fakeWindow = Object.assign(new EventTarget(), {
        AdasiI18n: { t: (k) => currentMessages[k] ?? k },
        setTimeout,
        clearTimeout,
        requestAnimationFrame: (cb) => cb(),
    });
    const fakeDoc = Object.assign(new EventTarget(), {
        body: null,
        querySelector: () => null,
        getElementById: () => null,
        createElement: () => makeElement('div'),
    });
    let registeredData = null;
    const fakeAlpine = {
        reactive: (obj) => obj,
        data: (name, factory) => {
            if (name === 'adasiToastCenter') registeredData = factory();
        },
    };

    globalThis.window = fakeWindow;
    globalThis.document = fakeDoc;
    try {
        registerToastCenter(fakeAlpine, { flushQueue: false });
        fakeWindow.AdasiToast.error('First failure');
        assert.equal(registeredData.state.visible[0].title, 'Action could not be completed');

        // Switch runtime dictionary to Indonesian after boot
        currentMessages = {
            ...currentMessages,
            'js.toast.failed': 'Tindakan tidak dapat diselesaikan',
        };
        fakeWindow.AdasiToast.error('Kegagalan kedua');
        assert.equal(registeredData.state.visible[0].title, 'Tindakan tidak dapat diselesaikan');
    } finally {
        fakeWindow.AdasiToast?.clear?.();
        globalThis.window = prevWindow;
        globalThis.document = prevDocument;
    }
});

