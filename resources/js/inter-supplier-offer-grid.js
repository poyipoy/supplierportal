/**
 * Flush Inter-Supplier Comparison Matrix controller.
 *
 * Manages the Infor LN side-by-side decision matrix (#interSupplierComparisonMatrix) inside
 * #interSupplierMatrixPane while preserving the native Laravel form (#itemAwardForm) and
 * the benchmark AG Grid (#interSupplierBenchmarkGrid) material filter:
 * - Click-anywhere cell selection with click-again / Space toggle-off on active offers
 * - Toolbar Find, Views (with live counters), filter-scoped Actions, and progressive focusgroup roving tabindex
 * - Bounded viewport-fill height (measureFillHeight) + Infor LN 6-button vertical scrollbar rail
 * - Status bar Next Unselected jump navigation
 * - Live sync of Save / Confirm PO command states, status bar summary, dirty flag, and KPI tile
 *
 * Strictly zero innerHTML, outerHTML, insertAdjacentHTML, eval, or raw hex colors.
 */
import { orderQtyProblem } from './inter-supplier-comparison.js';
import { measureFillHeight } from './grid/adasi-ag-records.js';
import { createInforSearchDialog } from './infor-search-dialog.js';

export const BENCHMARK_GRID_ID = 'interSupplierBenchmarkGrid';

const MATRIX_FILL_MIN_PX = 288;
const MATRIX_RAIL_COMPACT_PX = 216;
const MATRIX_MIN_STEP_PX = 36;
const MATRIX_SECTION_BREATHING_PX = 12;
const IGNORE_CLICK_SELECTOR = 'a, button, input, select, textarea, label, [data-order-qty-control], [data-offer-ignore-click]';

/**
 * Computes the bounded max-height (px) for the Comparison Matrix scroller.
 *
 * `measureFillHeight` subtracts the matrix's full document Y offset (`vr.top + scrollY`), which
 * collapses to ~0px when the Overview and chart sit above the matrix on a scrollable page. Using
 * the larger of `measuredFill` and `viewportHeight - chromeHeight` ensures that scrolling down to
 * the matrix fills the visible viewport cleanly instead of clamping to 288px.
 */
export function computeMatrixFillHeight({
    measuredFill = null,
    viewportHeight = 0,
    chromeHeight = 0,
    minHeight = MATRIX_FILL_MIN_PX,
} = {}) {
    const vp = Number(viewportHeight) || 0;
    const chrome = Math.max(0, Number(chromeHeight) || 0);
    const sectionHeight = vp > 0 ? Math.floor(vp - chrome) : 0;
    const candidate = Math.max(Number.isFinite(measuredFill) ? measuredFill : 0, sectionHeight);
    if (candidate <= 0) return null;
    return Math.max(minHeight, Math.floor(candidate));
}

/** PR item id of a grid row: benchmark rows carry meta.pr_item_id or encode it in the id. */
export function rowPrItemId(data) {
    const metaId = data?.meta?.pr_item_id;
    if (metaId !== undefined && metaId !== null && metaId !== '') return String(metaId);
    const match = /^(?:offer|benchmark)-(\d+)/.exec(String(data?.id ?? ''));
    return match ? match[1] : '';
}

/** Thumb size/offset (px) for a native scroller shown on a rail track of `trackHeight` px. */
export function computeMatrixScrollThumb({ scrollTop = 0, scrollHeight = 0, clientHeight = 0, trackHeight = 0 } = {}) {
    const max = Math.max(0, scrollHeight - clientHeight);
    const track = Math.max(0, trackHeight);
    const size = Math.min(track, Math.max(20, Math.round(track * (scrollHeight > 0 ? Math.min(1, clientHeight / scrollHeight) : 1))));
    const offset = max > 0 ? Math.round((track - size) * Math.min(1, Math.max(0, scrollTop / max))) : 0;
    return { max, size, offset, atStart: scrollTop <= 0, atEnd: scrollTop >= max - 1 };
}

/** Composes overview material filter, Search modal criteria, and Views filter cleanly. */
export function matchesMatrixFilters(row, {
    materialId = '',
    query = '',
    searchField = '__all__',
    exact = false,
    view = 'all',
} = {}) {
    if (!row) return false;
    const mat = String(materialId || '').trim();
    if (mat !== '' && String(row.materialId ?? '') !== mat) return false;

    const rawQuery = String(query || '').trim();
    if (rawQuery !== '') {
        const q = rawQuery.toLowerCase();
        if (searchField && searchField !== '__all__') {
            let cellVal = '';
            if (searchField === 'material') cellVal = String(row.materialName ?? '');
            else if (searchField === 'dimensions') cellVal = String(row.dimensions ?? '');
            else if (searchField === 'status') cellVal = String(row.selectionStatusText ?? '');
            else cellVal = String(row.searchText ?? '');
            const normalized = cellVal.trim().toLowerCase();
            if (exact ? normalized !== q : !normalized.includes(q)) return false;
        } else {
            const haystack = `${String(row.searchText || '')} ${String(row.selectionStatusText || '')}`.toLowerCase();
            if (!haystack.includes(q)) return false;
        }
    }

    switch (view) {
        case 'unselected':
            return Boolean(row.isSelectable) && !row.isSelected && !row.isPoLocked;
        case 'high_spread':
            return Boolean(row.spreadHigh);
        case 'selected':
            return Boolean(row.isSelected || row.isPoLocked);
        case 'all':
        default:
            return true;
    }
}

/** Live item counts for each Views option under the current overview Material and Search filters. */
export function computeViewCounts(rows, { materialId = '', query = '', searchField = '__all__', exact = false } = {}) {
    const counts = { all: 0, unselected: 0, high_spread: 0, selected: 0 };
    (rows || []).forEach((row) => {
        if (!matchesMatrixFilters(row, { materialId, query, searchField, exact, view: 'all' })) return;
        counts.all += 1;
        if (matchesMatrixFilters(row, { materialId, query, searchField, exact, view: 'unselected' })) counts.unselected += 1;
        if (matchesMatrixFilters(row, { materialId, query, searchField, exact, view: 'high_spread' })) counts.high_spread += 1;
        if (matchesMatrixFilters(row, { materialId, query, searchField, exact, view: 'selected' })) counts.selected += 1;
    });
    return counts;
}

