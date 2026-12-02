import test from 'node:test';
import assert from 'node:assert/strict';
import { gaClaimForm, gaSettlementForm, nominativeCompleteness, settlementOutcome } from '../../resources/js/ga-claim-form.js';

const complete = {
    given_on: '2026-11-12', venue_name: 'Restoran', venue_address: 'Jl. Sudirman', type: 'meal', other_type: 'other',
    value: '3250000', purpose: 'Negosiasi', relations: [{ name: 'Budi', position: 'Manager', company: 'PT X', business_type: 'Otomotif' }],
};

test('completeness counts the ten nominative columns', () => {
    assert.equal(nominativeCompleteness(complete).filledCount, 10);
    const missing = nominativeCompleteness({ ...complete, type: 'other', value: '0', relations: [{ name: 'Budi', position: '', company: 'PT X', business_type: '' }] });
    assert.equal(missing.items.type, false, 'Other requires a note');
    assert.equal(missing.items.value, false);
    assert.equal(missing.items.position, false);
    assert.equal(missing.filledCount, 6);
});

test('settlement outcome is derived from the realization in exact cents', () => {
    assert.deepEqual(settlementOutcome(100000000, '750000.50'), { outcome: 'REFUND', differenceCents: 24999950 });
    assert.deepEqual(settlementOutcome(100000000, '1250000'), { outcome: 'SHORTFALL', differenceCents: 25000000 });
    assert.deepEqual(settlementOutcome(100000000, '1000000.00'), { outcome: 'BALANCED', differenceCents: 0 });
    assert.equal(settlementOutcome(100000000, '').outcome, null);
    assert.equal(settlementOutcome(100000000, '1.000.000').outcome, null);
});

test('relation rows: add caps at the maximum, remove keeps one empty row, suggestion fills a blank row', () => {
    const form = gaClaimForm({ claimType: 'Entertainment Sales', maxRelations: 2, labels: { relationAdded: 'row :row added', relationRemoved: 'row :row removed' } });
    form.addRelation();
    form.addRelation();
    assert.equal(form.relations.length, 2);
    form.removeRelation(1);
    form.removeRelation(0);
    assert.equal(form.relations.length, 1);
    assert.equal(form.announcement, 'row 1 removed');
    form.pickSuggestion({ target: { value: 'x', selectedOptions: [{ dataset: { name: 'Maya', position: 'Supervisor', company: 'PT Y', businessType: 'Manufaktur' } }] } });
    assert.deepEqual(form.relations, [{ name: 'Maya', position: 'Supervisor', company: 'PT Y', business_type: 'Manufaktur' }]);
    assert.equal(form.isImmediate, true);
});

test('settlement form message fills the difference', () => {
    const form = gaSettlementForm({ advanceAmount: '1000000.00', realization: '750000', labels: { outcomeRefund: 'Sisa :amount' } });
    assert.equal(form.outcome, 'REFUND');
    assert.equal(form.outcomeMessage, 'Sisa Rp 250.000,00');
});
