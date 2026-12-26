import { readAlpineConfig } from './alpine/config-reader.js';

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
export function paymentVoucherForm(initialConfig = null) {
    const config = initialConfig || {};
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
        labels: config.labels || {},

        init() {
            if (!initialConfig) {
                const cfg = readAlpineConfig(this.$el, {});
                this.payeeType = cfg.payeeType || 'SUPPLIER';
                this.supplierHash = cfg.supplierHash ? String(cfg.supplierHash) : '';
                this.employeeId = cfg.employeeId ? String(cfg.employeeId) : '';
                this.employeeBankAccountId = cfg.employeeBankAccountId ? String(cfg.employeeBankAccountId) : '';
                this.claimType = cfg.claimType ? String(cfg.claimType) : '';
                this.dpp = cfg.dpp ?? '';
                this.ppn = cfg.ppn ?? '0';
                this.pph = cfg.pph ?? '0';
                this.bankFee = cfg.bankFee ?? '0';
                this.supplierMap = cfg.supplierMap || {};
                this.employeeMap = cfg.employeeMap || {};
                this.labels = cfg.labels || {};
                const ppnC = parseDecimalToCents(this.ppn);
                const pphC = parseDecimalToCents(this.pph);
                const feeC = parseDecimalToCents(this.bankFee);
                this.showBreakdown = Boolean(cfg.forceBreakdown || ppnC > 0 || pphC > 0 || feeC > 0);
            }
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

        get isNotEmployeeClaim() {
            return this.payeeType !== 'EMPLOYEE';
        },

        get isSupplierPayee() {
            return this.payeeType === 'SUPPLIER';
        },

        get isManualPayee() {
            return this.payeeType === 'MANUAL';
        },

        payeeTypeCardClass(type) {
            return this.payeeType === type
                ? 'tw:border-primary tw:bg-primary-container tw:text-primary-container-foreground'
                : 'tw:border-outline-strong tw:bg-surface tw:text-on-surface';
        },

        get isAdvanceEmployeeClaim() {
            return this.isEmployeeClaim && this.claimType === 'Advance Payment';
        },

        get isNotAdvanceEmployeeClaim() {
            return !this.isAdvanceEmployeeClaim;
        },

        get isEntertainmentEmployeeClaim() {
            return this.isEmployeeClaim && this.claimType === 'Entertainment Sales';
        },

        get isNotEntertainmentEmployeeClaim() {
            return !this.isEntertainmentEmployeeClaim;
        },

        get isUpdEmployeeClaim() {
            return this.isEmployeeClaim && ['UPD Employee', 'UPD Sales'].includes(this.claimType);
        },

        get isNotUpdEmployeeClaim() {
            return !this.isUpdEmployeeClaim;
        },

        get isComputedAmountMode() {
            return this.isEntertainmentEmployeeClaim || this.isUpdEmployeeClaim;
        },

        get descriptionRequired() {
            return !this.isEntertainmentEmployeeClaim && !this.isUpdEmployeeClaim;
        },

        get dppInputClass() {
            return this.isComputedAmountMode ? 'tw:bg-surface-container' : '';
        },

        get dppLabel() {
            return this.isEmployeeClaim ? (this.labels.claimAmount || '') : (this.labels.dppAmount || '');
        },

        get toggleBreakdownLabel() {
            return this.showBreakdown ? (this.labels.hideBreakdown || '') : (this.labels.showBreakdown || '');
        },

        get submitButtonLabel() {
            return this.isEmployeeClaim ? (this.labels.submitEmployeeClaim || '') : (this.labels.submitVoucher || '');
        },

        get showBreakdownFields() {
            return !this.isEmployeeClaim && this.showBreakdown;
        },

        toggleBreakdown() {
            this.showBreakdown = !this.showBreakdown;
        },

        get netAmountClass() {
            return this.totals.isPositive ? 'tw:text-on-surface' : 'tw:text-error';
        },

        get supportingOptionalNote() {
            return this.isAdvanceEmployeeClaim
                ? (this.labels.supportingAdvanceOptionalNote || '')
                : (this.labels.supportingOptionalNote || '');
        },

        get hasSelectedSupplier() {
            return this.selectedSupplier !== null;
        },

        get supplierHasVerifiedBank() {
            return Boolean(this.selectedSupplier?.has_verified_bank);
        },

        get supplierLacksVerifiedBank() {
            return Boolean(this.selectedSupplier && !this.selectedSupplier.has_verified_bank);
        },

        get hasSelectedEmployee() {
            return this.selectedEmployee !== null;
        },

        get hasSingleEmployeeBank() {
            return this.selectedEmployeeBankAccounts.length === 1;
        },

        get hasMultipleEmployeeBanks() {
            return this.selectedEmployeeBankAccounts.length > 1;
        },

        get firstEmployeeBankId() {
            return this.selectedEmployeeBankAccounts[0]?.id ?? '';
        },

        get employeeBankSelectDisabled() {
            return !this.isEmployeeClaim || this.selectedEmployeeBankAccounts.length <= 1;
        },

        employeeBankOptionSelected(acc) {
            return String(acc?.id) === String(this.employeeBankAccountId);
        },

        employeeBankOptionLabel(acc) {
            if (!acc) return '';
            const labelPart = acc.label ? ` [${acc.label}]` : '';
            const primaryPart = acc.is_primary ? ` (${this.labels.primaryBadge || ''})` : '';
            return `${acc.bank_name} · ${acc.account_number} (${acc.account_holder_name})${labelPart}${primaryPart}`;
        },

        get openAdvanceNoticeText() {
            return String(this.labels.openAdvanceNotice || '')
                .replace('__COUNT__', String(this.selectedEmployeeOpenAdvance.count))
                .replace('__NUMBERS__', this.selectedEmployeeOpenAdvance.numbers.join(', '));
        },

        get showDeptHeadNotice() {
            return Boolean(this.selectedEmployee && this.selectedEmployee.dept_head && this.selectedEmployeeRequiresDeptHead);
        },

        get deptHeadInvalid() {
            return Boolean(this.selectedEmployee?.dept_head && !this.selectedEmployee.dept_head.is_valid);
        },

        get deptHeadInvalidText() {
            return this.selectedEmployee?.dept_head?.has_head
                ? (this.labels.deptHeadInactive || '')
                : (this.labels.deptHeadRequired || '');
        },

        get deptHeadSelfEscalated() {
            return Boolean(this.selectedEmployee?.dept_head?.is_valid && this.selectedEmployee.dept_head.is_self_head);
        },

        get deptHeadEscalationText() {
            return String(this.labels.deptHeadEscalation || '').replace('__DEPT__', this.selectedEmployee?.dept_head?.department_name || '-');
        },

        get deptHeadTargetValid() {
            return Boolean(this.selectedEmployee?.dept_head?.is_valid && !this.selectedEmployee.dept_head.is_self_head);
        },

        get deptHeadTargetText() {
            return String(this.labels.deptHeadTarget || '')
                .replace('__DEPT__', this.selectedEmployee?.dept_head?.department_name || '-')
                .replace('__HEAD__', this.selectedEmployee?.dept_head?.head_name || '-');
        },

        handleRevealFieldEvent(event) {
            if (['ppn_amount', 'pph_amount', 'bank_fee'].includes(event?.detail?.key)) {
                this.showBreakdown = true;
            }
        },

        handleEntertainmentTotalEvent(event) {
            this.handleEntertainmentTotal(event?.detail);
        },

        handleUpdTotalEvent(event) {
            this.handleUpdTotal(event?.detail);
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

        get selectedEmployeeBankName() {
            return this.selectedEmployeeBankAccount?.bank_name || '';
        },

        get selectedEmployeeBankAccountNumber() {
            return this.selectedEmployeeBankAccount?.account_number || '';
        },

        get selectedEmployeeBankAccountHolder() {
            return this.selectedEmployeeBankAccount?.account_holder_name || '';
        },

        get selectedEmployeeBankLabel() {
            return this.selectedEmployeeBankAccount?.label || '';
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