/** Summarizes total selected items, distinct supplier PO groups, and estimated IDR total. */
export function computeMatrixSummary(rows) {
    let totalItems = 0;
    let lockedPoItems = 0;
    let selectableSelectedCount = 0;
    let unawardedSelectableCount = 0;
    let estimatedTotalIdr = 0;
    const supplierIds = new Set();

    (rows || []).forEach((row) => {
        if (!row) return;
        totalItems += 1;
        if (row.isPoLocked) {
            lockedPoItems += 1;
            return;
        }
        if (row.selectedOffer) {
            selectableSelectedCount += 1;
            if (row.selectedOffer.supplierId !== undefined && row.selectedOffer.supplierId !== null && row.selectedOffer.supplierId !== '') {
                supplierIds.add(String(row.selectedOffer.supplierId));
            }
            const amount = Number(row.selectedOffer.amountIdr);
            if (Number.isFinite(amount) && amount > 0) estimatedTotalIdr += amount;
        } else if (row.isSelectable) {
            unawardedSelectableCount += 1;
        }
    });

    const totalSelectedCount = lockedPoItems + selectableSelectedCount;
    return {
        totalItems,
        lockedPoItems,
        selectableSelectedCount,
        totalSelectedCount,
        unawardedSelectableCount,
        unawardedTotalCount: Math.max(0, totalItems - totalSelectedCount),
        supplierPoCount: supplierIds.size,
        estimatedTotalIdr,
    };
}

/** True when the current selectable awards map differs from the server-rendered initial state. */
export function computeDirtyState(initialMap, currentMap) {
    const a = initialMap instanceof Map ? initialMap : new Map(Object.entries(initialMap || {}));
    const b = currentMap instanceof Map ? currentMap : new Map(Object.entries(currentMap || {}));
    if (a.size !== b.size) return true;
    for (const [key, value] of a.entries()) {
        if (!b.has(key) || String(b.get(key)) !== String(value)) return true;
    }
    return false;
}

/** Picks the lowest selectable offer for each eligible row in the passed scope. */
export function pickLowestTargets(rows, { onlyUnselected = false } = {}) {
    const picks = new Map();
    (rows || []).forEach((row) => {
        if (!row || !row.isSelectable || row.isPoLocked) return;
        if (onlyUnselected && row.selectedQuotationItemId) return;
        const selectableOffers = (row.offers || []).filter((offer) => offer?.isSelectable && offer.quotationItemId);
        if (!selectableOffers.length) return;
        const flagged = selectableOffers.find((offer) => offer.isLowest);
        let winner = flagged || null;
        if (!winner) {
            winner = selectableOffers.reduce((best, offer) => {
                const price = Number(offer.priceIdr);
                if (!Number.isFinite(price) || price <= 0) return best;
                if (!best || price < Number(best.priceIdr)) return offer;
                return best;
            }, null);
        }
        if (winner) picks.set(String(row.prItemId), String(winner.quotationItemId));
    });
    return picks;
}

/** Picks the selectable offer from `supplierId` for every eligible row in the passed scope. */
export function pickSupplierTargets(rows, supplierId) {
    const wanted = String(supplierId ?? '');
    const picks = new Map();
    if (!wanted) return picks;
    (rows || []).forEach((row) => {
        if (!row || !row.isSelectable || row.isPoLocked) return;
        const match = (row.offers || []).find((offer) => offer?.isSelectable && String(offer.supplierId ?? '') === wanted && offer.quotationItemId);
        if (match) picks.set(String(row.prItemId), String(match.quotationItemId));
    });
    return picks;
}

/** Returns the next unselected row id after `currentRowId`, wrapping to the start if needed. */
export function findNextUnselectedRowId(rows, currentRowId = null) {
    const list = rows || [];
    const unselectedIndices = [];
    list.forEach((row, index) => {
        if (row && row.isSelectable && !row.isSelected && !row.isPoLocked) {
            unselectedIndices.push(index);
        }
    });
    if (!unselectedIndices.length) return null;
    if (currentRowId !== null && currentRowId !== undefined && currentRowId !== '') {
        const currentIdx = list.findIndex((row) => String(row?.materialId ?? '') === String(currentRowId));
        if (currentIdx >= 0) {
            const after = unselectedIndices.find((idx) => idx > currentIdx);
            if (after !== undefined) return String(list[after].materialId);
        }
    }
    return String(list[unselectedIndices[0]].materialId);
}

function formatTemplate(template, replacements = {}) {
    let text = String(template || '');
    Object.entries(replacements).forEach(([key, value]) => {
        text = text.replace(new RegExp(`:${key}\\b`, 'g'), String(value ?? ''));
    });
    return text;
}

