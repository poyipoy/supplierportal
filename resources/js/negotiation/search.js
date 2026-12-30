import {
    createLucideIcon,
    el,
    formatBytes,
    parseRetryAfterSeconds,
    resolveSafeSameOriginHref,
} from './format.js';

const MIME_LABELS = Object.freeze({
    'application/pdf': 'PDF',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'Excel (XLSX)',
    'application/vnd.ms-excel': 'Excel (XLS)',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document': 'Word (DOCX)',
    'application/msword': 'Word (DOC)',
    'image/png': 'PNG',
    'image/jpeg': 'JPEG',
    'text/csv': 'CSV',
});

function humanizeMimeType(rawType) {
    const t = String(rawType ?? '').trim();
    if (!t) return '-';
    return MIME_LABELS[t.toLowerCase()] || t;
}

const DEFAULT_SEARCH_LABELS = Object.freeze({
    placeholder: 'Search messages in this thread...',
    searchAriaLabel: 'Search conversation messages',
    prev: 'Previous match',
    next: 'Next match',
    clear: 'Clear search',
    noMatches: 'No matching messages',
    minChars: 'Type at least 2 characters',
    rateLimited: 'Search paused for :seconds seconds. Too many requests.',
    error: 'Search failed. Try again.',
    attachmentsTitle: 'Thread Attachments',
    filterType: 'File type',
    filterSender: 'Sender',
    filterAll: 'All',
    filterFrom: 'From date',
    filterTo: 'To date',
    filterApply: 'Apply',
    filterReset: 'Reset',
    loadMore: 'Load more attachments',
    formatChecked: 'File format inspected',
    download: 'Download',
    viewInChat: 'View in conversation',
    noAttachments: 'No attachments match the current filters.',
    emptyTitle: 'No matching attachments',
    loading: 'Loading attachments...',
    attachmentsError: 'Unable to load attachments. Try again.',
    retry: 'Retry',
    colName: 'File',
    colType: 'Type',
    colSize: 'Size',
    colSender: 'Sender',
    colDate: 'Uploaded',
    colActions: 'Actions',
});

function interpolate(tpl, params = {}) {
    let out = String(tpl ?? '');
    for (const [k, v] of Object.entries(params)) {
        out = out.replaceAll(`:${k}`, String(v ?? ''));
    }
    return out;
}

/**
 * Unwraps previously created DOM search `<mark class="neg-search-mark">` elements cleanly.
 */
export function clearTextHighlights(rootEl) {
    if (!rootEl) return;
    const marks = rootEl.querySelectorAll?.('mark.neg-search-mark') || [];
    for (const mark of marks) {
        const parent = mark.parentNode;
        if (!parent) continue;
        const text = mark.ownerDocument?.createTextNode?.(mark.textContent || '');
        if (text && typeof mark.replaceWith === 'function') {
            mark.replaceWith(text);
            parent.normalize?.();
        }
    }
}

/**
 * Highlights case-insensitive matches inside `rootEl` strictly using TreeWalker + DOM `<mark>` nodes.
 * Zero innerHTML parsing; XSS strings stay inert text.
 */
export function highlightElementText(rootEl, query, doc = rootEl?.ownerDocument || (typeof document !== 'undefined' ? document : null)) {
    if (!rootEl || !doc) return 0;
    clearTextHighlights(rootEl);

    const trimmed = String(query ?? '').trim();
    if (trimmed.length < 2) return 0;
    const lowerTerm = trimmed.toLowerCase();

    const walker = doc.createTreeWalker(rootEl, 4 /* NodeFilter.SHOW_TEXT */);
    const textNodes = [];
    for (let current = walker.nextNode(); current; current = walker.nextNode()) {
        textNodes.push(current);
    }

    let matchCount = 0;
    for (const textNode of textNodes) {
        const text = textNode.textContent || '';
        const lower = text.toLowerCase();
        let pos = lower.indexOf(lowerTerm);
        if (pos === -1) continue;

        const frag = doc.createDocumentFragment();
        let last = 0;
        while (pos !== -1) {
            if (pos > last) {
                frag.append(doc.createTextNode(text.slice(last, pos)));
            }
            const mark = doc.createElement('mark');
            mark.className = 'neg-search-mark';
            mark.textContent = text.slice(pos, pos + trimmed.length);
            frag.append(mark);
            matchCount += 1;
            last = pos + trimmed.length;
            pos = lower.indexOf(lowerTerm, last);
        }
        if (last < text.length) {
            frag.append(doc.createTextNode(text.slice(last)));
        }
        textNode.replaceWith(frag);
    }

    return matchCount;
}

