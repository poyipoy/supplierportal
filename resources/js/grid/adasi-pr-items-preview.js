/**
 * Accessible slide-over PR Items Preview Drawer backed by native Top-Layer `<dialog>`.
 *
 * Security & Accessibility Contracts:
 * - ZERO `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 * - Pure DOM construction via `createElement` + `textContent` + `replaceChildren`.
 * - Request cancellation via `AbortController` when switching rows or closing the drawer.
 * - Handles 401/419 via `window.AdasiSessionSync.handleActionResponse()`.
 * - Strict client-side URL validation via `isSafeGridUrl()` on both fetch and detail URLs.
 */

import { formatTemplate, isSameOriginGridUrl, isSafeGridUrl, parseJsonScript, setElHidden } from './adasi-ag-dom.js';

const VALID_TONES = new Set(['neutral', 'info', 'success', 'warning', 'error']);

function normalizeTone(tone) {
    const raw = String(tone || '').trim().toLowerCase();
    if (raw === 'primary') return 'info';
    if (raw === 'danger') return 'error';
    return VALID_TONES.has(raw) ? raw : 'neutral';
}

function readPreviewI18n(doc) {
    const script = doc?.querySelector?.('script[data-adasi-grid-i18n]');
    const parsed = parseJsonScript(script);
    return parsed?.pr_preview || {};
}

function clearNode(el) {
    if (!el) return;
    if (typeof el.replaceChildren === 'function') {
        el.replaceChildren();
        return;
    }
    while (el.firstChild) {
        el.removeChild(el.firstChild);
    }
}

