import { readAlpineConfig, evaluateAlpineBooleanPath } from './config-reader.js';

const FOCUSABLE_SELECTOR = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled]):not([type="hidden"])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(', ');

function getFocusableElements(container) {
    if (!container || typeof container.querySelectorAll !== 'function') {
        return [];
    }
    return [...container.querySelectorAll(FOCUSABLE_SELECTOR)].filter((el) => el.offsetParent !== null);
}

function getWin(el) {
    return el?.ownerDocument?.defaultView || (typeof window !== 'undefined' ? window : globalThis);
}

function getDoc(el) {
    return el?.ownerDocument || (typeof document !== 'undefined' ? document : null);
}

function formatMessage(template, values = {}) {
    return String(template || '').replace(/:(\w+)/g, (match, key) => (
        Object.prototype.hasOwnProperty.call(values, key) ? String(values[key]) : match
    ));
}

export function adasiPasswordToggle(initialConfig = null) {
    return {
        visible: false,
        showLabel: '',
        hideLabel: '',
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.visible = Boolean(cfg.visible);
            this.showLabel = String(cfg.showLabel ?? '');
            this.hideLabel = String(cfg.hideLabel ?? '');
        },
        get inputType() {
            return this.visible ? 'text' : 'password';
        },
        get toggleLabel() {
            if (this.showLabel || this.hideLabel) {
                return this.visible ? this.hideLabel : this.showLabel;
            }
            return '';
        },
        get pressedState() {
            return this.visible ? 'true' : 'false';
        },
        get isHidden() {
            return !this.visible;
        },
        toggle() {
            this.visible = !this.visible;
        },
    };
}

export function adasiDisclosure(initialConfig = null) {
    return {
        open: false,
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.open = Boolean(cfg.open);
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

export function adasiDismissible(initialConfig = null) {
    return {
        visible: true,
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.visible = cfg.visible !== false;
        },
        dismiss() {
            this.visible = false;
        },
    };
}

export function adasiTabSwitcher(initialConfig = null) {
    return {
        tab: '',
        activeClass: '',
        inactiveClass: '',
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.tab = String(cfg.tab ?? '');
            this.activeClass = String(cfg.activeClass ?? '');
            this.inactiveClass = String(cfg.inactiveClass ?? '');
        },
        selectTab(name) {
            this.tab = String(name ?? '');
        },
        isTab(name) {
            return this.tab === String(name ?? '');
        },
        tabSelectedAttr(name) {
            return this.tab === String(name ?? '') ? 'true' : 'false';
        },
        tabClass(name) {
            return this.tab === String(name ?? '') ? this.activeClass : this.inactiveClass;
        },
    };
}

export function adasiCharCounter(initialConfig = null) {
    return {
        value: '',
        max: 255,
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.value = String(cfg.initial ?? '');
            const parsedMax = Number(cfg.max);
            this.max = Number.isFinite(parsedMax) && parsedMax > 0 ? parsedMax : 255;
        },
        get length() {
            return String(this.value ?? '').length;
        },
        get counterText() {
            return `${this.length}/${this.max}`;
        },
    };
}

export function adasiHybridViewMode(initialConfig = null) {
    return {
        viewMode: 'cards',
        cardsLabel: '',
        tableLabel: '',
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.viewMode = cfg.mode === 'table' ? 'table' : 'cards';
            this.cardsLabel = String(cfg.cardsLabel ?? '');
            this.tableLabel = String(cfg.tableLabel ?? '');
        },
        get isCards() {
            return this.viewMode === 'cards';
        },
        get isTable() {
            return this.viewMode === 'table';
        },
        get modeLabel() {
            return this.viewMode === 'cards' ? this.cardsLabel : this.tableLabel;
        },
        get cardsButtonClass() {
            return this.viewMode === 'cards'
                ? 'tw:bg-surface tw:text-primary tw:shadow-ui-surface'
                : 'tw:bg-transparent tw:text-on-surface-variant';
        },
        get tableButtonClass() {
            return this.viewMode === 'table'
                ? 'tw:bg-surface tw:text-primary tw:shadow-ui-surface'
                : 'tw:bg-transparent tw:text-on-surface-variant';
        },
        get scrollFrameClass() {
            return this.viewMode === 'cards' ? 'tw:hidden tw:md:block' : '';
        },
        showCards() {
            this.viewMode = 'cards';
        },
        showTable() {
            this.viewMode = 'table';
        },
    };
}

