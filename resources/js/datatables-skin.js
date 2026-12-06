function assignDeepCompat(target, source) {
    if (!target || typeof target !== 'object' || !source || typeof source !== 'object') {
        return target;
    }

    Object.entries(source).forEach(([key, value]) => {
        if (value && typeof value === 'object' && !Array.isArray(value)) {
            if (!target[key] || typeof target[key] !== 'object' || Array.isArray(target[key])) {
                target[key] = {};
            }
            assignDeepCompat(target[key], value);
            return;
        }
        target[key] = value;
    });

    return target;
}

function mergeIntoDataTable(DataTable, target, source) {
    const objUtil = DataTable?.util?.object;
    if (typeof objUtil?.assignDeepObjects === 'function') {
        objUtil.assignDeepObjects(target, source, true);
        return;
    }
    if (typeof objUtil?.assignDeep === 'function') {
        objUtil.assignDeep(target, source);
        return;
    }
    assignDeepCompat(target, source);
}

function resolveWindow(win) {
    return win || (typeof window !== 'undefined' ? window : null);
}

export function resolveDataTableErrorMessage(win = undefined) {
    const resolvedWin = resolveWindow(win);
    const i18n = resolvedWin?.AdasiI18n;
    if (typeof i18n?.t === 'function') {
        const translated = i18n.t('js.server_tabs.failed');
        if (translated && translated !== 'js.server_tabs.failed') {
            return translated;
        }
    }
    const fallback = resolvedWin?.AdasiDataTable?.errorMessage;
    if (typeof fallback === 'string' && fallback.trim() !== '') {
        return fallback.trim();
    }
    return 'Unable to load data';
}

function isAbortedRequest(xhr, textStatus) {
    return textStatus === 'abort'
        || xhr?.aborted === true
        || xhr?.statusText === 'abort';
}

function isSessionExpiredRequest(xhr) {
    const status = Number(xhr?.status);
    return status === 401 || status === 419;
}

export function handleDataTableAjaxError(xhr, textStatus = '', thrown = '', context = 'DataTable', win = undefined) {
    if (isAbortedRequest(xhr, textStatus) || isSessionExpiredRequest(xhr)) {
        return false;
    }

    const resolvedWin = resolveWindow(win);
    resolvedWin?.AdasiDebug?.error?.(`[${context}] AJAX error:`, textStatus || xhr?.status || 'error', thrown || '');
    resolvedWin?.AdasiToast?.error?.(resolveDataTableErrorMessage(resolvedWin));
    return true;
}

export function handleDataTableError(settings, techNote, message, win = undefined) {
    const tableEl = settings?.table || settings?.nTable || null;
    if (tableEl?.hasAttribute?.('data-gr-table')) {
        return false;
    }

    const xhr = settings?.jqXHR || settings?.xhr || null;
    if (isAbortedRequest(xhr, xhr?.statusText) || isSessionExpiredRequest(xhr)) {
        return false;
    }

    const resolvedWin = resolveWindow(win);
    resolvedWin?.AdasiDebug?.error?.('[DataTable] error:', techNote, message);
    resolvedWin?.AdasiToast?.error?.(resolveDataTableErrorMessage(resolvedWin));
    return true;
}

/**
 * Promote DataTables 3.1.5's inner table layout cell (.dt-layout-table > .dt-layout-full)
 * to own the bounded scrollport, sticky classes, and accessible region semantics so top/bottom
 * DataTables chrome (length/info/paging) stays pinned outside the scroll region without double scrollbars.
 */
