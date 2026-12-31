/**
 * ADASI Searchable Select Component for Alpine.js
 * Supports single-select with Top-Layer Popover API, CSS Anchor Positioning with
 * viewport-aware fixed fallback, initial options, creatable custom options,
 * and asynchronous contextual suggestions.
 */

import { readAlpineConfig } from './alpine/config-reader.js';

const VIEWPORT_PADDING = 8;
const ANCHOR_GAP = 6;
const SUGGESTION_DEBOUNCE_MS = 150;
const SUGGESTION_CACHE_TTL_MS = 30000;
const SUGGESTION_CACHE_MAX_ENTRIES = 40;

function safeFocus(el) {
    if (!el || el.isConnected === false || typeof el.focus !== 'function') return;
    try {
        el.focus({ preventScroll: true });
    } catch {
        el.focus();
    }
}

function getDoc(el) {
    if (el?.nodeType === 9) return el;
    if (el?.ownerDocument) return el.ownerDocument;
    return globalThis.document || null;
}

function getWindow(el, doc = null) {
    return el?.ownerDocument?.defaultView || doc?.defaultView || globalThis.window || (typeof window !== 'undefined' ? window : null) || globalThis;
}

function supportsAnchorPositioning(win) {
    return Boolean(win?.CSS?.supports?.('position-area', 'block-end'));
}

function positionPopoverFallback(trigger, popover, listEl, win) {
    if (!trigger || !popover || !popover.style || !win || typeof trigger.getBoundingClientRect !== 'function') {
        return false;
    }

    popover.style.position = 'fixed';
    popover.style.margin = '0';
    popover.style.inset = 'auto';

    const vw = win.innerWidth || 1024;
    const vh = win.innerHeight || 768;
    const maxAllowedWidth = Math.max(160, vw - VIEWPORT_PADDING * 2);
    const triggerRect = trigger.getBoundingClientRect();

    const targetWidth = Math.min(Math.max(Math.round(triggerRect.width || 0), 224), maxAllowedWidth);
    popover.style.width = `${targetWidth}px`;
    popover.style.minWidth = `${targetWidth}px`;
    popover.style.maxWidth = `${maxAllowedWidth}px`;

    const popRect = typeof popover.getBoundingClientRect === 'function'
        ? popover.getBoundingClientRect()
        : { width: targetWidth, height: 280 };
    const popWidth = popRect.width || popover.offsetWidth || targetWidth;
    const popHeight = popRect.height || popover.offsetHeight || 280;

    let left = triggerRect.left;
    if (left + popWidth > vw - VIEWPORT_PADDING) {
        left = triggerRect.right - popWidth;
    }
    if (left + popWidth > vw - VIEWPORT_PADDING) {
        left = vw - popWidth - VIEWPORT_PADDING;
    }
    if (left < VIEWPORT_PADDING) {
        left = VIEWPORT_PADDING;
    }

    const spaceBelow = Math.max(0, vh - triggerRect.bottom - ANCHOR_GAP - VIEWPORT_PADDING);
    const spaceAbove = Math.max(0, triggerRect.top - ANCHOR_GAP - VIEWPORT_PADDING);
    const openUp = popHeight > spaceBelow && spaceAbove > spaceBelow;
    const availableHeight = Math.max(120, openUp ? spaceAbove : spaceBelow);

    popover.style.maxHeight = `${Math.min(352, Math.floor(availableHeight))}px`;
    if (listEl?.style) {
        listEl.style.maxHeight = `${Math.max(80, Math.min(240, Math.floor(availableHeight) - 56))}px`;
    }

    const measuredFinal = typeof popover.getBoundingClientRect === 'function'
        ? popover.getBoundingClientRect()
        : null;
    const finalHeight = measuredFinal?.height || Math.min(popHeight, availableHeight);

    let top = openUp
        ? triggerRect.top - ANCHOR_GAP - finalHeight
        : triggerRect.bottom + ANCHOR_GAP;
    if (top < VIEWPORT_PADDING) {
        top = VIEWPORT_PADDING;
    }
    if (top + finalHeight > vh - VIEWPORT_PADDING) {
        top = Math.max(VIEWPORT_PADDING, vh - finalHeight - VIEWPORT_PADDING);
    }

    popover.style.left = `${Math.round(left)}px`;
    popover.style.top = `${Math.round(top)}px`;

    return openUp;
}

