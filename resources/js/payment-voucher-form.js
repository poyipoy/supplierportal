export const OPTIONAL_SUPPORTING_TYPES = [
    'Entertainment Sales',
    'UPD Employee',
    'UPD Sales',
    'Advance Payment',
];

export function requiresSupportingAttachment(claimType) {
    return !OPTIONAL_SUPPORTING_TYPES.includes(String(claimType || ''));
}

/**
 * Parse a decimal amount string/number into exact integer cents (2 decimal places).
 * Negative or malformed inputs safely return 0.
 *
 * @param {string|number|null|undefined} value
 * @returns {number}
 */
export function parseDecimalToCents(value) {
    if (value === null || value === undefined) {
        return 0;
    }

    const raw = String(value).trim();
    if (raw === '' || !/^\d+(?:\.\d+)?$/.test(raw)) {
        return 0;
    }

    const [wholePart, fracPart = ''] = raw.split('.');
    const paddedFrac = `${fracPart}00`.slice(0, 2);
    const whole = Number.parseInt(wholePart, 10);
    const frac = Number.parseInt(paddedFrac, 10);

    if (!Number.isSafeInteger(whole) || !Number.isSafeInteger(frac)) {
        return 0;
    }

    const cents = whole * 100 + frac;

    return Number.isSafeInteger(cents) ? cents : 0;
}

/**
 * Format integer cents into Indonesian decimal notation (e.g. 10.897.500,25).
 *
 * @param {number} cents
 * @returns {string}
 */
export function formatIdrCents(cents) {
    if (!Number.isFinite(cents)) {
        return '0,00';
    }

    const sign = cents < 0 ? '-' : '';
    const abs = Math.abs(Math.trunc(cents));
    const whole = Math.floor(abs / 100);
    const frac = String(abs % 100).padStart(2, '0');
    const formattedWhole = String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, '.');

    return `${sign}${formattedWhole},${frac}`;
}

/**
 * Compute authoritative preview voucher component totals using integer cents.
 *
 * @param {{ dpp?: string|number, ppn?: string|number, pph?: string|number, bankFee?: string|number }} input
 */
export function computeVoucherTotals({ dpp = 0, ppn = 0, pph = 0, bankFee = 0 } = {}) {
    const dppCents = parseDecimalToCents(dpp);
    const ppnCents = parseDecimalToCents(ppn);
    const pphCents = parseDecimalToCents(pph);
    const bankFeeCents = parseDecimalToCents(bankFee);
    const netCents = dppCents + ppnCents - pphCents - bankFeeCents;

    return {
        dppCents,
        ppnCents,
        pphCents,
        bankFeeCents,
        netCents,
        isPositive: dppCents > 0 && netCents > 0,
    };
}

/**
 * Destination bank fields are always required because Bank Transfer is standard.
 *
 * @param {string} paymentMethod
 * @returns {boolean}
 */
export function shouldRequireBankFields(paymentMethod = 'BANK') {
    return paymentMethod === 'BANK';
}

/**
 * Alpine.js controller for the unified Payment Voucher & Employee Claim creation form.
 *
 * @param {Record<string, any>} config
 */