export function promoteDataTableScrollRegion(wrapper, options = {}) {
    if (!wrapper || typeof wrapper.querySelector !== 'function') {
        return null;
    }

    const innerRegion = wrapper.querySelector('.dt-layout-table > .dt-layout-full');
    if (!innerRegion) {
        return null;
    }

    const candidateOuter = wrapper.parentElement;
    const outerScroll = candidateOuter
        && candidateOuter !== innerRegion
        && (
            candidateOuter.classList?.contains?.('ui-data-table__scroll')
            || candidateOuter.classList?.contains?.('ui-table-sticky')
            || candidateOuter.dataset?.dtScrollHost === 'true'
        )
        ? candidateOuter
        : null;

    const alreadyPromoted = outerScroll?.dataset?.dtScrollHost === 'true';
    const isSticky = Boolean(options.sticky)
        || outerScroll?.classList?.contains?.('ui-table-sticky')
        || outerScroll?.dataset?.dtOriginalSticky === 'true'
        || innerRegion.classList?.contains?.('ui-table-sticky');

    const titleHeading = wrapper.closest?.('.ui-data-table')?.querySelector?.('.ui-data-table__header h2')?.textContent?.trim?.() || '';
    const label = String(
        options.label
        || outerScroll?.getAttribute?.('aria-label')
        || outerScroll?.dataset?.dtOriginalLabel
        || innerRegion.getAttribute?.('aria-label')
        || titleHeading
        || ''
    ).trim();

    if (outerScroll && !alreadyPromoted) {
        outerScroll.dataset.dtScrollHost = 'true';
        if (outerScroll.classList?.contains?.('ui-table-sticky')) {
            outerScroll.dataset.dtOriginalSticky = 'true';
        }
        if (outerScroll.classList?.contains?.('tw:overflow-x-auto')) {
            outerScroll.dataset.dtOriginalOverflowX = 'true';
        }
        if (outerScroll.hasAttribute?.('aria-label')) {
            outerScroll.dataset.dtOriginalLabel = outerScroll.getAttribute('aria-label') || '';
        }
        outerScroll.classList?.remove?.('ui-table-sticky', 'tw:overflow-x-auto');
        outerScroll.removeAttribute?.('role');
        outerScroll.removeAttribute?.('tabindex');
        outerScroll.removeAttribute?.('aria-label');
        outerScroll.removeAttribute?.('data-scroll-left');
        outerScroll.removeAttribute?.('data-scroll-right');
        const outerFrame = outerScroll.parentElement;
        if (outerFrame?.classList?.contains?.('ui-data-table__scroll-frame')) {
            outerFrame.removeAttribute?.('data-scroll-left');
            outerFrame.removeAttribute?.('data-scroll-right');
        }
    }

    innerRegion.classList?.add?.('ui-data-table__scroll');
    if (isSticky) {
        innerRegion.classList?.add?.('ui-table-sticky');
        innerRegion.classList?.remove?.('tw:overflow-x-auto');
    } else {
        innerRegion.classList?.add?.('tw:overflow-x-auto');
    }
    innerRegion.setAttribute?.('role', 'region');
    innerRegion.setAttribute?.('tabindex', '0');
    if (label) {
        innerRegion.setAttribute?.('aria-label', label);
    }

    return innerRegion;
}

export function restoreDataTableScrollRegion(wrapper, tableNode = null) {
    const outerScroll = (wrapper?.parentElement?.dataset?.dtScrollHost === 'true' ? wrapper.parentElement : null)
        || wrapper?.closest?.('[data-dt-scroll-host="true"]')
        || (tableNode?.parentElement?.dataset?.dtScrollHost === 'true' ? tableNode.parentElement : null)
        || tableNode?.closest?.('[data-dt-scroll-host="true"]')
        || null;

    if (!outerScroll) {
        return false;
    }

    if (outerScroll.dataset.dtOriginalSticky === 'true') {
        outerScroll.classList?.add?.('ui-table-sticky');
    }
    if (outerScroll.dataset.dtOriginalOverflowX === 'true') {
        outerScroll.classList?.add?.('tw:overflow-x-auto');
    }
    outerScroll.setAttribute?.('role', 'region');
    outerScroll.setAttribute?.('tabindex', '0');
    if (outerScroll.dataset.dtOriginalLabel) {
        outerScroll.setAttribute?.('aria-label', outerScroll.dataset.dtOriginalLabel);
    }

    delete outerScroll.dataset.dtScrollHost;
    delete outerScroll.dataset.dtOriginalSticky;
    delete outerScroll.dataset.dtOriginalOverflowX;
    delete outerScroll.dataset.dtOriginalLabel;
    return true;
}

