import { readAlpineConfig } from './config-reader.js';

export function adasiMaintenanceForm(initialConfig = null) {
    return {
        type: 'module',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.type = String(cfg.type ?? 'module');
        },

        get isModuleType() {
            return this.type === 'module';
        },
    };
}

export function adasiMaintenanceModuleGroup(initialConfig = null) {
    return {
        count: 0,
        total: 0,
        labels: {},

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.total = Number(cfg.total) || 0;
            this.labels = cfg.labels && typeof cfg.labels === 'object' ? cfg.labels : {};
            this.sync();
        },

        sync() {
            this.count = this.$el?.querySelectorAll?.('input[type=checkbox]:checked')?.length ?? 0;
        },

        toggleAll() {
            const next = this.count < this.total;
            this.$el?.querySelectorAll?.('input[type=checkbox]')?.forEach((box) => {
                box.checked = next;
            });
            this.sync();
        },

        get selectedCountText() {
            return String(this.labels.count ?? '')
                .replace(':count', String(this.count))
                .replace(':total', String(this.total));
        },

        get toggleLabel() {
            return this.count < this.total
                ? String(this.labels.selectAll ?? '')
                : String(this.labels.clearAll ?? '');
        },

        get toggleAriaLabel() {
            return this.count < this.total
                ? String(this.labels.selectAllIn ?? '')
                : String(this.labels.clearAllIn ?? '');
        },
    };
}

export function adasiTaxInvoiceNumber(initialConfig = null) {
    return {
        value: '',
        rawDigits: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.value = String(cfg.value ?? '');
            this.rawDigits = this.value.replace(/\D/g, '').slice(0, 17);
            if (this.rawDigits.length > 0) {
                this.value = this.formatDigits(this.rawDigits);
            }
        },

        formatDigits(digits) {
            const d = String(digits || '').replace(/\D/g, '').slice(0, 17);
            if (!d) return '';
            if (d.length === 16 && this.value && this.value.includes('-')) {
                return `${d.slice(0, 3)}.${d.slice(3, 6)}-${d.slice(6, 8)}.${d.slice(8)}`;
            }
            if (d.length <= 2) return d;
            if (d.length <= 4) return `${d.slice(0, 2)}.${d.slice(2)}`;
            if (d.length <= 6) return `${d.slice(0, 2)}.${d.slice(2, 4)}.${d.slice(4)}`;
            return `${d.slice(0, 2)}.${d.slice(2, 4)}.${d.slice(4, 6)}.${d.slice(6)}`;
        },

        get hasDigits() {
            return this.rawDigits.length > 0;
        },

        get isCoretax() {
            return this.rawDigits.length === 17;
        },

        get isEfaktur() {
            return this.rawDigits.length === 16;
        },

        get isIncomplete() {
            return this.rawDigits.length < 16;
        },

        get statusClass() {
            return (this.rawDigits.length === 17 || this.rawDigits.length === 16)
                ? 'tw:text-success tw:font-semibold'
                : 'tw:text-on-surface-variant';
        },

        get digitProgressText() {
            return globalThis.window?.AdasiI18n?.t
                ? globalThis.window.AdasiI18n.t('js.validation.digit_progress', { count: this.rawDigits.length, max: 17 })
                : `${this.rawDigits.length}/17`;
        },

        onInput(event) {
            const input = event?.target;
            if (!input) return;
            const oldCursor = input.selectionStart || 0;
            const oldVal = input.value;
            const digits = oldVal.replace(/\D/g, '').slice(0, 17);
            this.rawDigits = digits;
            const formatted = this.formatDigits(digits);
            this.value = formatted;

            const digitsBeforeCursor = oldVal.slice(0, oldCursor).replace(/\D/g, '').length;
            this.$nextTick?.(() => {
                input.value = formatted;
                let newCursor = formatted.length;
                if (digitsBeforeCursor === 0) {
                    newCursor = 0;
                } else if (digitsBeforeCursor < digits.length) {
                    let dCount = 0;
                    for (let i = 0; i < formatted.length; i++) {
                        if (/\d/.test(formatted[i])) dCount++;
                        if (dCount === digitsBeforeCursor) {
                            newCursor = i + 1;
                            break;
                        }
                    }
                }
                input.setSelectionRange?.(newCursor, newCursor);
            });
        },

        onPaste(event) {
            event?.preventDefault?.();
            const text = (event?.clipboardData || globalThis.window?.clipboardData)?.getData?.('text') || '';
            const digits = text.replace(/\D/g, '').slice(0, 17);
            this.rawDigits = digits;
            this.value = this.formatDigits(digits);
            this.$nextTick?.(() => {
                const input = this.$refs?.taxInput;
                if (input) {
                    input.value = this.value;
                    input.setSelectionRange?.(this.value.length, this.value.length);
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                }
            });
        },
    };
}

