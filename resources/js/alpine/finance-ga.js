import { readAlpineConfig } from './config-reader.js';

export function adasiClaimLayout(initialConfig = null) {
    return {
        expanded: false,
        expandedTypes: [],

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.expanded = Boolean(cfg.expanded);
            this.expandedTypes = Array.isArray(cfg.expandedTypes) ? cfg.expandedTypes.map(String) : [];
        },

        get containerClass() {
            return this.expanded ? 'tw:max-w-6xl' : 'tw:max-w-4xl';
        },

        handleTypeChange(event) {
            if (event?.target?.name === 'claim_type') {
                this.expanded = this.expandedTypes.includes(String(event.target.value ?? ''));
            }
        },
    };
}

export function adasiApprovalPolicy(initialConfig = null) {
    return {
        savedEnabled: true,
        savedTypes: [],
        globalEnabled: true,
        selectedTypes: [],
        totalTypes: 0,
        selectedCountTpl: '',
        stateOnLabel: '',
        stateOffLabel: '',
        ruleRequiredLabel: '',
        ruleSkippedLabel: '',
        routes: {},

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.savedEnabled = Boolean(cfg.savedEnabled);
            this.savedTypes = Array.isArray(cfg.savedTypes) ? cfg.savedTypes.map(String) : [];
            this.globalEnabled = Boolean(cfg.globalEnabled);
            this.selectedTypes = Array.isArray(cfg.selectedTypes) ? cfg.selectedTypes.map(String) : [];
            this.totalTypes = Number(cfg.totalTypes) || 0;
            this.selectedCountTpl = String(cfg.selectedCountTpl ?? '');
            this.stateOnLabel = String(cfg.stateOnLabel ?? '');
            this.stateOffLabel = String(cfg.stateOffLabel ?? '');
            this.ruleRequiredLabel = String(cfg.ruleRequiredLabel ?? '');
            this.ruleSkippedLabel = String(cfg.ruleSkippedLabel ?? '');
            this.routes = cfg.routes && typeof cfg.routes === 'object' ? cfg.routes : {};
        },

        get isGlobalOff() {
            return !this.globalEnabled;
        },

        get activeSelectedCount() {
            return this.globalEnabled ? this.selectedTypes.length : 0;
        },

        get isDirty() {
            if (this.globalEnabled !== this.savedEnabled) return true;
            if (this.selectedTypes.length !== this.savedTypes.length) return true;
            const a = [...this.selectedTypes].sort();
            const b = [...this.savedTypes].sort();
            return a.some((val, idx) => val !== b[idx]);
        },

        get isClean() {
            return !this.isDirty;
        },

        get globalRowClass() {
            return { 'is-active': this.globalEnabled };
        },

        get globalStateLabel() {
            return this.globalEnabled ? this.stateOnLabel : this.stateOffLabel;
        },

        get globalStateClass() {
            return this.globalEnabled ? 'tw:text-primary-text' : 'tw:text-on-surface-variant';
        },

        get selectedSummaryText() {
            return this.selectedCountTpl
                .replace(':selected', String(this.activeSelectedCount))
                .replace(':total', String(this.totalTypes));
        },

        isTypeActive(type) {
            return this.globalEnabled && this.selectedTypes.includes(String(type));
        },

        typeRowClass(type) {
            return {
                'is-active': this.isTypeActive(type),
                'is-disabled': !this.globalEnabled,
            };
        },

        typeRuleLabel(type) {
            return this.isTypeActive(type) ? this.ruleRequiredLabel : this.ruleSkippedLabel;
        },

        typeRuleClass(type) {
            return this.isTypeActive(type) ? 'tw:text-primary-text' : 'tw:text-on-surface-variant';
        },

        typeRouteLabel(type) {
            const entry = this.routes[type];
            if (!entry) return '';
            return this.isTypeActive(type) ? String(entry.on ?? '') : String(entry.off ?? '');
        },

        resetPolicy() {
            this.globalEnabled = this.savedEnabled;
            this.selectedTypes = [...this.savedTypes];
        },
    };
}

