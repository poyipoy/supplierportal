import test from 'node:test';
import assert from 'node:assert/strict';
import {
    parseDecimalToCents,
    formatIdrCents,
    computeVoucherTotals,
    shouldRequireBankFields,
    paymentVoucherForm,
} from '../../resources/js/payment-voucher-form.js';

test('parseDecimalToCents converts valid decimal strings into integer cents safely', () => {
    assert.equal(parseDecimalToCents('10000000'), 1000000000);
    assert.equal(parseDecimalToCents('12500.75'), 1250075);
    assert.equal(parseDecimalToCents('0.10') + parseDecimalToCents('0.20'), 30);
    assert.equal(parseDecimalToCents(''), 0);
    assert.equal(parseDecimalToCents('invalid'), 0);
    assert.equal(parseDecimalToCents('-500'), 0);
});

test('computeVoucherTotals computes exact net cents without floating point drift', () => {
    const result = computeVoucherTotals({
        dpp: '10000000.10',
        ppn: '1100000.20',
        pph: '200000.05',
        bankFee: '2500.00',
    });

    assert.equal(result.dppCents, 1000000010);
    assert.equal(result.ppnCents, 110000020);
    assert.equal(result.pphCents, 20000005);
    assert.equal(result.bankFeeCents, 250000);
    assert.equal(result.netCents, 1089750025);
    assert.equal(result.isPositive, true);
    assert.equal(formatIdrCents(result.netCents), '10.897.500,25');
});

test('computeVoucherTotals flags zero or negative net totals', () => {
    const zeroResult = computeVoucherTotals({
        dpp: '100000',
        ppn: '0',
        pph: '100000',
        bankFee: '0',
    });
    assert.equal(zeroResult.netCents, 0);
    assert.equal(zeroResult.isPositive, false);
});

test('shouldRequireBankFields only returns true when paymentMethod is BANK', () => {
    assert.equal(shouldRequireBankFields('BANK'), true);
    assert.equal(shouldRequireBankFields('KAS'), false);
});

test('paymentVoucherForm enforces BANK method, requires bank fields, and isolates Employee Claim totals', () => {
    const form = paymentVoucherForm({
        payeeType: 'EMPLOYEE',
        dpp: '450000',
        ppn: '49500',
        pph: '9000',
        bankFee: '2500',
        employeeMap: {
            '12': {
                id: 12,
                name: 'Siti Rahma',
                department: 'QC',
                bank_name: 'BCA',
                account_number: '1122334455',
                account_holder_name: 'Siti Rahma',
            },
        },
        supplierMap: {
            sup1: {
                hash: 'sup1',
                name: 'PT Unverified',
                has_verified_bank: false,
            },
        },
    });

    assert.equal(form.paymentMethod, 'BANK');
    assert.equal(form.needsBankFields, true);
    assert.equal(form.isEmployeeClaim, true);
    assert.equal(form.totals.netCents, 45000000);
    assert.equal(form.formattedNet, '450.000,00');

    form.handleFieldChange({ target: { name: 'payee_employee_id', value: '12' } });
    form.handleFieldChange({ target: { name: 'claim_type', value: 'Business Travel' } });
    assert.equal(form.selectedEmployee?.name, 'Siti Rahma');
    assert.equal(form.claimType, 'Business Travel');
    assert.deepEqual(form.selectedEmployeeOpenAdvance, { has_open: false, count: 0, numbers: [] });
    assert.equal(form.isAdvanceEmployeeClaim, false);
    assert.equal(form.isSupportingOptionalEmployeeClaim, false);
    assert.equal(form.requiresSupportingDocument, true);

    form.handleFieldChange({ target: { name: 'claim_type', value: 'Entertainment Sales' } });
    assert.equal(form.isSupportingOptionalEmployeeClaim, true);
    assert.equal(form.requiresSupportingDocument, false);

    form.handleFieldChange({ target: { name: 'claim_type', value: 'UPD Employee' } });
    assert.equal(form.isSupportingOptionalEmployeeClaim, true);
    assert.equal(form.requiresSupportingDocument, false);

    form.handleFieldChange({ target: { name: 'claim_type', value: 'Advance Payment' } });
    assert.equal(form.isAdvanceEmployeeClaim, true);
    assert.equal(form.isEntertainmentEmployeeClaim, false);
    assert.equal(form.isSupportingOptionalEmployeeClaim, true);
    assert.equal(form.requiresSupportingDocument, false);

    form.payeeType = 'SUPPLIER';
    form.handleFieldChange({ target: { name: 'payee_supplier_hash', value: 'sup1' } });
    assert.equal(form.isEmployeeClaim, false);
    assert.equal(form.isAdvanceEmployeeClaim, false);
    assert.equal(form.isEntertainmentEmployeeClaim, false);
    assert.equal(form.requiresSupportingDocument, true);
    assert.equal(form.supplierMissingVerifiedBank, true);
    assert.equal(form.totals.netCents, 48800000);
});

test('paymentVoucherForm syncs dpp from entertainment total when employee claim is Entertainment Sales', () => {
    const form = paymentVoucherForm({
        payeeType: 'EMPLOYEE',
        claimType: 'Entertainment Sales',
        dpp: '',
    });

    assert.equal(form.isEntertainmentEmployeeClaim, true);
    form.handleEntertainmentTotal({ totalCents: 108040000, totalDecimal: '1080400.00' });
    assert.equal(form.dpp, '1080400.00');
    assert.equal(form.formattedNet, '1.080.400,00');

    // Non-entertainment claim ignores entertainment total events.
    form.claimType = 'Business Travel';
    form.handleEntertainmentTotal({ totalCents: 5000000, totalDecimal: '50000.00' });
    assert.equal(form.dpp, '1080400.00');

    // Switching back to Entertainment Sales immediately syncs the latest entertainment total (clears stale manual DPP).
    form.dpp = '99999';
    form.handleFieldChange({ target: { name: 'claim_type', value: 'Entertainment Sales' } });
    assert.equal(form.dpp, '50000.00');
});