export function adasiLocalInvoiceWizard(initialConfig = null) {
    return {
        step: 1,
        isPkp: false,
        requiresDeliveryNote: false,
        isRevision: false,
        hasInvoice: false,
        hasTax: false,
        hasPo: false,
        hasGr: false,
        hasDn: false,
        hasSupporting: false,
        errorMessage: '',
        labels: {},

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.step = Number(cfg.initialStep) || 1;
            this.isPkp = Boolean(cfg.isPkp);
            this.requiresDeliveryNote = Boolean(cfg.requiresDeliveryNote);
            this.isRevision = Boolean(cfg.isRevision);
            this.hasInvoice = Number(cfg.existingInvoiceCount) > 0;
            this.hasTax = Number(cfg.existingTaxCount) > 0;
            this.hasPo = Number(cfg.existingPoCount) === 1;
            this.hasGr = Number(cfg.existingGrCount) > 0 && Number(cfg.existingGrCount) <= 5;
            this.hasDn = Number(cfg.existingDnCount) > 0;
            this.hasSupporting = Number(cfg.existingSuppCount) > 0;
            this.labels = cfg.labels && typeof cfg.labels === 'object' ? cfg.labels : {};

            this.$nextTick?.(() => this.checkFiles());
            ['file_invoice', 'file_tax_invoice', 'file_purchase_order', 'file_goods_receipt', 'file_delivery_note', 'file_supporting'].forEach((id) => {
                const el = document.getElementById(id);
                el?.addEventListener('change', () => {
                    this.checkFiles();
                    if (this.isStep1Complete) {
                        this.errorMessage = '';
                    }
                });
            });
        },

        get isStep1() {
            return this.step === 1;
        },

        get isStep2() {
            return this.step === 2;
        },

        get step1AriaCurrent() {
            return this.step === 1 ? 'step' : false;
        },

        get step2AriaCurrent() {
            return this.step === 2 ? 'step' : false;
        },

        get hasMissingDocuments() {
            return this.missingDocuments.length > 0;
        },

        get missingSummaryClass() {
            return this.errorMessage ? 'tw:font-semibold tw:text-error' : 'tw:text-on-surface-variant';
        },

        hasNextMissing(index) {
            return index < this.missingDocuments.length - 1;
        },

        goToStep1() {
            this.goToStep(1);
        },

        goToStep2() {
            this.goToStep(2);
        },

        handleRevealFieldEvent(event) {
            this.revealStepFor(event?.detail?.element);
        },

        handleFilesChangedEvent(event) {
            if (event?.detail) {
                this.updateFileCount(event.detail);
            }
        },

        updateFileCount({ id, count }) {
            const states = {
                file_invoice: 'hasInvoice',
                file_tax_invoice: 'hasTax',
                file_purchase_order: 'hasPo',
                file_goods_receipt: 'hasGr',
                file_delivery_note: 'hasDn',
                file_supporting: 'hasSupporting',
            };
            if (!states[id]) return;
            this[states[id]] = count > 0;
            if (id === 'file_purchase_order') this.hasPo = count === 1;
            if (id === 'file_goods_receipt') this.hasGr = count > 0 && count <= 5;
            if (this.isStep1Complete) this.errorMessage = '';
        },

        checkFiles() {
            ['file_invoice', 'file_tax_invoice', 'file_purchase_order', 'file_goods_receipt', 'file_delivery_note', 'file_supporting'].forEach((id) => {
                const input = document.getElementById(id);
                const retained = input?.closest('[x-data]')?.querySelectorAll('input[name="kept_document_ids[]"]').length || 0;
                this.updateFileCount({ id, count: retained + (input?.files?.length || 0) });
            });
        },

        get requiredDocuments() {
            return [
                { id: 'file_invoice', label: String(this.labels.physicalInvoice ?? ''), present: this.hasInvoice },
                ...(this.isPkp ? [{ id: 'file_tax_invoice', label: String(this.labels.taxInvoice ?? ''), present: this.hasTax }] : []),
                { id: 'file_purchase_order', label: String(this.labels.purchaseOrder ?? ''), present: this.hasPo },
                { id: 'file_goods_receipt', label: String(this.labels.goodsReceipt ?? ''), present: this.hasGr },
                ...(this.requiresDeliveryNote ? [{ id: 'file_delivery_note', label: String(this.labels.deliveryNote ?? ''), present: this.hasDn }] : []),
            ];
        },

        get missingDocuments() {
            return this.requiredDocuments.filter((doc) => !doc.present);
        },

        get requiredProgressText() {
            const total = this.requiredDocuments.length;
            return String(this.labels.requiredProgress ?? '')
                .replace(':done', () => String(total - this.missingDocuments.length))
                .replace(':total', () => String(total));
        },

        get isStep1Complete() {
            return this.hasInvoice && (!this.isPkp || this.hasTax) && this.hasPo && this.hasGr && (!this.requiresDeliveryNote || this.hasDn);
        },

        focusDocument(id) {
            const input = document.getElementById(id);
            input?.closest('[data-file-dropzone]')?.scrollIntoView?.({
                block: 'center',
                behavior: globalThis.window?.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
            });
            input?.closest('[x-data]')?.querySelector('[data-file-upload-trigger]')?.focus({ preventScroll: true });
        },

        focusMissingDoc(doc) {
            if (doc?.id) {
                this.focusDocument(doc.id);
            }
        },

        focusStepHeading(target) {
            const heading = document.querySelector?.(`[data-wizard-step="${target}"] h2`);
            if (!heading) return;
            heading.setAttribute('tabindex', '-1');
            heading.focus({ preventScroll: true });
        },

        goToStep(target) {
            if (target === 2) {
                this.checkFiles();
                if (!this.isStep1Complete) {
                    const missing = this.missingDocuments;
                    this.errorMessage = String(this.labels.missingFiles ?? '').replace(':files', () => missing.map((doc) => doc.label).join(', '));
                    missing.forEach((doc) => {
                        const input = document.getElementById(doc.id);
                        if (typeof input?.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
                            input.dispatchEvent(new CustomEvent('adasi:file-upload-missing', { detail: { message: String(this.labels.rowMissing ?? '') } }));
                        }
                    });
                    this.$nextTick?.(() => this.focusDocument(missing[0]?.id));
                    return;
                }
                this.errorMessage = '';
                ['file_invoice', 'file_tax_invoice', 'file_purchase_order', 'file_goods_receipt', 'file_delivery_note'].forEach((id) => {
                    document.getElementById(id)?.removeAttribute('required');
                });
            } else if (target === 1) {
                this.errorMessage = '';
            }
            if (target === this.step) return;
            this.step = target;
            this.$nextTick?.(() => {
                if (target === 2) {
                    globalThis.window?.dispatchEvent?.(new CustomEvent('adasi:local-invoice-validate'));
                }
                this.focusStepHeading(target);
            });
            globalThis.window?.scrollTo?.({ top: 0, behavior: globalThis.window?.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        },

        revealStepFor(element) {
            const container = element?.closest?.('[data-wizard-step]');
            const target = container ? Number(container.dataset.wizardStep) : null;
            if (target && target !== this.step) {
                this.errorMessage = '';
                this.step = target;
            }
        },
    };
}

export function adasiPrManageSuppliers(initialConfig = null) {
    return {
        pendingRemove: null,
        removeReason: '',
        confirmTemplate: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.confirmTemplate = String(cfg.confirmTemplate ?? '');
        },

        get hasPendingRemove() {
            return this.pendingRemove !== null;
        },

        get confirmText() {
            return this.pendingRemove ? this.confirmTemplate.replace(':supplier', this.pendingRemove.supplierName) : '';
        },

        get removeActionUrl() {
            return this.pendingRemove?.actionUrl || '#';
        },

        startRemove(actionUrl, supplierName) {
            this.pendingRemove = { actionUrl, supplierName };
            this.removeReason = '';
            this.$nextTick?.(() => this.$refs?.keepRemoveBtn?.focus?.({ preventScroll: true }));
        },

        startRemoveFromEl(event) {
            const btn = event?.currentTarget;
            if (!btn) return;
            this.startRemove(btn.dataset.removeUrl || '', btn.dataset.removeName || '');
        },

        cancelRemove() {
            this.pendingRemove = null;
            this.removeReason = '';
        },

        handleDialogClose(event) {
            if (event?.detail === 'manage-pr-suppliers' || event?.detail?.name === 'manage-pr-suppliers') {
                this.cancelRemove();
            }
        },
    };
}

