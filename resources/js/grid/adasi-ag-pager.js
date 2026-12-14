/**
 * ADASI External Pagination Footer for AG Grid Community.
 *
 * Produces pure DOM markup matching `resources/views/vendor/pagination/tailwind.blade.php`
 * (`ul.pagination > li.page-item > .page-link`) and `.ui-dt-length-select` (enhanced by
 * `AdasiSelect`), honoring every contract in `PaginationViewTest` and `DESIGN.md §5`:
 * - Total === 0: hides the entire footer container.
 * - Total > 0 && last_page <= 1: keeps pageLength + summary visible, omits `ul.pagination`.
 * - Window: `[1, last, current - 1, current, current + 1]`, filling single-page gaps instead
 *   of an ellipsis (`…`).
 */

export const DEFAULT_PAGE_SIZES = Object.freeze([10, 25, 50, 100]);

/**
 * Compute page sequence matching `resources/views/vendor/pagination/tailwind.blade.php`.
 * Returns an array of positive integers and `null` (for ellipsis `…`).
 */
export function computePageWindow(currentPage, lastPage) {
    const last = Math.max(1, Math.floor(Number(lastPage) || 1));
    const current = Math.min(last, Math.max(1, Math.floor(Number(currentPage) || 1)));

    const rawWindow = [1, last, current - 1, current, current + 1]
        .filter((page) => page >= 1 && page <= last);

    const uniqueSorted = [...new Set(rawWindow)].sort((a, b) => a - b);
    const items = [];
    let previous = 0;

    for (const page of uniqueSorted) {
        if (previous && page - previous === 2) {
            items.push(previous + 1);
        } else if (previous && page - previous > 2) {
            items.push(null);
        }
        items.push(page);
        previous = page;
    }

    return items;
}

function formatTemplate(template, replacements = {}) {
    let output = String(template || '');
    for (const [key, value] of Object.entries(replacements)) {
        output = output.replace(new RegExp(`:${key}\\b`, 'g'), String(value ?? ''));
    }
    return output;
}

function clonePagerIcon(hostEl, iconName, doc) {
    const selector = `template[data-adasi-grid-icon="${iconName}"]`;
    const tpl = hostEl?.querySelector?.(selector) || doc?.querySelector?.(selector);
    const first = tpl?.content?.firstElementChild;
    if (first && typeof first.cloneNode === 'function') {
        const clone = first.cloneNode(true);
        clone.setAttribute?.('aria-hidden', 'true');
        return clone;
    }
    return null;
}

function clearNode(node) {
    if (!node) return;
    if (typeof node.replaceChildren === 'function') {
        node.replaceChildren();
        return;
    }
    while (node.firstChild) {
        node.removeChild(node.firstChild);
    }
}