export const AdasiDataTables = Object.freeze({
    handleAjaxError: handleDataTableAjaxError,
    handleTableError: handleDataTableError,
    promoteScrollRegion: promoteDataTableScrollRegion,
    restoreScrollRegion: restoreDataTableScrollRegion,
    resolveErrorMessage: resolveDataTableErrorMessage,
});

/**
 * Register the pure-token ADASI DataTables 3.1.5 skin without Bootstrap 5 adapters.
 */
export function applyAdasiDataTablesSkin(DataTable = typeof window !== 'undefined' ? window.DataTable : null, win = undefined) {
    if (!DataTable || typeof DataTable.Dom?.c !== 'function') {
        return false;
    }

    DataTable.defaults ??= {};
    DataTable.ext ??= {};
    DataTable.ext.classes ??= {};
    DataTable.ext.renderer ??= {};
    DataTable.ext.renderer.pagingButton ??= {};
    DataTable.ext.renderer.pagingContainer ??= {};

    if (
        DataTable.ext.errMode === undefined
        || DataTable.ext.errMode === 'alert'
        || DataTable.ext.errMode?.adasiSessionAlertGuard === true
    ) {
        DataTable.ext.errMode = (settings, techNote, message) => handleDataTableError(settings, techNote, message, win);
    }

    mergeIntoDataTable(DataTable, DataTable.defaults, {
        renderer: 'adasi',
    });

    mergeIntoDataTable(DataTable, DataTable.ext.classes, {
        container: 'dt-container ui-dt-container',
        search: {
            input: 'ui-dt-search-input',
        },
        length: {
            select: 'ui-dt-length-select',
        },
        processing: {
            container: 'dt-processing',
        },
        layout: {
            row: 'dt-layout-row ui-dt-layout-row',
            cell: 'dt-layout-cell ui-dt-layout-cell',
            tableRow: 'dt-layout-table',
            tableCell: 'dt-layout-table-cell',
            start: 'dt-layout-start',
            end: 'dt-layout-end',
            full: 'dt-layout-full',
        },
    });

    DataTable.ext.renderer.pagingButton.adasi = (_settings, buttonType, content, active, disabled) => {
        const type = String(buttonType || '');
        const itemClasses = ['dt-paging-button', 'page-item'];
        if (type === 'previous' || type === 'next') {
            itemClasses.push(type);
        }
        if (active) {
            itemClasses.push('active');
        }
        if (disabled || type === 'ellipsis') {
            itemClasses.push('disabled');
        }

        const li = DataTable.Dom.c('li').classAdd(itemClasses.join(' '));
        if (type === 'ellipsis') {
            li.attr('aria-hidden', 'true');
            const span = DataTable.Dom.c('span')
                .classAdd('page-link ellipsis')
                .html(content)
                .appendTo(li);

            return {
                display: li.get(0),
                clicker: span.get(0),
            };
        }

        const btnClasses = ['page-link'];
        if (type === 'previous' || type === 'next') {
            btnClasses.push(type);
        }

        const btn = DataTable.Dom.c('button')
            .classAdd(btnClasses.join(' '))
            .attr('type', 'button')
            .html(content);

        if (active) {
            btn.attr('aria-current', 'page');
        }
        if (disabled) {
            btn.attr('disabled', 'disabled')
                .attr('aria-disabled', 'true');
        }

        btn.appendTo(li);

        return {
            display: li.get(0),
            clicker: btn.get(0),
        };
    };

    DataTable.ext.renderer.pagingContainer.adasi = (_settings, buttonEls) => DataTable.Dom.c('ul')
        .classAdd('pagination')
        .append(buttonEls)
        .get(0);

    return true;
}