export function adasiPrCancelDialog(initialConfig = null) {
    return {
        reason: '',
        touched: false,
        serverError: '',
        requiredMessage: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.reason = String(cfg.reason ?? '');
            this.touched = Boolean(cfg.touched);
            this.serverError = String(cfg.serverError ?? '');
            this.requiredMessage = String(cfg.requiredMessage ?? '');
        },

        get hasClientError() {
            return this.touched && this.reason.trim().length < 5;
        },

        get hasError() {
            return Boolean(this.serverError) || this.hasClientError;
        },

        get errorText() {
            if (this.serverError) return this.serverError;
            if (this.hasClientError) return this.requiredMessage;
            return '';
        },

        get reasonLengthText() {
            return `${this.reason.length}/1000`;
        },

        get ariaInvalidAttr() {
            return this.hasError ? 'true' : 'false';
        },

        get ariaDescribedBy() {
            return this.hasError ? 'pr-cancellation-reason-hint pr-cancellation-reason-error' : 'pr-cancellation-reason-hint';
        },

        get inputErrorClass() {
            return this.hasError ? 'is-invalid' : '';
        },

        onBlur() {
            this.touched = true;
        },

        onInput() {
            this.serverError = '';
        },

        validateBeforeSubmit(event) {
            this.touched = true;
            if (this.reason.trim().length < 5) {
                event?.preventDefault?.();
                this.$nextTick?.(() => this.$refs?.reasonInput?.focus?.());
            }
        },
    };
}

