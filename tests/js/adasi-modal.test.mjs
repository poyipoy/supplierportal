import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { AdasiModal, bootAdasiModals } from '../../resources/js/adasi-modal.js';

function createMockNode(tagName, { id = null, attrs = {}, parentElement = null } = {}) {
    const listeners = new Map();
    const attrMap = new Map(Object.entries(attrs));
    const node = {
        tagName: tagName.toUpperCase(),
        id,
        open: false,
        isConnected: true,
        disabled: false,
        parentElement,
        children: [],
        firstElementChild: null,
        _rect: { left: 100, right: 500, top: 80, bottom: 420, width: 400, height: 340 },
        addEventListener(type, fn) {
            if (!listeners.has(type)) listeners.set(type, new Set());
            listeners.get(type).add(fn);
        },
        removeEventListener(type, fn) {
            listeners.get(type)?.delete(fn);
        },
        dispatchEvent(evt) {
            for (const fn of [...(listeners.get(evt.type) || [])]) {
                fn(evt);
            }
            return !evt.defaultPrevented;
        },
        getAttribute(name) {
            return attrMap.has(name) ? attrMap.get(name) : null;
        },
        setAttribute(name, val) {
            attrMap.set(name, String(val));
        },
        removeAttribute(name) {
            attrMap.delete(name);
        },
        hasAttribute(name) {
            return attrMap.has(name);
        },
        showModal() {
            this.open = true;
            this.setAttribute('open', '');
        },
        close(returnValue = '') {
            this.open = false;
            this.returnValue = returnValue;
            this.removeAttribute('open');
            this.dispatchEvent(new Event('close'));
        },
        getBoundingClientRect() {
            return this._rect;
        },
        querySelector() {
            return this.firstElementChild;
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
                if (selector.includes('[data-ui-modal-open]') && cur.hasAttribute?.('data-ui-modal-open')) return cur;
                if (selector.includes('[data-ui-modal-close]') && cur.hasAttribute?.('data-ui-modal-close')) return cur;
                if (selector.includes('dialog') && cur.tagName === 'DIALOG') return cur;
                if (selector.includes('[popover]') && cur.hasAttribute?.('popover')) return cur;
                cur = cur.parentElement;
            }
            return null;
        },
        focus() {
            if (this.ownerDocument) {
                this.ownerDocument.activeElement = this;
            }
        },
    };
    return node;
}

function createMockDoc() {
    const docListeners = new Map();
    const state = { selectors: new Map() };
    const body = createMockNode('BODY');
    const doc = {
        nodeType: 9,
        body,
        activeElement: body,
        defaultView: globalThis,
        addEventListener(type, fn) {
            if (!docListeners.has(type)) docListeners.set(type, new Set());
            docListeners.get(type).add(fn);
        },
        dispatchEvent(evt) {
            for (const fn of [...(docListeners.get(evt.type) || [])]) {
                fn(evt);
            }
        },
        getElementById(id) {
            return state.selectors.get(`#${id}`) || null;
        },
        querySelector(sel) {
            return state.selectors.get(sel) || null;
        },
        querySelectorAll(sel) {
            return state.selectors.get(`ALL:${sel}`) || [];
        },
        _register(sel, val) {
            state.selectors.set(sel, val);
        },
    };
    body.ownerDocument = doc;
    return { doc, body, state };
}