export function adasiDeptOverrides(initialConfig = null) {
    return {
        deptQuery: '',
        deptFilter: 'all',
        depts: {},

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.depts = cfg.depts && typeof cfg.depts === 'object' ? cfg.depts : {};
        },

        matchesDept(hash) {
            const item = this.depts[hash];
            if (!item) return true;
            if (this.deptFilter === 'overrides' && !item.override) return false;
            const q = this.deptQuery.trim().toLowerCase();
            return q === '' || String(item.haystack || '').includes(q);
        },

        get visibleCount() {
            return Object.keys(this.depts).filter((hash) => this.matchesDept(hash)).length;
        },

        get hasNoMatches() {
            return this.visibleCount === 0;
        },
    };
}

export function adasiDeptModeForm(initialConfig = null) {
    return {
        saved: '',
        mode: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.saved = String(cfg.saved ?? '');
            this.mode = String(cfg.mode ?? this.saved);
        },

        get isUnchanged() {
            return this.mode === this.saved;
        },
    };
}

export function adasiDeptHeadBypass(initialConfig = null) {
    return {
        selected: [],
        selectedTpl: '',
        confirmTitle: '',
        confirmText: '',
        confirmYes: '',
        confirmNo: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.selected = Array.isArray(cfg.selected) ? cfg.selected.map(String) : [];
            this.selectedTpl = String(cfg.selectedTpl ?? '');
            this.confirmTitle = String(cfg.confirmTitle ?? '');
            this.confirmText = String(cfg.confirmText ?? '');
            this.confirmYes = String(cfg.confirmYes ?? '');
            this.confirmNo = String(cfg.confirmNo ?? '');

            const gridEl = document.getElementById('pendingDeptHeadClaimsGrid');
            if (!gridEl) return;
            gridEl.addEventListener('adasi:ag-grid:selection-change', (event) => {
                const rows = Array.isArray(event?.detail?.selectedRows) ? event.detail.selectedRows : [];
                this.selected = rows
                    .filter((row) => row?.meta?.can_bypass !== false && typeof row?.id === 'string' && row.id !== '')
                    .map((row) => row.id);
            });
        },

        get hasNoSelection() {
            return this.selected.length === 0;
        },

        get selectedLabel() {
            return this.selectedTpl.replace(':count', String(this.selected.length));
        },

        submitWithConfirm(event) {
            const form = event?.currentTarget || this.$el;
            if (!form || this.selected.length === 0) return;
            if (typeof form.reportValidity === 'function' && !form.reportValidity()) return;
            if (window.AdasiAlert && typeof window.AdasiAlert.confirm === 'function') {
                window.AdasiAlert.confirm({
                    title: this.confirmTitle,
                    text: this.confirmText,
                    confirmText: this.confirmYes,
                    cancelText: this.confirmNo,
                }).then((res) => {
                    if (res && res.isConfirmed) {
                        form.submit();
                    }
                });
                return;
            }
            form.submit();
        },
    };
}

export function adasiMarkPaidModal(initialConfig = null) {
    return {
        hasAdjustment: false,
        adjustments: {},
        overpaymentSummaryTpl: '',
        overpaymentDiffTpl: '',
        underpaymentDiffTpl: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.overpaymentSummaryTpl = String(cfg.overpaymentSummaryTpl ?? '');
            this.overpaymentDiffTpl = String(cfg.overpaymentDiffTpl ?? '');
            this.underpaymentDiffTpl = String(cfg.underpaymentDiffTpl ?? '');
        },

        get noAdjustment() {
            return !this.hasAdjustment;
        },

        updateItem(id, expected, actualVal) {
            const actual = parseFloat(actualVal) || 0;
            const diff = Math.round((actual - expected) * 100) / 100;
            this.adjustments[id] = { expected, actual, diff };
        },

        handleItemChange(event) {
            const detail = event?.detail;
            if (!detail || detail.id === undefined) return;
            this.updateItem(detail.id, detail.expected, detail.actual);
        },

        get totalOverpayment() {
            if (!this.hasAdjustment) return 0;
            let total = 0;
            for (const key in this.adjustments) {
                if (this.adjustments[key] && this.adjustments[key].diff > 0.009) {
                    total += this.adjustments[key].diff;
                }
            }
            return Math.round(total * 100) / 100;
        },

        get overpaidCount() {
            if (!this.hasAdjustment) return 0;
            let count = 0;
            for (const key in this.adjustments) {
                if (this.adjustments[key] && this.adjustments[key].diff > 0.009) count++;
            }
            return count;
        },

        get hasOverpayment() {
            return this.hasAdjustment && this.totalOverpayment > 0.009;
        },

        get overpaymentSummaryText() {
            return this.overpaymentSummaryTpl
                .replace(':amount', () => this.totalOverpayment.toLocaleString('id-ID'))
                .replace(':count', () => String(this.overpaidCount));
        },
    };
}