export function adasiInlineToast(initialConfig = null) {
    return {
        visible: true,
        duration: 5000,
        timer: null,
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.visible = cfg.show !== false;
            const d = Number(cfg.duration);
            this.duration = Number.isFinite(d) && d > 0 ? d : 0;
            this.startTimer();
        },
        startTimer() {
            this.clearTimer();
            if (this.visible && this.duration > 0) {
                const win = getWin(this.$el);
                this.timer = win.setTimeout(() => this.close(), this.duration);
            }
        },
        clearTimer() {
            if (this.timer) {
                const win = getWin(this.$el);
                win.clearTimeout(this.timer);
                this.timer = null;
            }
        },
        close() {
            this.clearTimer();
            this.visible = false;
        },
        destroy() {
            this.clearTimer();
        },
    };
}

export function adasiDialog(initialConfig = null) {
    return {
        dialogName: '',
        open: false,
        closeOnBackdrop: true,
        actionsHidden: false,
        modalityAcquired: false,
        returnFocus: null,
        get actionsVisible() {
            return !this.actionsHidden;
        },
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.dialogName = String(cfg.name ?? '');
            this.open = Boolean(cfg.show);
            this.closeOnBackdrop = cfg.closeOnBackdrop !== false;

            if (this.open) {
                const win = getWin(this.$el);
                const doc = getDoc(this.$el);
                if (win?.AdasiOverlayModality) {
                    this.modalityAcquired = true;
                    win.AdasiOverlayModality.acquire(this.$root || this.$el);
                } else {
                    doc?.body?.classList?.add('ui-dialog-open');
                }
                this.$nextTick?.(() => this.focusInitial(0));
            }
        },
        focusables() {
            return getFocusableElements(this.$refs?.panel);
        },
        focusInitial(attempt = 0) {
            if (!this.open) return;
            const panel = this.$refs?.panel;
            const doc = getDoc(panel || this.$el);
            const win = getWin(panel || this.$el);
            const preferred = panel?.querySelector?.('[data-dialog-initial-focus]:not([disabled]), [autofocus]:not([disabled])');
            const initialTarget = preferred && preferred.offsetParent !== null
                ? preferred
                : (this.focusables()[0] || panel);
            initialTarget?.focus?.({ preventScroll: true });
            if (panel && doc && !panel.contains(doc.activeElement) && attempt < 3) {
                win?.requestAnimationFrame?.(() => this.focusInitial(attempt + 1));
            }
        },
        openDialog() {
            const win = getWin(this.$el);
            const doc = getDoc(this.$el);
            this.returnFocus = doc?.activeElement || null;
            this.actionsHidden = false;
            this.open = true;
            if (win?.AdasiOverlayModality) {
                this.modalityAcquired = true;
                win.AdasiOverlayModality.acquire(this.$root || this.$el, { triggerEl: this.returnFocus });
            } else {
                doc?.body?.classList?.add('ui-dialog-open');
            }
            this.$nextTick?.(() => this.focusInitial(0));
        },
        closeDialog(dispatchCloseEvent = true, options = {}) {
            if (!this.open) return;
            const restoreFocus = options?.restoreFocus !== false;
            const win = getWin(this.$el);
            const doc = getDoc(this.$el);
            this.open = false;
            this.actionsHidden = false;
            this.modalityAcquired = false;
            const targetFocus = this.returnFocus;
            this.returnFocus = null;
            if (win?.AdasiOverlayModality) {
                win.AdasiOverlayModality.release(this.$root || this.$el, { restoreFocus });
            } else {
                doc?.body?.classList?.remove('ui-dialog-open');
                if (restoreFocus && targetFocus && targetFocus.isConnected !== false) {
                    targetFocus.focus?.({ preventScroll: true });
                }
            }
            if (dispatchCloseEvent && win?.dispatchEvent) {
                win.dispatchEvent(new win.CustomEvent('close-ui-dialog', { detail: { name: this.dialogName, fromDialog: true } }));
            }
        },
        handleOpenEvent(event) {
            const detail = event?.detail;
            if (detail === this.dialogName || detail?.name === this.dialogName) {
                this.openDialog();
            }
        },
        handleCloseEvent(event) {
            const detail = event?.detail;
            if ((detail === this.dialogName || detail?.name === this.dialogName) && !detail?.fromDialog) {
                this.closeDialog(false, { restoreFocus: detail?.restoreFocus !== false });
            }
        },
        handleActionsEvent(event) {
            if (event?.detail?.name === this.dialogName) {
                this.actionsHidden = Boolean(event.detail.hidden);
            }
        },
        handleEscape() {
            if (this.open) {
                this.closeDialog();
            }
        },
        handleBackdropClick() {
            if (this.closeOnBackdrop) {
                this.closeDialog();
            }
        },
        trapFocus(event) {
            const items = this.focusables();
            const doc = getDoc(this.$el);
            if (!items.length) {
                event?.preventDefault?.();
                this.$refs?.panel?.focus?.();
                return;
            }
            const first = items[0];
            const last = items[items.length - 1];
            if (event?.shiftKey && doc?.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event?.shiftKey && doc?.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },
        destroy() {
            const shouldRelease = this.modalityAcquired || this.open;
            this.open = false;
            this.modalityAcquired = false;
            this.returnFocus = null;
            if (shouldRelease) {
                getWin(this.$el)?.AdasiOverlayModality?.release?.(this.$root || this.$el, { restoreFocus: false });
            }
        },
    };
}