test('AdasiModal manages singleton lifecycle, cancelable show/hide events, and single close emission', () => {
    const { doc } = createMockDoc();
    const dialog = createMockNode('DIALOG', { id: 'rateModal', attrs: { closedby: 'any' } });
    dialog.ownerDocument = doc;
    const content = createMockNode('DIV', { parentElement: dialog });
    dialog.firstElementChild = content;
    const trigger = createMockNode('BUTTON', { attrs: { 'data-ui-modal-open': '#rateModal' } });
    trigger.ownerDocument = doc;
    doc._register('#rateModal', dialog);

    const events = [];
    let preventNextShow = true;
    dialog.addEventListener('adasi:modal-show', (e) => {
        events.push(['show', e.relatedTarget, e.detail?.relatedTarget]);
        if (preventNextShow) e.preventDefault();
    });
    dialog.addEventListener('adasi:modal-shown', (e) => {
        events.push(['shown', e.relatedTarget]);
    });
    dialog.addEventListener('adasi:modal-hide', () => events.push(['hide']));
    dialog.addEventListener('adasi:modal-hidden', () => events.push(['hidden']));

    assert.equal(AdasiModal.getInstance(dialog), null);
    const modal = AdasiModal.getOrCreateInstance(dialog);
    assert.equal(AdasiModal.getOrCreateInstance('#rateModal', {}, doc), modal);

    // Prevented show leaves dialog closed.
    modal.show(trigger);
    assert.equal(dialog.open, false);

    // Allowed show opens top-layer dialog and passes relatedTarget.
    preventNextShow = false;
    modal.show(trigger);
    assert.equal(dialog.open, true);
    assert.equal(events.some(([t, r]) => t === 'shown' && r === trigger), true);

    // Hide emits adasi:modal-hide and adasi:modal-hidden strictly once even though close() emits native 'close'.
    modal.hide();
    assert.equal(dialog.open, false);
    assert.equal(events.filter(([t]) => t === 'hidden').length, 1);
    assert.equal(doc.activeElement, trigger);

    modal.dispose();
    assert.equal(AdasiModal.getInstance(dialog), null);
});

test('AdasiModal guards Escape cancel on closedby="none", Swal, higher dialogs, and inner calendars', () => {
    const { doc } = createMockDoc();
    const staticDialog = createMockNode('DIALOG', { attrs: { closedby: 'none' } });
    staticDialog.ownerDocument = doc;
    AdasiModal.getOrCreateInstance(staticDialog).show();
    const cancelStatic = new Event('cancel', { cancelable: true });
    staticDialog.dispatchEvent(cancelStatic);
    assert.equal(cancelStatic.defaultPrevented, true);

    const anyDialog = createMockNode('DIALOG', { attrs: { closedby: 'any' } });
    anyDialog.ownerDocument = doc;
    const innerCal = createMockNode('DIV', { parentElement: anyDialog });
    AdasiModal.getOrCreateInstance(anyDialog).show();

    doc._register('.ui-calendar-panel:not([hidden]), .ui-time-panel:not([hidden])', innerCal);
    const cancelWithCal = new Event('cancel', { cancelable: true });
    anyDialog.dispatchEvent(cancelWithCal);
    assert.equal(cancelWithCal.defaultPrevented, true);

    doc._register('.ui-calendar-panel:not([hidden]), .ui-time-panel:not([hidden])', null);
    const innerAgPopup = createMockNode('DIV', { parentElement: anyDialog });
    doc._register('.ag-popup-child', innerAgPopup);
    const cancelWithAgPopup = new Event('cancel', { cancelable: true });
    anyDialog.dispatchEvent(cancelWithAgPopup);
    assert.equal(cancelWithAgPopup.defaultPrevented, true, 'open AG Grid popup inside dialog must block dialog Escape dismissal');

    doc._register('.ag-popup-child', null);
    doc._register('[data-adasi-alert-dialog][open], [data-session-expired-modal][open]', createMockNode('DIALOG'));
    const cancelWithAlert = new Event('cancel', { cancelable: true });
    anyDialog.dispatchEvent(cancelWithAlert);
    assert.equal(cancelWithAlert.defaultPrevented, true);
});