export function searchableSelect(initialConfig = null) {
    const hasFactoryConfig = initialConfig !== null && initialConfig !== undefined;
    const config = hasFactoryConfig ? initialConfig : {};
    return {
        open: false,
        openUpwards: false,
        search: '',
        targetName: String(config.name ?? ''),
        targetId: String(config.id ?? ''),
        baseDescribedBy: String(config.describedBy ?? ''),
        asyncDescribedBy: String(config.asyncDescribedBy ?? ''),
        serverInvalid: Boolean(config.serverInvalid),
        selectedValue: String(config.selectedValue ?? ''),
        options: Array.isArray(config.options) ? config.options : [],
        highlightedIndex: -1,
        allowCustom: Boolean(config.allowCustom),
        clearable: config.clearable !== false,
        placeholderText: String(config.placeholder ?? ''),
        suggestionsUrl: config.suggestionsUrl || null,
        remoteSearch: Boolean(config.remoteSearch),
        preloadOnOpen: Boolean(config.preloadOnOpen),
        exportFilterContext: Boolean(config.exportFilterContext),
        isDisabled: Boolean(config.disabled),
        hasAsyncError: false,
        loadingSuggestions: false,
        debounceTimer: null,
        abortController: null,
        latestRequestId: 0,
        _suggestionCache: new Map(),
        _prefetchInFlight: null,
        _prefetchUrl: null,
        _closedOnPointerDown: false,
        _fallbackCleanup: null,
        _dialogCleanup: null,
        _nativeSelectCleanup: null,

        applyConfig(cfg = {}) {
            if (!cfg || typeof cfg !== 'object') return;
            this.targetName = String(cfg.name ?? '');
            this.targetId = String(cfg.id ?? '');
            this.baseDescribedBy = String(cfg.describedBy ?? '');
            this.asyncDescribedBy = String(cfg.asyncDescribedBy ?? '');
            this.serverInvalid = Boolean(cfg.serverInvalid);
            this.selectedValue = String(cfg.selectedValue ?? '');
            this.options = Array.isArray(cfg.options) ? cfg.options : [];
            this.allowCustom = Boolean(cfg.allowCustom);
            this.clearable = cfg.clearable !== false;
            this.placeholderText = String(cfg.placeholder ?? '');
            this.suggestionsUrl = cfg.suggestionsUrl || null;
            this.remoteSearch = Boolean(cfg.remoteSearch);
            this.preloadOnOpen = Boolean(cfg.preloadOnOpen);
            this.exportFilterContext = Boolean(cfg.exportFilterContext);
            this.isDisabled = Boolean(cfg.disabled);
        },

        init() {
            if (!hasFactoryConfig && this.$el) {
                this.applyConfig(readAlpineConfig(this.$el, {}));
            }
            this.$watch('selectedValue', (val) => {
                if (this.$refs?.nativeSelect && this.$refs.nativeSelect.value !== String(val ?? '')) {
                    this.syncNativeSelect(val);
                }
            });
            this.$watch('search', () => {
                if (this.open) {
                    this.$nextTick?.(() => this.repositionFallback());
                }
            });
            const selectEl = this.$refs?.nativeSelect;
            if (selectEl && typeof selectEl.addEventListener === 'function') {
                const onNativeMouseDown = (event) => {
                    if (event.cancelable) {
                        event.preventDefault();
                    }
                };
                const onNativeClick = (event) => {
                    if (event.cancelable) {
                        event.preventDefault();
                    }
                    if (!this.isDisabled && !selectEl.disabled) {
                        safeFocus(this.$refs?.triggerButton);
                    }
                };
                selectEl.addEventListener('mousedown', onNativeMouseDown);
                selectEl.addEventListener('click', onNativeClick);
                this._nativeSelectCleanup = () => {
                    selectEl.removeEventListener?.('mousedown', onNativeMouseDown);
                    selectEl.removeEventListener?.('click', onNativeClick);
                };
            }
            const form = selectEl?.form;
            if (form && typeof form.addEventListener === 'function') {
                const validationKey = String(selectEl.name || '')
                    .replace(/\[([^\]]*)\]/g, '.$1')
                    .replace(/^\.+|\.+$/g, '');
                form.addEventListener('adasi:form-submitting', () => {
                    this.hasAsyncError = false;
                });
                form.addEventListener('adasi:form-errors', (event) => {
                    const errors = event.detail?.errors || {};
                    this.hasAsyncError = Boolean(validationKey && errors[validationKey]);
                });
            }
            const enclosingDialog = this.$el?.closest?.('dialog');
            if (
                enclosingDialog
                && (enclosingDialog.tagName === 'DIALOG' || typeof enclosingDialog.showModal === 'function')
                && typeof enclosingDialog.addEventListener === 'function'
            ) {
                const handleDialogClose = () => {
                    if (this.open) {
                        this.close(false);
                    }
                };
                const handleExportPrefetch = () => {
                    if (this.exportFilterContext && this.preloadOnOpen && this.suggestionsUrl) {
                        this.prefetchSuggestions();
                    }
                };
                enclosingDialog.addEventListener('close', handleDialogClose);
                enclosingDialog.addEventListener('adasi:modal-hide', handleDialogClose);
                enclosingDialog.addEventListener('adasi:export-prefetch-suggestions', handleExportPrefetch);
                this._dialogCleanup = () => {
                    enclosingDialog.removeEventListener?.('close', handleDialogClose);
                    enclosingDialog.removeEventListener?.('adasi:modal-hide', handleDialogClose);
                    enclosingDialog.removeEventListener?.('adasi:export-prefetch-suggestions', handleExportPrefetch);
                };
            }
            if (this.selectedValue) {
                this.ensureCustomOptionPresent(this.selectedValue);
                this.syncNativeSelect(this.selectedValue, false);
            }
            if ((this.allowCustom || this.remoteSearch) && this.suggestionsUrl) {
                this.$watch('search', (val) => {
                    if (this.preloadOnOpen && !this.open) return;
                    this.fetchSuggestions(val, { replaceOptions: this.preloadOnOpen });
                });
            }
        },

        destroy() {
            if (this.debounceTimer) {
                clearTimeout(this.debounceTimer);
                this.debounceTimer = null;
            }
            this._suggestionCache?.clear?.();
            this._prefetchInFlight = null;
            this._prefetchUrl = null;
            this.close(false);
            this._dialogCleanup?.();
            this._dialogCleanup = null;
            this._nativeSelectCleanup?.();
            this._nativeSelectCleanup = null;
        },

        ensureCustomOptionPresent(val) {
            const normalized = String(val ?? '').trim();
            if (!normalized || !(this.allowCustom || this.remoteSearch)) return;
            if (!this.options.some((opt) => String(opt.value) === normalized)) {
                this.options.unshift({
                    value: normalized,
                    label: normalized,
                    sublabel: null,
                    badge: null,
                    badgeTone: 'neutral',
                    searchKeywords: normalized.toLowerCase(),
                });
            }
        },

        setExternalValue(val, silent = false) {
            const nextVal = String(val ?? '');
            if (nextVal) {
                this.ensureCustomOptionPresent(nextVal);
            }
            this.selectedValue = nextVal;
            this.syncNativeSelect(nextVal, !silent);
        },

        normalizeOption(item) {
            const val = String(item?.value ?? '');
            const label = item?.label !== undefined ? String(item.label) : val;
            const sublabel = item?.sublabel ? String(item.sublabel) : null;
            const badge = item?.badge ? String(item.badge) : null;
            const badgeTone = item?.badgeTone ? String(item.badgeTone) : 'neutral';
            const keywords = item?.searchKeywords
                ? String(item.searchKeywords)
                : [label, sublabel, badge, val].filter(Boolean).join(' ');
            const dataset = item?.dataset && typeof item.dataset === 'object' ? { ...item.dataset } : {};

            return {
                value: val,
                label,
                sublabel,
                badge,
                badgeTone,
                searchKeywords: keywords.toLowerCase(),
                dataset,
            };
        },

        setExternalOptions(newOptions, config = {}) {
            const normalized = Array.isArray(newOptions)
                ? newOptions.map((item) => this.normalizeOption(item))
                : [];
            this.options = normalized;

            if (config.placeholder !== undefined) {
                this.placeholderText = String(config.placeholder ?? '');
            }
            if (config.disabled !== undefined) {
                this.isDisabled = Boolean(config.disabled);
                if (this.isDisabled) {
                    this.close(false);
                }
            }

            let nextVal = config.value !== undefined ? String(config.value ?? '') : this.selectedValue;
            if (nextVal !== '' && !this.options.some((opt) => String(opt.value) === nextVal)) {
                if (this.allowCustom && config.value !== undefined) {
                    this.ensureCustomOptionPresent(nextVal);
                } else {
                    nextVal = '';
                }
            }

            const selectEl = this.$refs?.nativeSelect;
            const createOption = (value, label) => {
                if (typeof globalThis.document?.createElement === 'function') {
                    const optEl = globalThis.document.createElement('option');
                    optEl.value = value;
                    optEl.textContent = label;
                    return optEl;
                }
                const optEl = new Option(label, value);
                optEl.value = value;
                optEl.textContent = label;
                if (!optEl.dataset) optEl.dataset = {};
                return optEl;
            };
            const appendOption = (optEl) => {
                if (typeof selectEl.appendChild === 'function') {
                    selectEl.appendChild(optEl);
                } else if (typeof selectEl.add === 'function') {
                    selectEl.add(optEl);
                }
            };
            if (selectEl && (typeof selectEl.appendChild === 'function' || typeof selectEl.add === 'function')) {
                if (typeof selectEl.replaceChildren === 'function') {
                    selectEl.replaceChildren();
                }
                if (Array.isArray(selectEl.options)) selectEl.options.length = 0;
                const hasEmpty = this.options.some((opt) => String(opt.value) === '');
                if (!hasEmpty && this.clearable) {
                    appendOption(createOption('', this.placeholderText));
                }
                this.options.forEach((opt) => {
                    const optEl = createOption(String(opt.value), String(opt.label));
                    if (opt.dataset && optEl.dataset) {
                        Object.entries(opt.dataset).forEach(([k, v]) => {
                            if (v !== undefined && v !== null) {
                                optEl.dataset[k] = String(v);
                            }
                        });
                    }
                    if (String(opt.value) === nextVal) {
                        optEl.selected = true;
                        optEl.setAttribute?.('selected', 'selected');
                    }
                    appendOption(optEl);
                });
            }

            this.selectedValue = nextVal;
            this.syncNativeSelect(nextVal, config.silent === false);
        },

        buildSuggestionsUrl(query) {
            const origin = globalThis.location?.origin || 'http://localhost';
            const url = new URL(this.suggestionsUrl, origin);
            if (query !== '') {
                url.searchParams.set('q', query);
            }
            if (this.exportFilterContext) {
                const form = this.$el?.closest?.('[data-advanced-export-form]') || this.$refs?.nativeSelect?.form;
                if (form && typeof form.querySelectorAll === 'function') {
                    const selfName = this.$refs?.nativeSelect?.dataset?.filterName || this.$refs?.nativeSelect?.name || '';
                    form.querySelectorAll('[data-filter-name]').forEach((input) => {
                        const filterName = input.dataset?.filterName;
                        if (!filterName || filterName === selfName || filterName === 'search' || filterName === 'q') return;
                        if (!input.disabled && input.value !== undefined && String(input.value) !== '') {
                            url.searchParams.set(filterName, String(input.value));
                        }
                    });
                    ['date_from', 'date_to'].forEach((name) => {
                        const input = form.querySelector?.(`[name="${name}"]`);
                        if (input && !input.disabled && input.value) {
                            url.searchParams.set(name, String(input.value));
                        }
                    });
                    const relativeBox = form.querySelector?.('[data-export-relative]');
                    const daysBox = form.querySelector?.('[data-export-days]');
                    if (relativeBox?.checked && daysBox?.value) {
                        url.searchParams.set('date_range[mode]', 'relative');
                        url.searchParams.set('date_range[days]', String(daysBox.value));
                    }
                }
            }
            return url.toString();
        },

        getCachedSuggestions(url) {
            const entry = this._suggestionCache?.get(url);
            if (!entry) return null;
            if (Date.now() >= entry.expiresAt) {
                this._suggestionCache.delete(url);
                return null;
            }
            return entry;
        },

        setCachedSuggestions(url, items, exhaustive = false) {
            if (!this._suggestionCache) return;
            if (this._suggestionCache.size >= SUGGESTION_CACHE_MAX_ENTRIES) {
                const oldest = this._suggestionCache.keys().next().value;
                if (oldest !== undefined) this._suggestionCache.delete(oldest);
            }
            this._suggestionCache.set(url, {
                items: items.slice(),
                exhaustive: Boolean(exhaustive),
                expiresAt: Date.now() + SUGGESTION_CACHE_TTL_MS,
            });
        },

        applyIncomingSuggestions(incoming, replaceOptions) {
            if (replaceOptions) {
                const preservedSelected = this.selectedValue
                    ? this.options.find((opt) => String(opt.value) === String(this.selectedValue))
                    : null;
                this.options = [];
                incoming.forEach((item) => this.addSuggestion(item));
                if (this.selectedValue && !this.options.some((opt) => String(opt.value) === String(this.selectedValue))) {
                    if (preservedSelected) {
                        this.options.unshift(preservedSelected);
                    } else {
                        this.ensureCustomOptionPresent(this.selectedValue);
                    }
                }
                this.syncNativeSelect(this.selectedValue, false);
            } else {
                incoming.forEach((item) => this.addSuggestion(item));
            }
        },

        prefetchSuggestions() {
            if (!this.suggestionsUrl || !(this.allowCustom || this.remoteSearch) || this._prefetchInFlight) return;
            const targetUrl = this.buildSuggestionsUrl('');
            if (this.getCachedSuggestions(targetUrl)) return;
            this._prefetchUrl = targetUrl;
            this._prefetchInFlight = fetch(targetUrl, {
                credentials: 'same-origin',
                priority: 'low',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            })
                .then(async (res) => {
                    if (!res.ok) return null;
                    const json = await res.json();
                    const incoming = Array.isArray(json.data) ? json.data : [];
                    this.setCachedSuggestions(targetUrl, incoming, Boolean(json.meta?.exhaustive));
                    return incoming;
                })
                .catch(() => null)
                .finally(() => {
                    this._prefetchInFlight = null;
                    this._prefetchUrl = null;
                });
        },

        fetchSuggestions(query, { immediate = false, replaceOptions = false } = {}) {
            if (!this.suggestionsUrl || !(this.allowCustom || this.remoteSearch)) return;
            const q = query ? query.trim() : '';
            if (this.debounceTimer) {
                clearTimeout(this.debounceTimer);
                this.debounceTimer = null;
            }
            this.abortController?.abort();
            this.abortController = null;

            if (!this.preloadOnOpen && q.length < 2) {
                this.latestRequestId++;
                this.loadingSuggestions = false;
                return;
            }

            if (this.preloadOnOpen && q !== '') {
                const baseCached = this.getCachedSuggestions(this.buildSuggestionsUrl(''));
                if (baseCached?.exhaustive) {
                    this.latestRequestId++;
                    this.loadingSuggestions = false;
                    this.applyIncomingSuggestions(baseCached.items, replaceOptions);
                    return;
                }
            }

            const targetUrl = this.buildSuggestionsUrl(q);
            const cached = this.getCachedSuggestions(targetUrl);
            if (cached) {
                this.latestRequestId++;
                this.loadingSuggestions = false;
                this.applyIncomingSuggestions(cached.items, replaceOptions);
                if (this.open) {
                    this.$nextTick?.(() => this.repositionFallback());
                }
                return;
            }

            const execute = async () => {
                this.debounceTimer = null;
                const requestId = ++this.latestRequestId;
                this.loadingSuggestions = true;
                const AbortCtrl = globalThis.AbortController;
                const controller = AbortCtrl ? new AbortCtrl() : null;
                this.abortController = controller;

                try {
                    const liveUrl = this.buildSuggestionsUrl(q);
                    if (this._prefetchInFlight && this._prefetchUrl === liveUrl) {
                        await this._prefetchInFlight;
                        if (requestId !== this.latestRequestId) return;
                    }
                    const liveCached = this.getCachedSuggestions(liveUrl);
                    if (liveCached) {
                        if (requestId !== this.latestRequestId) return;
                        this.applyIncomingSuggestions(liveCached.items, replaceOptions);
                        return;
                    }
                    const res = await fetch(liveUrl, {
                        credentials: 'same-origin',
                        priority: 'low',
                        ...(controller ? { signal: controller.signal } : {}),
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    if (res.ok) {
                        const json = await res.json();
                        if (requestId !== this.latestRequestId) return;
                        const incoming = Array.isArray(json.data) ? json.data : [];
                        this.setCachedSuggestions(liveUrl, incoming, Boolean(json.meta?.exhaustive));
                        this.applyIncomingSuggestions(incoming, replaceOptions);
                    }
                } catch {
                    // Graceful degradation on abort/network/offline
                } finally {
                    if (requestId === this.latestRequestId) {
                        this.loadingSuggestions = false;
                        this.abortController = null;
                        if (this.open) {
                            this.$nextTick?.(() => this.repositionFallback());
                        }
                    }
                }
            };

            if (immediate) {
                execute();
            } else {
                this.debounceTimer = setTimeout(execute, SUGGESTION_DEBOUNCE_MS);
            }
        },

        addSuggestion(item) {
            const val = String(item.pr_number || item.value || '');
            if (!val || this.options.some((o) => o.value.toLowerCase() === val.toLowerCase())) return;
            const label = item.label ? String(item.label) : val;
            const sublabel = item.sublabel ? String(item.sublabel) : null;
            const badge = item.badge ? String(item.badge) : null;
            const keywords = item.searchKeywords
                ? String(item.searchKeywords)
                : [label, sublabel, badge].filter(Boolean).join(' ');
            this.options.push({
                value: val,
                label,
                sublabel,
                badge,
                badgeTone: item.badgeTone ? String(item.badgeTone) : 'neutral',
                searchKeywords: keywords.toLowerCase(),
                // Remote rows may carry data for the parent form (e.g. a suggested relation row).
                dataset: item?.dataset && typeof item.dataset === 'object' ? { ...item.dataset } : {},
            });
        },

        get filteredOptions() {
            if (!this.search.trim()) return this.options;
            const q = this.search.toLowerCase().trim();
            return this.options.filter(
                (opt) =>
                    (opt.searchKeywords && opt.searchKeywords.includes(q)) ||
                    opt.label.toLowerCase().includes(q) ||
                    (opt.sublabel && opt.sublabel.toLowerCase().includes(q))
            );
        },

        get selectedOption() {
            return this.options.find((opt) => String(opt.value) === String(this.selectedValue)) || null;
        },

        get noSelectedOption() {
            return !this.selectedOption;
        },

        get hasExactMatch() {
            const q = this.search.trim().toLowerCase();
            if (!q) return true;
            return this.options.some((opt) => opt.value.toLowerCase() === q || opt.label.toLowerCase() === q);
        },

        get showCustomOption() {
            return this.allowCustom && this.search.trim().length > 0 && !this.hasExactMatch;
        },

        get totalSelectableCount() {
            return this.filteredOptions.length + (this.showCustomOption ? 1 : 0);
        },

        select(option) {
            this.selectedValue = option ? String(option.value) : '';
            this.hasAsyncError = false;
            this.syncNativeSelect(this.selectedValue);
            this.search = '';
            this.$dispatch?.('change', { value: this.selectedValue });
            this.close(true);
        },

        selectCustom(val) {
            const trimmed = String(val).trim();
            if (!trimmed) return;
            let opt = this.options.find((o) => o.value.toLowerCase() === trimmed.toLowerCase());
            if (!opt) {
                opt = {
                    value: trimmed,
                    label: trimmed,
                    sublabel: null,
                    badge: null,
                    badgeTone: 'neutral',
                    searchKeywords: trimmed.toLowerCase(),
                };
                this.options.unshift(opt);
            }
            this.select(opt);
        },

        clear() {
            this.select(null);
        },

        cleanupFallbackPosition() {
            if (this._fallbackCleanup) {
                this._fallbackCleanup();
                this._fallbackCleanup = null;
            }
            const popover = this.$refs?.popover;
            if (popover?.style) {
                popover.style.position = '';
                popover.style.margin = '';
                popover.style.inset = '';
                popover.style.left = '';
                popover.style.top = '';
                popover.style.width = '';
                popover.style.minWidth = '';
                popover.style.maxWidth = '';
                popover.style.maxHeight = '';
            }
            const listEl = this.$refs?.optionsList;
            if (listEl?.style) {
                listEl.style.maxHeight = '';
            }
        },

        repositionFallback() {
            if (!this.open) return;
            const trigger = this.$refs?.triggerButton;
            const popover = this.$refs?.popover;
            const listEl = this.$refs?.optionsList;
            const doc = getDoc(popover || trigger || this.$el);
            const win = getWindow(popover || trigger || this.$el, doc);

            if (supportsAnchorPositioning(win) && typeof popover?.showPopover === 'function') {
                return;
            }
            if (trigger && popover?.style) {
                this.openUpwards = positionPopoverFallback(trigger, popover, listEl, win);
            }
        },

        bindFallbackPosition() {
            this.cleanupFallbackPosition();
            const trigger = this.$refs?.triggerButton;
            const popover = this.$refs?.popover;
            const doc = getDoc(popover || trigger || this.$el);
            const win = getWindow(popover || trigger || this.$el, doc);

            this.repositionFallback();
            if (!win?.addEventListener) return;

            const onReposition = () => {
                if (!this.open || trigger?.isConnected === false || popover?.isConnected === false) {
                    this.cleanupFallbackPosition();
                    return;
                }
                this.repositionFallback();
            };

            win.addEventListener('scroll', onReposition, { capture: true, passive: true });
            win.addEventListener('resize', onReposition, { passive: true });

            this._fallbackCleanup = () => {
                win.removeEventListener('scroll', onReposition, { capture: true });
                win.removeEventListener('resize', onReposition);
            };
        },

        onTriggerPointerDown(event) {
            if (event?.button !== undefined && event.button !== 0) return;
            if (this.open) {
                this._closedOnPointerDown = true;
                this.close(true);
                const trigger = this.$refs?.triggerButton;
                const doc = getDoc(trigger || this.$el);
                const win = getWindow(trigger || this.$el, doc);
                const resetFlag = () => {
                    setTimeout(() => {
                        this._closedOnPointerDown = false;
                    }, 0);
                };
                if (win?.addEventListener) {
                    win.addEventListener('pointerup', resetFlag, { once: true, capture: true });
                    win.addEventListener('pointercancel', resetFlag, { once: true, capture: true });
                } else {
                    resetFlag();
                }
            }
        },

        onTriggerClick() {
            if (this._closedOnPointerDown) {
                this._closedOnPointerDown = false;
                return;
            }
            this.toggle();
        },

        openPopover() {
            if (this.isDisabled || this.$refs?.nativeSelect?.disabled) return;
            if (this.open) {
                this.$nextTick?.(() => safeFocus(this.$refs?.searchInput));
                return;
            }

            const trigger = this.$refs?.triggerButton;
            const popover = this.$refs?.popover;
            const doc = getDoc(popover || trigger || this.$el);
            const win = getWindow(popover || trigger || this.$el, doc);

            doc?.querySelectorAll?.('[data-adasi-searchable-select-popover][data-ui-searchable-select-open="true"]')?.forEach((other) => {
                if (other !== popover && typeof other.hidePopover === 'function' && other.matches?.(':popover-open')) {
                    try {
                        other.hidePopover();
                    } catch {
                        // Ignore closed or detached popovers from previous renders.
                    }
                }
            });
            doc?.querySelectorAll?.('[data-ui-searchable-select-open="true"]')?.forEach((node) => {
                if (node !== trigger && node !== popover) {
                    node.removeAttribute?.('data-ui-searchable-select-open');
                }
            });

            win?.AdasiDropdown?.dismissAll?.(null, doc);
            win?.AdasiSelect?.closeAll?.(null, doc);

            this.open = true;
            this.search = '';
            this.highlightedIndex = -1;
            this.openUpwards = false;

            trigger?.setAttribute?.('data-ui-searchable-select-open', 'true');
            popover?.setAttribute?.('data-ui-searchable-select-open', 'true');

            let usedNativePopover = false;
            if (typeof popover?.showPopover === 'function') {
                try {
                    if (!popover.matches?.(':popover-open')) {
                        popover.showPopover();
                    }
                    usedNativePopover = true;
                } catch {
                    popover.classList?.add?.('is-open');
                }
            } else {
                popover?.classList?.add?.('is-open');
            }

            if (!usedNativePopover || !supportsAnchorPositioning(win)) {
                this.bindFallbackPosition();
            }

            if (this.preloadOnOpen && this.suggestionsUrl) {
                this.fetchSuggestions('', { immediate: true, replaceOptions: true });
            }

            this.$nextTick?.(() => {
                if (!this.open) return;
                this.repositionFallback();
                safeFocus(this.$refs?.searchInput);
            });
        },

        toggle() {
            if (this.isDisabled || this.$refs?.nativeSelect?.disabled) return;
            if (this.open) {
                this.close(true);
            } else {
                this.openPopover();
            }
        },

        finishClosedState(focusTrigger = false) {
            this.cleanupFallbackPosition();
            this.open = false;
            this.openUpwards = false;
            this.highlightedIndex = -1;
            this.abortController?.abort();
            this.abortController = null;
            this.$refs?.triggerButton?.removeAttribute?.('data-ui-searchable-select-open');
            this.$refs?.popover?.removeAttribute?.('data-ui-searchable-select-open');
            this.$refs?.popover?.classList?.remove?.('is-open');
            if (focusTrigger) {
                this.$nextTick?.(() => safeFocus(this.$refs?.triggerButton));
            }
        },

        close(focusTrigger = false) {
            const popover = this.$refs?.popover;
            if (typeof popover?.hidePopover === 'function' && popover.matches?.(':popover-open')) {
                try {
                    popover.hidePopover();
                } catch {
                    // Fall through to finishClosedState cleanup below.
                }
            }
            this.finishClosedState(focusTrigger);
        },

        handlePopoverToggle(event) {
            if (event?.newState === 'closed' && this.open) {
                this.finishClosedState(false);
            }
        },

        syncNativeSelect(val, dispatchChange = true) {
            const selectEl = this.$refs?.nativeSelect;
            if (selectEl) {
                if ((this.allowCustom || this.remoteSearch) && val) {
                    const escaped = globalThis.CSS?.escape ? globalThis.CSS.escape(val) : String(val).replace(/["\\]/g, '\\$&');
                    let opt = selectEl.querySelector('option[value="' + escaped + '"]');
                    if (!opt) {
                        const known = this.options.find((o) => String(o.value) === String(val));
                        opt = new Option(known?.label ?? val, val, true, true);
                        selectEl.add(opt);
                    }
                }
                if (selectEl.value !== val) {
                    selectEl.value = val;
                }
                if (dispatchChange) {
                    selectEl.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
        },

        navigate(step) {
            const count = this.totalSelectableCount;
            if (!count) return;
            this.highlightedIndex = (this.highlightedIndex + step + count) % count;
            this.$nextTick?.(() => {
                const listEl = this.$refs?.optionsList;
                const itemEl = listEl?.children[this.highlightedIndex];
                itemEl?.scrollIntoView?.({ block: 'nearest' });
            });
        },

        selectHighlighted(event) {
            if (event && (event.isComposing || event.keyCode === 229)) return;
            if (this.showCustomOption && this.highlightedIndex === this.filteredOptions.length) {
                this.selectCustom(this.search.trim());
                return;
            }
            if (this.highlightedIndex >= 0 && this.highlightedIndex < this.filteredOptions.length) {
                this.select(this.filteredOptions[this.highlightedIndex]);
            } else if (this.filteredOptions.length === 1 && !this.showCustomOption) {
                this.select(this.filteredOptions[0]);
            } else if (this.showCustomOption && this.filteredOptions.length === 0) {
                this.selectCustom(this.search.trim());
            }
        },

        get triggerDescribedByAttr() {
            if (this.hasAsyncError) return this.asyncDescribedBy || null;
            return this.baseDescribedBy || null;
        },

        get triggerInvalidAttr() {
            return (this.serverInvalid || this.hasAsyncError) ? 'true' : null;
        },

        get triggerTooltipText() {
            return this.selectedOption?.label || '';
        },

        get triggerBorderClass() {
            if (this.serverInvalid || this.hasAsyncError) return 'tw:border-error';
            if (this.open) return 'tw:border-primary tw:ring-2 tw:ring-primary/20';
            return 'tw:border-outline-strong';
        },

        get triggerInnerPadClass() {
            return this.shouldShowClear ? 'tw:pe-8' : '';
        },

        get shouldShowClear() {
            return this.clearable && this.selectedValue !== '' && Boolean(this.selectedOption) && !this.isDisabled;
        },

        get selectedLabelClass() {
            return this.selectedValue === '' ? 'tw:font-normal tw:text-on-surface-variant' : 'tw:font-semibold tw:text-on-surface';
        },

        get chevronClass() {
            return this.open ? 'tw:rotate-180' : '';
        },

        get listboxId() {
            return `${this.targetId}-listbox`;
        },

        get searchActivedescendantAttr() {
            if (this.highlightedIndex < 0) return null;
            if (this.showCustomOption && this.highlightedIndex === this.filteredOptions.length) {
                return `${this.targetId}-opt-custom`;
            }
            return `${this.targetId}-opt-${this.highlightedIndex}`;
        },

        get hasSearchText() {
            return this.search.length > 0;
        },

        get trimmedSearch() {
            return this.search.trim();
        },

        get showLoadingState() {
            return this.loadingSuggestions && this.filteredOptions.length === 0;
        },

        get showEmptyState() {
            return !this.loadingSuggestions && this.filteredOptions.length === 0 && !this.showCustomOption;
        },

        get customOptionClass() {
            return this.highlightedIndex === this.filteredOptions.length ? 'tw:ring-1 tw:ring-primary tw:bg-primary-container tw:text-on-primary-container' : '';
        },

        optionId(idx) {
            return `${this.targetId}-opt-${idx}`;
        },

        isOptionSelected(opt) {
            return String(opt?.value) === String(this.selectedValue);
        },

        optionRowClass(idx, opt) {
            const selected = this.isOptionSelected(opt);
            if (selected && idx === this.highlightedIndex) {
                return 'tw:bg-primary-container tw:text-on-primary-container tw:ring-1 tw:ring-primary';
            }
            if (selected) {
                return 'tw:bg-primary-container tw:text-on-primary-container';
            }
            if (idx === this.highlightedIndex) {
                return 'tw:bg-surface-container-high tw:text-on-surface';
            }
            return 'tw:hover:bg-surface-container-high';
        },

        optionLabelClass(opt) {
            return this.isOptionSelected(opt) ? 'tw:text-on-primary-container' : 'tw:text-on-surface';
        },

        optionBadgeClass(opt) {
            if (opt?.badgeTone === 'success' || opt?.badge === 'OPEN') return 'tw:bg-success-container tw:text-on-success-container';
            if (opt?.badgeTone === 'warning') return 'tw:bg-warning-container tw:text-on-warning-container';
            if (opt?.badgeTone === 'error') return 'tw:bg-error-container tw:text-on-error-container';
            return 'tw:bg-surface-container tw:text-on-surface-variant';
        },

        highlightIndex(idx) {
            this.highlightedIndex = idx;
        },

        highlightCustom() {
            this.highlightedIndex = this.filteredOptions.length;
        },

        matchesWindowEvent(event) {
            const detail = event?.detail;
            if (!detail) return false;
            if (this.targetName && detail.name === this.targetName) return true;
            return Boolean(this.targetId && detail.id === this.targetId);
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

        handleSetValueEvent(event) {
            if (this.matchesWindowEvent(event)) {
                this.setExternalValue(event.detail.value, Boolean(event.detail?.silent));
            }
        },

        handleSetOptionsEvent(event) {
            if (this.matchesWindowEvent(event)) {
                this.setExternalOptions(event.detail.options, event.detail);
            }
        },

        handleSetDisabledEvent(event) {
            if (this.matchesWindowEvent(event)) {
                this.isDisabled = Boolean(event.detail.disabled);
                if (this.isDisabled) this.close(false);
            }
        },

        handleNativeFocus() {
            if (!this.open) {
                safeFocus(this.$refs?.triggerButton);
            }
        },

        focusTrigger() {
            safeFocus(this.$refs?.triggerButton);
        },

        handleTriggerDown() {
            if (this.open) this.navigate(1);
            else this.openPopover();
        },

        handleTriggerUp() {
            if (this.open) this.navigate(-1);
            else this.openPopover();
        },

        clearAndFocusTrigger() {
            this.clear();
            this.$nextTick?.(() => safeFocus(this.$refs?.triggerButton));
        },

        clearSearchAndFocus() {
            this.search = '';
            safeFocus(this.$refs?.searchInput);
        },

        handleSearchEnter(event) {
            if (event && (event.isComposing || event.keyCode === 229)) return;
            event?.preventDefault?.();
            this.selectHighlighted(event);
        },

        selectCustomFromSearch() {
            this.selectCustom(this.search.trim());
        },
    };
}
