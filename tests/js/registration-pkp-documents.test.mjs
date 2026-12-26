import test from 'node:test';
import assert from 'node:assert/strict';
import { supplierRegistrationWizard } from '../../resources/js/alpine/supplier-registration-wizard.js';

const origDocument = globalThis.document;
test.afterEach(() => {
    globalThis.document = origDocument;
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
