import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.HTMLTextAreaElement ??= class {};
globalThis.HTMLInputElement ??= class {};
globalThis.document ??= { querySelector: () => null };

const { supplierAuditForm } = await import('../../resources/js/supplier-audit-form.js');

const labels = {
    progress: ':filled/:total',
    sectionPicker: ':current/:total',
    sectionStates: {},
    confirmTitle: 'Submit?',
    confirmText: 'Scored :scored · N/A :na',
    confirmYes: 'Submit',
    cancel: 'Close',
};

function makeForm(scheme, answers) {
    const form = supplierAuditForm({
        scheme,
        answers,
        sections: [{ code: '1', title: 'PROCESS QUALITY CONTROL', ids: Object.keys(answers) }],
        labels,
        autosaveUrl: '/autosave',
    });
    form.$dispatch = () => {};
    return form;
}

const settle = (form) => clearTimeout(form.timer);

function key(form, id, value) {
    const event = { key: value, target: { hasAttribute: () => false }, preventDefault() { this.prevented = true; } };
    form.onRowKeydown(event, id);
    settle(form);
    return event;
}

test('scale scheme: 0 and N/A are complete answers, blank is not', () => {
    const form = makeForm('scale', { 1: { rating: '0' }, 2: { rating: 'NA' }, 3: { rating: null }, 4: { rating: '' } });
    assert.equal(form.usesScale, true);
    assert.deepEqual([form.isComplete('1'), form.isComplete('2'), form.isComplete('3'), form.isComplete('4')], [true, true, false, false]);
    assert.equal(form.filled, 2);
    assert.equal(form.scoredCount, 1);
    assert.equal(form.naCount, 1);
});

test('scale scheme: setRating queues only the rating for autosave', () => {
    const form = makeForm('scale', { 7: { rating: null } });
    form.setRating('7', 3);
    settle(form);
    assert.deepEqual(form.answers['7'], { rating: '3' });
    assert.deepEqual(form.pending['7'], { rating: '3' });

    form.pending = {};
    form.setRating('7', '3');
    settle(form);
    assert.deepEqual(form.pending, {}, 'Unchanged rating is not re-queued.');
});

test('scale scheme: keyboard 0–4 rates, N marks N/A, Y/T/5 do nothing', () => {
    const form = makeForm('scale', { 1: { rating: null } });
    assert.equal(key(form, '1', '0').prevented, true);
    assert.equal(form.answers['1'].rating, '0');
    key(form, '1', 'n');
    assert.equal(form.answers['1'].rating, 'NA');
    for (const ignored of ['t', 'y', '5']) {
        key(form, '1', ignored);
        assert.deepEqual(form.answers['1'], { rating: 'NA' }, `"${ignored}" must not change a scale answer`);
    }
});

test('yes/no scheme keeps the original shortcuts and payload', () => {
    const form = makeForm(undefined, { 1: { answer: null, score: null } });
    assert.equal(form.usesScale, false);
    key(form, '1', 'y');
    key(form, '1', '4');
    assert.deepEqual(form.answers['1'], { answer: 'YES', score: 4 });
    assert.deepEqual(form.pending['1'], { answer: 'YES', score: 4 });
    key(form, '1', 't');
    assert.deepEqual(form.answers['1'], { answer: 'NO', score: null });
    form.setRating('1', '3');
    assert.equal(form.answers['1'].rating, undefined, 'setRating is ignored outside the scale scheme.');
});

test('autosave clears only entries that did not change while the request was in flight', async () => {
    const form = makeForm('scale', { 1: { rating: null }, 2: { rating: null } });
    form.setRating('1', '2');
    form.setRating('2', '4');
    settle(form);

    globalThis.fetch = async (_url, options) => {
        assert.deepEqual(JSON.parse(options.body), { action: 'draft', answers: { 1: { rating: '2' }, 2: { rating: '4' } } });
        form.setRating('2', 'NA'); // changed while saving
        settle(form);
        return { ok: true, status: 200, json: async () => ({ saved_label: '10:00' }) };
    };
    const originalFlush = form.flush.bind(form);
    form.flush = async () => {}; // stop the follow-up flush; the queue is inspected directly
    await originalFlush();

    assert.equal(form.saveState, 'saved');
    assert.deepEqual(form.pending, { 2: { rating: 'NA' } });
    delete globalThis.fetch;
});

test('autosave does not enter an infinite retry loop on 403 or non-row 422 errors', async () => {
    for (const status of [403, 422]) {
        const form = makeForm('scale', { 1: { rating: null } });
        form.setRating('1', '3');
        settle(form);
        form.timer = null;

        globalThis.fetch = async () => ({
            ok: false,
            status,
            json: async () => (status === 422 ? { errors: { answers: ['Locked'] } } : {}),
        });
        await form.flush();
        delete globalThis.fetch;

        assert.equal(form.saveState, 'failed');
        assert.equal(form.timer, null, `HTTP ${status} without row-level recovery must not schedule an infinite retry.`);
    }
});

test('keyboard shortcuts ignore IME composition events', () => {
    const form = makeForm('scale', { 1: { rating: null } });
    const event = { key: '3', isComposing: true, target: { hasAttribute: () => false }, preventDefault() { this.prevented = true; } };
    form.onRowKeydown(event, '1');
    settle(form);
    assert.equal(event.prevented, undefined);
    assert.equal(form.answers['1'].rating, null);
});

test('submit ignores concurrent double-clicks while confirmation is open', async () => {
    const form = makeForm('scale', { 1: { rating: '4' } });
    let confirmCalls = 0;
    let resolveConfirm;
    let submitted = 0;
    form.$refs = { form: { requestSubmit() { submitted += 1; } } };
    globalThis.window = {
        AdasiAlert: {
            confirm() {
                confirmCalls += 1;
                return new Promise((resolve) => { resolveConfirm = resolve; });
            },
        },
    };

    const first = form.submit();
    const second = form.submit();
    await Promise.resolve();
    resolveConfirm({ isConfirmed: true });
    await Promise.all([first, second]);
    delete globalThis.window;

    assert.equal(confirmCalls, 1, 'Second click while confirm dialog is pending must be ignored.');
    assert.equal(submitted, 1);
});
