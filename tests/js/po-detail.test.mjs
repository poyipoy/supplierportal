import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { dropIneligible, needsReason, progressRows, rowsPayload, selectEligible } from '../../resources/js/po-detail/document-status.js';
import { bootLegacyDocumentDialog } from '../../resources/js/po-detail/legacy-document-dialog.js';

const ranks = { pending: 0, received: 2, verified: 3 };
const rows = [
    { shipment: 'a', eligible: true, status: 'received', attachment_hash: 'file-a' },
    { shipment: 'b', eligible: true, status: 'pending', attachment_hash: null },
    { shipment: 'c', eligible: false, status: 'verified', attachment_hash: 'file-c' },
];

test('a reason is asked only when a selected, eligible document moves back', () => {
    assert.equal(needsReason(rows, new Set(['a']), 'verified', ranks), false);
    assert.equal(needsReason(rows, new Set(['a']), 'pending', ranks), true);
    assert.equal(needsReason(rows, new Set(['a']), 'received', ranks), false, 'an unchanged status is skipped by the server');
    assert.equal(needsReason(rows, new Set(['c']), 'pending', ranks), false, 'an ineligible shipment is never sent');
    assert.equal(needsReason(rows, new Set(['a']), '', ranks), false);
});

test('a request carries the status and file the user saw', () => {
    assert.deepEqual(rowsPayload(rows, new Set(['a', 'b', 'c'])), [
        { shipment: 'a', expected_status: 'received', expected_attachment: 'file-a' },
        { shipment: 'b', expected_status: 'pending', expected_attachment: null },
    ]);
});

test('selections only hold eligible shipments', () => {
    const selected = new Set();
    selectEligible(rows, selected);
    assert.deepEqual([...selected], ['a', 'b']);

    dropIneligible([{ shipment: 'a', eligible: false }, { shipment: 'b', eligible: true }], selected);
    assert.deepEqual([...selected], ['b']);
});

test('a document without progress has no rows, and rows are copied', () => {
    assert.deepEqual(progressRows({ documents: [] }, 'invoice'), []);
    const progress = { documents: { invoice: { rows } } };
    progressRows(progress, 'invoice')[0].status = 'changed';
    assert.equal(rows[0].status, 'received');
});

test('the manual status button opens its dialog and keeps a historical status visible', (t) => {
    const elements = {};
    const element = (id) => (elements[id] ??= {
        id, value: '', textContent: '', children: [],
        replaceChildren(...children) { this.children = children; },
        addEventListener() {},
    });
    const listeners = {};
    const shown = [];
    class FakeButton {
        dataset = { docId: '7', docLabel: 'Invoice', docStatus: 'issued', docStatusLabel: 'Issued' };
        getAttribute() { return '{"pending":"Not Available","received":"Accepted"}'; }
        closest(selector) { return selector === '.btn-update-doc' ? this : null; }
    }
    globalThis.Element = FakeButton;
    globalThis.document = {
        getElementById: element,
        createElement: () => ({}),
        addEventListener: (type, listener) => { listeners[type] = listener; },
    };
    globalThis.window = { AdasiModal: { getOrCreateInstance: (modal) => ({ show: (trigger) => shown.push([modal.id, trigger]) }) } };
    t.after(() => { delete globalThis.Element; delete globalThis.document; delete globalThis.window; });

    bootLegacyDocumentDialog({ copy: { update_document: 'Update :document' } });
    const button = new FakeButton();
    listeners.click({ target: button });

    assert.deepEqual(shown, [['updateDocModal', button]]);
    assert.equal(elements.modalDocTitle.textContent, 'Update Invoice');
    assert.deepEqual(elements.modalDocStatus.children.map((option) => [option.value, option.selected, option.disabled]), [
        ['', true, true],
        ['pending', false, false],
        ['received', false, false],
    ]);
});

test('the PO detail view keeps no inline script', () => {
    const view = readFileSync(new URL('../../resources/views/purchasing/po/show.blade.php', import.meta.url), 'utf8');
    assert.deepEqual([...view.matchAll(/<script[^>]*>/g)].map((match) => match[0]), ['<script type="application/json" data-po-detail-config>']);
});