export function adasiMarkPaidItem(initialConfig = null) {
    return {
        itemId: '',
        expected: 0,
        actual: '0',
        overpaymentDiffTpl: '',
        underpaymentDiffTpl: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.itemId = String(cfg.itemId ?? '');
            this.expected = Number(cfg.expected) || 0;
            this.actual = String(cfg.actual ?? this.expected);
            this.overpaymentDiffTpl = String(cfg.overpaymentDiffTpl ?? '');
            this.underpaymentDiffTpl = String(cfg.underpaymentDiffTpl ?? '');
            const emit = (val) => {
                if (typeof CustomEvent === 'undefined' || !this.$el?.dispatchEvent) return;
                this.$el.dispatchEvent(new CustomEvent('adasi:mark-paid-item-change', {
                    bubbles: true,
                    detail: {
                        id: this.itemId,
                        expected: this.expected,
                        actual: val,
                    },
                }));
            };
            emit(this.actual);
            this.$watch?.('actual', (val) => emit(val));
        },

        get diff() {
            return Math.round(((parseFloat(this.actual) || 0) - this.expected) * 100) / 100;
        },

        get isOverpaid() {
            return this.diff > 0.009;
        },

        get isUnderpaid() {
            return this.diff < -0.009;
        },

        get isExact() {
            return Math.abs(this.diff) <= 0.009;
        },

        get overpaymentDiffText() {
            return String(this.overpaymentDiffTpl || '').replace(':amount', () => Math.abs(this.diff).toLocaleString('id-ID'));
        },

        get underpaymentDiffText() {
            return String(this.underpaymentDiffTpl || '').replace(':amount', () => Math.abs(this.diff).toLocaleString('id-ID'));
        },
    };
}

export function adasiAccountModeForm(initialConfig = null) {
    return {
        accountMode: 'keep',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.accountMode = String(cfg.accountMode ?? 'keep');
        },

        get isCreateNew() {
            return this.accountMode === 'create_new';
        },

        get isNotCreateNew() {
            return this.accountMode !== 'create_new';
        },

        get isLinkExisting() {
            return this.accountMode === 'link_existing';
        },

        get isNotLinkExisting() {
            return this.accountMode !== 'link_existing';
        },
    };
}

export function adasiRevisionToggle(initialConfig = null) {
    return {
        open: false,

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.open = Boolean(cfg.open);
        },

        get isClosed() {
            return !this.open;
        },

        get expandedAttr() {
            return this.open ? 'true' : 'false';
        },

        toggle() {
            this.open = !this.open;
        },

        show() {
            this.open = true;
        },

        hide() {
            this.open = false;
        },
    };
}