/**
 * Scoped conversation search with 300ms debounce, AbortController cancellation, cursor stepping,
 * Retry-After cooldown handling, and DOM `<mark>` highlighting. Never writes keyword to page URL.
 */
export function mountNegotiationSearch(mountEl, {
    searchUrl = null,
    labels = {},
    debounceMs = 300,
    onJumpToMessage = null,
    onQueryApplied = null,
    fetchImpl = (...args) => globalThis.fetch(...args),
    clock = {
        now: () => Date.now(),
        setTimeout: (fn, ms) => globalThis.setTimeout(fn, ms),
        clearTimeout: (id) => globalThis.clearTimeout(id),
    },
    documentObj = typeof document !== 'undefined' ? document : null,
} = {}) {
    if (!mountEl || !documentObj) return null;
    const doc = documentObj;
    const l = { ...DEFAULT_SEARCH_LABELS, ...(labels || {}) };

    let destroyed = false;
    let debounceTimer = null;
    let activeAbort = null;
    let requestSeq = 0;
    let blockedUntilMs = 0;
    let currentQuery = '';
    let hits = [];
    let totalHits = 0;
    let hasMore = false;
    let nextCursor = null;
    let activeIndex = -1;
    let lastCompositionEndAt = null;

    mountEl.replaceChildren();

    const form = el(doc, 'form', 'neg-search-bar');
    form.setAttribute('role', 'search');
    form.setAttribute('data-track-unsaved', 'false');

    const fieldGroup = el(doc, 'div', 'neg-search-field');
    const searchIconWrap = el(doc, 'span', 'neg-search-field__icon');
    searchIconWrap.setAttribute('aria-hidden', 'true');
    const searchIcon = createLucideIcon(doc, 'search', 14);
    if (searchIcon) searchIconWrap.append(searchIcon);

    const input = el(doc, 'input', 'neg-search-bar__input');
    input.setAttribute('type', 'search');
    input.setAttribute('placeholder', l.placeholder);
    input.setAttribute('aria-label', l.searchAriaLabel);
    input.setAttribute('autocomplete', 'off');
    input.setAttribute('data-neg-search-input', '');

    const countBadge = el(doc, 'span', 'neg-search-bar__count ui-tabular-nums');
    countBadge.setAttribute('data-neg-search-count', '');
    countBadge.setAttribute('aria-live', 'polite');

    const controlsGroup = el(doc, 'span', 'neg-search-field__controls');
    controlsGroup.setAttribute('data-neg-search-controls', '');

    const prevBtn = el(doc, 'button', 'neg-search-bar__nav-btn ui-focus-ring');
    const prevIcon = createLucideIcon(doc, 'chevron-up', 14);
    if (prevIcon) prevBtn.append(prevIcon);
    else prevBtn.textContent = '↑';
    prevBtn.setAttribute('type', 'button');
    prevBtn.setAttribute('aria-label', l.prev);
    prevBtn.setAttribute('data-ui-tooltip', l.prev);
    prevBtn.setAttribute('data-neg-search-prev', '');
    prevBtn.disabled = true;

    const nextBtn = el(doc, 'button', 'neg-search-bar__nav-btn ui-focus-ring');
    const nextIcon = createLucideIcon(doc, 'chevron-down', 14);
    if (nextIcon) nextBtn.append(nextIcon);
    else nextBtn.textContent = '↓';
    nextBtn.setAttribute('type', 'button');
    nextBtn.setAttribute('aria-label', l.next);
    nextBtn.setAttribute('data-ui-tooltip', l.next);
    nextBtn.setAttribute('data-neg-search-next', '');
    nextBtn.disabled = true;

    const clearBtn = el(doc, 'button', 'neg-search-bar__clear-btn ui-focus-ring');
    const clearIcon = createLucideIcon(doc, 'x', 14);
    if (clearIcon) clearBtn.append(clearIcon);
    else clearBtn.textContent = '×';
    clearBtn.setAttribute('type', 'button');
    clearBtn.setAttribute('aria-label', l.clear);
    clearBtn.setAttribute('data-ui-tooltip', l.clear);
    clearBtn.setAttribute('data-neg-search-clear', '');
    clearBtn.hidden = true;

    controlsGroup.append(prevBtn, nextBtn, clearBtn);
    fieldGroup.append(searchIconWrap, input, countBadge, controlsGroup);

    const statusLine = el(doc, 'span', 'neg-search-bar__status');
    statusLine.setAttribute('data-neg-search-status', '');
    statusLine.setAttribute('role', 'status');
    statusLine.setAttribute('aria-live', 'polite');
    statusLine.hidden = true;

    form.append(fieldGroup, statusLine);
    mountEl.append(form);

    const updateNavUi = () => {
        clearBtn.hidden = input.value === '';
        if (currentQuery.length < 2) {
            countBadge.textContent = '';
            prevBtn.disabled = true;
            nextBtn.disabled = true;
            return;
        }
        if (totalHits === 0) {
            countBadge.textContent = l.noMatches;
            prevBtn.disabled = true;
            nextBtn.disabled = true;
            return;
        }
        countBadge.textContent = `${activeIndex + 1} / ${totalHits}`;
        prevBtn.disabled = totalHits <= 1;
        nextBtn.disabled = totalHits <= 1;
    };

    const setStatus = (msg = '') => {
        statusLine.textContent = msg;
        statusLine.hidden = !msg;
    };

    const fetchPage = async (query, cursor = null) => {
        if (destroyed || !searchUrl) return null;
        const now = clock.now();
        if (now < blockedUntilMs) {
            const remaining = Math.max(1, Math.ceil((blockedUntilMs - now) / 1000));
            setStatus(interpolate(l.rateLimited, { seconds: remaining }));
            return null;
        }

        activeAbort?.abort();
        const abort = new AbortController();
        activeAbort = abort;
        const seq = ++requestSeq;

        const url = new URL(searchUrl, doc.baseURI || 'http://localhost/');
        url.searchParams.set('q', query);
        if (cursor !== null && cursor !== undefined) {
            url.searchParams.set('cursor', String(cursor));
        }

        try {
            const response = await fetchImpl(url.toString(), {
                method: 'GET',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: abort.signal,
            });
            if (destroyed || seq !== requestSeq) return null;

            if (response.status === 429) {
                const waitSec = parseRetryAfterSeconds(response, clock.now());
                blockedUntilMs = clock.now() + waitSec * 1000;
                setStatus(interpolate(l.rateLimited, { seconds: waitSec }));
                return null;
            }
            if (!response.ok) {
                setStatus(l.error);
                return null;
            }
            setStatus('');
            return await response.json();
        } catch (err) {
            if (err?.name === 'AbortError' || destroyed) return null;
            setStatus(l.error);
            return null;
        }
    };

    const executeSearch = async (rawQuery) => {
        const q = String(rawQuery ?? '').trim();
        currentQuery = q;
        hits = [];
        totalHits = 0;
        hasMore = false;
        nextCursor = null;
        activeIndex = -1;

        if (q.length < 2) {
            activeAbort?.abort();
            setStatus(q.length === 1 ? l.minChars : '');
            updateNavUi();
            onQueryApplied?.('');
            return;
        }

        const payload = await fetchPage(q, null);
        if (!payload || destroyed || q !== currentQuery) return;

        hits = Array.isArray(payload.messages) ? [...payload.messages] : [];
        totalHits = Number(payload.total ?? hits.length);
        hasMore = Boolean(payload.has_more);
        nextCursor = payload.next_cursor ?? null;
        activeIndex = hits.length > 0 ? 0 : -1;

        updateNavUi();
        onQueryApplied?.(q);
        if (activeIndex >= 0 && hits[activeIndex]) {
            await onJumpToMessage?.(hits[activeIndex].id, hits[activeIndex], q, { focusMessage: false });
        }
    };

    const step = async (delta) => {
        if (totalHits === 0 || hits.length === 0) return;
        let targetIndex = activeIndex + delta;

        if (targetIndex >= hits.length && hasMore && nextCursor !== null) {
            const more = await fetchPage(currentQuery, nextCursor);
            if (more && Array.isArray(more.messages) && more.messages.length > 0) {
                const seen = new Set(hits.map((m) => m.id));
                for (const m of more.messages) {
                    if (!seen.has(m.id)) hits.push(m);
                }
                hasMore = Boolean(more.has_more);
                nextCursor = more.next_cursor ?? null;
            }
        }

        if (targetIndex >= hits.length) targetIndex = 0;
        if (targetIndex < 0) targetIndex = hits.length - 1;
        activeIndex = targetIndex;
        updateNavUi();
        await onJumpToMessage?.(hits[activeIndex].id, hits[activeIndex], currentQuery, { focusMessage: false });
    };

    const onInput = () => {
        clearBtn.hidden = input.value === '';
        if (debounceTimer !== null) clock.clearTimeout(debounceTimer);
        const val = input.value;
        debounceTimer = clock.setTimeout(() => {
            debounceTimer = null;
            return executeSearch(val);
        }, debounceMs);
    };

    const onCompositionEnd = (event) => {
        lastCompositionEndAt = typeof event?.timeStamp === 'number' ? event.timeStamp : null;
    };

    const onKeydown = (event) => {
        if (event.key === 'Escape') {
            if (input.value !== '' || currentQuery !== '') {
                event.preventDefault();
                onClear({ restoreFocus: true });
            }
            return;
        }
        if (event.key !== 'Enter') return;
        const recentComp = lastCompositionEndAt !== null
            && typeof event.timeStamp === 'number'
            && Math.abs(event.timeStamp - lastCompositionEndAt) < 50;
        if (event.isComposing || event.keyCode === 229 || recentComp) {
            return;
        }
        event.preventDefault();
        const trimmed = input.value.trim();
        if (debounceTimer !== null) {
            clock.clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        if (trimmed.length >= 2 && trimmed === currentQuery && totalHits > 0) {
            void step(event.shiftKey ? -1 : 1);
            return;
        }
        void executeSearch(input.value);
    };

    const onSubmit = (event) => {
        event.preventDefault();
        if (debounceTimer !== null) {
            clock.clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        const trimmed = input.value.trim();
        if (trimmed.length >= 2 && trimmed === currentQuery && totalHits > 0) {
            void step(1);
            return;
        }
        void executeSearch(input.value);
    };

    const onClear = ({ restoreFocus = false } = {}) => {
        if (debounceTimer !== null) {
            clock.clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        input.value = '';
        void executeSearch('');
        if (restoreFocus) {
            input.focus?.();
        }
    };

    const onClearClick = () => onClear({ restoreFocus: true });
    const onPrev = () => void step(-1);
    const onNext = () => void step(1);

    input.addEventListener('input', onInput);
    input.addEventListener('compositionend', onCompositionEnd);
    input.addEventListener('keydown', onKeydown);
    form.addEventListener('submit', onSubmit);
    clearBtn.addEventListener('click', onClearClick);
    prevBtn.addEventListener('click', onPrev);
    nextBtn.addEventListener('click', onNext);

    return Object.freeze({
        getQuery: () => currentQuery,
        clear: onClear,
        destroy() {
            destroyed = true;
            if (debounceTimer !== null) clock.clearTimeout(debounceTimer);
            activeAbort?.abort();
            input.removeEventListener('input', onInput);
            input.removeEventListener('compositionend', onCompositionEnd);
            input.removeEventListener('keydown', onKeydown);
            form.removeEventListener('submit', onSubmit);
            clearBtn.removeEventListener('click', onClearClick);
            prevBtn.removeEventListener('click', onPrev);
            nextBtn.removeEventListener('click', onNext);
        },
    });
}

/**
 * Attachments tab controller with type/sender/date filters, cursor pagination,
 * same-origin safe links, format-checked indicator, and message jump.
 */
export function mountNegotiationAttachments(mountEl, {
    attachmentsUrl = null,
    senders = [],
    labels = {},
    onJumpToMessage = null,
    fetchImpl = (...args) => globalThis.fetch(...args),
    windowObj = typeof window !== 'undefined' ? window : null,
    documentObj = typeof document !== 'undefined' ? document : null,
} = {}) {
    if (!mountEl || !documentObj) return null;
    const doc = documentObj;
    const l = { ...DEFAULT_SEARCH_LABELS, ...(labels || {}) };

    let destroyed = false;
    let activeAbort = null;
    let items = [];
    let hasMore = false;
    let nextCursor = null;

    // Preserve any pre-rendered Blade <x-ui.date-picker> inputs inside mountEl if present.
    const existingFromInput = mountEl.querySelector('input[name="att_from"]');
    const existingToInput = mountEl.querySelector('input[name="att_to"]');

    const filterForm = mountEl.querySelector('[data-neg-att-filters]') || (() => {
        const f = el(doc, 'form', 'neg-att__filters');
        f.setAttribute('data-neg-att-filters', '');
        f.setAttribute('data-track-unsaved', 'false');
        mountEl.append(f);
        return f;
    })();

    let typeSelect = filterForm.querySelector('[data-neg-att-type]');
    let senderSelect = filterForm.querySelector('[data-neg-att-sender]');
    const anchorBeforeDates = filterForm.firstChild || null;

    if (!typeSelect) {
        const typeField = el(doc, 'label', 'neg-att__field');
        typeField.append(el(doc, 'span', 'neg-att__field-label', l.filterType));
        typeSelect = el(doc, 'select', 'ui-select ui-select--sm');
        typeSelect.setAttribute('name', 'att_type');
        typeSelect.setAttribute('data-neg-att-type', '');
        typeSelect.setAttribute('aria-label', l.filterType);
        for (const [val, text] of [
            ['', l.filterAll],
            ['application/pdf', 'PDF'],
            ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Excel (XLSX)'],
            ['application/vnd.ms-excel', 'Excel (XLS)'],
            ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Word (DOCX)'],
            ['image/png', 'PNG'],
            ['image/jpeg', 'JPEG'],
        ]) {
            const opt = el(doc, 'option', '', text);
            opt.value = val;
            opt.setAttribute('value', val);
            typeSelect.append(opt);
        }
        typeField.append(typeSelect);
        if (anchorBeforeDates && typeof filterForm.insertBefore === 'function') {
            filterForm.insertBefore(typeField, anchorBeforeDates);
        } else {
            filterForm.append(typeField);
        }
    }

    if (!senderSelect) {
        const senderField = el(doc, 'label', 'neg-att__field');
        senderField.append(el(doc, 'span', 'neg-att__field-label', l.filterSender));
        senderSelect = el(doc, 'select', 'ui-select ui-select--sm');
        senderSelect.setAttribute('name', 'att_sender');
        senderSelect.setAttribute('data-neg-att-sender', '');
        senderSelect.setAttribute('aria-label', l.filterSender);
        const allOpt = el(doc, 'option', '', l.filterAll);
        allOpt.value = '';
        senderSelect.append(allOpt);
        for (const s of senders) {
            const opt = el(doc, 'option', '', s.name);
            opt.value = String(s.id);
            opt.setAttribute('value', String(s.id));
            senderSelect.append(opt);
        }
        senderField.append(senderSelect);
        if (anchorBeforeDates && typeof filterForm.insertBefore === 'function') {
            filterForm.insertBefore(senderField, anchorBeforeDates);
        } else {
            filterForm.append(senderField);
        }
    }

    let applyBtn = filterForm.querySelector('[data-neg-att-apply]');
    let resetBtn = filterForm.querySelector('[data-neg-att-reset]');
    if (!applyBtn) {
        const actionsGroup = el(doc, 'div', 'neg-att__filter-actions');
        applyBtn = el(doc, 'button', 'ui-button ui-button--outline-primary ui-button--sm ui-focus-ring', l.filterApply);
        applyBtn.setAttribute('type', 'submit');
        applyBtn.setAttribute('data-neg-att-apply', '');

        resetBtn = el(doc, 'button', 'ui-button ui-button--ghost ui-button--sm ui-focus-ring');
        const resetIcon = createLucideIcon(doc, 'rotate-ccw', 14);
        if (resetIcon) resetBtn.append(resetIcon);
        resetBtn.append(el(doc, 'span', '', l.filterReset));
        resetBtn.setAttribute('type', 'button');
        resetBtn.setAttribute('data-neg-att-reset', '');

        actionsGroup.append(applyBtn, resetBtn);
        filterForm.append(actionsGroup);
    }

    const listHost = mountEl.querySelector('[data-neg-att-list]') || (() => {
        const host = el(doc, 'div', 'neg-att__list');
        host.setAttribute('data-neg-att-list', '');
        mountEl.append(host);
        return host;
    })();

    const stateNotice = el(doc, 'div', 'neg-att__state');
    stateNotice.setAttribute('data-neg-att-state', '');
    stateNotice.hidden = true;
    if (typeof mountEl.insertBefore === 'function' && listHost.parentNode === mountEl) {
        mountEl.insertBefore(stateNotice, listHost);
    } else {
        mountEl.append(stateNotice);
    }

    const moreWrap = el(doc, 'div', 'neg-att__more-wrap');
    moreWrap.hidden = true;
    const loadMoreBtn = el(doc, 'button', 'ui-button ui-button--outline ui-button--sm ui-focus-ring', l.loadMore);
    loadMoreBtn.setAttribute('type', 'button');
    loadMoreBtn.setAttribute('data-neg-att-more', '');
    loadMoreBtn.hidden = true;
    moreWrap.append(loadMoreBtn);
    mountEl.append(moreWrap);

    const setStateNotice = (mode = 'idle', { onRetry = null } = {}) => {
        stateNotice.replaceChildren();
        if (mode === 'loading') {
            stateNotice.className = 'neg-att__state neg-att__state--loading';
            stateNotice.setAttribute('role', 'status');
            stateNotice.setAttribute('aria-live', 'polite');
            const spinner = el(doc, 'span', 'ui-spinner');
            spinner.setAttribute('aria-hidden', 'true');
            stateNotice.append(spinner, el(doc, 'span', '', l.loading));
            stateNotice.hidden = false;
            return;
        }
        if (mode === 'error') {
            stateNotice.className = 'neg-att__state neg-att__state--error';
            stateNotice.setAttribute('role', 'alert');
            const icon = createLucideIcon(doc, 'alert-triangle', 14);
            if (icon) stateNotice.append(icon);
            stateNotice.append(el(doc, 'span', '', l.attachmentsError || l.error));
            if (typeof onRetry === 'function') {
                const retryBtn = el(doc, 'button', 'ui-button ui-button--outline ui-button--sm ui-focus-ring', l.retry);
                retryBtn.setAttribute('type', 'button');
                retryBtn.setAttribute('data-neg-att-retry', '');
                retryBtn.addEventListener('click', onRetry);
                stateNotice.append(retryBtn);
            }
            stateNotice.hidden = false;
            return;
        }
        stateNotice.hidden = true;
    };

    const readFilters = () => ({
        type: typeSelect?.value?.trim() || '',
        sender: senderSelect?.value?.trim() || '',
        from: existingFromInput?.value?.trim() || '',
        to: existingToInput?.value?.trim() || '',
    });

    const syncFiltersToUrl = (filters) => {
        if (!windowObj?.history?.replaceState || !windowObj?.location?.href) return;
        try {
            const url = new URL(windowObj.location.href);
            for (const [param, val] of [
                ['att_type', filters.type],
                ['att_sender', filters.sender],
                ['att_from', filters.from],
                ['att_to', filters.to],
            ]) {
                if (val) url.searchParams.set(param, val);
                else url.searchParams.delete(param);
            }
            windowObj.history.replaceState(windowObj.history.state, '', url.toString());
        } catch {
            // Optional progressive enhancement.
        }
    };

    const renderList = () => {
        listHost.replaceChildren();
        loadMoreBtn.hidden = !hasMore;
        moreWrap.hidden = !hasMore;

        if (items.length === 0) {
            const empty = el(doc, 'div', 'neg-pane-empty');
            const icon = createLucideIcon(doc, 'paperclip', 24);
            if (icon) {
                icon.setAttribute('class', 'neg-pane-empty__icon');
                empty.append(icon);
            }
            empty.append(
                el(doc, 'p', 'neg-pane-empty__title', l.emptyTitle),
                el(doc, 'p', 'neg-pane-empty__desc', l.noAttachments),
            );
            listHost.append(empty);
            return;
        }

        const scroll = el(doc, 'div', 'neg-table-scroll neg-table-scroll--flush');
        scroll.setAttribute('role', 'region');
        scroll.setAttribute('tabindex', '0');
        scroll.setAttribute('aria-label', l.attachmentsTitle);

        const table = el(doc, 'table', 'ui-table neg-att-table');
        const thead = el(doc, 'thead');
        const htr = el(doc, 'tr');
        for (const [text, cls] of [
            [l.colName, ''],
            [l.colType, ''],
            [l.colSize, 'tw:text-right'],
            [l.colSender, ''],
            [l.colDate, 'tw:text-right'],
            [l.colActions, 'tw:text-right neg-att__actions-col'],
        ]) {
            const th = el(doc, 'th', cls, text);
            th.setAttribute('scope', 'col');
            htr.append(th);
        }
        thead.append(htr);

        const tbody = el(doc, 'tbody');
        for (const att of items) {
            const tr = el(doc, 'tr');
            const nameTd = el(doc, 'td', 'ui-col-data-name');
            nameTd.append(el(doc, 'div', 'tw:font-semibold', att.name || '-'));
            if (att.format_checked) {
                const badge = el(doc, 'span', 'neg-att__checked-badge');
                const checkIcon = createLucideIcon(doc, 'check', 12);
                if (checkIcon) badge.append(checkIcon);
                badge.append(el(doc, 'span', '', l.formatChecked));
                nameTd.append(badge);
            }
            const typeTd = el(doc, 'td');
            typeTd.append(el(doc, 'span', 'neg-att__type-label', humanizeMimeType(att.type)));
            tr.append(
                nameTd,
                typeTd,
                el(doc, 'td', 'tw:text-right ui-tabular-nums', formatBytes(att.size)),
                el(doc, 'td', '', att.sender || '-'),
                el(doc, 'td', 'tw:text-right ui-tabular-nums', att.created_at_display || att.created_at || '-'),
            );

            // Keep <td> as display: table-cell so vertical-align: middle and row bottom hairline stay intact.
            const actTd = el(doc, 'td', 'neg-att__actions-cell tw:text-right');
            const actGroup = el(doc, 'div', 'neg-att__actions');
            const safeHref = resolveSafeSameOriginHref(att.url, doc.baseURI || 'http://localhost/');
            if (safeHref) {
                const a = el(doc, 'a', 'ui-data-action ui-data-action--primary ui-motion ui-focus-ring');
                a.setAttribute('href', safeHref);
                a.setAttribute('rel', 'noopener');
                a.setAttribute('data-neg-att-download', '');
                if (att.name) a.setAttribute('aria-label', `${l.download}: ${att.name}`);
                const dlIcon = createLucideIcon(doc, 'download', 14);
                if (dlIcon) a.append(dlIcon);
                a.append(el(doc, 'span', '', l.download));
                actGroup.append(a);
            }
            if (att.message_id) {
                const jump = el(doc, 'button', 'ui-data-action ui-motion ui-focus-ring');
                jump.setAttribute('type', 'button');
                jump.setAttribute('data-neg-att-jump', String(att.message_id));
                if (att.name) jump.setAttribute('aria-label', `${l.viewInChat}: ${att.name}`);
                const jumpIcon = createLucideIcon(doc, 'message-square', 14);
                if (jumpIcon) jump.append(jumpIcon);
                jump.append(el(doc, 'span', '', l.viewInChat));
                jump.addEventListener('click', () => onJumpToMessage?.(att.message_id, { focusMessage: true }));
                actGroup.append(jump);
            }
            actTd.append(actGroup);
            tr.append(actTd);
            tbody.append(tr);
        }

        table.append(thead, tbody);
        scroll.append(table);
        listHost.append(scroll);
    };

    const load = async ({ append = false } = {}) => {
        if (destroyed || !attachmentsUrl) return [];
        activeAbort?.abort();
        const abort = new AbortController();
        activeAbort = abort;

        const filters = readFilters();
        if (!append) syncFiltersToUrl(filters);

        const url = new URL(attachmentsUrl, doc.baseURI || 'http://localhost/');
        if (filters.type) url.searchParams.set('type', filters.type);
        if (filters.sender) url.searchParams.set('sender', filters.sender);
        if (filters.from) url.searchParams.set('from', filters.from);
        if (filters.to) url.searchParams.set('to', filters.to);
        if (append && nextCursor) url.searchParams.set('cursor', String(nextCursor));

        if (!append) setStateNotice('loading');
        loadMoreBtn.disabled = true;

        try {
            const response = await fetchImpl(url.toString(), {
                method: 'GET',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: abort.signal,
            });
            if (destroyed) return items;
            if (!response.ok) {
                setStateNotice('error', { onRetry: () => void load({ append }) });
                return items;
            }
            const data = await response.json();
            if (destroyed) return items;
            const batch = Array.isArray(data?.attachments) ? data.attachments : [];
            items = append ? [...items, ...batch] : batch;
            hasMore = Boolean(data?.has_more);
            nextCursor = data?.next_cursor ?? null;
            setStateNotice('idle');
            renderList();
        } catch (err) {
            if (err?.name !== 'AbortError' && !destroyed) {
                setStateNotice('error', { onRetry: () => void load({ append }) });
            }
        } finally {
            loadMoreBtn.disabled = false;
        }
        return items;
    };

    const onFilterSubmit = (event) => {
        event.preventDefault();
        void load({ append: false });
    };
    const onFilterReset = () => {
        for (const fieldEl of [typeSelect, senderSelect, existingFromInput, existingToInput]) {
            if (!fieldEl) continue;
            fieldEl.value = '';
            if (typeof windowObj?.Event === 'function' && typeof fieldEl.dispatchEvent === 'function') {
                fieldEl.dispatchEvent(new windowObj.Event('change', { bubbles: true }));
            }
        }
        void load({ append: false });
    };
    const onLoadMore = () => void load({ append: true });

    filterForm.addEventListener('submit', onFilterSubmit);
    resetBtn?.addEventListener('click', onFilterReset);
    loadMoreBtn.addEventListener('click', onLoadMore);

    return Object.freeze({
        load,
        getItems: () => [...items],
        destroy() {
            destroyed = true;
            activeAbort?.abort();
            filterForm.removeEventListener('submit', onFilterSubmit);
            resetBtn?.removeEventListener('click', onFilterReset);
            loadMoreBtn.removeEventListener('click', onLoadMore);
        },
    });
}