function formatIdr(amount, doc) {
    const value = Number(amount);
    if (!Number.isFinite(value)) return '0';
    const lang = doc?.documentElement?.lang || 'id-ID';
    const locale = lang.toLowerCase().startsWith('id') ? 'id-ID' : 'en-US';
    try {
        return new Intl.NumberFormat(locale, { minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(value);
    } catch {
        return String(Math.round(value));
    }
}

function isEditableTarget(target) {
    if (!(target instanceof Element)) return false;
    if (target.isContentEditable) return true;
    const tag = target.tagName.toUpperCase();
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';
}

function readMatrixI18n(doc) {
    const configEl = doc.getElementById('interSupplierConfig');
    if (!configEl) return {};
    try {
        const parsed = JSON.parse(configEl.textContent || '{}');
        return parsed?.i18n?.matrix || {};
    } catch {
        return {};
    }
}

function closeDialogOf(element) {
    const dialog = element?.closest?.('dialog');
    if (!dialog?.open) return;
    const win = element.ownerDocument.defaultView || window;
    const instance = win.AdasiModal?.getOrCreateInstance?.(dialog);
    if (instance) instance.hide();
    else dialog.close();
}

function closeDropdownOf(el, doc) {
    const menu = el?.closest?.('[data-ui-dropdown-menu]');
    if (!menu) return;
    const win = doc.defaultView || window;
    if (win.AdasiDropdown?.hide) {
        win.AdasiDropdown.hide(menu, doc);
        return;
    }
    try {
        menu.hidePopover?.();
    } catch {}
}

/** Filters #interSupplierBenchmarkGrid by the overview Material select. */
function applyBenchmarkMaterialFilter(doc, controller) {
    const api = controller?.api;
    if (!api?.setGridOption) return;
    const value = String(doc.getElementById('comparisonMaterialFilter')?.value ?? '');
    api.setGridOption('isExternalFilterPresent', () => value !== '');
    api.setGridOption('doesExternalFilterPass', (node) => value === '' || rowPrItemId(node?.data) === value);
    api.onFilterChanged?.();
}

/** Progressive enhancement roving tabindex for role="toolbar" when native focusgroup is unsupported. */
function bindToolbarRovingFocus(toolbarEl, signal) {
    if (!toolbarEl) return;
    const supportsFocusGroup = typeof HTMLElement !== 'undefined' && 'focusGroup' in HTMLElement.prototype;
    if (supportsFocusGroup) return;

    const getItems = () => [...toolbarEl.querySelectorAll('button.ui-ag-command')]
        .filter((el) => !el.hidden && !el.closest('[hidden]') && el.getClientRects().length > 0);

    const syncTabIndex = (activeEl = null) => {
        const items = getItems();
        if (!items.length) return;
        const target = activeEl && items.includes(activeEl) ? activeEl : items[0];
        items.forEach((item) => item.setAttribute('tabindex', item === target ? '0' : '-1'));
    };

    syncTabIndex();
    toolbarEl.addEventListener('focusin', (event) => {
        const item = event.target instanceof Element ? event.target.closest('button.ui-ag-command') : null;
        if (item) syncTabIndex(item);
    }, { signal });

    toolbarEl.addEventListener('keydown', (event) => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        const items = getItems();
        if (!items.length) return;
        const current = items.indexOf(event.target instanceof Element ? event.target.closest('button.ui-ag-command') : null);
        if (current < 0) return;
        event.preventDefault();
        const win = toolbarEl.ownerDocument.defaultView || window;
        const rtl = win.getComputedStyle?.(toolbarEl)?.direction === 'rtl';
        const stepRight = rtl ? -1 : 1;
        let nextIdx = current;
        if (event.key === 'ArrowRight') nextIdx = (current + stepRight + items.length) % items.length;
        else if (event.key === 'ArrowLeft') nextIdx = (current - stepRight + items.length) % items.length;
        else if (event.key === 'Home') nextIdx = 0;
        else if (event.key === 'End') nextIdx = items.length - 1;
        syncTabIndex(items[nextIdx]);
        items[nextIdx].focus();
    }, { signal });
}

/** Bounded viewport-fill + Infor LN 6-button vertical scrollbar rail (mirrors pr-infor-form.js). */
function bindMatrixScrollRail(shellEl, signal) {
    const wrapEl = shellEl.querySelector('[data-matrix-rail-wrap]');
    const scrollEl = wrapEl?.querySelector('[data-matrix-scroll]');
    const railEl = wrapEl?.querySelector('[data-matrix-scroll-rail]');
    const trackEl = railEl?.querySelector('[data-matrix-scroll-track]');
    const thumbEl = railEl?.querySelector('[data-matrix-scroll-thumb]');
    if (!wrapEl || !scrollEl || !railEl || !trackEl || !thumbEl) return { refresh: () => {}, destroy: () => {} };

    const doc = shellEl.ownerDocument;
    const win = doc.defaultView || window;
    const paneEl = shellEl.closest('.ui-workbench360__grid-pane') || shellEl.parentElement;
    const workbenchEl = shellEl.closest('[data-workbench-360]');
    const theadEl = scrollEl.querySelector('thead');
    const tableEl = scrollEl.querySelector('table');
    const buttons = [...railEl.querySelectorAll('[data-matrix-scroll-btn]')];

    wrapEl.dataset.matrixRail = 'true';
    railEl.hidden = false;

    const visible = () => scrollEl.getClientRects().length > 0;
    const rowStep = () => {
        const row = [...scrollEl.querySelectorAll('tbody > tr[data-comparison-row]')].find((r) => !r.hidden && r.offsetHeight > 0);
        return Math.max(MATRIX_MIN_STEP_PX, row?.offsetHeight || 52);
    };
    const pageStep = () => {
        const body = scrollEl.clientHeight - (theadEl?.offsetHeight || 0);
        return Math.max(rowStep(), body - rowStep());
    };
    const maxScroll = () => Math.max(0, scrollEl.scrollHeight - scrollEl.clientHeight);
    const scrollToTop = (top) => {
        scrollEl.scrollTop = Math.min(maxScroll(), Math.max(0, Math.round(top)));
    };

    const syncThumb = () => {
        const geo = computeMatrixScrollThumb({
            scrollTop: scrollEl.scrollTop,
            scrollHeight: scrollEl.scrollHeight,
            clientHeight: scrollEl.clientHeight,
            trackHeight: trackEl.clientHeight,
        });
        thumbEl.hidden = geo.max <= 0;
        thumbEl.style.setProperty('--ui-ag-records-thumb-size', `${geo.size}px`);
        thumbEl.style.setProperty('--ui-ag-records-thumb-offset', `${geo.offset}px`);
        buttons.forEach((btn) => {
            const backward = ['first', 'prev-page', 'up'].includes(btn.dataset.matrixScrollBtn);
            btn.setAttribute('aria-disabled', String(backward ? geo.atStart : geo.atEnd));
        });
        const pct = geo.max > 0 ? Math.round((scrollEl.scrollTop / geo.max) * 100) : 0;
        trackEl.setAttribute('aria-valuenow', String(pct));
        trackEl.setAttribute('aria-valuetext', `${pct}%`);
    };

    const placeRail = () => {
        if (!visible()) return;
        const sbw = Math.max(0, scrollEl.offsetWidth - scrollEl.clientWidth);
        const sbh = Math.max(0, scrollEl.offsetHeight - scrollEl.clientHeight);
        wrapEl.style.setProperty('--matrix-native-sbw', `${sbw}px`);
        wrapEl.style.setProperty('--matrix-native-sbh', `${sbh}px`);
        const headH = Math.round(theadEl?.offsetHeight || 0);
        wrapEl.style.setProperty('--ui-ag-records-top', `${headH}px`);
        railEl.style.setProperty('--ui-ag-records-top', `${headH}px`);
        const railH = Math.max(0, scrollEl.clientHeight - headH);
        railEl.style.setProperty('--ui-ag-records-height', `${railH}px`);
        railEl.classList.toggle('is-compact', railH < MATRIX_RAIL_COMPACT_PX);
        syncThumb();
    };

    const fill = () => {
        if (!visible() || !paneEl) return;
        const measuredFill = measureFillHeight({ container: paneEl, viewportEl: scrollEl, doc, win });
        const viewportHeight = doc.documentElement?.clientHeight || win.innerHeight || 0;
        const tabsHeight = workbenchEl?.querySelector('.ui-workbench360__tabs')?.offsetHeight || 0;
        const toolbarHeight = shellEl.querySelector('[data-matrix-toolbar]')?.offsetHeight || 0;
        const statusHeight = shellEl.querySelector('[data-matrix-statusbar]')?.offsetHeight || 0;
        const height = computeMatrixFillHeight({
            measuredFill,
            viewportHeight,
            chromeHeight: tabsHeight + toolbarHeight + statusHeight + MATRIX_SECTION_BREATHING_PX,
        });
        if (height === null) {
            delete wrapEl.dataset.matrixFill;
            wrapEl.style.removeProperty('--matrix-fill-height');
        } else {
            wrapEl.dataset.matrixFill = 'true';
            wrapEl.style.setProperty('--matrix-fill-height', `${height}px`);
        }
    };

    let frame = 0;
    const schedule = (withFill) => {
        if (frame) return;
        frame = (win.requestAnimationFrame || ((cb) => win.setTimeout(cb, 16)))(() => {
            frame = 0;
            if (signal.aborted) return;
            if (withFill) fill();
            placeRail();
        });
    };

    scrollEl.addEventListener('scroll', syncThumb, { passive: true, signal });
    railEl.addEventListener('click', (event) => {
        const btn = event.target instanceof Element ? event.target.closest('[data-matrix-scroll-btn]') : null;
        if (!btn || btn.getAttribute('aria-disabled') === 'true') return;
        const top = scrollEl.scrollTop;
        const targets = {
            first: 0,
            'prev-page': top - pageStep(),
            up: top - rowStep(),
            down: top + rowStep(),
            'next-page': top + pageStep(),
            last: maxScroll(),
        };
        scrollToTop(targets[btn.dataset.matrixScrollBtn] ?? top);
    }, { signal });

    let drag = null;
    trackEl.addEventListener('pointerdown', (event) => {
        if (event.button !== 0) return;
        event.preventDefault();
        if (event.target === thumbEl) {
            const geo = computeMatrixScrollThumb({
                scrollTop: scrollEl.scrollTop,
                scrollHeight: scrollEl.scrollHeight,
                clientHeight: scrollEl.clientHeight,
                trackHeight: trackEl.clientHeight,
            });
            drag = { y: event.clientY, top: scrollEl.scrollTop, perPx: geo.max / Math.max(1, trackEl.clientHeight - geo.size) };
            thumbEl.classList.add('is-dragging');
            trackEl.setPointerCapture?.(event.pointerId);
            return;
        }
        const thumbTop = thumbEl.getBoundingClientRect().top;
        scrollToTop(scrollEl.scrollTop + (event.clientY < thumbTop ? -pageStep() : pageStep()));
    }, { signal });

    trackEl.addEventListener('pointermove', (event) => {
        if (drag) scrollToTop(drag.top + (event.clientY - drag.y) * drag.perPx);
    }, { signal });

    const endDrag = () => {
        drag = null;
        thumbEl.classList.remove('is-dragging');
    };
    trackEl.addEventListener('pointerup', endDrag, { signal });
    trackEl.addEventListener('lostpointercapture', endDrag, { signal });

    win.addEventListener('resize', () => schedule(true), { signal });
    doc.addEventListener('adasi:workbench:resize', () => schedule(true), { signal });

    const observers = [];
    if (typeof win.ResizeObserver === 'function') {
        const fillObserver = new win.ResizeObserver(() => schedule(true));
        [workbenchEl?.querySelector('[data-workbench-top]'), paneEl].forEach((el) => el && fillObserver.observe(el));
        const layoutObserver = new win.ResizeObserver(() => schedule(false));
        [scrollEl, theadEl, tableEl].forEach((el) => el && layoutObserver.observe(el));
        observers.push(fillObserver, layoutObserver);
    }

    fill();
    placeRail();

    return {
        refresh: () => schedule(true),
        destroy: () => {
            if (frame && typeof win.cancelAnimationFrame === 'function') win.cancelAnimationFrame(frame);
            observers.forEach((observer) => observer.disconnect());
        },
    };
}

let activeDispose = null;
let benchmarkBound = false;

function bindBenchmarkListeners(doc) {
    if (benchmarkBound) return;
    benchmarkBound = true;
    doc.addEventListener('adasi:ag-grid:ready', (event) => {
        if (event.detail?.gridId !== BENCHMARK_GRID_ID) return;
        applyBenchmarkMaterialFilter(event.target?.ownerDocument || doc, event.detail?.controller);
    });
    doc.addEventListener('change', (event) => {
        if (!(event.target instanceof Element) || event.target.id !== 'comparisonMaterialFilter') return;
        const ownerDoc = event.target.ownerDocument;
        const win = ownerDoc.defaultView || window;
        applyBenchmarkMaterialFilter(ownerDoc, win.AdasiAgGrid?.get?.(BENCHMARK_GRID_ID));
    });
}

function mountMatrixShell(doc, shellEl) {
    activeDispose?.();
    activeDispose = null;

    const win = doc.defaultView || window;
    const controller = new AbortController();
    const { signal } = controller;
    const i18n = readMatrixI18n(doc);

    const tableEl = shellEl.querySelector('[data-inter-comparison-matrix]');
    const scrollEl = shellEl.querySelector('[data-matrix-scroll]');
    const toolbarEl = shellEl.querySelector('[data-matrix-toolbar]');
    const findToggleBtn = shellEl.querySelector('[data-matrix-find-toggle]');
    const searchChipsEl = shellEl.querySelector('[data-matrix-search-chips]');
    const searchDialogEl = shellEl.querySelector('#interMatrixSearchDialog') || doc.getElementById('interMatrixSearchDialog');
    const emptyRowEl = shellEl.querySelector('[data-matrix-empty-row]');
    const visibleCountEl = shellEl.querySelector('[data-matrix-visible-count]');
    const statusSummaryEl = shellEl.querySelector('[data-matrix-status-summary]');
    const dirtyBadgeEl = shellEl.querySelector('[data-matrix-dirty]');
    const nextUnselectedBtn = shellEl.querySelector('[data-matrix-next-unselected]');
    const liveEl = shellEl.querySelector('[data-matrix-live]');
    const saveBtn = shellEl.querySelector('[data-inter-award-save]');
    const poBtn = shellEl.querySelector('[data-inter-po-open]');
    const formEl = shellEl.closest('form[data-inter-award-form]');
    const materialFilterEl = doc.getElementById('comparisonMaterialFilter');

    const getRowEls = () => (tableEl ? [...tableEl.querySelectorAll('tbody > tr[data-comparison-row]')] : []);
    const getRadios = () => (tableEl ? [...tableEl.querySelectorAll('input.award-radio')] : []);

    const snapshotSelections = () => {
        const map = new Map();
        getRadios().forEach((radio) => {
            if (radio.checked && radio.dataset.prItemId) {
                map.set(String(radio.dataset.prItemId), String(radio.value));
            }
        });
        return map;
    };

    const initialSelections = snapshotSelections();
    let activeView = 'all';
    let activeSearch = { field: '__all__', value: '', exact: false };
    let lastFocusedMaterialId = null;
    let jumpTimer = 0;

    const announce = (message) => {
        if (!liveEl || !message) return;
        liveEl.textContent = '';
        (win.requestAnimationFrame || ((cb) => win.setTimeout(cb, 16)))(() => {
            if (!signal.aborted) liveEl.textContent = String(message);
        });
    };

    const collectRowModels = () => getRowEls().map((tr) => {
        const checkedRadio = tr.querySelector('input.award-radio:checked');
        const checkedCell = checkedRadio?.closest('[data-offer-cell]');
        const offers = [...tr.querySelectorAll('[data-offer-cell]')].map((td) => {
            const radio = td.querySelector('input.award-radio');
            return {
                td,
                radio,
                isSelectable: td.dataset.offerSelectable === '1' && Boolean(radio),
                isLowest: td.dataset.offerLowest === '1',
                supplierId: td.dataset.offerSupplierId || '',
                supplierName: td.dataset.offerSupplierName || '',
                quotationItemId: td.dataset.offerQuotationItemId || radio?.value || '',
                priceIdr: td.dataset.offerPriceIdr || '',
                amountIdr: td.dataset.offerAmountIdr || '0',
            };
        });
        const isPoLocked = tr.dataset.poLocked === '1';
        const isSelectable = tr.dataset.selectableRow === '1';
        const selectedOffer = checkedRadio && checkedCell ? {
            supplierId: checkedCell.dataset.offerSupplierId || checkedRadio.dataset.supplierId || '',
            supplierName: checkedCell.dataset.offerSupplierName || checkedRadio.dataset.supplierName || '',
            amountIdr: checkedCell.dataset.offerAmountIdr || '0',
        } : null;
        let selectionStatusText = '';
        if (isPoLocked) {
            selectionStatusText = i18n.poCreated || tr.querySelector('[data-row-selection-status]')?.textContent?.trim() || '';
        } else if (selectedOffer) {
            selectionStatusText = formatTemplate(i18n.selectedSupplier || 'Selected: :supplier', { supplier: selectedOffer.supplierName });
        } else if (isSelectable) {
            selectionStatusText = i18n.unselected || 'Unselected';
        } else {
            selectionStatusText = tr.querySelector('[data-row-selection-status]')?.textContent?.trim() || '';
        }

        return {
            tr,
            prItemId: tr.dataset.materialId || '',
            materialId: tr.dataset.materialId || '',
            materialName: tr.dataset.materialName || '',
            dimensions: String(tr.dataset.dimensions ?? tr.querySelector('[data-requested-dimensions]')?.textContent ?? '').trim(),
            selectionStatusText,
            searchText: tr.dataset.searchText || '',
            spreadHigh: tr.dataset.spreadHigh === '1',
            isPoLocked,
            isSelectable,
            isSelected: Boolean(checkedRadio),
            selectedQuotationItemId: checkedRadio ? String(checkedRadio.value) : '',
            selectedOffer,
            offers,
        };
    });

    const rail = bindMatrixScrollRail(shellEl, signal);
    bindToolbarRovingFocus(toolbarEl, signal);

    const syncKpiTile = (summary) => {
        const kpiRoot = doc.querySelector('[data-inter-kpi-selected]');
        if (!kpiRoot) return;
        const valEl = kpiRoot.querySelector('[data-inter-kpi-selected-value]');
        const subEl = kpiRoot.querySelector('[data-inter-kpi-selected-sub]');
        const total = Number(kpiRoot.dataset.totalItems) || summary.totalItems;
        if (valEl && i18n.kpiSelectedValue) {
            valEl.textContent = formatTemplate(i18n.kpiSelectedValue, {
                awarded: summary.totalSelectedCount,
                total,
            });
        }
        if (subEl) {
            const remaining = Math.max(0, total - summary.totalSelectedCount);
            if (remaining === 0 && total > 0) {
                subEl.textContent = i18n.kpiFullySelected || '100% fully selected';
            } else if (i18n.kpiUnselected) {
                subEl.textContent = formatTemplate(i18n.kpiUnselected, { count: remaining });
            }
        }
    };

    const syncCommands = (summary) => {
        const hasSelectableSelection = summary.selectableSelectedCount > 0;
        if (saveBtn) {
            if (!hasSelectableSelection) {
                saveBtn.setAttribute('aria-disabled', 'true');
                saveBtn.setAttribute('data-ui-tooltip', saveBtn.dataset.hintEmpty || i18n.saveSelectFirst || '');
            } else {
                saveBtn.removeAttribute('aria-disabled');
                saveBtn.removeAttribute('data-ui-tooltip');
            }
        }
        if (poBtn) {
            const generationOff = poBtn.hasAttribute('data-po-generation-off');
            if (generationOff || !hasSelectableSelection) {
                poBtn.setAttribute('aria-disabled', 'true');
                poBtn.setAttribute('data-ui-tooltip', generationOff ? poBtn.dataset.hintDisabled || '' : poBtn.dataset.hintEmpty || '');
            } else {
                poBtn.removeAttribute('aria-disabled');
                poBtn.removeAttribute('data-ui-tooltip');
            }
        }
    };

    const buildMatrixSearchFields = () => [
        { key: 'material', label: i18n.colMaterial || 'Material', type: 'text', supportsExact: true },
        { key: 'dimensions', label: i18n.colDimensions || 'Dimensions (mm)', type: 'text', supportsExact: true },
        { key: 'status', label: i18n.colStatus || 'Status', type: 'text', supportsExact: true },
    ];

    const syncSearchUi = () => {
        const term = String(activeSearch.value || '').trim();
        const isActive = term !== '';
        findToggleBtn?.setAttribute('aria-pressed', isActive ? 'true' : 'false');

        if (!searchChipsEl) return;
        if (!isActive) {
            searchChipsEl.replaceChildren();
            searchChipsEl.hidden = true;
            return;
        }

        const matchedField = activeSearch.field !== '__all__'
            ? buildMatrixSearchFields().find((f) => f.key === activeSearch.field)
            : null;
        const keyLabel = matchedField
            ? `${matchedField.label}${activeSearch.exact ? ' =' : ':'}`
            : `${i18n.searchChipKey || 'Search'}:`;

        const chip = doc.createElement('span');
        chip.className = 'ui-filter-chip';

        const keySpan = doc.createElement('span');
        keySpan.className = 'ui-filter-chip__key';
        keySpan.textContent = keyLabel;

        const valSpan = doc.createElement('span');
        valSpan.className = 'ui-filter-chip__value';
        valSpan.textContent = term;

        const removeBtn = doc.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'ui-filter-chip__remove ui-focus-ring';
        removeBtn.setAttribute(
            'aria-label',
            formatTemplate(i18n.clearActiveSearch || 'Clear active search: :value', { value: term }),
        );
        removeBtn.textContent = '×';
        removeBtn.addEventListener('click', () => {
            activeSearch = { ...activeSearch, value: '', exact: false };
            syncAll();
            findToggleBtn?.focus?.();
        });

        chip.append(keySpan, valSpan, removeBtn);
        searchChipsEl.replaceChildren(chip);
        searchChipsEl.hidden = false;
    };

    const syncAll = () => {
        const models = collectRowModels();
        const materialId = String(materialFilterEl?.value ?? '');
        const query = String(activeSearch.value ?? '').trim();
        const searchField = activeSearch.field || '__all__';
        const exact = Boolean(searchField !== '__all__' && activeSearch.exact);

        syncSearchUi();

        // Cell selected classes + Column 1 selection cue.
        models.forEach((row) => {
            row.offers.forEach((offer) => {
                const isChecked = offer.isSelectable ? Boolean(offer.radio?.checked) : offer.td.classList.contains('ui-comparison-matrix__cell--selected');
                if (offer.isSelectable) {
                    offer.td.classList.toggle('ui-comparison-matrix__cell--selected', isChecked);
                }
            });
            const statusEl = row.tr.querySelector('[data-row-selection-status]');
            if (statusEl && !row.isPoLocked) {
                if (row.selectedOffer) {
                    statusEl.textContent = formatTemplate(i18n.selectedSupplier || 'Selected: :supplier', { supplier: row.selectedOffer.supplierName });
                    statusEl.classList.add('ui-comparison-matrix__row-status--selected');
                    statusEl.classList.remove('ui-comparison-matrix__row-status--empty');
                } else {
                    statusEl.textContent = i18n.unselected || 'Unselected';
                    statusEl.classList.remove('ui-comparison-matrix__row-status--selected');
                    statusEl.classList.add('ui-comparison-matrix__row-status--empty');
                }
            }
        });

        // Filter rows & update Views counts.
        let visibleCount = 0;
        let visibleUnselectedCount = 0;
        models.forEach((row) => {
            const visible = matchesMatrixFilters(row, { materialId, query, searchField, exact, view: activeView });
            row.tr.hidden = !visible;
            row.tr.classList.remove('tw:hidden');
            if (visible) {
                visibleCount += 1;
                if (row.isSelectable && !row.isSelected && !row.isPoLocked) visibleUnselectedCount += 1;
            }
        });

        if (emptyRowEl) emptyRowEl.hidden = visibleCount > 0 || models.length === 0;

        const counts = computeViewCounts(models, { materialId, query, searchField, exact });
        Object.entries(counts).forEach(([key, count]) => {
            const countEl = shellEl.querySelector(`[data-matrix-view-count="${key}"]`);
            if (countEl) countEl.textContent = String(count);
        });
        shellEl.querySelectorAll('[data-matrix-view]').forEach((item) => {
            item.setAttribute('aria-checked', item.dataset.matrixView === activeView ? 'true' : 'false');
        });

        if (visibleCountEl) {
            visibleCountEl.textContent = formatTemplate(i18n.showingItems || 'Showing :visible of :total items', {
                visible: visibleCount,
                total: models.length,
            });
        }

        const summary = computeMatrixSummary(models);
        if (statusSummaryEl) {
            if (summary.totalSelectedCount > 0) {
                const defaultSummary = summary.supplierPoCount === 1
                    ? ':selected/:total selected · :pos supplier PO · Est. Rp :amount'
                    : ':selected/:total selected · :pos supplier POs · Est. Rp :amount';
                statusSummaryEl.textContent = formatTemplate(
                    i18n.statusSummary || defaultSummary,
                    {
                        selected: summary.totalSelectedCount,
                        total: summary.totalItems,
                        pos: summary.supplierPoCount,
                        amount: formatIdr(summary.estimatedTotalIdr, doc),
                    },
                );
            } else {
                statusSummaryEl.textContent = formatTemplate(
                    i18n.statusSummaryEmpty || '0/:total selected',
                    { total: summary.totalItems },
                );
            }
        }

        if (dirtyBadgeEl) {
            dirtyBadgeEl.hidden = !computeDirtyState(initialSelections, snapshotSelections());
        }

        if (nextUnselectedBtn) {
            nextUnselectedBtn.hidden = visibleUnselectedCount === 0;
        }

        syncCommands(summary);
        syncKpiTile(summary);
        rail.refresh();
        return { models, summary, visibleCount };
    };

    // Track checked state before pointer clicks so clicking an already-checked radio/cell toggles it off.
    let pointerCheckedRadio = null;
    tableEl?.addEventListener('pointerdown', (event) => {
        if (event.button !== 0) return;
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const directRadio = target.closest('input.award-radio');
        if (directRadio && directRadio.checked) {
            pointerCheckedRadio = directRadio;
            return;
        }
        const cell = target.closest('[data-offer-cell][data-offer-selectable="1"]');
        if (cell && !target.closest(IGNORE_CLICK_SELECTOR)) {
            const radio = cell.querySelector('input.award-radio');
            pointerCheckedRadio = radio?.checked ? radio : null;
            return;
        }
        pointerCheckedRadio = null;
    }, { signal });

    tableEl?.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        const directRadio = target.closest('input.award-radio');
        if (directRadio) {
            lastFocusedMaterialId = directRadio.dataset.prItemId || null;
            if (pointerCheckedRadio === directRadio) {
                pointerCheckedRadio = null;
                directRadio.checked = false;
                directRadio.dispatchEvent(new Event('change', { bubbles: true }));
            } else {
                pointerCheckedRadio = null;
            }
            return;
        }

        if (target.closest(IGNORE_CLICK_SELECTOR)) {
            pointerCheckedRadio = null;
            return;
        }

        const cell = target.closest('[data-offer-cell][data-offer-selectable="1"]');
        if (!cell) {
            pointerCheckedRadio = null;
            return;
        }
        const radio = cell.querySelector('input.award-radio');
        if (!radio) return;
        lastFocusedMaterialId = radio.dataset.prItemId || null;
        const wasChecked = pointerCheckedRadio === radio || radio.checked;
        pointerCheckedRadio = null;
        radio.checked = !wasChecked;
        radio.focus({ preventScroll: true });
        radio.dispatchEvent(new Event('change', { bubbles: true }));
    }, { signal });

    // Keyboard Space on an already-checked radio deselects it (native radio cannot uncheck itself).
    tableEl?.addEventListener('keydown', (event) => {
        if (event.key !== ' ') return;
        const radio = event.target instanceof Element ? event.target.closest('input.award-radio') : null;
        if (!radio || !radio.checked) return;
        event.preventDefault();
        lastFocusedMaterialId = radio.dataset.prItemId || null;
        radio.checked = false;
        radio.dispatchEvent(new Event('change', { bubbles: true }));
    }, { signal });

    tableEl?.addEventListener('change', (event) => {
        if (event.target instanceof Element && event.target.matches('input.award-radio')) {
            lastFocusedMaterialId = event.target.dataset.prItemId || null;
            syncAll();
        }
    }, { signal });

    tableEl?.addEventListener('focusin', (event) => {
        const row = event.target instanceof Element ? event.target.closest('tr[data-comparison-row]') : null;
        if (row?.dataset.materialId) lastFocusedMaterialId = row.dataset.materialId;
    }, { signal });

    // Shared Infor LN Search Modal ("<Title> - Search") + shortcut `f`.
    const searchDialog = searchDialogEl
        ? createInforSearchDialog({
            dialogEl: searchDialogEl,
            getTitle: () => searchDialogEl.dataset?.searchTitleBase || '',
            getFields: buildMatrixSearchFields,
            getInitialState: () => ({
                field: activeSearch.field || '__all__',
                value: activeSearch.value || '',
                exact: Boolean(activeSearch.exact),
            }),
            onApply: ({ field, value, exact }) => {
                activeSearch = {
                    field: field || '__all__',
                    value: String(value || '').trim(),
                    exact: Boolean(field && field !== '__all__' && exact),
                };
                syncAll();
            },
            getZoomItems: ({ field }) => {
                const rowModels = collectRowModels();
                const statusOptMap = new Map();
                const rows = rowModels.map((row) => {
                    const statusText = row.selectionStatusText || '';
                    const tone = row.isPoLocked ? 'success' : (row.selectedOffer ? 'info' : 'neutral');
                    const icon = row.isPoLocked ? 'circle-check' : (row.selectedOffer ? 'info' : 'circle');
                    if (statusText && !statusOptMap.has(statusText.toLowerCase())) {
                        statusOptMap.set(statusText.toLowerCase(), {
                            value: statusText,
                            label: statusText,
                            tone,
                            icon,
                        });
                    }
                    const cells = {
                        material: row.materialName || '',
                        dimensions: row.dimensions || '',
                        status: statusText,
                    };
                    const val = field && field !== '__all__'
                        ? (cells[field] || '')
                        : (row.materialName || row.dimensions || statusText || '');
                    return {
                        value: val,
                        label: row.materialName || val,
                        cells,
                        cellMeta: statusText
                            ? { status: { type: 'status', tone, icon, label: statusText } }
                            : {},
                    };
                });
                const statusOptions = [...statusOptMap.values()];
                const cols = buildMatrixSearchFields().map((f) => ({
                    key: f.key,
                    label: f.label,
                    type: f.key === 'status' ? 'status' : 'text',
                    filterable: true,
                    sortable: true,
                    filter_type: f.key === 'status' && statusOptions.length > 0 ? 'status' : 'text',
                    filter_options: f.key === 'status' ? statusOptions : [],
                    width: f.key === 'material' ? 240 : 180,
                    grow: true,
                }));
                return { columns: cols, rows };
            },
            doc,
            win,
        })
        : null;

    findToggleBtn?.addEventListener('click', () => {
        searchDialog?.open(findToggleBtn);
    }, { signal });

    doc.addEventListener('keydown', (event) => {
        if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey) return;
        if (String(event.key).toLowerCase() !== 'f') return;
        if (isEditableTarget(event.target) || shellEl.closest('[hidden]')) return;
        if (doc.querySelector('dialog[open]')) return;
        event.preventDefault();
        searchDialog?.open(findToggleBtn);
    }, { signal });

    // Views filter selection & Reset filter button.
    shellEl.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        const viewBtn = target.closest('[data-matrix-view]');
        if (viewBtn) {
            activeView = viewBtn.dataset.matrixView || 'all';
            closeDropdownOf(viewBtn, doc);
            syncAll();
            return;
        }

        if (target.closest('[data-matrix-reset-filter]')) {
            activeView = 'all';
            activeSearch = { field: '__all__', value: '', exact: false };
            if (materialFilterEl && materialFilterEl.value !== '') {
                materialFilterEl.value = '';
                win.dispatchEvent?.(new CustomEvent('set-select-value', {
                    detail: { id: 'comparisonMaterialFilter', value: '', silent: true },
                }));
                materialFilterEl.dispatchEvent(new Event('change', { bubbles: true }));
            } else {
                syncAll();
            }
            return;
        }

        const actionBtn = target.closest('[data-matrix-action]');
        if (actionBtn) {
            const action = actionBtn.dataset.matrixAction;
            const allModels = collectRowModels();
            const isFiltered = Boolean(String(materialFilterEl?.value ?? '') !== '' || String(activeSearch.value ?? '').trim() !== '' || activeView !== 'all');
            const scopedModels = isFiltered ? allModels.filter((row) => !row.tr.hidden) : allModels;
            let touchedRadio = null;
            let affectedCount = 0;

            if (action === 'clear-all') {
                scopedModels.forEach((row) => {
                    if (!row.isSelectable || row.isPoLocked) return;
                    row.offers.forEach((offer) => {
                        if (offer.isSelectable && offer.radio?.checked) {
                            offer.radio.checked = false;
                            touchedRadio = offer.radio;
                            affectedCount += 1;
                        }
                    });
                });
                closeDropdownOf(actionBtn, doc);
                const notifyTarget = touchedRadio || getRadios()[0];
                notifyTarget?.dispatchEvent(new Event('change', { bubbles: true }));
                syncAll();
                const defaultCleared = affectedCount === 1
                    ? 'Cleared selections on 1 item.'
                    : 'Cleared selections on :scope items.';
                const msg = formatTemplate(i18n.announcedCleared || defaultCleared, { scope: affectedCount });
                announce(msg);
                return;
            }

            let picks = new Map();
            if (action === 'select-lowest-unselected') {
                picks = pickLowestTargets(scopedModels, { onlyUnselected: true });
            } else if (action === 'select-lowest-all') {
                picks = pickLowestTargets(scopedModels, { onlyUnselected: false });
            } else if (action === 'select-supplier') {
                picks = pickSupplierTargets(scopedModels, actionBtn.dataset.supplierId || '');
            }

            scopedModels.forEach((row) => {
                const chosenQItemId = picks.get(String(row.prItemId));
                if (!chosenQItemId) return;
                const match = row.offers.find((offer) => offer.isSelectable && String(offer.quotationItemId) === String(chosenQItemId));
                if (match?.radio && !match.radio.checked) {
                    match.radio.checked = true;
                    touchedRadio = match.radio;
                    affectedCount += 1;
                }
            });

            closeDropdownOf(actionBtn, doc);
            const notifyTarget = touchedRadio || getRadios()[0];
            notifyTarget?.dispatchEvent(new Event('change', { bubbles: true }));
            const { summary } = syncAll();
            const defaultFiltered = affectedCount === 1
                ? 'Applied to 1 filtered item. Total selected: :selected of :total.'
                : 'Applied to :scope filtered items. Total selected: :selected of :total.';
            const msg = isFiltered
                ? formatTemplate(i18n.announcedFilteredUpdated || defaultFiltered, {
                    scope: affectedCount,
                    selected: summary.totalSelectedCount,
                    total: summary.totalItems,
                })
                : formatTemplate(i18n.announcedUpdated || 'Updated selection: :selected of :total items selected.', {
                    selected: summary.totalSelectedCount,
                    total: summary.totalItems,
                });
            announce(msg);
        }
    }, { signal });

    // Next Unselected jump button.
    nextUnselectedBtn?.addEventListener('click', () => {
        const visibleModels = collectRowModels().filter((row) => !row.tr.hidden);
        const nextId = findNextUnselectedRowId(visibleModels, lastFocusedMaterialId);
        if (!nextId) {
            announce(i18n.noUnselectedLeft || 'All selectable items are selected.');
            return;
        }
        const targetModel = visibleModels.find((row) => String(row.materialId) === nextId);
        if (!targetModel) return;
        lastFocusedMaterialId = nextId;
        const reduced = win.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
        targetModel.tr.scrollIntoView({ block: 'center', inline: 'nearest', behavior: reduced ? 'auto' : 'smooth' });
        targetModel.tr.classList.add('ui-comparison-matrix__row--jumped');
        if (jumpTimer) win.clearTimeout(jumpTimer);
        jumpTimer = win.setTimeout(() => targetModel.tr.classList.remove('ui-comparison-matrix__row--jumped'), 1200);
        const firstRadio = targetModel.tr.querySelector('input.award-radio');
        firstRadio?.focus({ preventScroll: true });
        announce(formatTemplate(i18n.announcedJumped || 'Moved to unselected item: :material.', { material: targetModel.materialName }));
    }, { signal });

    // Compose with overview Material select (#comparisonMaterialFilter).
    materialFilterEl?.addEventListener('change', () => syncAll(), { signal });

    // Guard aria-disabled Save & Confirm PO toolbar commands.
    shellEl.addEventListener('click', (event) => {
        const btn = event.target instanceof Element ? event.target.closest('[data-inter-award-save], [data-inter-po-open]') : null;
        if (!btn || btn.getAttribute('aria-disabled') !== 'true') return;
        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();
        const hint = btn.getAttribute('data-ui-tooltip') || btn.dataset.hintEmpty || i18n.saveSelectFirst || '';
        if (hint) win.AdasiToast?.info?.(hint);
    }, { capture: true, signal });

    // Guard form submit: require at least one selectable offer and surface inline order_qty problems out of the modal.
    formEl?.addEventListener('submit', (event) => {
        const checkedRadios = getRadios().filter((radio) => radio.checked);
        if (!checkedRadios.length) {
            event.preventDefault();
            event.stopImmediatePropagation();
            closeDialogOf(event.submitter || formEl.querySelector('dialog [type="submit"]'));
            win.AdasiToast?.info?.(i18n.saveSelectFirst || '');
            return;
        }

        const activeOrderInputs = [...formEl.querySelectorAll('[data-order-qty-input]:not(:disabled)')];
        for (const input of activeOrderInputs) {
            const problem = orderQtyProblem(input.value, input.max);
            if (problem !== null) {
                event.preventDefault();
                event.stopImmediatePropagation();
                closeDialogOf(event.submitter || formEl.querySelector('dialog [type="submit"]'));
                const message = problem === 'required' ? input.dataset.requiredMessage : input.dataset.rangeMessage;
                win.AdasiToast?.error?.(message || '');
                input.scrollIntoView({ block: 'center', inline: 'nearest' });
                input.focus({ preventScroll: false });
                return;
            }
        }
    }, { capture: true, signal });

    // Release listeners and observers cleanly if a server-tab swap replaces this pane.
    doc.addEventListener('adasi:server-tabs:before-swap', (event) => {
        if (event.target instanceof Element && event.target.contains(shellEl)) {
            activeDispose?.();
            activeDispose = null;
        }
    }, { signal });

    // Initial sync.
    syncAll();

    // A server validation error on a PO field returns with the dialog open on that field.
    const dialog = doc.querySelector('#interSupplierPoDialog[data-open-on-load]');
    if (dialog) {
        dialog.removeAttribute('data-open-on-load');
        win.AdasiModal?.getOrCreateInstance?.(dialog)?.show?.();
    }

    activeDispose = () => {
        if (jumpTimer) win.clearTimeout(jumpTimer);
        searchDialog?.destroy?.();
        rail.destroy();
        controller.abort();
    };
}

/** Boots the Flush Comparison Matrix controller (initial load and every server-tab swap). */
export function bootInterSupplierOfferGrid(doc = document) {
    if (!doc) return;
    bindBenchmarkListeners(doc);

    const win = doc.defaultView || window;
    const benchmark = win.AdasiAgGrid?.get?.(BENCHMARK_GRID_ID);
    if (benchmark) applyBenchmarkMaterialFilter(doc, benchmark);

    const shellEl = doc.querySelector('[data-inter-matrix-shell]');
    if (shellEl) {
        mountMatrixShell(doc, shellEl);
    } else {
        activeDispose?.();
        activeDispose = null;
    }
}