export function createAdasiAgPager({
    footerEl,
    hostEl = null,
    gridId = 'adasi-grid',
    gridTitle = '',
    i18n = {},
    pageSizes = DEFAULT_PAGE_SIZES,
    onPageChange = () => {},
    onPageSizeChange = () => {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    if (!footerEl || !doc) {
        return Object.freeze({
            render() {},
            destroy() {},
        });
    }

    const allowedSizes = Array.isArray(pageSizes) && pageSizes.length > 0
        ? pageSizes.map((n) => Number(n)).filter((n) => Number.isFinite(n) && n > 0)
        : [...DEFAULT_PAGE_SIZES];

    const labels = {
        navigation: i18n?.pagination?.navigation || 'Table pagination',
        perPage: i18n?.pagination?.per_page || 'Rows per page',
        summary: i18n?.pagination?.summary || 'Showing :first to :last of :total results',
        summaryInfinite: i18n?.pagination?.summary_infinite || 'Loaded :count of :total results',
        summaryInfiniteOpen: i18n?.pagination?.summary_infinite_open || 'Loaded :count results',
        summaryRecords: i18n?.pagination?.summary_records || 'Records :first–:last of :total',
        previous: i18n?.pagination?.previous || 'Previous',
        next: i18n?.pagination?.next || 'Next',
        page: i18n?.pagination?.page || 'Go to page :page',
    };

    const cleanTitle = String(gridTitle || '').trim();
    const navLabel = cleanTitle ? `${cleanTitle} — ${labels.navigation}` : labels.navigation;

    const nav = doc.createElement('nav');
    nav.className = 'ui-pagination ui-ag-pager';
    nav.setAttribute('aria-label', navLabel);

    const metaWrap = doc.createElement('div');
    metaWrap.className = 'ui-ag-pager__meta';

    const lengthWrap = doc.createElement('div');
    lengthWrap.className = 'ui-ag-pager__length';

    const lengthSelectId = `${gridId}-per-page`;
    const lengthLabel = doc.createElement('label');
    lengthLabel.className = 'ui-ag-pager__length-label';
    lengthLabel.setAttribute('for', lengthSelectId);
    lengthLabel.textContent = labels.perPage;

    const lengthSelect = doc.createElement('select');
    lengthSelect.id = lengthSelectId;
    lengthSelect.className = 'ui-dt-length-select ui-focus-ring';
    lengthSelect.setAttribute('aria-label', labels.perPage);
    lengthSelect.setAttribute('data-select-search', 'false');

    for (const size of allowedSizes) {
        const option = doc.createElement('option');
        option.value = String(size);
        option.textContent = String(size);
        lengthSelect.appendChild(option);
    }

    const onSelectChange = () => {
        const parsed = Number(lengthSelect.value);
        if (Number.isFinite(parsed) && parsed > 0) {
            onPageSizeChange(parsed);
        }
    };
    lengthSelect.addEventListener('change', onSelectChange);

    lengthWrap.appendChild(lengthLabel);
    lengthWrap.appendChild(lengthSelect);

    const summaryEl = doc.createElement('p');
    summaryEl.className = 'ui-pagination__summary';

    metaWrap.appendChild(lengthWrap);
    metaWrap.appendChild(summaryEl);

    const listHost = doc.createElement('div');
    listHost.className = 'ui-ag-pager__controls';

    const footerContentHost = footerEl.querySelector?.('[data-adasi-grid-footer-content]') || footerEl;
    nav.appendChild(metaWrap);
    nav.appendChild(listHost);
    clearNode(footerContentHost);
    footerContentHost.appendChild(nav);

    let selectEnhanced = false;

    const ensureSelectEnhanced = () => {
        if (selectEnhanced) return;
        if (typeof win?.AdasiSelect?.enhance === 'function') {
            win.AdasiSelect.enhance(lengthSelect);
            selectEnhanced = true;
        }
    };

    const setFooterVisible = (visible) => {
        footerEl.hidden = !visible;
        footerEl.classList?.toggle?.('tw:hidden', !visible);
    };

    const captureFocusIntent = () => {
        const active = doc?.activeElement;
        if (!active || !listHost.contains?.(active)) return null;
        if (active.closest?.('.page-item.next')) return { kind: 'next' };
        if (active.closest?.('.page-item.previous')) return { kind: 'previous' };
        return { kind: 'page', page: active.getAttribute?.('data-ag-page') || '' };
    };

    const restoreFocusIntent = (intent) => {
        if (!intent || typeof listHost.querySelector !== 'function') return;
        let target = null;
        if (intent.kind === 'next') {
            target = listHost.querySelector('.page-item.next button.page-link:not([disabled])')
                || listHost.querySelector('.page-item.previous button.page-link:not([disabled])');
        } else if (intent.kind === 'previous') {
            target = listHost.querySelector('.page-item.previous button.page-link:not([disabled])')
                || listHost.querySelector('.page-item.next button.page-link:not([disabled])');
        } else {
            target = listHost.querySelector('.page-item.next button.page-link:not([disabled])')
                || listHost.querySelector('.page-item.previous button.page-link:not([disabled])')
                || listHost.querySelector('button.page-link:not([disabled])');
        }
        if (!target) {
            target = footerEl.querySelector?.('.ui-custom-select__trigger:not([disabled]), select:not([disabled])') || null;
        }
        if (target && typeof target.focus === 'function') {
            try {
                target.focus({ preventScroll: true });
            } catch {
                target.focus();
            }
        }
    };

    const renderPageList = (current, last, disabled = false) => {
        const focusIntent = captureFocusIntent();
        clearNode(listHost);
        if (last <= 1) {
            listHost.hidden = true;
            restoreFocusIntent(focusIntent);
            return;
        }
        listHost.hidden = false;

        const ul = doc.createElement('ul');
        ul.className = 'pagination';

        // Previous button
        const prevLi = doc.createElement('li');
        prevLi.className = 'page-item previous' + (current <= 1 || disabled ? ' disabled' : '');
        if (current <= 1 || disabled) {
            prevLi.setAttribute('aria-disabled', 'true');
            const span = doc.createElement('span');
            span.className = 'page-link';
            const prevIcon = clonePagerIcon(hostEl, 'chevron-left', doc);
            if (prevIcon) span.appendChild(prevIcon);
            const prevText = doc.createElement('span');
            prevText.className = 'tw:sr-only tw:sm:not-sr-only';
            prevText.textContent = labels.previous;
            span.appendChild(prevText);
            prevLi.appendChild(span);
        } else {
            const btn = doc.createElement('button');
            btn.type = 'button';
            btn.className = 'page-link';
            btn.setAttribute('data-ag-page', String(current - 1));
            const prevIcon = clonePagerIcon(hostEl, 'chevron-left', doc);
            if (prevIcon) btn.appendChild(prevIcon);
            const prevText = doc.createElement('span');
            prevText.className = 'tw:sr-only tw:sm:not-sr-only';
            prevText.textContent = labels.previous;
            btn.appendChild(prevText);
            btn.addEventListener('click', () => onPageChange(current - 1));
            prevLi.appendChild(btn);
        }
        ul.appendChild(prevLi);

        // Window items
        const sequence = computePageWindow(current, last);
        for (const item of sequence) {
            const li = doc.createElement('li');
            if (item === null) {
                li.className = 'page-item disabled';
                li.setAttribute('aria-hidden', 'true');
                const span = doc.createElement('span');
                span.className = 'page-link ellipsis';
                span.textContent = '…';
                li.appendChild(span);
            } else if (item === current) {
                li.className = 'page-item active';
                li.setAttribute('aria-current', 'page');
                const span = doc.createElement('span');
                span.className = 'page-link';
                span.textContent = String(item);
                li.appendChild(span);
            } else {
                li.className = 'page-item' + (disabled ? ' disabled' : '');
                const btn = doc.createElement('button');
                btn.type = 'button';
                btn.className = 'page-link';
                btn.textContent = String(item);
                btn.setAttribute('aria-label', formatTemplate(labels.page, { page: item }));
                btn.setAttribute('data-ag-page', String(item));
                if (disabled) {
                    btn.disabled = true;
                    btn.setAttribute('aria-disabled', 'true');
                } else {
                    btn.addEventListener('click', () => onPageChange(item));
                }
                li.appendChild(btn);
            }
            ul.appendChild(li);
        }

        // Next button
        const nextLi = doc.createElement('li');
        nextLi.className = 'page-item next' + (current >= last || disabled ? ' disabled' : '');
        if (current >= last || disabled) {
            nextLi.setAttribute('aria-disabled', 'true');
            const span = doc.createElement('span');
            span.className = 'page-link';
            const nextText = doc.createElement('span');
            nextText.className = 'tw:sr-only tw:sm:not-sr-only';
            nextText.textContent = labels.next;
            span.appendChild(nextText);
            const nextIcon = clonePagerIcon(hostEl, 'chevron-right', doc);
            if (nextIcon) span.appendChild(nextIcon);
            nextLi.appendChild(span);
        } else {
            const btn = doc.createElement('button');
            btn.type = 'button';
            btn.className = 'page-link';
            btn.setAttribute('data-ag-page', String(current + 1));
            const nextText = doc.createElement('span');
            nextText.className = 'tw:sr-only tw:sm:not-sr-only';
            nextText.textContent = labels.next;
            btn.appendChild(nextText);
            const nextIcon = clonePagerIcon(hostEl, 'chevron-right', doc);
            if (nextIcon) btn.appendChild(nextIcon);
            btn.addEventListener('click', () => onPageChange(current + 1));
            nextLi.appendChild(btn);
        }
        ul.appendChild(nextLi);

        listHost.appendChild(ul);
        restoreFocusIntent(focusIntent);
    };

    const render = ({
        mode = 'paginated',
        page = 1,
        perPage = 25,
        total = 0,
        lastPage = 1,
        from = 0,
        to = 0,
        loadedCount = 0,
        loading = false,
    } = {}) => {
        if (mode === 'records') {
            // Infor LN record window: no page links or page size; the window follows the viewport.
            const safeTotal = Math.max(0, Math.floor(Number(total) || 0));
            setFooterVisible(safeTotal > 0);
            lengthWrap.hidden = true;
            clearNode(listHost);
            listHost.hidden = true;
            summaryEl.textContent = safeTotal > 0
                ? formatTemplate(labels.summaryRecords, { first: Math.max(1, from), last: Math.max(from, to), total: safeTotal })
                : '';
            return;
        }

        if (mode === 'infinite') {
            const numericTotal = Number(total);
            const count = Math.max(0, Number(loadedCount) || 0);
            if (count === 0 && (!Number.isFinite(numericTotal) || numericTotal <= 0)) {
                setFooterVisible(false);
                return;
            }
            setFooterVisible(true);
            lengthWrap.hidden = true;
            clearNode(listHost);
            listHost.hidden = true;
            summaryEl.textContent = Number.isFinite(numericTotal) && numericTotal > 0
                ? formatTemplate(labels.summaryInfinite, { count, total: numericTotal })
                : formatTemplate(labels.summaryInfiniteOpen, { count });
            return;
        }

        const safeTotal = Math.max(0, Math.floor(Number(total) || 0));
        if (safeTotal === 0) {
            setFooterVisible(false);
            clearNode(listHost);
            summaryEl.textContent = '';
            return;
        }

        setFooterVisible(true);
        lengthWrap.hidden = false;
        listHost.hidden = false;
        const sizeStr = String(perPage);
        if (lengthSelect.value !== sizeStr && allowedSizes.includes(Number(perPage))) {
            lengthSelect.value = sizeStr;
            win?.AdasiSelect?.sync?.(lengthSelect);
        }
        ensureSelectEnhanced();

        const safeFrom = from > 0 ? from : ((Math.max(1, page) - 1) * perPage) + 1;
        const safeTo = to > 0 ? to : Math.min(safeTotal, Math.max(1, page) * perPage);
        summaryEl.textContent = formatTemplate(labels.summary, {
            first: safeFrom,
            last: safeTo,
            total: safeTotal,
        });

        renderPageList(page, Math.max(1, Math.floor(Number(lastPage) || 1)), loading);
    };

    const destroy = () => {
        lengthSelect.removeEventListener('change', onSelectChange);
        if (selectEnhanced && typeof win?.AdasiSelect?.destroy === 'function') {
            win.AdasiSelect.destroy(lengthSelect);
        }
        clearNode(footerContentHost);
    };

    return Object.freeze({
        render,
        destroy,
        getSelectElement: () => lengthSelect,
    });
}