export function adasiSupplierAuditAssign(initialConfig = null) {
    return {
        rows: [],
        selected: [],
        search: '',
        labels: {},
        period: '',
        deadline: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.rows = Array.isArray(cfg.rows) ? cfg.rows : [];
            const initial = Array.isArray(cfg.initial) ? cfg.initial.map(String) : [];
            this.selected = initial.filter((value) => this.rows.some((row) => row.value === value && !row.disabled));
            this.labels = cfg.labels && typeof cfg.labels === 'object' ? cfg.labels : {};
            this.period = String(cfg.period ?? '');
            this.deadline = String(cfg.deadline ?? '');

            const dueInput = document.getElementById('due_date');
            if (dueInput) {
                dueInput.addEventListener('change', (e) => {
                    this.deadline = e.target.value;
                });
                dueInput.addEventListener('input', (e) => {
                    this.deadline = e.target.value;
                });
            }
            const syncBrowseValues = (vals) => {
                const host = this.$el?.querySelector?.('[data-lookup-entity="suppliers"]');
                if (host) host.dataset.lookupMultiValues = JSON.stringify(vals);
            };
            syncBrowseValues(this.selected);
            this.$watch?.('selected', (vals) => syncBrowseValues(vals));
            this.$el?.addEventListener?.('adasi:lookup-picked', (e) => {
                if (e.detail?.entity !== 'suppliers' || e.detail?.mode !== 'multi') return;
                const eligible = new Set(this.rows.filter((r) => !r.disabled).map((r) => String(r.value)));
                this.selected = (e.detail.values || []).map((v) => String(v)).filter((v) => eligible.has(v));
            });
        },

        get visibleRows() {
            const term = this.search.trim().toLowerCase();
            if (!term) return this.rows;
            return this.rows.filter((row) => `${row.label} ${row.email}`.toLowerCase().includes(term));
        },

        get hasNoVisibleRows() {
            return this.visibleRows.length === 0;
        },

        get selectedLabel() {
            return String(this.labels.selected ?? '').replace(':count', String(this.selected.length));
        },

        get skippedCount() {
            return this.rows.filter((row) => row.disabled).length;
        },

        get summaryLabel() {
            return String(this.labels.summary ?? '')
                .replace(':selected', String(this.selected.length))
                .replace(':skipped', String(this.skippedCount));
        },

        rowLabelClass(row) {
            return row?.disabled ? 'tw:cursor-not-allowed tw:opacity-60' : 'tw:cursor-pointer tw:hover:bg-surface-container';
        },

        periodPresetClass(presetLabel) {
            return this.period === presetLabel
                ? 'tw:border-primary tw:bg-primary-container tw:text-on-primary-container tw:font-semibold'
                : 'tw:border-outline-variant tw:bg-surface tw:text-on-surface-variant tw:hover:border-outline tw:hover:bg-surface-container tw:hover:text-on-surface';
        },

        deadlinePresetClass(presetValue) {
            return (this.deadline === presetValue || (!this.deadline && presetValue === ''))
                ? 'tw:border-primary tw:bg-primary-container tw:text-on-primary-container tw:font-semibold'
                : 'tw:border-outline-variant tw:bg-surface tw:text-on-surface-variant tw:hover:border-outline tw:hover:bg-surface-container tw:hover:text-on-surface';
        },

        setPeriod(value) {
            this.period = value;
            const input = document.getElementById('period_label');
            if (!input) return;
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            input.focus();
        },

        setDeadline(value) {
            this.deadline = value;
            const input = document.getElementById('due_date');
            if (!input) return;
            input.value = value;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        },

        activeLabel(row) {
            return String(this.labels.active ?? '').replace(':status', String(row?.status ?? ''));
        },

        selectAllVisible() {
            const values = new Set(this.selected);
            this.visibleRows.filter((row) => !row.disabled).forEach((row) => values.add(row.value));
            this.selected = [...values];
        },

        clearSelection() {
            this.selected = [];
        },
    };
}