export function adasiDrawer(initialConfig = null) {
    return {
        drawerName: '',
        open: false,
        modalityAcquired: false,
        returnFocus: null,
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.drawerName = String(cfg.name ?? '');
            this.open = Boolean(cfg.show);

            if (this.open) {
                const win = getWin(this.$el);
                const doc = getDoc(this.$el);
                if (win?.AdasiOverlayModality) {
                    this.modalityAcquired = true;
                    win.AdasiOverlayModality.acquire(this.$root || this.$el);
                } else {
                    doc?.body?.classList?.add('ui-dialog-open');
                }
                this.$nextTick?.(() => this.focusInitial(0));
            }
        },
        focusables() {
            return getFocusableElements(this.$refs?.panel);
        },
        focusInitial(attempt = 0) {
            if (!this.open) return;
            const panel = this.$refs?.panel;
            const doc = getDoc(panel || this.$el);
            const win = getWin(panel || this.$el);
            (this.focusables()[0] || panel)?.focus?.({ preventScroll: true });
            if (panel && doc && !panel.contains(doc.activeElement) && attempt < 3) {
                win?.requestAnimationFrame?.(() => this.focusInitial(attempt + 1));
            }
        },
        openDrawer() {
            const win = getWin(this.$el);
            const doc = getDoc(this.$el);
            this.returnFocus = doc?.activeElement || null;
            this.open = true;
            if (win?.AdasiOverlayModality) {
                this.modalityAcquired = true;
                win.AdasiOverlayModality.acquire(this.$root || this.$el, { triggerEl: this.returnFocus });
            } else {
                doc?.body?.classList?.add('ui-dialog-open');
            }
            this.$nextTick?.(() => this.focusInitial(0));
        },
        closeDrawer(options = {}) {
            if (!this.open) return;
            const restoreFocus = options?.restoreFocus !== false;
            const win = getWin(this.$el);
            const doc = getDoc(this.$el);
            this.open = false;
            this.modalityAcquired = false;
            const targetFocus = this.returnFocus;
            this.returnFocus = null;
            if (win?.AdasiOverlayModality) {
                win.AdasiOverlayModality.release(this.$root || this.$el, { restoreFocus });
            } else {
                doc?.body?.classList?.remove('ui-dialog-open');
                if (restoreFocus && targetFocus && targetFocus.isConnected !== false) {
                    targetFocus.focus?.({ preventScroll: true });
                }
            }
        },
        handleOpenEvent(event) {
            const detail = event?.detail;
            if (detail === this.drawerName || detail?.name === this.drawerName) {
                this.openDrawer();
            }
        },
        handleCloseEvent(event) {
            const detail = event?.detail;
            if (detail === this.drawerName || detail?.name === this.drawerName) {
                this.closeDrawer({ restoreFocus: detail?.restoreFocus !== false });
            }
        },
        handleEscape() {
            if (this.open) {
                this.closeDrawer();
            }
        },
        trapFocus(event) {
            const items = this.focusables();
            const doc = getDoc(this.$el);
            if (!items.length) {
                event?.preventDefault?.();
                this.$refs?.panel?.focus?.();
                return;
            }
            const first = items[0];
            const last = items[items.length - 1];
            if (event?.shiftKey && doc?.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event?.shiftKey && doc?.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },
        destroy() {
            const shouldRelease = this.modalityAcquired || this.open;
            this.open = false;
            this.modalityAcquired = false;
            this.returnFocus = null;
            if (shouldRelease) {
                getWin(this.$el)?.AdasiOverlayModality?.release?.(this.$root || this.$el, { restoreFocus: false });
            }
        },
    };
}

