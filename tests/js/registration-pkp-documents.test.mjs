import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { supplierRegistrationWizard } from '../../resources/js/alpine/supplier-registration-wizard.js';

const origDocument = globalThis.document;
test.afterEach(() => {
    globalThis.document = origDocument;
});

test('every client error text belongs to its field, and an incomplete step shows one notice', () => {
    const view = readFileSync(new URL('../../resources/views/auth/supplier-register.blade.php', import.meta.url), 'utf8');
    const fields = [...view.matchAll(/x-model="formData\.(\w+)"\s+:aria-invalid="errors\.(\w+) \? 'true' : 'false'"\s+aria-describedby="(\w+)"/g)];
    assert.equal(fields.length, 13);
    for (const [, model, error, described] of fields) {
        assert.deepEqual([error, described], [model, `${model}_error`]);
        assert.ok(view.includes(`<p id="${model}_error" x-show="errors.${model}"`), model);
    }
    assert.match(view, /x-show="clientStepError"\s+x-cloak\s+role="alert"/);

    const state = supplierRegistrationWizard();
    const toasts = [];
    Object.assign(state, { step: 1, validateStep: () => false, scrollToTop() {}, showWarningToast: (text) => toasts.push(text) });
    state.nextStep();
    state.goToStep(3);
    assert.deepEqual([state.step, toasts], [1, []], 'the notice in the page is the only one');
});

test('PKP wizard requires SPPKP and checkbox changes preserve the selected files', () => {
    const inputs = Object.fromEntries(['nib_file', 'npwp_file', 'sknr_file', 'sppkp_file'].map(id => [id, { files: id === 'sppkp_file' ? [] : [{ name: id + '.pdf' }] }]));
    globalThis.document = { getElementById: id => inputs[id] };
    const state = supplierRegistrationWizard();
    state.formData = { is_pkp: false };
    state.wizardMessages = {
        'registration.js.complete_step': 'complete_step',
        'registration.js.documents_missing': 'missing: :documents',
    };
    state.setStepError = () => {};
    const focus = [];
    state.focusField = id => focus.push(id);
    assert.equal(state.validateStep(4), true);
    state.formData.is_pkp = true;
    assert.equal(state.validateStep(4), false);
    assert.equal(focus.at(-1), 'sppkp_file');
    const file = { name: 'sppkp.pdf' };
    inputs.sppkp_file.files = [file];
    assert.equal(state.validateStep(4), true);
    state.formData.is_pkp = false;
    assert.equal(state.validateStep(4), true);
    state.formData.is_pkp = true;
    assert.equal(state.validateStep(4), true);
    assert.equal(inputs.sppkp_file.files[0], file);
    inputs.sppkp_file.files = [];
    assert.equal(state.validateStep(4), false);
});