export function adasiSupplierAuditScoreGuide() {
    return {
        init() {
            try {
                this.$el.open = globalThis.localStorage?.getItem('supplierAuditScoreGuide') !== 'closed';
            } catch {
                // ignore storage errors
            }
        },

        handleToggle() {
            try {
                globalThis.localStorage?.setItem('supplierAuditScoreGuide', this.$el.open ? 'open' : 'closed');
            } catch {
                // ignore storage errors
            }
        },
    };
}

export function adasiSupplierAuditRevision(initialConfig = null) {
    return {
        changeDue: false,

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.changeDue = Boolean(cfg.changeDue);
        },

        get isNotChangeDue() {
            return !this.changeDue;
        },
    };
}

export function adasiSupplierAuditAnswers(initialConfig = null) {
    return {
        filter: 'all',
        sectionCounts: {},
        counts: {},
        parentSiblings: {},
        rowMatchesMap: {},

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.sectionCounts = cfg.sectionCounts && typeof cfg.sectionCounts === 'object' ? cfg.sectionCounts : {};
            this.counts = cfg.counts && typeof cfg.counts === 'object' ? cfg.counts : {};
            this.parentSiblings = cfg.parentSiblings && typeof cfg.parentSiblings === 'object' ? cfg.parentSiblings : {};
            this.rowMatchesMap = cfg.rowMatchesMap && typeof cfg.rowMatchesMap === 'object' ? cfg.rowMatchesMap : {};
        },

        setFilter(key) {
            this.filter = String(key);
        },

        isFilterActive(key) {
            return this.filter === key ? 'true' : 'false';
        },

        filterBtnClass(key) {
            return this.filter === key
                ? 'tw:border-primary tw:bg-primary-container tw:text-on-primary-container'
                : 'tw:border-outline-variant tw:text-on-surface-variant tw:hover:bg-surface-container';
        },

        filterCountClass(key) {
            return this.filter === key ? 'tw:text-on-primary-container' : 'tw:text-on-surface-variant';
        },

        get hasNoMatches() {
            return Number(this.counts[this.filter] ?? 0) === 0;
        },

        parentVisible(parentCode) {
            if (this.filter === 'all') return true;
            const siblings = this.parentSiblings[parentCode];
            if (!Array.isArray(siblings)) return false;
            return siblings.some((code) => Number(this.sectionCounts[code]?.[this.filter] ?? 0) > 0);
        },

        sectionVisible(code) {
            return Number(this.sectionCounts[code]?.[this.filter] ?? 0) > 0;
        },

        rowVisible(rowKey) {
            if (this.filter === 'all') return true;
            return Boolean(this.rowMatchesMap[rowKey]?.[this.filter]);
        },

        expandAll() {
            this.$root?.querySelectorAll?.('details[data-answer-section]')?.forEach((d) => {
                d.open = true;
            });
        },

        collapseAll() {
            this.$root?.querySelectorAll?.('details[data-answer-section]')?.forEach((d) => {
                d.open = false;
            });
        },
    };
}