export function adasiBranchHeaderPicker(initialConfig = null) {
    return {
        branch: '',
        printBase: '',
        downloadBase: '',
        format: '',
        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.branch = String(cfg.branch ?? '');
            this.printBase = String(cfg.printBase ?? '');
            this.downloadBase = String(cfg.downloadBase ?? '');
            this.format = cfg.format ? String(cfg.format) : '';
        },
        buildUrl(base, extra = {}) {
            if (!base) return '#';
            const win = getWin(this.$el);
            const url = new URL(base, win?.location?.origin || 'http://localhost');
            if (this.branch) url.searchParams.set('branch', this.branch);
            if (this.format) url.searchParams.set('format', this.format);
            Object.entries(extra).forEach(([k, v]) => url.searchParams.set(k, v));
            return url.pathname + url.search;
        },
        get downloadHref() {
            return this.buildUrl(this.downloadBase, { download: '1' });
        },
        get printHref() {
            return this.buildUrl(this.printBase);
        },
    };
}

export function adasiMultiSelect(initialConfig = null) {
    return {
        open: false,
        search: '',
        resolvedId: '',
        selectedValues: [],
        options: [],
        highlightedIndex: -1,
        isDisabled: false,
        hasError: false,
        defaultPlaceholder: '',
        disabledPlaceholder: '',
        describedBy: '',
        selectedStateText: '',
        selectedCountTemplate: '',
        selectedWord: '',
        ofWord: '',
        eventName: '',
        _suppressWatchDispatch: false,

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.resolvedId = String(cfg.id ?? '');
            this.selectedValues = Array.isArray(cfg.selectedValues) ? cfg.selectedValues.map(String) : [];
            this.options = Array.isArray(cfg.options) ? cfg.options : [];
            this.isDisabled = Boolean(cfg.disabled);
            this.hasError = Boolean(cfg.hasError);
            this.defaultPlaceholder = String(cfg.placeholder ?? '');
            this.disabledPlaceholder = String(cfg.disabledPlaceholder ?? '');
            this.describedBy = String(cfg.describedBy ?? '');
            this.selectedStateText = String(cfg.selectedStateText ?? '');
            this.selectedCountTemplate = String(cfg.selectedCountTemplate ?? '');
            this.selectedWord = String(cfg.selectedWord ?? '');
            this.ofWord = String(cfg.ofWord ?? '');
            this.eventName = String(cfg.eventName ?? '');

            this.syncNativeElements();
            this.$watch?.('selectedValues', () => {
                this.syncNativeElements();
            });
            this.$watch?.('search', () => {
                this.highlightedIndex = -1;
            });
            this.$watch?.('isDisabled', (val) => {
                if (val) this.open = false;
            });
        },

        get filteredOptions() {
            if (!this.search.trim()) return this.options;
            const q = this.search.toLowerCase().trim();
            return this.options.filter((opt) => (
                (opt.searchKeywords && opt.searchKeywords.includes(q))
                || String(opt.label || '').toLowerCase().includes(q)
                || (opt.description && String(opt.description).toLowerCase().includes(q))
                || (opt.sublabel && String(opt.sublabel).toLowerCase().includes(q))
            ));
        },

        get selectedOptions() {
            return this.options.filter((opt) => this.selectedValues.includes(String(opt.value)));
        },

        get totalAmount() {
            return this.selectedOptions.reduce((acc, opt) => acc + (Number(opt.amount) || 0), 0);
        },

        get hasTotalAmount() {
            return this.totalAmount > 0;
        },

        get noTotalAmount() {
            return !this.hasTotalAmount;
        },

        get totalAmountFormatted() {
            return this.formatRupiah(this.totalAmount);
        },

        get hasSelection() {
            return this.selectedValues.length > 0;
        },

        get showClearButton() {
            return this.selectedValues.length > 0 && !this.isDisabled;
        },

        get selectedCount() {
            return this.selectedValues.length;
        },

        get optionsCount() {
            return this.options.length;
        },

        get hasSearch() {
            return this.search.length > 0;
        },

        get isEmptyResults() {
            return this.filteredOptions.length === 0;
        },

        get selectedFooterText() {
            return formatMessage(this.selectedCountTemplate, { count: this.selectedValues.length });
        },

        get statusAnnouncement() {
            if (!this.open) return '';
            return `${this.selectedWord} ${this.selectedValues.length} ${this.ofWord} ${this.filteredOptions.length}`;
        },

        get describedByAttr() {
            return this.describedBy || null;
        },

        get invalidAttr() {
            return this.hasError ? 'true' : null;
        },

        get triggerClass() {
            if (this.hasError) return 'tw:border-error';
            if (this.open) return 'tw:border-primary tw:ring-2 tw:ring-primary/20';
            return 'tw:border-outline-strong';
        },

        get triggerInnerClass() {
            return this.showClearButton ? 'tw:pe-8' : '';
        },

        get chevronClass() {
            return this.open ? 'tw:rotate-180' : '';
        },

        get activedescendantAttr() {
            if (this.highlightedIndex >= 0 && this.filteredOptions[this.highlightedIndex]) {
                return `${this.resolvedId}-opt-${this.highlightedIndex}`;
            }
            return null;
        },

        optionId(idx) {
            return `${this.resolvedId}-opt-${idx}`;
        },

        optionKey(opt) {
            return opt.value;
        },

        optionClass(idx, opt) {
            const selected = this.isSelected(opt.value);
            if (idx === this.highlightedIndex && selected) {
                return 'tw:bg-primary-container tw:ring-1 tw:ring-primary';
            }
            if (idx === this.highlightedIndex) {
                return 'tw:bg-surface-container-high';
            }
            if (selected) {
                return 'tw:bg-primary-container';
            }
            return 'tw:hover:bg-surface-container-high';
        },

        optionCheckboxClass(opt) {
            return this.isSelected(opt.value)
                ? 'tw:bg-primary tw:border-primary tw:text-on-primary'
                : 'tw:border-outline-strong tw:bg-surface';
        },

        optionDescriptionText(opt) {
            return ` ${opt.description ?? ''}`;
        },

        optionHasAmount(opt) {
            return opt.amount !== undefined && Number(opt.amount) > 0;
        },

        optionAmountFormatted(opt) {
            return this.formatRupiah(opt.amount);
        },

        optionHasQty(opt) {
            return opt.quantityLabel !== undefined && opt.quantityLabel !== null;
        },

        optionHasSecondaryMeta(opt) {
            return this.optionHasQty(opt) || Boolean(opt?.sublabel);
        },

        optionUomText(opt) {
            return opt.uom || '—';
        },

        formatRupiah(num) {
            const el = this.$root || this.$el;
            const prefix = el?.dataset?.currencyPrefix || 'Rp';
            return `${prefix} ${Number(num || 0).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
        },

        get summaryDisplay() {
            const el = this.$root || this.$el;
            const unit = el?.dataset?.unitLabel || 'GR';
            if (this.isDisabled && !this.options.length) {
                return { count: 0, badgeText: '', text: this.disabledPlaceholder, totalFormatted: '' };
            }
            const count = this.selectedValues.length;
            if (count === 0) {
                return { count: 0, badgeText: '', text: this.defaultPlaceholder, totalFormatted: '' };
            }
            const totalStr = this.totalAmount > 0 ? this.formatRupiah(this.totalAmount) : '';
            if (count === 1) {
                const first = this.selectedOptions[0];
                const lbl = first ? first.label : `1 ${unit}`;
                return { count: 1, badgeText: `1 ${unit}`, text: lbl, totalFormatted: totalStr };
            }
            return { count, badgeText: `${count} ${unit}`, text: this.selectedStateText, totalFormatted: totalStr };
        },

        get summaryHasCount() {
            return this.summaryDisplay.count > 0;
        },

        get summaryIsEmpty() {
            return this.summaryDisplay.count === 0;
        },

        get summaryBadgeText() {
            return this.summaryDisplay.badgeText;
        },

        get summaryText() {
            return this.summaryDisplay.text;
        },

        get summaryTotalText() {
            return this.summaryDisplay.totalFormatted ? `· ${this.summaryDisplay.totalFormatted}` : '';
        },

        get summaryHasTotal() {
            return Boolean(this.summaryDisplay.totalFormatted);
        },

        isSelected(val) {
            return this.selectedValues.includes(String(val));
        },

        get maxSelectionLimit() {
            const el = this.$root || this.$el;
            const raw = Number(el?.dataset?.maxSelection || 0);
            return Number.isFinite(raw) && raw > 0 ? raw : 0;
        },

        toggleOption(option) {
            if (this.isDisabled) return;
            const val = String(option.value);
            const idx = this.selectedValues.indexOf(val);
            if (idx === -1) {
                if (this.maxSelectionLimit > 0 && this.selectedValues.length >= this.maxSelectionLimit) {
                    return;
                }
                this.selectedValues.push(val);
            } else {
                this.selectedValues.splice(idx, 1);
            }
        },

        highlightOption(idx) {
            this.highlightedIndex = idx;
        },

        selectAll() {
            if (this.isDisabled || !this.options.length) return;
            const visibleVals = this.filteredOptions.map((o) => String(o.value));
            visibleVals.forEach((v) => {
                if (this.maxSelectionLimit > 0 && this.selectedValues.length >= this.maxSelectionLimit) {
                    return;
                }
                if (!this.selectedValues.includes(v)) {
                    this.selectedValues.push(v);
                }
            });
        },

        clearAll() {
            if (this.isDisabled) return;
            this.selectedValues = [];
        },

        clearAllAndFocusTrigger() {
            this.clearAll();
            this.$nextTick?.(() => this.$refs?.triggerButton?.focus?.());
        },

        clearSearchAndFocus() {
            this.search = '';
            this.$refs?.searchInput?.focus?.();
        },

        focusTrigger() {
            this.$refs?.triggerButton?.focus?.();
        },

        handleNativeInvalid() {
            if (!this.isDisabled) {
                this.open = true;
                this.$nextTick?.(() => this.$refs?.triggerButton?.focus?.());
            }
        },

        handleNativeFocus() {
            if (!this.open) {
                this.$refs?.triggerButton?.focus?.();
            }
        },

        handleTriggerDown() {
            if (this.open) this.navigate(1);
            else this.toggle();
        },

        handleWindowPointerDown(event) {
            const el = this.$root || this.$el;
            if (this.open && el && !el.contains(event?.target)) {
                this.close(false);
            }
        },

        handleWindowDismiss() {
            if (this.open) this.close(false);
        },

        handleFocusOut(event) {
            const el = this.$root || this.$el;
            if (event?.relatedTarget && el && !el.contains(event.relatedTarget)) {
                this.close(false);
            }
        },

        handleCustomOptionsEvent(event) {
            const d = event?.detail;
            if (!d) return;
            this.setOptions(d.options, d.autoSelect, d.emptyPlaceholder, d.selected ?? null, Boolean(d.silent));
        },

        handleSetOptionsEvent(event) {
            const d = event?.detail;
            if (d && d.id === this.resolvedId) {
                this.setOptions(d.options, d.autoSelect, d.emptyPlaceholder, d.selected ?? null, Boolean(d.silent));
            }
        },

        handleSetValueEvent(event) {
            const d = event?.detail;
            if (d && d.id === this.resolvedId) {
                this.setExternalValues(d.values ?? [], Boolean(d.silent));
            }
        },

        toggle() {
            if (this.isDisabled) return;
            this.open = !this.open;
            if (this.open) {
                this.search = '';
                this.highlightedIndex = -1;
                this.$nextTick?.(() => {
                    this.revealPopover();
                    this.$refs?.searchInput?.focus?.({ preventScroll: true });
                });
            }
        },

        revealPopover() {
            const popover = this.$refs?.popover;
            if (!popover || typeof popover.scrollIntoView !== 'function') return;
            const win = getWin(popover);
            const reduceMotion = win?.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches === true;
            popover.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' });
        },

        close(focusTrigger = false) {
            this.open = false;
            this.highlightedIndex = -1;
            if (focusTrigger) {
                this.$nextTick?.(() => {
                    this.$refs?.triggerButton?.focus?.();
                });
            }
        },

        navigate(step) {
            const count = this.filteredOptions.length;
            if (!count) return;
            this.highlightedIndex = (this.highlightedIndex + step + count) % count;
            this.scrollHighlightedIntoView();
        },

        navigateTo(index) {
            const count = this.filteredOptions.length;
            if (!count) return;
            this.highlightedIndex = Math.max(0, Math.min(index, count - 1));
            this.scrollHighlightedIntoView();
        },

        navigateHome() {
            this.navigateTo(0);
        },

        navigateEnd() {
            this.navigateTo(this.filteredOptions.length - 1);
        },

        scrollHighlightedIntoView() {
            this.$nextTick?.(() => {
                const itemEl = this.$refs?.optionsList?.querySelector?.(`[data-option-index='${this.highlightedIndex}']`)
                    || this.$refs?.optionsList?.children?.[this.highlightedIndex];
                itemEl?.scrollIntoView?.({ block: 'nearest' });
            });
        },

        toggleHighlighted() {
            if (this.highlightedIndex >= 0 && this.highlightedIndex < this.filteredOptions.length) {
                this.toggleOption(this.filteredOptions[this.highlightedIndex]);
            } else if (this.filteredOptions.length === 1) {
                this.toggleOption(this.filteredOptions[0]);
            }
        },

        setOptions(newOptions, autoSelectAll = false, emptyPlaceholder = null, explicitSelected = null, silent = false) {
            const win = getWin(this.$el);
            this.options = (newOptions || []).map((opt) => ({
                value: String(opt.id ?? opt.value),
                label: String(opt.number ?? opt.label ?? ''),
                description: opt.description ?? null,
                sublabel: opt.sublabel ?? (opt.date ? (win?.AdasiI18n?.t?.('js.select.date', { date: opt.dateFormatted ?? opt.date }) || '') : null),
                amount: parseFloat(opt.amount ?? 0),
                qty: opt.qty !== undefined ? parseFloat(opt.qty) : null,
                uom: opt.uom ?? null,
                receipt_amount: opt.receipt_amount !== undefined ? (opt.receipt_amount !== null ? parseFloat(opt.receipt_amount) : null) : null,
                quantityLabel: opt.quantityLabel ?? null,
                date: opt.date ?? null,
                dateFormatted: opt.dateFormatted ?? null,
                dataset: opt.dataset && typeof opt.dataset === 'object' ? { ...opt.dataset } : {},
                searchKeywords: `${String(opt.number ?? opt.label ?? '')} ${opt.description ?? ''} ${opt.sublabel ?? ''} ${opt.amount ?? ''} ${opt.date ?? ''}`.toLowerCase(),
            }));

            this.isDisabled = this.options.length === 0;
            if (emptyPlaceholder) {
                this.disabledPlaceholder = emptyPlaceholder;
            }

            const validIds = this.options.map((o) => String(o.value));
            let nextSelected;
            if (Array.isArray(explicitSelected)) {
                nextSelected = explicitSelected.map(String).filter((v) => validIds.includes(v));
            } else if (autoSelectAll && this.options.length > 0) {
                nextSelected = this.maxSelectionLimit > 0 ? validIds.slice(0, this.maxSelectionLimit) : validIds;
            } else {
                nextSelected = this.selectedValues.filter((v) => validIds.includes(v));
            }
            if (this.maxSelectionLimit > 0 && nextSelected.length > this.maxSelectionLimit) {
                nextSelected = nextSelected.slice(0, this.maxSelectionLimit);
            }
            this._suppressWatchDispatch = Boolean(silent);
            this.selectedValues = nextSelected;
            this.syncNativeElements(!silent);
            this.$nextTick?.(() => { this._suppressWatchDispatch = false; });
        },

        setExternalValues(values, silent = false) {
            const validIds = this.options.map((o) => String(o.value));
            let nextSelected = Array.isArray(values)
                ? values.map(String).filter((v) => validIds.includes(v))
                : [];
            if (this.maxSelectionLimit > 0 && nextSelected.length > this.maxSelectionLimit) {
                nextSelected = nextSelected.slice(0, this.maxSelectionLimit);
            }
            this._suppressWatchDispatch = Boolean(silent);
            this.selectedValues = nextSelected;
            this.syncNativeElements(!silent);
            this.$nextTick?.(() => { this._suppressWatchDispatch = false; });
        },

        syncNativeElements(dispatchEvents = true) {
            const selectEl = this.$refs?.nativeMultiSelect;
            const doc = getDoc(this.$el);
            if (!selectEl || !doc) return;
            selectEl.replaceChildren();
            this.options.forEach((opt) => {
                const optEl = doc.createElement('option');
                optEl.value = String(opt.value);
                optEl.textContent = String(opt.label);
                if (opt.dataset) {
                    Object.entries(opt.dataset).forEach(([k, v]) => {
                        if (v !== undefined && v !== null) {
                            optEl.dataset[k] = String(v);
                        }
                    });
                }
                const isSelected = this.selectedValues.includes(String(opt.value));
                optEl.selected = isSelected;
                if (isSelected) {
                    optEl.setAttribute('selected', 'selected');
                }
                selectEl.appendChild(optEl);
            });
            if (dispatchEvents && !this._suppressWatchDispatch) {
                selectEl.dispatchEvent(new CustomEvent('multi-select-change', {
                    bubbles: true,
                    detail: {
                        values: this.selectedValues,
                        total: this.totalAmount,
                        options: this.selectedOptions,
                    },
                }));
                selectEl.dispatchEvent(new Event('change', { bubbles: true }));
            }
        },
    };
}

export function adasiConditionalField(initialConfig = null) {
    return {
        requiredWhenPath: '',
        helperWhenPath: '',
        requiredDefault: false,
        helperVisibleDefault: true,
        withHelperDescribedBy: '',
        baseDescribedBy: '',

        init() {
            const cfg = initialConfig ?? readAlpineConfig(this.$el, {});
            this.requiredWhenPath = String(cfg.requiredWhenPath ?? '');
            this.helperWhenPath = String(cfg.helperWhenPath ?? '');
            this.requiredDefault = Boolean(cfg.requiredDefault);
            this.helperVisibleDefault = cfg.helperVisibleDefault !== false;
            this.withHelperDescribedBy = String(cfg.withHelperDescribedBy ?? '');
            this.baseDescribedBy = String(cfg.baseDescribedBy ?? '');
        },

        get isRequired() {
            if (!this.requiredWhenPath) return this.requiredDefault;
            return evaluateAlpineBooleanPath(this.$el, this.requiredWhenPath, this.requiredDefault);
        },

        get isOptional() {
            return !this.isRequired;
        },

        get requiredAriaAttr() {
            return this.isRequired ? 'true' : 'false';
        },

        get optionalAriaHidden() {
            return this.isRequired ? 'true' : null;
        },

        get requiredAriaHidden() {
            return this.isRequired ? null : 'true';
        },

        get isHelperVisible() {
            if (!this.helperWhenPath) return this.helperVisibleDefault;
            return evaluateAlpineBooleanPath(this.$el, this.helperWhenPath, this.helperVisibleDefault);
        },

        get describedByAttr() {
            if (this.isHelperVisible) {
                return this.withHelperDescribedBy || null;
            }
            return this.baseDescribedBy || null;
        },
    };
}

export function registerUiPrimitives(Alpine) {
    Alpine.data('adasiConditionalField', adasiConditionalField);
    Alpine.data('adasiPasswordToggle', adasiPasswordToggle);
    Alpine.data('adasiDisclosure', adasiDisclosure);
    Alpine.data('adasiDismissible', adasiDismissible);
    Alpine.data('adasiTabSwitcher', adasiTabSwitcher);
    Alpine.data('adasiCharCounter', adasiCharCounter);
    Alpine.data('adasiHybridViewMode', adasiHybridViewMode);
    Alpine.data('adasiInlineToast', adasiInlineToast);
    Alpine.data('adasiDialog', adasiDialog);
    Alpine.data('adasiDrawer', adasiDrawer);
    Alpine.data('adasiBranchHeaderPicker', adasiBranchHeaderPicker);
    Alpine.data('adasiMultiSelect', adasiMultiSelect);
}
