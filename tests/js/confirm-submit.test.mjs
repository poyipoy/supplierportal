import test from 'node:test';
import assert from 'node:assert/strict';
import { handleConfirmSubmitEvent } from '../../resources/js/confirm-submit.js';

function createForm({
    mode = 'confirm',
    title = 'Discard draft?',
    text = 'Changes will be lost.',
    ok = 'Discard',
    cancel = 'Cancel',
    validate = undefined,
    useButtonSubmit = undefined,
    valid = true,
} = {}) {
    const calls = { reportValidity: 0, submit: 0 };
    const dataset = {
        adasiConfirmSubmit: mode,
        confirmTitle: title,
        confirmText: text,
        confirmOk: ok,
        confirmCancel: cancel,
    };
    if (validate !== undefined) dataset.confirmValidate = validate;
    if (useButtonSubmit !== undefined) dataset.confirmUseButtonSubmit = useButtonSubmit;

    return {
        calls,
        dataset,
        matches(selector) {
            return selector === 'form[data-adasi-confirm-submit]';
        },
        reportValidity() {
            calls.reportValidity += 1;
            return valid;
        },
        submit() {
            calls.submit += 1;
        },
    };
}

function createEvent(form, defaultPrevented = false) {
    const event = {
        target: form,
        defaultPrevented,
        preventDefault() {
            this.defaultPrevented = true;
        },
    };
    return event;
}

test('standard confirm submits form only when user confirms', async () => {
    const form = createForm({ mode: 'confirm' });
    const event = createEvent(form);
    let capturedOptions = null;

    const win = {
        AdasiAlert: {
            confirm(options) {
                capturedOptions = options;
                return Promise.resolve({ isConfirmed: true });
            },
        },
    };

    const handled = handleConfirmSubmitEvent(event, win);
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(handled, true);
    assert.equal(event.defaultPrevented, true);
    assert.deepEqual(capturedOptions, {
        title: 'Discard draft?',
        text: 'Changes will be lost.',
        confirmText: 'Discard',
        cancelText: 'Cancel',
    });
    assert.equal(form.calls.submit, 1);
});

test('danger confirm does not submit when dismissed', async () => {
    const form = createForm({ mode: 'danger' });
    const event = createEvent(form);
    let dangerCalled = false;

    const win = {
        AdasiAlert: {
            confirmDanger() {
                dangerCalled = true;
                return Promise.resolve({ isConfirmed: false });
            },
        },
    };

    handleConfirmSubmitEvent(event, win);
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(dangerCalled, true);
    assert.equal(form.calls.submit, 0);
});

test('data-confirm-validate blocks confirmation dialog when form is invalid', async () => {
    const form = createForm({ validate: 'true', valid: false });
    const event = createEvent(form);
    let confirmCalled = false;

    const win = {
        AdasiAlert: {
            confirm() {
                confirmCalled = true;
                return Promise.resolve({ isConfirmed: true });
            },
        },
    };

    handleConfirmSubmitEvent(event, win);
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(event.defaultPrevented, true);
    assert.equal(form.calls.reportValidity, 1);
    assert.equal(confirmCalled, false);
    assert.equal(form.calls.submit, 0);
});

test('data-confirm-use-button-submit delegates to AdasiButton.submitForm when available', async () => {
    const form = createForm({ useButtonSubmit: 'true' });
    const event = createEvent(form);
    let submittedForm = null;

    const win = {
        AdasiAlert: {
            confirm: () => Promise.resolve({ isConfirmed: true }),
        },
        AdasiButton: {
            submitForm(target) {
                submittedForm = target;
            },
        },
    };

    handleConfirmSubmitEvent(event, win);
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(submittedForm, form);
    assert.equal(form.calls.submit, 0);
});

test('ignores already prevented events and non-matching elements', () => {
    const form = createForm();
    const prevented = createEvent(form, true);
    assert.equal(handleConfirmSubmitEvent(prevented, {}), false);

    const unrelated = { matches: () => false };
    assert.equal(handleConfirmSubmitEvent(createEvent(unrelated), {}), false);
});

test('re-prompts on a subsequent submit when the form stays on the page', async () => {
    const form = createForm({ mode: 'confirm' });
    let confirmCalls = 0;
    const win = {
        AdasiAlert: {
            confirm() {
                confirmCalls += 1;
                return Promise.resolve({ isConfirmed: true });
            },
        },
    };

    handleConfirmSubmitEvent(createEvent(form), win);
    await new Promise((resolve) => setImmediate(resolve));
    handleConfirmSubmitEvent(createEvent(form), win);
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(confirmCalls, 2);
    assert.equal(form.calls.submit, 2);
});