export function adasiGoodsLocationModal(initialConfig = null) {
    return {
        mode: 'create',
        formAction: '',
        storeUrl: '',
        editHash: '',
        labels: {},
        fields: {
            name: '',
            contact: '',
            address: '',
            city: '',
            country: '',
            country_unmapped: '',
            telephone: '',
            mobile: '',
            fax: '',
            email: '',
            is_default: false,
        },

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.mode = String(cfg.mode ?? 'create');
            this.formAction = String(cfg.formAction ?? '');
            this.storeUrl = String(cfg.storeUrl ?? '');
            this.editHash = String(cfg.editHash ?? '');
            this.labels = cfg.labels && typeof cfg.labels === 'object' ? cfg.labels : {};
            if (cfg.fields && typeof cfg.fields === 'object') {
                this.fields = { ...this.fields, ...cfg.fields, is_default: Boolean(cfg.fields.is_default) };
            }
        },

        get isEditMode() {
            return this.mode === 'edit';
        },

        get dialogTitle() {
            return this.isEditMode ? String(this.labels.edit ?? '') : String(this.labels.add ?? '');
        },

        get hasCountryUnmapped() {
            return Boolean(this.fields.country_unmapped);
        },

        get countryUnmappedText() {
            return String(this.labels.legacyCountryNotice ?? '').replace(':val', String(this.fields.country_unmapped ?? ''));
        },

        clearValidation() {
            const form = document.getElementById('goodsLocationModalForm');
            if (!form) return;
            form.querySelectorAll('.ui-field-error, .invalid-feedback, [data-async-error]').forEach((el) => el.remove());
            form.querySelectorAll('.is-invalid, [data-async-invalid]').forEach((el) => {
                el.classList.remove('is-invalid');
                el.removeAttribute('aria-invalid');
                el.removeAttribute('data-async-invalid');
            });
        },

        syncCountrySelect(value) {
            globalThis.window?.dispatchEvent?.(new CustomEvent('set-select-value', {
                detail: { name: 'country', value: String(value || ''), silent: true },
            }));
        },

        handleCountryChange(event) {
            if (event?.target?.tagName === 'SELECT') {
                this.fields.country = event.target.value;
                this.fields.country_unmapped = '';
            }
        },

        openCreate() {
            this.clearValidation();
            this.mode = 'create';
            this.editHash = '';
            this.formAction = this.storeUrl;
            this.fields = {
                name: '',
                contact: '',
                address: '',
                city: '',
                country: '',
                country_unmapped: '',
                telephone: '',
                mobile: '',
                fax: '',
                email: '',
                is_default: false,
            };
            this.syncCountrySelect('');
            globalThis.window?.AdasiUnsaved?.resetSnapshot?.(document.getElementById('goodsLocationModalForm'));
            this.$dispatch?.('open-ui-dialog', 'goods-location-form');
        },

        openEdit(loc) {
            if (!loc) return;
            this.clearValidation();
            this.mode = 'edit';
            this.editHash = loc.hash;
            this.formAction = loc.update_url;
            this.fields = {
                name: loc.name || '',
                contact: loc.contact || '',
                address: loc.address || '',
                city: loc.city || '',
                country: loc.country || '',
                country_unmapped: loc.country_unmapped || '',
                telephone: loc.telephone || '',
                mobile: loc.mobile || '',
                fax: loc.fax || '',
                email: loc.email || '',
                is_default: Boolean(loc.is_default),
            };
            this.syncCountrySelect(this.fields.country);
            globalThis.window?.AdasiUnsaved?.resetSnapshot?.(document.getElementById('goodsLocationModalForm'));
            this.$dispatch?.('open-ui-dialog', 'goods-location-form');
        },

        handleEditEvent(event) {
            if (event?.detail) {
                this.openEdit(event.detail);
            }
        },

        handleDialogClose(event) {
            if (event?.detail === 'goods-location-form' || event?.detail?.name === 'goods-location-form') {
                this.clearValidation();
                globalThis.window?.AdasiUnsaved?.resetSnapshot?.(document.getElementById('goodsLocationModalForm'));
            }
        },

        closeModal() {
            this.closeDialog?.();
        },
    };
}

