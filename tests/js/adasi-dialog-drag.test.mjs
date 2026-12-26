import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { bootDialogDrag, clampDialogOffset, resetDialogPosition } from '../../resources/js/adasi-dialog-drag.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const viewport = { viewportWidth: 1280, viewportHeight: 800, headerHeight: 56 };
const rect = { left: 340, top: 150, width: 600, height: 500 };

test('clampDialogOffset follows the pointer inside the viewport', () => {
    assert.deepEqual(clampDialogOffset({ rect, dx: -100, dy: 50, ...viewport }), { x: -100, y: 50 });
    assert.deepEqual(clampDialogOffset({ rect, dx: 10, dy: 10, startX: 40, startY: -20, ...viewport }), { x: 50, y: -10 });
});

test('clampDialogOffset keeps the header reachable at every edge', () => {
    // Never above the top edge.
    assert.equal(clampDialogOffset({ rect, dx: 0, dy: -999, ...viewport }).y, -150);
    // The header stays above the bottom edge.
    assert.equal(clampDialogOffset({ rect, dx: 0, dy: 9999, ...viewport }).y, 800 - 56 - 150);
    // At least 96px of the dialog stays visible horizontally.
    assert.equal(clampDialogOffset({ rect, dx: -9999, dy: 0, ...viewport }).x, 96 - 600 - 340);
    assert.equal(clampDialogOffset({ rect, dx: 9999, dy: 0, ...viewport }).x, 1280 - 96 - 340);
});

test('resetDialogPosition clears the offset and the moved marker only when moved', () => {
    const props = new Map([['--ui-dialog-drag-x', '12px'], ['--ui-dialog-drag-y', '8px']]);
    const attrs = new Set(['data-dialog-moved']);
    const dialog = {
        hasAttribute: (n) => attrs.has(n),
        removeAttribute: (n) => attrs.delete(n),
        style: { removeProperty: (n) => props.delete(n) },
    };
    resetDialogPosition(dialog);
    assert.equal(attrs.size, 0);
    assert.equal(props.size, 0);
    resetDialogPosition(dialog);
    resetDialogPosition(null);
});

test('bootDialogDrag binds once on the document and resets on close', () => {
    const listeners = [];
    const doc = {
        documentElement: { dataset: {} },
        addEventListener: (type, fn, opts) => listeners.push({ type, fn, opts }),
        querySelectorAll: () => [],
    };
    const win = { matchMedia: () => ({ matches: true }), addEventListener() {} };
    bootDialogDrag(doc, win);
    bootDialogDrag(doc, win);
    assert.deepEqual(listeners.map((l) => l.type).sort(), ['close', 'dblclick', 'pointerdown']);
    assert.equal(listeners.find((l) => l.type === 'close').opts, true, 'close does not bubble, so it is captured');

    const attrs = new Set(['data-dialog-moved']);
    const dialog = { matches: () => true, hasAttribute: (n) => attrs.has(n), removeAttribute: (n) => attrs.delete(n), style: { removeProperty() {} } };
    listeners.find((l) => l.type === 'close').fn({ target: dialog });
    assert.equal(attrs.size, 0, 'each open starts centered');
});

test('drag is global, scoped to centered modal headers, and styled only once moved', () => {
    const app = read('resources/js/app.js');
    const css = read('resources/css/app.css');
    const js = read('resources/js/adasi-dialog-drag.js');
    assert.match(app, /bootAdasiModals\(document\);\s*\nbootDialogDrag\(document, window\);/);
    assert.match(js, /dialog\.ui-native-dialog\[open\] \.modal-dialog \.modal-header/);
    assert.match(js, /data-ui-drawer/);
    assert.match(css, /dialog\[data-dialog-moved\],\s*\[data-ui-dialog\] \[role="dialog"\]\[data-dialog-moved\] \{\s*translate: var\(--ui-dialog-drag-x, 0\) var\(--ui-dialog-drag-y, 0\);/);
    assert.match(css, /@media \(min-width: 48rem\) and \(pointer: fine\) \{\s*dialog\.ui-native-dialog:not\(\[data-ui-drawer\]\) > \.modal-dialog \.modal-header,[^{}]*\{\s*cursor: move;/);
});

function fakeDoc(surfaces = []) {
    const listeners = {};
    return {
        listeners,
        documentElement: { dataset: {} },
        addEventListener: (type, fn) => { listeners[type] = fn; },
        querySelectorAll: () => surfaces,
    };
}

function movedSurface(dialogName) {
    const attrs = new Set(['data-dialog-moved']);
    return {
        attrs,
        matches: (selector) => selector === 'dialog',
        hasAttribute: (n) => attrs.has(n),
        removeAttribute: (n) => attrs.delete(n),
        closest: () => ({ getAttribute: () => dialogName }),
        style: { removeProperty() {} },
    };
}

test('every centered dialog header is a drag handle', () => {
    const js = read('resources/js/adasi-dialog-drag.js');
    for (const handle of [
        'dialog.ui-native-dialog[open] .modal-dialog .modal-header',
        'dialog[open] .ui-lookup-modal__header',
        'dialog[open] .ui-ag-personalize-dialog__header',
        'dialog[open] .ui-ag-inline-guard-dialog__header',
        '[data-ui-dialog] [role="dialog"] > header',
    ]) {
        assert.ok(js.includes(handle), handle);
    }
});

test('close resets any native dialog, including ones without ui-native-dialog', () => {
    const doc = fakeDoc();
    bootDialogDrag(doc, { matchMedia: () => ({ matches: true }), addEventListener() {} });
    const surface = movedSurface();
    doc.listeners.close({ target: surface });
    assert.equal(surface.attrs.size, 0);
});

test('reopening an x-ui.dialog re-centers only that dialog', () => {
    const target = movedSurface('manage-pr-suppliers');
    const other = movedSurface('other');
    const winListeners = {};
    const win = { matchMedia: () => ({ matches: true }), addEventListener: (type, fn) => { winListeners[type] = fn; } };
    bootDialogDrag(fakeDoc([target, other]), win);

    winListeners['open-ui-dialog']({ detail: 'manage-pr-suppliers' });
    assert.equal(target.attrs.size, 0);
    assert.equal(other.attrs.size, 1);
    winListeners['open-ui-dialog']({ detail: { name: 'other' } });
    assert.equal(other.attrs.size, 0);
});

test('both entry bundles boot the drag and style it', () => {
    for (const [script, style] of [['app.js', 'app.css'], ['auth.js', 'auth.css']]) {
        assert.match(read(`resources/js/${script}`), /bootDialogDrag\(document, window\);/, script);
        const css = read(`resources/css/${style}`);
        assert.match(css, /\[data-ui-dialog\] \[role="dialog"\]\[data-dialog-moved\]/, style);
        assert.match(css, /translate: var\(--ui-dialog-drag-x, 0\) var\(--ui-dialog-drag-y, 0\);/, style);
    }
});

test('starting a drag dispatches adasi:dialog-drag-start so inner floating pickers close cleanly', () => {
    const js = read('resources/js/adasi-dialog-drag.js');
    assert.match(js, /adasi:dialog-drag-start/);
});