export function paymentForecastModule(initialConfig = null) {
    // Outside Alpine state: a reactive Proxy around a Chart.js instance recurses forever on update().
    let forecastChart = null;
    let activeForecastController = null;
    let forecastRequestSeq = 0;
    let tableFeedbackTimer = null;
    let copyButtonResetTimer = null;
    let toolbarMod = null;
    let toolbarModPromise = null;

    const resetCopiedButton = (rootEl) => {
        if (copyButtonResetTimer) {
            clearTimeout(copyButtonResetTimer);
            copyButtonResetTimer = null;
        }
        const dialog = rootEl?.querySelector?.('#paymentForecastChart-table-dialog')
            || globalThis.document?.getElementById?.('paymentForecastChart-table-dialog');
        const copyBtn = dialog?.querySelector?.('[data-chart-action="copy-table"]');
        if (copyBtn?.dataset) {
            delete copyBtn.dataset.copied;
        }
    };

    const loadToolbarModule = () => {
        if (toolbarMod) return Promise.resolve(toolbarMod);
        if (!toolbarModPromise) {
            toolbarModPromise = import('../charts/toolbar.js')
                .then((mod) => {
                    toolbarMod = mod;
                    return mod;
                })
                .catch((err) => {
                    toolbarModPromise = null;
                    throw err;
                });
        }
        return toolbarModPromise;
    };

    return {
        mode: 'weekly',
        selectedMonth: '',
        monthLabels: {},
        forecastUrl: '',
        weeklyData: [],
        monthlyData: [],
        summary: {},
        isLoading: false,
        loadError: false,
        tableFeedback: '',
        labels: {
            accumulatedUntil: '',
            loadFailed: '',
            weeks: ':count',
            weeksOne: '',
            months: ':count',
            monthsOne: '',
            rowsZero: '0 rows',
            weekly: 'Weekly',
            monthly: 'Monthly',
            dateRange: ':start - :end',
            accumulation: '',
            periodAmount: '',
            amountTooltip: ':amount',
            cumulativeTooltip: ':amount',
            colPeriod: 'Period',
            colDateRange: 'Date Range',
            colInvoices: 'Invoices',
            csvExported: '',
            tableCopied: '',
            copyFailed: '',
            copyEmpty: '',
        },

        get isWeekly() {
            return this.mode === 'weekly';
        },

        get isMonthly() {
            return this.mode === 'monthly';
        },

        get ssrRowVisible() {
            return false;
        },

        get weeklyButtonClass() {
            return this.isWeekly
                ? 'tw:bg-surface tw:text-primary tw:shadow-ui-surface tw:font-semibold'
                : 'tw:bg-transparent tw:text-on-surface-variant tw:hover:text-on-surface tw:font-semibold';
        },

        get monthlyButtonClass() {
            return this.isMonthly
                ? 'tw:bg-surface tw:text-primary tw:shadow-ui-surface tw:font-semibold'
                : 'tw:bg-transparent tw:text-on-surface-variant tw:hover:text-on-surface tw:font-semibold';
        },

        get containerLoadingClass() {
            return this.isLoading ? 'tw:opacity-50 tw:pointer-events-none' : '';
        },

        get chartLoadingClass() {
            return this.isLoading ? 'tw:opacity-60' : '';
        },

        get totalAccumulationText() {
            return this.formatRupiah(this.totalAccumulation);
        },

        get currentPeriodAmountText() {
            return this.formatRupiah(this.currentPeriodAmount);
        },

        get accumulatedUntilText() {
            return String(this.labels.accumulatedUntil || '').replace(':period', this.latestPeriodLabel);
        },

        get currentPeriodCountText() {
            return globalThis.window?.AdasiI18n?.choice?.('js.finance.current_period_count', this.currentPeriodCount) ?? String(this.currentPeriodCount);
        },

        get loadErrorText() {
            return this.loadError ? String(this.labels.loadFailed || '') : '';
        },

        get periodDetailCountText() {
            const count = this.currentData.length;
            if (count === 0) {
                return String(this.labels.rowsZero || '0 rows');
            }
            if (count === 1) {
                const singular = this.isWeekly ? this.labels.weeksOne : this.labels.monthsOne;
                if (singular) return String(singular);
            }
            const tpl = String(this.isWeekly ? (this.labels.weeks || '') : (this.labels.months || ''));
            return tpl.replaceAll(':count', String(count));
        },

        get hasNoData() {
            return this.currentData.length === 0;
        },

        get hasNoDataAttr() {
            return this.currentData.length === 0 ? 'true' : 'false';
        },

        get forecastTableScopeText() {
            if (this.isWeekly) {
                const monthText = this.monthLabels[this.selectedMonth] || this.selectedMonth;
                return [this.labels.weekly, monthText, 'IDR'].filter(Boolean).join(' · ');
            }
            return [this.labels.monthly, 'IDR'].filter(Boolean).join(' · ');
        },

        get tableFeedbackText() {
            return this.tableFeedback;
        },

        setTableFeedback(message) {
            if (tableFeedbackTimer) {
                clearTimeout(tableFeedbackTimer);
                tableFeedbackTimer = null;
            }
            this.tableFeedback = String(message || '');
            if (this.tableFeedback && typeof setTimeout === 'function') {
                tableFeedbackTimer = setTimeout(() => {
                    this.tableFeedback = '';
                    tableFeedbackTimer = null;
                }, 4000);
            }
        },

        clearTableFeedback() {
            resetCopiedButton(this.$el);
            this.setTableFeedback('');
        },

        preloadTableTools() {
            void loadToolbarModule().catch(() => {});
        },

        async exportTableCsv() {
            if (!this.currentData.length) return;
            const { downloadCsvFile } = await import('../charts/export-frame.js');
            const columns = [
                String(this.labels.colPeriod || 'Period'),
                String(this.labels.colDateRange || 'Date Range'),
                String(this.labels.colInvoices || 'Invoices'),
                String(this.labels.periodAmount || 'Period Amount'),
                String(this.labels.accumulation || 'Accumulation'),
            ];
            const rows = this.currentData.map((row) => [
                this.rowTitle(row),
                this.rowDateRange(row),
                Number(row?.count ?? 0),
                Number(row?.period_amount ?? 0),
                Number(row?.cumulative_amount ?? 0),
            ]);
            const scopeSlug = this.isWeekly ? (this.selectedMonth || 'weekly') : 'monthly';
            downloadCsvFile(columns, rows, `finance-payment-forecast-${scopeSlug}.csv`);
            this.setTableFeedback(this.labels.csvExported || '');
        },

        async copyTable() {
            if (!this.currentData.length) {
                this.setTableFeedback(this.labels.copyEmpty || '');
                return;
            }
            const dialog = this.$el?.querySelector?.('#paymentForecastChart-table-dialog')
                || globalThis.document?.getElementById?.('paymentForecastChart-table-dialog');
            const tableEl = dialog?.querySelector?.('[data-forecast-table]') || null;
            const copyBtn = dialog?.querySelector?.('[data-chart-action="copy-table"]') || null;
            const mod = toolbarMod || await loadToolbarModule();
            const { copyTextToClipboard, serializeTableToTsv } = mod;
            const tsv = tableEl
                ? serializeTableToTsv(tableEl)
                : [
                    [this.labels.colPeriod, this.labels.colDateRange, this.labels.colInvoices, this.labels.periodAmount, this.labels.accumulation].join('\t'),
                    ...this.currentData.map((row) => [
                        this.rowTitle(row),
                        this.rowDateRange(row),
                        this.rowInvoiceCountText(row),
                        this.rowPeriodAmountText(row),
                        this.rowCumulativeAmountText(row),
                    ].join('\t')),
                ].join('\n');
            if (!tsv) {
                this.setTableFeedback(this.labels.copyEmpty || '');
                return;
            }
            const ok = await copyTextToClipboard(tsv, {
                environment: globalThis.window || globalThis,
                anchorEl: dialog,
            });
            if (ok && copyBtn?.dataset) {
                copyBtn.dataset.copied = 'true';
                if (copyButtonResetTimer) clearTimeout(copyButtonResetTimer);
                if (typeof setTimeout === 'function') {
                    copyButtonResetTimer = setTimeout(() => {
                        delete copyBtn.dataset.copied;
                        copyButtonResetTimer = null;
                    }, 2000);
                }
            }
            this.setTableFeedback(ok ? (this.labels.tableCopied || '') : (this.labels.copyFailed || ''));
        },

        async printTable() {
            if (!this.currentData.length) return;
            const dialog = this.$el?.querySelector?.('#paymentForecastChart-table-dialog')
                || globalThis.document?.getElementById?.('paymentForecastChart-table-dialog');
            if (!dialog) return;
            const mod = toolbarMod || await loadToolbarModule();
            mod.printChartTableDialog(dialog, globalThis.window || globalThis);
        },

        rowKey(row) {
            return `${row?.start ?? ''}_${this.mode}`;
        },

        rowTitle(row) {
            return row?.week || row?.month || row?.label || '';
        },

        rowDateRange(row) {
            return String(this.labels.dateRange || '')
                .replace(':start', this.formatDate(row?.start))
                .replace(':end', this.formatDate(row?.end));
        },

        rowCountClass(row) {
            return (row?.count ?? 0) > 0
                ? 'tw:bg-primary-container tw:text-primary-container-foreground'
                : 'tw:bg-surface-container tw:text-on-surface-variant';
        },

        rowInvoiceCountText(row) {
            return globalThis.window?.AdasiI18n?.choice?.('js.finance.invoice_count', row?.count ?? 0) ?? String(row?.count ?? 0);
        },

        rowPeriodAmountText(row) {
            return this.formatRupiah(row?.period_amount);
        },

        rowCumulativeAmountText(row) {
            return this.formatRupiah(row?.cumulative_amount);
        },

        setWeeklyMode() {
            this.setMode('weekly');
        },

        setMonthlyMode() {
            this.setMode('monthly');
        },

        handleMonthChange(event) {
            this.changeMonth(event?.target?.value || '');
        },

        get currentData() {
            return this.mode === 'weekly' ? this.weeklyData : this.monthlyData;
        },

        get latestPeriod() {
            return this.currentData.length > 0 ? this.currentData[this.currentData.length - 1] : null;
        },

        get totalAccumulation() {
            return this.latestPeriod ? this.latestPeriod.cumulative_amount : 0;
        },

        get latestPeriodLabel() {
            return this.latestPeriod ? (this.latestPeriod.label || this.latestPeriod.week || this.latestPeriod.month) : '-';
        },

        get currentPeriodCount() {
            return this.latestPeriod ? this.latestPeriod.count : 0;
        },

        get currentPeriodAmount() {
            return this.latestPeriod ? this.latestPeriod.period_amount : 0;
        },

        formatNumber(text, profile = 'plain') {
            return globalThis.window?.AdasiPreferences?.displayNumber ? globalThis.window.AdasiPreferences.displayNumber(text, profile) : text;
        },

        formatDate(value) {
            return globalThis.window?.AdasiPreferences?.displayDate ? globalThis.window.AdasiPreferences.displayDate(value, 'iso') : value;
        },

        formatRupiah(val) {
            const num = Number(val) || 0;
            return 'Rp ' + this.formatNumber(num.toLocaleString('id-ID'), 'indonesian');
        },

        setMode(newMode) {
            if (this.mode === newMode) return;
            this.mode = newMode;
            this.updateChart();
        },

        async changeMonth(month) {
            this.selectedMonth = month;
            if (!this.forecastUrl) return;
            const requestSeq = ++forecastRequestSeq;
            activeForecastController?.abort?.();
            const controller = typeof globalThis.AbortController === 'function' ? new globalThis.AbortController() : null;
            activeForecastController = controller;
            this.isLoading = true;
            this.loadError = false;
            try {
                const separator = this.forecastUrl.includes('?') ? '&' : '?';
                const fetchOptions = {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                };
                if (controller) {
                    fetchOptions.signal = controller.signal;
                }
                const response = await globalThis.fetch(`${this.forecastUrl}${separator}month=${encodeURIComponent(month)}`, fetchOptions);
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (requestSeq !== forecastRequestSeq) return;
                this.weeklyData = Array.isArray(data?.weekly) ? data.weekly : [];
                if (Array.isArray(data?.available_months)) {
                    const nextLabels = { ...this.monthLabels };
                    for (const m of data.available_months) {
                        if (m?.key && m?.label) nextLabels[String(m.key)] = String(m.label);
                    }
                    this.monthLabels = nextLabels;
                }
                if (this.mode === 'weekly') {
                    this.updateChart();
                }
            } catch (err) {
                if (requestSeq !== forecastRequestSeq || err?.name === 'AbortError') return;
                // The previous render stays on screen; the status line says it is not the new month.
                this.loadError = true;
                globalThis.window?.AdasiDebug?.error?.('Failed to load forecast for month', month, err);
            } finally {
                if (requestSeq === forecastRequestSeq) {
                    activeForecastController = null;
                    this.isLoading = false;
                }
            }
        },

        destroy() {
            forecastRequestSeq += 1;
            activeForecastController?.abort?.();
            activeForecastController = null;
            resetCopiedButton(this.$el);
            if (tableFeedbackTimer) {
                clearTimeout(tableFeedbackTimer);
                tableFeedbackTimer = null;
            }
            if (this._onThemeChange && globalThis.window?.removeEventListener) {
                globalThis.window.removeEventListener('adasi:theme-change', this._onThemeChange);
                globalThis.window.removeEventListener('adasi:accent-change', this._onThemeChange);
                this._onThemeChange = null;
            }
            forecastChart?.destroy?.();
            forecastChart = null;
        },

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.selectedMonth = String(cfg.selectedMonth ?? '');
            this.monthLabels = cfg.monthLabels && typeof cfg.monthLabels === 'object' ? { ...cfg.monthLabels } : {};
            this.forecastUrl = String(cfg.forecastUrl ?? '');
            this.weeklyData = Array.isArray(cfg.weeklyData) ? cfg.weeklyData : [];
            this.monthlyData = Array.isArray(cfg.monthlyData) ? cfg.monthlyData : [];
            this.summary = cfg.summary && typeof cfg.summary === 'object' ? cfg.summary : {};
            if (cfg.labels && typeof cfg.labels === 'object') {
                this.labels = { ...this.labels, ...cfg.labels };
            }
            this.$nextTick?.(() => {
                this.initChart();
            });
        },

        initChart() {
            const canvas = globalThis.document?.getElementById?.('paymentForecastChart');
            const theme = globalThis.window?.AdasiChart;
            const ChartCtor = globalThis.Chart || globalThis.window?.Chart;
            if (!canvas || !theme) return;
            if (typeof ChartCtor !== 'function') {
                if (!this._waitingForChartJs && typeof globalThis.window?.AdasiLoadChartJs === 'function') {
                    this._waitingForChartJs = true;
                    globalThis.window.AdasiLoadChartJs().then((loaded) => {
                        this._waitingForChartJs = false;
                        if (typeof loaded === 'function') this.initChart();
                    });
                }
                return;
            }

            if (forecastChart) {
                forecastChart.destroy();
                forecastChart = null;
            }

            const labels = this.currentData.map((d) => d.short_label || d.label || d.week || d.month);
            const periodAmounts = this.currentData.map((d) => d.period_amount);
            const cumulativeAmounts = this.currentData.map((d) => d.cumulative_amount);
            const self = this;
            const reducedMotion = Boolean(globalThis.window?.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches);
            const lineColor = theme.color('series-3');
            const barColor = theme.color('series-1');
            const surfaceColor = theme.color('surface');
            const gridColor = theme.color('gridLine');
            const scales = theme.getScales({
                yMaxTicks: 5,
                yBeginAtZero: true,
                yFormat: theme.compactTicks('Rp '),
            });
            scales.x = {
                ...scales.x,
                border: { display: false },
                grid: { display: false },
            };
            scales.y = {
                ...scales.y,
                border: { display: false, dash: [2, 4] },
                grid: { ...(scales.y?.grid || {}), color: gridColor, drawTicks: false },
            };

            // Subtle Artificial Analysis vertical crosshair guide on hover (purely visual).
            const verticalCrosshair = {
                id: 'forecastVerticalCrosshair',
                afterDatasetsDraw(chartInstance) {
                    const active = chartInstance.tooltip?.getActiveElements?.();
                    if (!active || active.length === 0) return;
                    const x = active[0].element?.x;
                    if (!Number.isFinite(x)) return;
                    const { ctx, chartArea } = chartInstance;
                    const colors = theme.getColors?.() || {};
                    ctx.save();
                    ctx.beginPath();
                    ctx.setLineDash([3, 3]);
                    ctx.strokeStyle = colors.gridLine || colors.outlineVariant || '#CBD5E1';
                    ctx.lineWidth = 1;
                    ctx.moveTo(x, chartArea.top);
                    ctx.lineTo(x, chartArea.bottom);
                    ctx.stroke();
                    ctx.restore();
                },
            };

            forecastChart = new ChartCtor(canvas, {
                data: {
                    labels,
                    datasets: [
                        {
                            type: 'line',
                            label: String(this.labels.accumulation || ''),
                            data: cumulativeAmounts,
                            order: 1,
                            ...theme.lineDataset({ color: lineColor, pointStyle: 'circle', multi: false }),
                            fill: false,
                            borderWidth: 2,
                            tension: 0,
                            pointRadius: 4,
                            pointHoverRadius: 6,
                            pointBackgroundColor: lineColor,
                            pointBorderColor: surfaceColor,
                            pointBorderWidth: 1.5,
                        },
                        {
                            type: 'bar',
                            label: String(this.labels.periodAmount || ''),
                            data: periodAmounts,
                            order: 2,
                            ...theme.barDataset({ index: 0 }),
                            backgroundColor: barColor,
                            borderRadius: { topLeft: 3, topRight: 3 },
                            borderSkipped: false,
                            maxBarThickness: 36,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: reducedMotion ? false : { duration: 150, easing: 'easeOutCubic' },
                    interaction: {
                        mode: 'index',
                        intersect: false,
                    },
                    plugins: {
                        legend: { display: false },
                        adasiA11y: {
                            format: (value) => self.formatRupiah(value),
                            formatLabel: (label, index) => {
                                const item = self.currentData[index];
                                return item ? (item.label || item.week || item.month) : label;
                            },
                        },
                        tooltip: theme.getTooltip({
                            callbacks: {
                                title(items) {
                                    if (!items || !items.length) return '';
                                    const item = self.currentData[items[0].dataIndex];
                                    return item ? (item.label || item.week || item.month) : items[0].label;
                                },
                                label(context) {
                                    const item = self.currentData[context.dataIndex];
                                    if (!item) return '';
                                    if (context.dataset.type === 'bar') {
                                        return [
                                            globalThis.window?.AdasiI18n?.choice?.('js.finance.invoices_tooltip', item.count) ?? String(item.count),
                                            String(self.labels.amountTooltip || '').replace(':amount', self.formatRupiah(item.period_amount)),
                                        ];
                                    }
                                    return String(self.labels.cumulativeTooltip || '').replace(':amount', self.formatRupiah(item.cumulative_amount));
                                },
                            },
                        }),
                    },
                    scales,
                },
                plugins: [verticalCrosshair],
            });

            if (!this._onThemeChange && globalThis.window?.addEventListener) {
                this._onThemeChange = () => this.initChart();
                globalThis.window.addEventListener('adasi:theme-change', this._onThemeChange);
                globalThis.window.addEventListener('adasi:accent-change', this._onThemeChange);
            }
        },

        updateChart() {
            if (!forecastChart) return;

            forecastChart.data.labels = this.currentData.map((d) => d.short_label || d.label || d.week || d.month);
            forecastChart.data.datasets[0].data = this.currentData.map((d) => d.cumulative_amount);
            forecastChart.data.datasets[1].data = this.currentData.map((d) => d.period_amount);
            forecastChart.update();
        },
    };
}

export function registerFinanceGaComponents(Alpine) {
    Alpine.data('adasiClaimLayout', adasiClaimLayout);
    Alpine.data('adasiApprovalPolicy', adasiApprovalPolicy);
    Alpine.data('adasiDeptOverrides', adasiDeptOverrides);
    Alpine.data('adasiDeptModeForm', adasiDeptModeForm);
    Alpine.data('adasiDeptHeadBypass', adasiDeptHeadBypass);
    Alpine.data('adasiMarkPaidModal', adasiMarkPaidModal);
    Alpine.data('adasiMarkPaidItem', adasiMarkPaidItem);
    Alpine.data('adasiAccountModeForm', adasiAccountModeForm);
    Alpine.data('adasiRevisionToggle', adasiRevisionToggle);
    Alpine.data('paymentForecastModule', paymentForecastModule);
}