export function adasiDimFilterToggle(initialConfig = null) {
    return {
        dimOpen: false,

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.dimOpen = Boolean(cfg.dimOpen);
        },

        get expandedAttr() {
            return this.dimOpen ? 'true' : 'false';
        },

        toggle() {
            this.dimOpen = !this.dimOpen;
        },
    };
}

export function adasiChartOpenToggle(initialConfig = null) {
    return {
        chartOpen: true,
        hideLabel: '',
        showLabel: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.chartOpen = cfg.chartOpen !== false;
            this.hideLabel = String(cfg.hideLabel ?? '');
            this.showLabel = String(cfg.showLabel ?? '');
        },

        get expandedAttr() {
            return this.chartOpen ? 'true' : 'false';
        },

        get chevronClass() {
            return this.chartOpen ? 'tw:rotate-180' : '';
        },

        get toggleLabel() {
            return this.chartOpen ? this.hideLabel : this.showLabel;
        },

        toggle() {
            this.chartOpen = !this.chartOpen;
        },
    };
}

export function adasiSummaryClamp(initialConfig = null) {
    return {
        open: false,
        showLessLabel: '',
        showMoreLabel: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.showLessLabel = String(cfg.showLessLabel ?? '');
            this.showMoreLabel = String(cfg.showMoreLabel ?? '');
        },

        get clampClass() {
            return { 'tw:line-clamp-2': !this.open };
        },

        get expandedAttr() {
            return this.open ? 'true' : 'false';
        },

        get toggleLabel() {
            return this.open ? this.showLessLabel : this.showMoreLabel;
        },

        toggle() {
            this.open = !this.open;
        },
    };
}

export function adasiPsiManageMode() {
    return {
        psiManage: false,

        get isFormVisible() {
            return !this.psiManage;
        },

        handlePanelMode(event) {
            if (event?.detail?.idPrefix === 'dialog_psi') {
                this.psiManage = event.detail.mode === 'manage';
            }
        },
    };
}

export function adasiShipmentPsiDialog() {
    return {
        handlePanelMode(event) {
            if (event?.detail?.idPrefix === 'dialog_psi') {
                this.$dispatch?.('ui-dialog-actions', {
                    name: 'shipment-psi-form',
                    hidden: event.detail.mode === 'manage',
                });
            }
        },
    };
}

export function registerProcurementAdminComponents(Alpine) {
    Alpine.data('adasiMaintenanceForm', adasiMaintenanceForm);
    Alpine.data('adasiMaintenanceModuleGroup', adasiMaintenanceModuleGroup);
    Alpine.data('adasiTaxInvoiceNumber', adasiTaxInvoiceNumber);
    Alpine.data('localInvoiceWizard', adasiLocalInvoiceWizard);
    Alpine.data('adasiPrManageSuppliers', adasiPrManageSuppliers);
    Alpine.data('adasiPrCancelDialog', adasiPrCancelDialog);
    Alpine.data('adasiSupplierAuditAssign', adasiSupplierAuditAssign);
    Alpine.data('adasiSupplierAuditScoreGuide', adasiSupplierAuditScoreGuide);
    Alpine.data('adasiSupplierAuditRevision', adasiSupplierAuditRevision);
    Alpine.data('adasiSupplierAuditAnswers', adasiSupplierAuditAnswers);
    Alpine.data('adasiGoodsLocationModal', adasiGoodsLocationModal);
    Alpine.data('adasiDimFilterToggle', adasiDimFilterToggle);
    Alpine.data('adasiChartOpenToggle', adasiChartOpenToggle);
    Alpine.data('adasiSummaryClamp', adasiSummaryClamp);
    Alpine.data('adasiPsiManageMode', adasiPsiManageMode);
    Alpine.data('adasiShipmentPsiDialog', adasiShipmentPsiDialog);
}