test('bootAdasiModals delegates triggers, closes enclosing popovers first, and supports backdrop click fallback', () => {
    const { doc, body } = createMockDoc();
    bootAdasiModals(doc);

    const popover = createMockNode('UL', { attrs: { popover: 'auto' }, parentElement: body });
    let popoverClosed = false;
    popover.matches = (sel) => sel === ':popover-open';
    popover.hidePopover = () => { popoverClosed = true; };

    const openBtn = createMockNode('BUTTON', { attrs: { 'data-ui-modal-open': '#importModal' }, parentElement: popover });
    openBtn.ownerDocument = doc;

    const dialog = createMockNode('DIALOG', { id: 'importModal', attrs: { closedby: 'any' }, parentElement: body });
    dialog.ownerDocument = doc;
    const content = createMockNode('DIV', { parentElement: dialog });
    dialog.firstElementChild = content;
    const closeBtn = createMockNode('BUTTON', { attrs: { 'data-ui-modal-close': '' }, parentElement: dialog });
    closeBtn.ownerDocument = doc;

    doc._register('#importModal', dialog);

    // Click delegated open trigger inside popover -> hides popover, opens modal.
    doc.dispatchEvent({ type: 'click', target: openBtn, preventDefault() {} });
    assert.equal(popoverClosed, true);
    assert.equal(dialog.open, true);

    // Outside click fallback closes closedby="any" dialog when pointerdown + click occur outside content rect.
    dialog.dispatchEvent({ type: 'pointerdown', target: dialog, clientX: 5, clientY: 5 });
    dialog.dispatchEvent({ type: 'click', target: dialog, clientX: 5, clientY: 5 });
    assert.equal(dialog.open, false);

    // Reopen then dismiss via delegated [data-ui-modal-close].
    doc.dispatchEvent({ type: 'click', target: openBtn, preventDefault() {} });
    assert.equal(dialog.open, true);
    doc.dispatchEvent({ type: 'click', target: closeBtn, preventDefault() {} });
    assert.equal(dialog.open, false);

    // Laravel Blade components (<x-ui.button data-ui-modal-close>) emit boolean value equal to attribute name,
    // or "true"/"1", often clicked on an inner label <span>.
    for (const boolValue of ['data-ui-modal-close', 'true', '1']) {
        const bladeOpen = createMockNode('A', {
            attrs: { 'data-ui-modal-open': 'data-ui-modal-open', href: '#importModal' },
            parentElement: body,
        });
        bladeOpen.ownerDocument = doc;
        doc.dispatchEvent({ type: 'click', target: bladeOpen, preventDefault() {} });
        assert.equal(dialog.open, true);

        const bladeCancel = createMockNode('BUTTON', {
            attrs: { 'data-ui-modal-close': boolValue },
            parentElement: dialog,
        });
        bladeCancel.ownerDocument = doc;
        const cancelLabel = createMockNode('SPAN', { parentElement: bladeCancel });
        cancelLabel.ownerDocument = doc;

        doc.dispatchEvent({ type: 'click', target: cancelLabel, preventDefault() {} });
        assert.equal(dialog.open, false, `must dismiss enclosing dialog when data-ui-modal-close="${boolValue}"`);
    }

    // Explicit target selector still closes the named dialog from anywhere inside document.
    doc.dispatchEvent({ type: 'click', target: openBtn, preventDefault() {} });
    assert.equal(dialog.open, true);
    const externalClose = createMockNode('BUTTON', { attrs: { 'data-ui-modal-close': '#importModal' }, parentElement: body });
    externalClose.ownerDocument = doc;
    doc.dispatchEvent({ type: 'click', target: externalClose, preventDefault() {} });
    assert.equal(dialog.open, false);
});