export function paymentVoucherForm(config = {}) {
    const initialPpn = parseDecimalToCents(config.ppn);
    const initialPph = parseDecimalToCents(config.pph);
    const initialBankFee = parseDecimalToCents(config.bankFee);

    const initialEmployeeId = config.employeeId ? String(config.employeeId) : '';
    const employeeMap = config.employeeMap || {};
    let initialEmployeeBankAccountId = config.employeeBankAccountId ? String(config.employeeBankAccountId) : '';
    if (!initialEmployeeBankAccountId && initialEmployeeId && employeeMap[initialEmployeeId]) {
        const accounts = Array.isArray(employeeMap[initialEmployeeId].bank_accounts)
            ? employeeMap[initialEmployeeId].bank_accounts
            : [];
        if (accounts.length > 0) {
            const primary = accounts.find((acc) => acc.is_primary) || accounts[0];
            initialEmployeeBankAccountId = String(primary.id);
        }
    }

    return {
        payeeType: config.payeeType || 'SUPPLIER',
        supplierHash: config.supplierHash ? String(config.supplierHash) : '',
        employeeId: initialEmployeeId,
        employeeBankAccountId: initialEmployeeBankAccountId,
        claimType: config.claimType ? String(config.claimType) : '',
        paymentMethod: 'BANK',
        dpp: config.dpp ?? '',
        ppn: config.ppn ?? '0',
        pph: config.pph ?? '0',
        bankFee: config.bankFee ?? '0',
        showBreakdown: Boolean(config.forceBreakdown || initialPpn > 0 || initialPph > 0 || initialBankFee > 0),
        lastEntertainmentDetail: null,
        lastUpdDetail: null,
        supplierMap: config.supplierMap || {},
        employeeMap,

        init() {
            const syncFromDom = (selector, prop) => {
                const el = this.$el.querySelector(selector);
                if (el && el.value) {
                    this[prop] = String(el.value);
                }
            };
            syncFromDom('select[name="payee_supplier_hash"]', 'supplierHash');
            syncFromDom('select[name="payee_employee_id"]', 'employeeId');
            syncFromDom('select[name="claim_type"]', 'claimType');
            this.syncDefaultEmployeeBankAccount();
            this.syncSelectedEmployeeNpk({ force: false });
        },

        syncDefaultEmployeeBankAccount() {
            const accounts = this.selectedEmployeeBankAccounts;
            if (accounts.length === 0) {
                this.employeeBankAccountId = '';
                return;
            }
            const exists = accounts.some((acc) => String(acc.id) === String(this.employeeBankAccountId));
            if (!exists) {
                const primary = accounts.find((acc) => acc.is_primary) || accounts[0];
                this.employeeBankAccountId = String(primary.id);
            }
        },

        handleFieldChange(event) {
            const target = event?.target;
            if (!target || !target.name) {
                return;
            }
            if (target.name === 'payee_type') {
                this.payeeType = String(target.value || '');
                this.applyEntertainmentTotal();
                this.applyUpdTotal();
            } else if (target.name === 'payee_supplier_hash') {
                this.supplierHash = String(target.value || '');
            } else if (target.name === 'payee_employee_id') {
                this.employeeId = String(target.value || '');
                this.syncDefaultEmployeeBankAccount();
                this.syncSelectedEmployeeNpk({ force: true });
            } else if (target.name === 'employee_bank_account_id') {
                this.employeeBankAccountId = String(target.value || '');
            } else if (target.name === 'claim_type') {
                this.claimType = String(target.value || '');
                this.applyEntertainmentTotal();
                this.applyUpdTotal();
                this.syncSelectedEmployeeNpk({ force: false });
            }
        },

        syncSelectedEmployeeNpk({ force = false } = {}) {
            const npk = String(this.selectedEmployee?.npk || '');
            const input = this.$el?.querySelector?.('input[name="upd_npk"]');
            if (!input) {
                return;
            }
            const current = String(input.value || '').trim();
            if (!force && (current !== '' || npk === '')) {
                return;
            }
            input.value = npk;
            input.dispatchEvent(new Event('input', { bubbles: true }));
        },

        get isEmployeeClaim() {
            return this.payeeType === 'EMPLOYEE';
        },

        get isAdvanceEmployeeClaim() {
            return this.isEmployeeClaim && this.claimType === 'Advance Payment';
        },

        get isEntertainmentEmployeeClaim() {
            return this.isEmployeeClaim && this.claimType === 'Entertainment Sales';
        },

        get isUpdEmployeeClaim() {
            return this.isEmployeeClaim && ['UPD Employee', 'UPD Sales'].includes(this.claimType);
        },

        get isSupportingOptionalEmployeeClaim() {
            return this.isEmployeeClaim && this.claimType !== '' && !requiresSupportingAttachment(this.claimType);
        },

        get requiresSupportingDocument() {
            return !this.isSupportingOptionalEmployeeClaim;
        },

        get selectedEmployeeRequiresDeptHead() {
            if (!this.isEmployeeClaim || !this.claimType) {
                return false;
            }
            const requiredTypes = this.selectedEmployee?.dept_head?.required_types;
            if (!Array.isArray(requiredTypes)) {
                return this.claimType === 'Advance Payment';
            }
            return requiredTypes.includes(this.claimType);
        },

        applyEntertainmentTotal() {
            if (!this.isEntertainmentEmployeeClaim || !this.lastEntertainmentDetail) {
                return;
            }
            const detail = this.lastEntertainmentDetail;
            const nextDecimal = typeof detail?.totalDecimal === 'string' ? detail.totalDecimal : '';
            if (nextDecimal !== '') {
                this.dpp = nextDecimal;
            } else if (Number(detail?.totalCents ?? 0) === 0) {
                this.dpp = '';
            }
        },

        handleEntertainmentTotal(detail) {
            this.lastEntertainmentDetail = detail || null;
            this.applyEntertainmentTotal();
        },

        applyUpdTotal() {
            if (!this.isUpdEmployeeClaim || !this.lastUpdDetail) {
                return;
            }
            const detail = this.lastUpdDetail;
            const nextDecimal = typeof detail?.totalDecimal === 'string' ? detail.totalDecimal : '';
            if (nextDecimal !== '') {
                this.dpp = nextDecimal;
            } else if (Number(detail?.totalCents ?? 0) === 0) {
                this.dpp = '';
            }
        },

        handleUpdTotal(detail) {
            this.lastUpdDetail = detail || null;
            this.applyUpdTotal();
        },

        get selectedSupplier() {
            return this.supplierHash && this.supplierMap[this.supplierHash]
                ? this.supplierMap[this.supplierHash]
                : null;
        },

        get selectedEmployee() {
            return this.employeeId && this.employeeMap[String(this.employeeId)]
                ? this.employeeMap[String(this.employeeId)]
                : null;
        },

        get selectedEmployeeOpenAdvance() {
            const raw = this.isEmployeeClaim ? this.selectedEmployee?.open_advance : null;
            if (!raw || !raw.has_open) {
                return { has_open: false, count: 0, numbers: [] };
            }
            return {
                has_open: true,
                count: Number(raw.count || 0),
                numbers: Array.isArray(raw.numbers) ? raw.numbers : [],
            };
        },

        get selectedEmployeeBankAccounts() {
            const emp = this.selectedEmployee;
            return emp && Array.isArray(emp.bank_accounts) ? emp.bank_accounts : [];
        },

        get selectedEmployeeBankAccount() {
            const accounts = this.selectedEmployeeBankAccounts;
            if (accounts.length === 0) {
                return this.selectedEmployee;
            }
            return accounts.find((acc) => String(acc.id) === String(this.employeeBankAccountId))
                || accounts.find((acc) => acc.is_primary)
                || accounts[0];
        },

        get needsBankFields() {
            return true;
        },

        get totals() {
            if (this.isEmployeeClaim) {
                return computeVoucherTotals({
                    dpp: this.dpp,
                    ppn: 0,
                    pph: 0,
                    bankFee: 0,
                });
            }

            return computeVoucherTotals({
                dpp: this.dpp,
                ppn: this.ppn,
                pph: this.pph,
                bankFee: this.bankFee,
            });
        },

        get formattedNet() {
            return formatIdrCents(this.totals.netCents);
        },

        get supplierMissingVerifiedBank() {
            return (
                this.payeeType === 'SUPPLIER'
                && this.selectedSupplier !== null
                && !this.selectedSupplier.has_verified_bank
            );
        },
    };
}