export function createPrItemsPreviewDrawer(dialogEl, {
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
} = {}) {
    if (!dialogEl || !doc) return null;

    const titleEl = dialogEl.querySelector('[data-pr-preview-title]');
    const subtitleEl = dialogEl.querySelector('[data-pr-preview-subtitle]');
    const statusSlotEl = dialogEl.querySelector('[data-pr-preview-status]');
    const summaryEl = dialogEl.querySelector('[data-pr-preview-summary]');
    const loadingEl = dialogEl.querySelector('[data-pr-preview-loading]');
    const emptyEl = dialogEl.querySelector('[data-pr-preview-empty]');
    const errorEl = dialogEl.querySelector('[data-pr-preview-error]');
    const errorMsgEl = dialogEl.querySelector('[data-pr-preview-error-message]');
    const retryBtn = dialogEl.querySelector('[data-pr-preview-retry]');
    const contentEl = dialogEl.querySelector('[data-pr-preview-content]');
    const detailLinkEl = dialogEl.querySelector('[data-pr-preview-detail-link]');
    const closeBtns = [...dialogEl.querySelectorAll('[data-pr-preview-close]')];
    const targetGridId = dialogEl.getAttribute('data-pr-preview-grid-id') || '';

    const i18n = readPreviewI18n(doc);
    let activeController = null;
    let lastUrl = null;
    let lastRowData = null;
    let lastTriggerEl = null;
    let requestToken = 0;

    const abortPending = () => {
        if (activeController) {
            activeController.abort();
            activeController = null;
        }
    };

    const setState = (mode, message = '') => {
        dialogEl.setAttribute('aria-busy', mode === 'loading' ? 'true' : 'false');
        setElHidden(loadingEl, mode !== 'loading');
        setElHidden(emptyEl, mode !== 'empty');
        setElHidden(errorEl, mode !== 'error');
        setElHidden(contentEl, mode !== 'loaded');
        if (mode === 'error' && errorMsgEl) {
            errorMsgEl.textContent = String(message || i18n.error_message || 'Unable to load requisition items.');
        }
    };

    const updateDetailLink = (url) => {
        if (!detailLinkEl) return;
        if (typeof url === 'string' && isSafeGridUrl(url)) {
            detailLinkEl.setAttribute('href', url);
            setElHidden(detailLinkEl, false);
        } else {
            detailLinkEl.removeAttribute('href');
            setElHidden(detailLinkEl, true);
        }
    };

    const renderHeaderMeta = (payload, fallbackRowData) => {
        const prNumber = String(
            payload?.pr_number
            || fallbackRowData?.meta?.mmt_ref
            || fallbackRowData?.cells?.pr_number?.formatted
            || i18n.title
            || 'Requisition Items'
        );
        if (titleEl) {
            titleEl.textContent = prNumber;
        }

        const periodLabel = String(
            payload?.period_label
            || fallbackRowData?.cells?.period_name?.formatted
            || ''
        ).trim();
        const creatorName = String(
            payload?.creator_name
            || fallbackRowData?.cells?.creator_name?.formatted
            || ''
        ).trim();
        if (subtitleEl) {
            const parts = [periodLabel, creatorName].filter((part) => part && part !== '—');
            subtitleEl.textContent = parts.join(' • ');
            setElHidden(subtitleEl, parts.length === 0);
        }

        if (statusSlotEl) {
            clearNode(statusSlotEl);
            const statusLabel = String(payload?.status_label || fallbackRowData?.cells?.status?.label || '').trim();
            if (statusLabel) {
                const chip = doc.createElement('span');
                chip.className = `ui-status-chip ui-status-chip--${normalizeTone(payload?.status_tone || fallbackRowData?.cells?.status?.tone)}`;
                chip.textContent = statusLabel;
                statusSlotEl.appendChild(chip);
                setElHidden(statusSlotEl, false);
            } else {
                setElHidden(statusSlotEl, true);
            }
        }
    };

    const renderSummary = (payload) => {
        if (!summaryEl) return;
        clearNode(summaryEl);
        const count = Number(payload?.summary?.item_count ?? (Array.isArray(payload?.items) ? payload.items.length : 0));
        const totalQty = String(payload?.summary?.total_qty_formatted ?? payload?.summary?.total_qty ?? '0');
        const totalKg = String(payload?.summary?.total_weight_kg_formatted ?? payload?.summary?.total_weight_kg ?? '0');

        const pills = [
            formatTemplate(i18n.summary_items || ':count items', { count }),
            formatTemplate(i18n.summary_total_qty || 'Total Qty: :qty', { qty: totalQty }),
            formatTemplate(i18n.summary_total_kg || 'Total Weight: :weight kg', { weight: totalKg }),
        ];

        for (const text of pills) {
            const badge = doc.createElement('span');
            badge.className = 'ui-pr-preview-stat ui-tabular-nums';
            badge.textContent = text;
            summaryEl.appendChild(badge);
        }
        setElHidden(summaryEl, false);
    };

    const renderItemsTable = (payload) => {
        if (!contentEl) return;
        clearNode(contentEl);

        const items = Array.isArray(payload?.items) ? payload.items : [];
        if (items.length === 0) {
            setState('empty');
            return;
        }

        const wrap = doc.createElement('div');
        wrap.className = 'ui-pr-preview-table-wrap';

        const table = doc.createElement('table');
        table.className = 'ui-table ui-pr-preview-table';

        const thead = doc.createElement('thead');
        const headRow = doc.createElement('tr');
        const columns = [
            { label: i18n.col_no || '#', cls: 'tw:text-center' },
            { label: i18n.col_material || 'Material', cls: '' },
            { label: i18n.col_shape || 'Shape', cls: '' },
            { label: i18n.col_dimensions || 'Dimensions', cls: '' },
            { label: i18n.col_qty || 'Qty', cls: 'tw:text-end' },
            { label: i18n.col_unit_weight || 'Weight / Pc', cls: 'tw:text-end' },
            { label: i18n.col_total_weight || 'Total Weight', cls: 'tw:text-end' },
            { label: i18n.col_remark || 'Remark', cls: '' },
        ];
        for (const col of columns) {
            const th = doc.createElement('th');
            th.setAttribute('scope', 'col');
            if (col.cls) th.className = col.cls;
            th.textContent = col.label;
            headRow.appendChild(th);
        }
        thead.appendChild(headRow);
        table.appendChild(thead);

        const tbody = doc.createElement('tbody');
        items.forEach((item, index) => {
            const tr = doc.createElement('tr');

            const noTd = doc.createElement('td');
            noTd.className = 'tw:text-center ui-tabular-nums';
            noTd.textContent = String(index + 1);
            tr.appendChild(noTd);

            const matTd = doc.createElement('td');
            const matName = doc.createElement('div');
            matName.className = 'ui-pr-preview-material__name';
            matName.textContent = String(item?.material_name || '—');
            matTd.appendChild(matName);
            const hsCode = String(item?.hs_code || '').trim();
            if (hsCode) {
                const hsEl = doc.createElement('div');
                hsEl.className = 'ui-pr-preview-material__meta ui-tabular-nums';
                hsEl.textContent = `${i18n.hs_prefix || 'HS'}: ${hsCode}`;
                matTd.appendChild(hsEl);
            }
            tr.appendChild(matTd);

            const shapeTd = doc.createElement('td');
            shapeTd.textContent = String(item?.shape_label || item?.shape || '—');
            tr.appendChild(shapeTd);

            const dimTd = doc.createElement('td');
            dimTd.className = 'ui-tabular-nums';
            dimTd.textContent = String(item?.dimension_label || '—');
            tr.appendChild(dimTd);

            const qtyTd = doc.createElement('td');
            qtyTd.className = 'tw:text-end ui-tabular-nums';
            qtyTd.textContent = String(item?.quantity_formatted ?? item?.quantity ?? '—');
            tr.appendChild(qtyTd);

            const unitWtTd = doc.createElement('td');
            unitWtTd.className = 'tw:text-end ui-tabular-nums';
            unitWtTd.textContent = String(item?.unit_weight_kg_formatted ?? '—');
            tr.appendChild(unitWtTd);

            const totalWtTd = doc.createElement('td');
            totalWtTd.className = 'tw:text-end tw:font-semibold ui-tabular-nums';
            totalWtTd.textContent = String(item?.total_weight_kg_formatted ?? '—');
            tr.appendChild(totalWtTd);

            const remarkTd = doc.createElement('td');
            remarkTd.textContent = String(item?.remark || '—');
            tr.appendChild(remarkTd);

            tbody.appendChild(tr);
        });
        table.appendChild(tbody);

        wrap.appendChild(table);
        contentEl.appendChild(wrap);
        setState('loaded');
    };

    const loadPreview = async (url, rowData = null) => {
        if (!isSameOriginGridUrl(url, win)) return;
        abortPending();
        lastUrl = url;
        lastRowData = rowData;
        requestToken += 1;
        const currentToken = requestToken;

        renderHeaderMeta(null, rowData);
        setElHidden(summaryEl, true);
        updateDetailLink(rowData?.cells?.pr_number?.href || null);
        setState('loading');

        const doFetch = fetchImpl || win?.fetch || (typeof fetch === 'function' ? fetch : null);
        if (typeof doFetch !== 'function') {
            setState('error', i18n.error_message);
            return;
        }

        const AbortCtor = win?.AbortController || (typeof AbortController === 'function' ? AbortController : null);
        const controller = AbortCtor ? new AbortCtor() : null;
        activeController = controller;

        try {
            const response = await doFetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                ...(controller ? { signal: controller.signal } : {}),
            });

            if (currentToken !== requestToken) return;

            if (response.status === 401 || response.status === 419) {
                win?.AdasiSessionSync?.handleActionResponse?.(response);
                closeDrawer();
                return;
            }

            if (!response.ok) {
                let errMsg = i18n.error_message || 'Unable to load requisition items.';
                try {
                    const errBody = await response.json();
                    if (typeof errBody?.message === 'string' && errBody.message.trim()) {
                        errMsg = errBody.message.trim();
                    }
                } catch {
                    // Keep default translated message.
                }
                setState('error', errMsg);
                return;
            }

            const payload = await response.json();
            if (currentToken !== requestToken) return;

            renderHeaderMeta(payload, rowData);
            if (Array.isArray(payload?.items) && payload.items.length > 0) {
                renderSummary(payload);
            } else {
                clearNode(summaryEl);
                setElHidden(summaryEl, true);
            }
            updateDetailLink(payload?.detail_url || rowData?.cells?.pr_number?.href || null);
            renderItemsTable(payload);
        } catch (error) {
            if (error?.name === 'AbortError' || currentToken !== requestToken) return;
            setState('error', i18n.error_message);
        } finally {
            if (activeController === controller) {
                activeController = null;
            }
        }
    };

    const openDrawer = ({ url, rowData = null, triggerEl = null }) => {
        if (!isSameOriginGridUrl(url, win)) return;
        lastTriggerEl = triggerEl || null;
        if (!dialogEl.open) {
            if (typeof dialogEl.showModal === 'function') {
                dialogEl.showModal();
            } else {
                dialogEl.setAttribute('open', '');
            }
        }
        void loadPreview(url, rowData);
    };

    const closeDrawer = () => {
        abortPending();
        if (dialogEl.open) {
            if (typeof dialogEl.close === 'function') {
                dialogEl.close();
            } else {
                dialogEl.removeAttribute('open');
            }
        }
    };

    const onPreviewEvent = (event) => {
        const detail = event?.detail;
        if (!detail || !detail.url) return;
        if (targetGridId && detail.gridId && detail.gridId !== targetGridId) return;
        openDrawer(detail);
    };

    const onDialogClose = () => {
        abortPending();
        dialogEl.returnValue = '';
        lastRowData = null;
        if (lastTriggerEl && lastTriggerEl.isConnected !== false && typeof lastTriggerEl.focus === 'function') {
            lastTriggerEl.focus();
        }
        lastTriggerEl = null;
    };

    const onDialogClick = (event) => {
        if (event.target === dialogEl) {
            closeDrawer();
        }
    };

    const onRetryClick = () => {
        if (lastUrl) {
            void loadPreview(lastUrl, lastRowData);
        }
    };

    const onDetailLinkClick = (event) => {
        const href = detailLinkEl?.getAttribute('href') || '';
        if (!href || !isSafeGridUrl(href)) {
            event.preventDefault();
            return;
        }
        if (typeof win?.AdasiNavigateUrl === 'function' && href.startsWith('/')) {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            event.preventDefault();
            closeDrawer();
            win.AdasiNavigateUrl(href);
        }
    };

    doc.addEventListener('adasi:ag-grid:preview', onPreviewEvent);
    dialogEl.addEventListener('close', onDialogClose);
    dialogEl.addEventListener('click', onDialogClick);
    retryBtn?.addEventListener('click', onRetryClick);
    detailLinkEl?.addEventListener('click', onDetailLinkClick);
    closeBtns.forEach((btn) => btn.addEventListener('click', closeDrawer));

    return {
        open: openDrawer,
        close: closeDrawer,
        destroy() {
            abortPending();
            doc.removeEventListener('adasi:ag-grid:preview', onPreviewEvent);
            dialogEl.removeEventListener('close', onDialogClose);
            dialogEl.removeEventListener('click', onDialogClick);
            retryBtn?.removeEventListener('click', onRetryClick);
            detailLinkEl?.removeEventListener('click', onDetailLinkClick);
            closeBtns.forEach((btn) => btn.removeEventListener('click', closeDrawer));
        },
    };
}

export function bootPrItemsPreviewDrawers(root = document) {
    if (!root || typeof root.querySelectorAll !== 'function') return [];
    const drawers = [...root.querySelectorAll('dialog[data-pr-items-preview-drawer]')];
    return drawers
        .filter((el) => el.dataset.prPreviewBound !== 'true')
        .map((el) => {
            el.dataset.prPreviewBound = 'true';
            return createPrItemsPreviewDrawer(el, { doc: el.ownerDocument || document, win: window });
        })
        .filter(Boolean);
}