test('AdasiModal ignores stale queued native close events delivered after dialog is reopened', () => {
    const { doc } = createMockDoc();
    const dialog = createMockNode('DIALOG', { id: 'asyncCloseModal', attrs: { closedby: 'any' } });
    dialog.ownerDocument = doc;

    const queuedNativeCloses = [];
    dialog.close = function (returnValue = '') {
        this.open = false;
        this.returnValue = returnValue;
        this.removeAttribute('open');
        queuedNativeCloses.push(() => this.dispatchEvent(new Event('close')));
    };

    const events = [];
    dialog.addEventListener('adasi:modal-show', () => events.push('show'));
    dialog.addEventListener('adasi:modal-shown', () => events.push('shown'));
    dialog.addEventListener('adasi:modal-hide', () => events.push('hide'));
    dialog.addEventListener('adasi:modal-hidden', () => events.push('hidden'));

    const modal = AdasiModal.getOrCreateInstance(dialog);
    modal.show();
    assert.equal(dialog.open, true);

    modal.hide();
    assert.equal(dialog.open, false);
    assert.equal(queuedNativeCloses.length, 1);

    // Reopen before browser flushes the queued native 'close' task.
    modal.show();
    assert.equal(dialog.open, true);
    const eventsBeforeStaleClose = events.length;

    // Delivering the stale native 'close' while open must not tear down the reopened dialog.
    queuedNativeCloses.shift()();
    assert.equal(dialog.open, true);
    assert.equal(events.length, eventsBeforeStaleClose);

    // A genuine native close (e.g. Esc after dialog closes) still emits lifecycle events cleanly.
    dialog.open = false;
    dialog.removeAttribute('open');
    dialog.dispatchEvent(new Event('close'));
    assert.deepEqual(events.slice(eventsBeforeStaleClose), ['hide', 'hidden']);
    assert.equal(dialog.returnValue, '');

    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(css, /dialog\.ui-native-dialog::backdrop\s*\{[^}]*overscroll-behavior:\s*contain;/s);

    // dialog.ui-native-dialog[open] must never declare transform/translate/filter/perspective/contain,
    // which turn <dialog> into a containing block for position:fixed menus/pickers and misalign them.
    const openDialogRule = css.match(/dialog\.ui-native-dialog\[open\]\s*\{([^}]*)\}/);
    assert.ok(openDialogRule, 'dialog.ui-native-dialog[open] rule must exist');
    assert.equal(
        /\b(?:transform|translate|scale|rotate|filter|backdrop-filter|perspective|contain)\s*:/i.test(openDialogRule[1]),
        false,
        'dialog.ui-native-dialog[open] must not create a containing block for position:fixed descendants',
    );

    assert.match(
        css,
        /dialog\.ui-native-dialog\s*>\s*\.modal-dialog-scrollable\s+\.modal-body\s*\{[^}]*overflow-y:\s*auto;[^}]*overscroll-behavior-y:\s*contain;/s,
        'scrollable dialog body must scroll vertically without chaining',
    );
    assert.match(
        css,
        /@media\s*\(max-height:\s*480px\)\s*\{[^}]*\.ui-density-modal[^}]*>\s*\.modal-dialog-scrollable\s*>\s*form\s*>\s*\.modal-content\s*\{[^}]*overflow-y:\s*auto;/s,
        'short viewport fallback must allow whole .modal-content scrolling for .ui-density-modal form dialogs',
    );
});

test('modal opened from a popover menu item returns focus to the popover invoker, keeping relatedTarget', () => {
    const { doc, body } = createMockDoc();
    bootAdasiModals(doc);

    const invoker = createMockNode('BUTTON', { attrs: { popovertarget: 'gridExportMenu' }, parentElement: body });
    invoker.ownerDocument = doc;
    const popover = createMockNode('UL', { id: 'gridExportMenu', attrs: { popover: 'auto' }, parentElement: body });
    popover.matches = (sel) => sel === ':popover-open';
    popover.hidePopover = () => {};
    const item = createMockNode('BUTTON', { attrs: { 'data-ui-modal-open': '#exportDesigner' }, parentElement: popover });
    item.ownerDocument = doc;

    const dialog = createMockNode('DIALOG', { id: 'exportDesigner', parentElement: body });
    dialog.ownerDocument = doc;
    const closeBtn = createMockNode('BUTTON', { attrs: { 'data-ui-modal-close': '' }, parentElement: dialog });
    closeBtn.ownerDocument = doc;
    doc._register('#exportDesigner', dialog);
    doc._register('[popovertarget="gridExportMenu"]', invoker);

    let relatedTarget = null;
    dialog.addEventListener('adasi:modal-show', (evt) => { relatedTarget = evt.detail?.relatedTarget ?? null; });

    doc.dispatchEvent({ type: 'click', target: item, preventDefault() {} });
    assert.equal(dialog.open, true);
    assert.equal(relatedTarget, item, 'show listeners still receive the clicked menu item');

    doc.activeElement = body;
    doc.dispatchEvent({ type: 'click', target: closeBtn, preventDefault() {} });
    assert.equal(dialog.open, false);
    assert.equal(doc.activeElement, invoker, 'focus returns to the visible popover invoker, not the hidden item');
});