test('paymentVoucherForm syncs and switches multi-bank employee accounts cleanly', () => {
    const form = paymentVoucherForm({
        payeeType: 'EMPLOYEE',
        employeeId: '10',
        employeeMap: {
            '10': {
                id: 10,
                name: 'Andi Saputra',
                department: 'Finance',
                bank_name: 'BCA',
                account_number: '1111111111',
                account_holder_name: 'Andi Saputra',
                bank_accounts: [
                    {
                        id: 101,
                        label: 'Payroll',
                        bank_name: 'BCA',
                        account_number: '1111111111',
                        account_holder_name: 'Andi Saputra',
                        is_primary: true,
                    },
                    {
                        id: 102,
                        label: 'Reimburse',
                        bank_name: 'BANK MANDIRI',
                        account_number: '2222222222',
                        account_holder_name: 'Andi Saputra',
                        is_primary: false,
                    },
                ],
            },
            '20': {
                id: 20,
                name: 'Rina Wijaya',
                department: 'QC',
                bank_name: 'BRI',
                account_number: '3333333333',
                account_holder_name: 'Rina Wijaya',
                bank_accounts: [],
            },
        },
    });

    assert.equal(form.employeeBankAccountId, '101');
    assert.equal(form.selectedEmployeeBankAccounts.length, 2);
    assert.equal(form.selectedEmployeeBankAccount?.bank_name, 'BCA');

    form.handleFieldChange({ target: { name: 'employee_bank_account_id', value: '102' } });
    assert.equal(form.employeeBankAccountId, '102');
    assert.equal(form.selectedEmployeeBankAccount?.bank_name, 'BANK MANDIRI');
    assert.equal(form.selectedEmployeeBankAccount?.account_number, '2222222222');

    // Switching to an employee with no EmployeeBankAccount rows falls back cleanly
    form.handleFieldChange({ target: { name: 'payee_employee_id', value: '20' } });
    assert.equal(form.employeeBankAccountId, '');
    assert.equal(form.selectedEmployeeBankAccounts.length, 0);
    assert.equal(form.selectedEmployeeBankAccount?.bank_name, 'BRI');
});

test('paymentVoucherForm syncs UPD total and evaluates per-employee dynamic deptHead policy', () => {
    const form = paymentVoucherForm({
        payeeType: 'EMPLOYEE',
        employeeId: '10',
        claimType: 'UPD Sales',
        dpp: '',
        employeeMap: {
            '10': {
                id: 10,
                name: 'Sony Stiawan',
                npk: '5391',
                department: 'Sales',
                bank_accounts: [],
                dept_head: {
                    is_valid: true,
                    required_types: ['Advance Payment', 'UPD Sales'],
                },
            },
        },
    });

    assert.equal(form.isUpdEmployeeClaim, true);
    assert.equal(form.selectedEmployeeRequiresDeptHead, true);

    form.handleUpdTotal({ totalCents: 148553000, totalDecimal: '1485530.00' });
    assert.equal(form.dpp, '1485530.00');
    assert.equal(form.formattedNet, '1.485.530,00');

    form.handleFieldChange({ target: { name: 'claim_type', value: 'Reimburse/Claim' } });
    assert.equal(form.isUpdEmployeeClaim, false);
    assert.equal(form.selectedEmployeeRequiresDeptHead, false);
});

test('paymentVoucherForm syncs, updates, and clears upd_npk cleanly when switching employees', () => {
    const dispatched = [];
    const npkInput = {
        value: '',
        dispatchEvent(ev) {
            dispatched.push(ev.type);
        },
    };
    const originalEvent = globalThis.Event;
    globalThis.Event = class FakeEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.bubbles = Boolean(init.bubbles);
        }
    };

    try {
        const form = paymentVoucherForm({
            payeeType: 'EMPLOYEE',
            employeeId: '10',
            claimType: 'UPD Employee',
            employeeMap: {
                '10': { id: 10, name: 'Sony Stiawan', npk: '5391', department: 'Sales', bank_accounts: [] },
                '20': { id: 20, name: 'Budi Kosong', npk: '', department: 'GA', bank_accounts: [] },
                '30': { id: 30, name: 'Citra Baru', npk: '7742', department: 'Finance', bank_accounts: [] },
            },
        });
        form.$el = {
            querySelector(selector) {
                return selector === 'input[name="upd_npk"]' ? npkInput : null;
            },
        };

        form.init();
        assert.equal(npkInput.value, '5391');

        // Switching to an employee with no NPK clears stale NPK instead of leaking previous user's NPK.
        form.handleFieldChange({ target: { name: 'payee_employee_id', value: '20' } });
        assert.equal(npkInput.value, '');

        // Switching to another employee with NPK autofills new NPK.
        form.handleFieldChange({ target: { name: 'payee_employee_id', value: '30' } });
        assert.equal(npkInput.value, '7742');

        // Manual correction is preserved when switching claim_type back and forth.
        npkInput.value = '9999';
        form.handleFieldChange({ target: { name: 'claim_type', value: 'UPD Sales' } });
        assert.equal(npkInput.value, '9999');
        assert.ok(dispatched.length >= 3);
    } finally {
        globalThis.Event = originalEvent;
    }
});