test('stacked modal opened from inside level-1 modal closes only level-2 on Esc/close and returns focus to the level-1 trigger', () => {
    const { doc, body, state } = createMockDoc();
    bootAdasiModals(doc);

    const level1 = createMockNode('DIALOG', { id: 'level1Dialog', attrs: { closedby: 'any' }, parentElement: body });
    level1.ownerDocument = doc;
    const drillBtn = createMockNode('BUTTON', { attrs: { 'data-ui-modal-open': '#level2Dialog' }, parentElement: level1 });
    drillBtn.ownerDocument = doc;

    const level2 = createMockNode('DIALOG', { id: 'level2Dialog', attrs: { closedby: 'any' }, parentElement: body });
    level2.ownerDocument = doc;
    const backBtn = createMockNode('BUTTON', { attrs: { 'data-ui-modal-close': '' }, parentElement: level2 });
    backBtn.ownerDocument = doc;

    doc._register('#level1Dialog', level1);
    doc._register('#level2Dialog', level2);

    const allDialogs = [level1, level2];
    doc.querySelectorAll = (sel) => (sel === 'dialog[open]' ? allDialogs.filter((d) => d.open) : []);

    AdasiModal.getOrCreateInstance(level1).show();
    assert.equal(level1.open, true);

    doc.dispatchEvent({ type: 'click', target: drillBtn, preventDefault() {} });
    assert.equal(level2.open, true);

    // Cancel event on level1 while level2 is open must be prevented; level2 closes instead.
    let level1Cancelled = false;
    level1.dispatchEvent({ type: 'cancel', preventDefault() { level1Cancelled = true; } });
    assert.equal(level1Cancelled, true, 'level1 must ignore cancel while level2 is topmost');

    doc.activeElement = backBtn;
    doc.dispatchEvent({ type: 'click', target: backBtn, preventDefault() {} });
    assert.equal(level2.open, false);
    assert.equal(level1.open, true);
    assert.equal(doc.activeElement, drillBtn, 'closing level-2 returns focus to the exact drill button inside level-1');
});

test('stacked modal blocks same-turn CloseWatcher cancel cascade onto level-1 when level-2 dismisses via Esc', async () => {
    const { doc, body } = createMockDoc();
    bootAdasiModals(doc);

    const level1 = createMockNode('DIALOG', { id: 'escLevel1', attrs: { closedby: 'any' }, parentElement: body });
    level1.ownerDocument = doc;
    const drillBtn = createMockNode('BUTTON', { attrs: { 'data-ui-modal-open': '#escLevel2' }, parentElement: level1 });
    drillBtn.ownerDocument = doc;
    const otherBtn = createMockNode('BUTTON', { parentElement: level1 });
    otherBtn.ownerDocument = doc;

    const level2 = createMockNode('DIALOG', { id: 'escLevel2', attrs: { closedby: 'any' }, parentElement: body });
    level2.ownerDocument = doc;

    doc._register('#escLevel1', level1);
    doc._register('#escLevel2', level2);
    const allDialogs = [level1, level2];
    doc.querySelectorAll = (sel) => (sel === 'dialog[open]' ? allDialogs.filter((d) => d.open) : []);

    AdasiModal.getOrCreateInstance(level1).show();
    doc.dispatchEvent({ type: 'click', target: drillBtn, preventDefault() {} });
    assert.equal(level1.open, true);
    assert.equal(level2.open, true);

    // Chromium CloseWatcher closes level2 on cancel and may immediately fire cancel on level1 in the same turn.
    let cancel2Prevented = false;
    level2.dispatchEvent({ type: 'cancel', preventDefault() { cancel2Prevented = true; } });
    assert.equal(cancel2Prevented, false);
    level2.open = false;
    level2.removeAttribute('open');
    // Simulate Chrome moving activeElement to an autofocus fallback inside parent instead of drillBtn.
    doc.activeElement = otherBtn;
    level2.dispatchEvent({ type: 'close' });

    let cancel1SameTurnPrevented = false;
    level1.dispatchEvent({ type: 'cancel', preventDefault() { cancel1SameTurnPrevented = true; } });
    assert.equal(cancel1SameTurnPrevented, true, 'level1 must block grouped Escape cascade in the same turn');
    assert.equal(doc.activeElement, drillBtn, 'focus must still restore to the level-1 drill trigger');

    // A subsequent Escape keypress in the next macrotask can dismiss level1 normally.
    await new Promise((resolve) => setTimeout(resolve, 10));
    let cancel1NextTurnPrevented = false;
    level1.dispatchEvent({ type: 'cancel', preventDefault() { cancel1NextTurnPrevented = true; } });
    assert.equal(cancel1NextTurnPrevented, false, 'next Escape turn can dismiss level1');
});
