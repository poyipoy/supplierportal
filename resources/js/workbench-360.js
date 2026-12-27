/**
 * Infor LN 360 Two-Section Workbench controller (cisli3600m000 parity).
 *
 * Responsibilities:
 * - Resizable horizontal splitter with pointer drag, keyboard ArrowUp/ArrowDown/Home/End/Enter,
 *   double-click reset, and localStorage persistence.
 * - Synchronized Donut charts via Chart.js + window.AdasiChart (stored outside Alpine Proxy),
 *   interactive legend pills, slice-click filtering, and accessible <details> data tables.
 * - Synchronized Invoice Filter form (Apply Filter / Show All), 5 BCMath KPI tiles,
 *   and bottom WAI-ARIA underline Queue Tabs driving the underlying AG Grid.
 *
 * Strictly zero innerHTML, outerHTML, insertAdjacentHTML, eval, or raw hex colors.
 */

import { setPaneCollapsedState } from './splitter.js';

const STORAGE_PREFIX = 'adasi.workbench360.';
const DESKTOP_BREAKPOINT = 768;
const KEYBOARD_STEP = 5;
const KEYBOARD_LARGE_STEP = 10;

/**
 * CSS value for the top pane share. The ratio is a share of the viewport height (drags divide by
 * window.innerHeight), so it is written in vh: a percentage max-height does not resolve against
 * the auto-height workbench, which left the top pane uncapped and keyboard resizing inert.
 */
export function workbenchTopRatioValue(ratio) {
    return `${ratio}vh`;
}

export function clampWorkbenchRatio(raw, min = 0, max = 100, fallback = 38) {
    const hasValue = raw !== null && raw !== undefined && String(raw).trim() !== '';
    const num = hasValue ? Number(raw) : NaN;
    const base = Number.isFinite(num) ? Math.round(num) : fallback;
    return Math.min(max, Math.max(min, base));
}

function readStoredRatio(id, min, max, fallback) {
    try {
        const raw = window.localStorage?.getItem(`${STORAGE_PREFIX}${id}.ratio`);
        if (raw === null || raw.trim() === '') return null;
        const parsed = clampWorkbenchRatio(raw, min, max, fallback);
        if (parsed <= 0 || parsed >= 100) return null;
        return parsed;
    } catch {
        return null;
    }
}

function writeStoredRatio(id, ratio) {
    try {
        window.localStorage?.setItem(`${STORAGE_PREFIX}${id}.ratio`, String(ratio));
    } catch {
        // Ignore storage quota / private-mode restrictions.
    }
}

function clearStoredRatio(id) {
    try {
        window.localStorage?.removeItem(`${STORAGE_PREFIX}${id}.ratio`);
    } catch {
        // Ignore storage quota / private-mode restrictions.
    }
}

function resolveSlicePalette(count, theme) {
    const palette = theme?.getSeriesPalette?.() || [];
    const fallback = [
        'var(--md-chart-series-1)',
        'var(--md-chart-series-2)',
        'var(--md-chart-series-3)',
        'var(--md-chart-series-4)',
        'var(--md-chart-series-5)',
        'var(--md-chart-series-6)',
    ];
    const source = palette.length ? palette : fallback;
    return Array.from({ length: Math.max(1, count) }, (_, idx) => source[idx % source.length]);
}

function resolveToneColor(tone, index, theme) {
    const colors = theme?.getColors?.() || {};
    const palette = resolveSlicePalette(6, theme);
    if (tone === 'error' || tone === 'danger') return colors.error || palette[1];
    if (tone === 'warning') return colors.warning || palette[3];
    if (tone === 'success') return colors.success || palette[2];
    if (tone === 'info' || tone === 'primary') return colors.primary || palette[0];
    if (tone === 'neutral') return colors.secondary || palette[5];
    return palette[index % palette.length];
}

function parseJsonScript(root, selector, fallback = {}) {
    const script = root.querySelector(selector);
    if (!script) return fallback;
    try {
        return JSON.parse(script.textContent || '{}') || fallback;
    } catch {
        return fallback;
    }
}

export function bindHorizontalSplitter(workbenchEl) {
    const splitterEl = workbenchEl.querySelector('[data-workbench-splitter]');
    const topEl = workbenchEl.querySelector('[data-workbench-top]');
    const liveEl = workbenchEl.querySelector('[data-workbench-live]');
    if (!splitterEl || !topEl) return { reset: () => {}, destroy: () => {} };

    const id = workbenchEl.dataset.workbenchId || 'default';
    const rawMin = clampWorkbenchRatio(workbenchEl.dataset.minRatio, 0, 100, 0);
    const rawMax = clampWorkbenchRatio(workbenchEl.dataset.maxRatio, 0, 100, 100);
    const minRatio = Math.min(rawMin, rawMax);
    const maxRatio = Math.max(rawMin, rawMax);
    const defaultRatio = clampWorkbenchRatio(workbenchEl.dataset.defaultRatio, minRatio, maxRatio, 38);
    const storedRatio = readStoredRatio(id, minRatio, maxRatio, defaultRatio);
    let userSized = storedRatio !== null;
    let ratio = userSized ? storedRatio : defaultRatio;
    let dragState = null;
    let rafId = null;

    const announce = (msg) => {
        if (!liveEl || !msg) return;
        liveEl.textContent = '';
        window.requestAnimationFrame?.(() => {
            liveEl.textContent = String(msg);
        });
    };

    const notifyResize = () => {
        try {
            document.dispatchEvent(new CustomEvent('adasi:workbench:resize', {
                detail: { id, ratio },
            }));
        } catch {}
    };

    const syncDom = ({ maxPx = null } = {}) => {
        const isDesktop = (window.innerWidth || 1280) >= DESKTOP_BREAKPOINT;
        const isCollapsed = isDesktop && ratio <= 0;
        if (isDesktop) {
            workbenchEl.style.setProperty('--ui-workbench-top-ratio', workbenchTopRatioValue(ratio));
            if (userSized) {
                workbenchEl.dataset.workbenchUserSized = 'true';
            } else {
                delete workbenchEl.dataset.workbenchUserSized;
            }
            if (maxPx !== null && Number.isFinite(maxPx) && maxPx >= 0) {
                workbenchEl.style.setProperty('--ui-workbench-top-max', `${Math.round(maxPx)}px`);
            } else {
                workbenchEl.style.removeProperty('--ui-workbench-top-max');
            }
            if (splitterEl.dataset) {
                if (isCollapsed) {
                    splitterEl.dataset.paneEdge = 'start';
                } else {
                    delete splitterEl.dataset.paneEdge;
                }
            }
        } else {
            workbenchEl.style.removeProperty('--ui-workbench-top-ratio');
            workbenchEl.style.removeProperty('--ui-workbench-top-max');
            delete workbenchEl.dataset.workbenchUserSized;
            if (splitterEl.dataset) {
                delete splitterEl.dataset.paneEdge;
            }
        }
        setPaneCollapsedState(topEl, isCollapsed);
        splitterEl.setAttribute('aria-valuemin', String(minRatio));
        splitterEl.setAttribute('aria-valuemax', String(maxRatio));
        splitterEl.setAttribute('aria-valuenow', String(ratio));
        splitterEl.setAttribute('aria-valuetext', `${ratio}%`);
    };

    const commitRatio = (next, { persist = true, maxPx = null, isUserSized = true } = {}) => {
        ratio = clampWorkbenchRatio(next, minRatio, maxRatio, defaultRatio);
        userSized = Boolean(isUserSized);
        syncDom({ maxPx });
        if (!userSized) {
            clearStoredRatio(id);
        } else if (persist) {
            if (ratio <= 0 || ratio >= 100) {
                clearStoredRatio(id);
            } else {
                writeStoredRatio(id, ratio);
            }
        }
        notifyResize();
        return ratio;
    };

    const ratioFromPx = (px, span) => {
        if (px <= 0) return 0;
        return Math.max(1, Math.round((px / span) * 100));
    };

    const resolveDragBounds = (span) => {
        const minPx = Math.round((span * minRatio) / 100);
        const maxPxLimit = Math.round((span * maxRatio) / 100);
        const currentHeight = Math.round(topEl.getBoundingClientRect().height || 0);
        const naturalMax = Math.max(currentHeight, Math.round(topEl.scrollHeight || currentHeight));
        const maxPx = Math.max(minPx, Math.min(naturalMax, maxPxLimit));
        return { minPx, maxPx, currentHeight };
    };

    const endDrag = (event = null) => {
        if (!dragState) return;
        if (rafId !== null) {
            window.cancelAnimationFrame?.(rafId);
            rafId = null;
        }
        const finalPx = dragState.latestPx;
        const span = dragState.span;
        const pointerId = dragState.pointerId;
        dragState = null;
        splitterEl.classList.remove('is-dragging');
        delete workbenchEl.dataset.workbenchResizing;
        window.removeEventListener('pointerup', endDrag);
        window.removeEventListener('pointercancel', endDrag);
        try {
            const releaseId = event?.pointerId ?? pointerId;
            if (releaseId !== null && splitterEl.hasPointerCapture?.(releaseId)) {
                splitterEl.releasePointerCapture(releaseId);
            }
        } catch {}
        const nextRatio = ratioFromPx(finalPx, span);
        commitRatio(nextRatio, { persist: true, maxPx: finalPx });
    };

    const onPointerDown = (event) => {
        if (event.button !== 0 || (window.innerWidth || 1280) < DESKTOP_BREAKPOINT) return;
        event.preventDefault();
        const span = Math.max(360, window.innerHeight || 720);
        const { minPx, maxPx, currentHeight } = resolveDragBounds(span);
        const startPx = Math.min(maxPx, Math.max(minPx, currentHeight));
        dragState = {
            pointerId: event.pointerId,
            startY: event.clientY,
            startPx,
            latestPx: startPx,
            minPx,
            span,
        };
        splitterEl.classList.add('is-dragging');
        workbenchEl.dataset.workbenchResizing = 'true';
        window.addEventListener('pointerup', endDrag);
        window.addEventListener('pointercancel', endDrag);
        try {
            splitterEl.setPointerCapture?.(event.pointerId);
        } catch {}
    };

    const onPointerMove = (event) => {
        if (!dragState) return;
        const candidatePx = dragState.startPx + (event.clientY - dragState.startY);
        if (candidatePx > 0 && topEl.dataset?.paneCollapsed === 'true') {
            setPaneCollapsedState(topEl, false);
        }
        const { maxPx } = resolveDragBounds(dragState.span);
        const nextPx = Math.min(maxPx, Math.max(dragState.minPx, candidatePx));
        dragState.latestPx = nextPx;
        if (rafId !== null) return;
        const applyFrame = () => {
            rafId = null;
            if (!dragState) return;
            const liveRatio = ratioFromPx(dragState.latestPx, dragState.span);
            commitRatio(liveRatio, { persist: false, maxPx: dragState.latestPx });
        };
        if (typeof window.requestAnimationFrame === 'function') {
            rafId = window.requestAnimationFrame(applyFrame);
        } else {
            applyFrame();
        }
    };

    const onDblClick = () => {
        const applied = commitRatio(defaultRatio, { persist: false, maxPx: null, isUserSized: false });
        announce(`${applied}%`);
    };

    const onKeyDown = (event) => {
        const step = event.shiftKey ? KEYBOARD_LARGE_STEP : KEYBOARD_STEP;
        let target = null;
        if (event.key === 'ArrowUp') target = ratio - step;
        else if (event.key === 'ArrowDown') target = ratio + step;
        else if (event.key === 'Home') target = minRatio;
        else if (event.key === 'End') target = maxRatio;
        else if (event.key === 'Enter') target = defaultRatio;
        if (target === null) return;
        event.preventDefault();
        const isReset = event.key === 'Enter';
        const applied = commitRatio(target, { persist: !isReset, maxPx: null, isUserSized: !isReset });
        announce(`${applied}%`);
    };

    const onResize = () => syncDom();
    splitterEl.addEventListener('pointerdown', onPointerDown);
    splitterEl.addEventListener('pointermove', onPointerMove);
    splitterEl.addEventListener('lostpointercapture', () => endDrag(null));
    splitterEl.addEventListener('dblclick', onDblClick);
    splitterEl.addEventListener('keydown', onKeyDown);
    window.addEventListener('resize', onResize, { passive: true });
    syncDom();

    return {
        reset: () => commitRatio(defaultRatio, { persist: false, maxPx: null, isUserSized: false }),
        destroy: () => {
            endDrag(null);
            splitterEl.removeEventListener('pointerdown', onPointerDown);
            splitterEl.removeEventListener('pointermove', onPointerMove);
            splitterEl.removeEventListener('dblclick', onDblClick);
            splitterEl.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('resize', onResize);
        },
    };
}

function renderAccessibleTable(tbody, slices, { showAmount = false, emptyText = 'No data' } = {}) {
    if (!tbody) return;
    tbody.replaceChildren();
    if (!slices.length) {
        const tr = document.createElement('tr');
        const td = document.createElement('td');
        td.colSpan = showAmount ? 3 : 2;
        td.className = 'ui-workbench360__table-empty';
        td.textContent = emptyText;
        tr.appendChild(td);
        tbody.appendChild(tr);
        return;
    }
    slices.forEach((slice) => {
        const tr = document.createElement('tr');
        const labelTd = document.createElement('td');
        labelTd.textContent = String(slice.label || slice.key || '');
        tr.appendChild(labelTd);

        const countTd = document.createElement('td');
        countTd.className = 'tw:text-end ui-tabular-nums';
        countTd.textContent = String(slice.count ?? 0);
        tr.appendChild(countTd);

        if (showAmount) {
            const amountTd = document.createElement('td');
            amountTd.className = 'tw:text-end ui-tabular-nums';
            amountTd.textContent = String(slice.amount_formatted || '');
            tr.appendChild(amountTd);
        }
        tbody.appendChild(tr);
    });
}

function renderLegend(legendEl, slices, { activeParam, activeValue, onToggle, theme }) {
    if (!legendEl) return;
    legendEl.replaceChildren();
    slices.forEach((slice, index) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        const isActive = activeValue !== '' && activeValue === String(slice.key || '');
        btn.className = isActive ? 'ui-workbench360__legend-item is-active' : 'ui-workbench360__legend-item';
        btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        btn.dataset.filterParam = String(slice.filter_param || activeParam || '');
        btn.dataset.filterValue = String(slice.key || '');

        const swatch = document.createElement('span');
        swatch.className = 'ui-workbench360__legend-swatch';
        swatch.setAttribute('aria-hidden', 'true');
        swatch.style.backgroundColor = resolveToneColor(slice.tone, index, theme);
        btn.appendChild(swatch);

        const text = document.createElement('span');
        text.className = 'ui-workbench360__legend-label';
        text.textContent = `${slice.label} (${slice.count ?? 0})`;
        btn.appendChild(text);

        btn.addEventListener('click', () => {
            onToggle(slice.filter_param || activeParam, String(slice.key || ''));
        });
        legendEl.appendChild(btn);
    });
}

function initWorkbenchInstance(workbenchEl) {
    if (!workbenchEl || workbenchEl.dataset.workbenchBooted === 'true') return;
    workbenchEl.dataset.workbenchBooted = 'true';

    bindHorizontalSplitter(workbenchEl);

    const formEl = workbenchEl.querySelector('[data-workbench-filter-form]') || document.getElementById('invoiceFilterForm');
    const summaryUrl = workbenchEl.dataset.summaryUrl || '';
    const i18n = parseJsonScript(workbenchEl, 'script[data-workbench-i18n]', {});
    let currentSummary = parseJsonScript(workbenchEl, 'script[data-workbench-initial-summary]', {});
    let abortController = null;

    // Chart.js instances kept strictly in closure Map (never inside Alpine reactive state).
    const charts = new Map();

    const getHiddenInput = (name) => formEl?.querySelector(`input[name="${name}"]`) || null;
    const getFilterValue = (name) => {
        const el = formEl?.querySelector(`[name="${name}"]`);
        if (!el) return '';
        if (el.type === 'checkbox') return el.checked ? '1' : '';
        return String(el.value || '').trim();
    };

    const setFilterValue = (name, value) => {
        const el = formEl?.querySelector(`[name="${name}"]`);
        if (!el) return;
        if (el.type === 'checkbox') {
            el.checked = Boolean(value);
        } else {
            el.value = String(value ?? '');
            if (el.tagName === 'SELECT') {
                window.AdasiSelect?.sync?.(el);
            }
        }
    };

    const buildQueryParams = ({ includeQueueTab = true } = {}) => {
        const params = new URLSearchParams();
        if (!formEl) return params;
        const data = new FormData(formEl);
        for (const [key, rawValue] of data.entries()) {
            const val = String(rawValue ?? '').trim();
            if (!val) continue;
            if (key === 'overpayment_status' && val.toLowerCase() === 'all') continue;
            if (key === 'queue_tab' && (!includeQueueTab || val === 'all')) continue;
            if (key.endsWith('[]')) params.append(key, val);
            else params.set(key, val);
        }
        return params;
    };

    const syncUrlState = () => {
        try {
            const params = buildQueryParams({ includeQueueTab: true });
            const nextQuery = params.toString();
            const nextUrl = nextQuery ? `${window.location.pathname}?${nextQuery}` : window.location.pathname;
            window.history?.replaceState?.(null, '', nextUrl);
        } catch {
            // Ignore history restrictions in embedded frames.
        }
    };

    const notifyGridReload = () => {
        if (!formEl) return;
        formEl.dispatchEvent(new CustomEvent('adasi:filter-bar:change', {
            bubbles: true,
            detail: { reason: 'change' },
        }));
    };

    const syncActiveIndicators = () => {
        const activeTab = getFilterValue('queue_tab') || 'all';
        const tabs = Array.from(workbenchEl.querySelectorAll('[data-workbench-tab]'));
        tabs.forEach((tabEl) => {
            const isSelected = (tabEl.dataset.workbenchTab || 'all') === activeTab;
            tabEl.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            tabEl.setAttribute('tabindex', isSelected ? '0' : '-1');
            tabEl.classList.toggle('is-active', isSelected);
        });

        const overdueTile = workbenchEl.querySelector('[data-workbench-kpi-card="overdue"]');
        if (overdueTile) {
            const isOverdue = getFilterValue('overdue') === '1' || getFilterValue('exception_bucket') === 'overdue';
            overdueTile.setAttribute('aria-pressed', isOverdue ? 'true' : 'false');
            overdueTile.classList.toggle('is-active', isOverdue);
        }
    };

    const toggleChartFilter = (param, value) => {
        if (!param || !value) return;
        const current = getFilterValue(param);
        const next = current === value ? '' : value;
        setFilterValue(param, next);
        if (param === 'exception_bucket' && next === 'overdue') {
            setFilterValue('overdue', '');
        }
        syncUrlState();
        syncActiveIndicators();
        notifyGridReload();
        void refreshSummary();
    };

    const renderDonut = (chartKey, canvasId, donutData, { valueField, filterParam, showTableAmount }) => {
        const canvas = workbenchEl.querySelector(`#${canvasId}`);
        const card = workbenchEl.querySelector(`[data-workbench-donut="${chartKey}"]`);
        if (!card) return;

        const slices = Array.isArray(donutData?.slices) ? donutData.slices : [];
        const centerValEl = card.querySelector('[data-workbench-donut-center]');
        const centerSubEl = card.querySelector('[data-workbench-donut-sub]');
        if (centerValEl) centerValEl.textContent = String(donutData?.center_value ?? '0');
        if (centerSubEl) centerSubEl.textContent = String(donutData?.center_sub ?? '');

        const theme = window.AdasiChart;
        const activeValue = getFilterValue(filterParam);
        renderLegend(card.querySelector('[data-workbench-donut-legend]'), slices, {
            activeParam: filterParam,
            activeValue,
            onToggle: toggleChartFilter,
            theme,
        });
        renderAccessibleTable(card.querySelector('[data-workbench-donut-tbody]'), slices, {
            showAmount: showTableAmount,
            emptyText: i18n.no_data || 'No data',
        });

        const ChartCtor = window.Chart;
        if (!canvas) return;
        if (typeof ChartCtor !== 'function') {
            if (!workbenchEl.dataset.waitingForChartJs && typeof window.AdasiLoadChartJs === 'function') {
                workbenchEl.dataset.waitingForChartJs = 'true';
                window.AdasiLoadChartJs().then((loaded) => {
                    delete workbenchEl.dataset.waitingForChartJs;
                    if (typeof loaded === 'function') renderSummary(currentSummary);
                });
            }
            return;
        }

        const colors = theme?.getColors?.() || {};
        const hasValues = slices.some((s) => Number(s[valueField]) > 0);
        const labels = hasValues ? slices.map((s) => String(s.label || s.key)) : [i18n.no_data || 'No data'];
        const values = hasValues ? slices.map((s) => Math.max(0, Number(s[valueField]) || 0)) : [1];
        const bgColors = hasValues
            ? slices.map((s, idx) => resolveToneColor(s.tone, idx, theme))
            : [colors.outlineVariant || 'rgba(148, 163, 184, 0.35)'];

        const existing = charts.get(chartKey);
        if (existing) {
            existing.data.labels = labels;
            existing.data.datasets[0].data = values;
            existing.data.datasets[0].backgroundColor = bgColors;
            existing.data.datasets[0].borderColor = colors.surface || 'transparent';
            existing.$adasiSlices = hasValues ? slices : [];
            existing.update('none');
            return;
        }

        const instance = new ChartCtor(canvas, {
            type: 'doughnut',
            data: {
                labels,
                datasets: [{
                    data: values,
                    backgroundColor: bgColors,
                    borderColor: colors.surface || 'transparent',
                    borderWidth: hasValues ? 2 : 0,
                    hoverOffset: hasValues ? 4 : 0,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '70%',
                // Only the ring itself is a target; the global index/no-intersect mode would
                // open a tooltip (and toggle a filter) from the empty centre and corners.
                interaction: { mode: 'nearest', intersect: true },
                onClick: (_evt, elements) => {
                    if (!elements?.length) return;
                    const idx = elements[0].index;
                    const targetSlice = instance.$adasiSlices?.[idx];
                    if (targetSlice) {
                        toggleChartFilter(targetSlice.filter_param || filterParam, String(targetSlice.key || ''));
                    }
                },
                plugins: {
                    legend: { display: false },
                    tooltip: theme?.getTooltip ? theme.getTooltip({
                        callbacks: {
                            // The default title repeats the slice name; two short lines also
                            // keep the box inside the narrow donut canvas.
                            title: () => '',
                            label: (ctx) => {
                                const slice = instance.$adasiSlices?.[ctx.dataIndex];
                                if (!slice) return i18n.no_data || 'No data';
                                return showTableAmount
                                    ? [`${slice.label} (${slice.count})`, String(slice.amount_formatted)]
                                    : [String(slice.label), String(slice.count)];
                            },
                        },
                    }) : { enabled: hasValues },
                    adasiA11y: {
                        summary: 'distribution',
                        format: (val) => (theme?.formatNumber ? theme.formatNumber(val) : String(val)),
                    },
                },
            },
        });
        instance.$adasiSlices = hasValues ? slices : [];
        charts.set(chartKey, instance);
    };

    const renderSummary = (summary) => {
        if (!summary || typeof summary !== 'object') return;
        currentSummary = summary;
        const kpis = summary.kpis || {};
        const setKpi = (key, text) => {
            const el = workbenchEl.querySelector(`[data-workbench-kpi="${key}"]`);
            if (el) el.textContent = String(text ?? '');
        };
        setKpi('dpp', kpis.dpp_formatted ?? 'Rp 0');
        setKpi('ppn', kpis.verified_ppn_formatted ?? 'Rp 0');
        setKpi('pph', kpis.withholding_pph_formatted ?? 'Rp 0');
        setKpi('net', kpis.net_payable_formatted ?? 'Rp 0');
        setKpi('overdue_count', String(kpis.overdue_count ?? 0));
        setKpi('overdue_amount', kpis.overdue_amount_formatted ?? 'Rp 0');

        const tabCounts = summary.tab_counts || {};
        Object.entries(tabCounts).forEach(([tabKey, count]) => {
            const badge = workbenchEl.querySelector(`[data-workbench-tab-count="${tabKey}"]`);
            if (badge) badge.textContent = String(count ?? 0);
        });

        renderDonut('status', 'financeStatusDonutChart', summary.status_donut || {}, {
            valueField: 'value',
            filterParam: 'status',
            showTableAmount: true,
        });
        renderDonut('exception', 'financeExceptionDonutChart', summary.exception_donut || {}, {
            valueField: 'count',
            filterParam: 'exception_bucket',
            showTableAmount: false,
        });
        syncActiveIndicators();
    };

    const refreshSummary = async () => {
        if (!summaryUrl) return;
        if (abortController) abortController.abort();
        abortController = new AbortController();
        const params = buildQueryParams({ includeQueueTab: false });
        const query = params.toString();
        const url = query ? `${summaryUrl}?${query}` : summaryUrl;

        workbenchEl.dataset.workbenchLoading = 'true';
        try {
            const res = await fetch(url, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: abortController.signal,
            });
            if (!res.ok) return;
            const payload = await res.json();
            renderSummary(payload);
        } catch (err) {
            if (err?.name !== 'AbortError') {
                window.AdasiDebug?.error?.('Workbench 360 summary refresh failed', err);
            }
        } finally {
            delete workbenchEl.dataset.workbenchLoading;
        }
    };

    // Wire bottom Queue Tabs (click + WAI-ARIA arrow-key navigation).
    const tabs = Array.from(workbenchEl.querySelectorAll('[data-workbench-tab]'));
    const activateTab = (tabKey, { focus = false } = {}) => {
        const input = getHiddenInput('queue_tab');
        if (input) input.value = tabKey === 'all' ? '' : tabKey;
        syncUrlState();
        syncActiveIndicators();
        notifyGridReload();
        if (focus) {
            const target = tabs.find((el) => (el.dataset.workbenchTab || 'all') === tabKey);
            target?.focus?.();
        }
    };

    tabs.forEach((tabEl, index) => {
        tabEl.addEventListener('click', () => {
            activateTab(tabEl.dataset.workbenchTab || 'all');
        });
        tabEl.addEventListener('keydown', (event) => {
            let nextIdx = null;
            if (event.key === 'ArrowRight') nextIdx = (index + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') nextIdx = (index - 1 + tabs.length) % tabs.length;
            else if (event.key === 'Home') nextIdx = 0;
            else if (event.key === 'End') nextIdx = tabs.length - 1;
            if (nextIdx === null) return;
            event.preventDefault();
            activateTab(tabs[nextIdx].dataset.workbenchTab || 'all', { focus: true });
        });
    });

    // Wire Overdue KPI shortcut tile.
    const overdueTile = workbenchEl.querySelector('[data-workbench-kpi-card="overdue"]');
    overdueTile?.addEventListener('click', () => {
        const isActive = getFilterValue('overdue') === '1';
        setFilterValue('overdue', !isActive);
        if (!isActive) setFilterValue('exception_bucket', '');
        syncUrlState();
        syncActiveIndicators();
        notifyGridReload();
        void refreshSummary();
    });

    // Wire Apply Filter and Show All buttons.
    if (formEl) {
        formEl.addEventListener('submit', (event) => {
            event.preventDefault();
            syncUrlState();
            syncActiveIndicators();
            void refreshSummary();
        });

        let inputDebounce = null;
        formEl.addEventListener('change', (event) => {
            if (event.target?.name === 'queue_tab') return;
            syncUrlState();
            syncActiveIndicators();
            void refreshSummary();
        });
        formEl.addEventListener('input', (event) => {
            if (event.target?.name !== 'q') return;
            clearTimeout(inputDebounce);
            inputDebounce = setTimeout(() => {
                syncUrlState();
                void refreshSummary();
            }, 260);
        });
    }

    const showAllBtn = workbenchEl.querySelector('[data-workbench-show-all]');
    showAllBtn?.addEventListener('click', () => {
        if (!formEl) return;
        formEl.querySelectorAll('input, select').forEach((el) => {
            const type = String(el.type || '').toLowerCase();
            if (type === 'checkbox' || type === 'radio') {
                el.checked = false;
            } else if (type !== 'button' && type !== 'submit') {
                el.value = el.getAttribute('data-default-value') ?? '';
            }
            if (el.tagName === 'SELECT') window.AdasiSelect?.sync?.(el);
        });
        formEl.querySelectorAll('[data-ui-browse-hidden-bag]').forEach((bag) => bag.replaceChildren());
        formEl.querySelectorAll('[data-ui-browse-field]').forEach((fieldEl) => {
            if (fieldEl.dataset.lookupMode === 'multi') {
                fieldEl.dataset.lookupMultiValues = '[]';
                fieldEl.dataset.lookupMultiLabels = '{}';
            }
            const disp = fieldEl.querySelector('[data-ui-browse-display]');
            if (disp) {
                disp.removeAttribute('title');
                disp.removeAttribute('data-ui-tooltip');
            }
        });
        formEl.querySelectorAll('[data-ui-browse-clear]').forEach((btn) => { btn.hidden = true; });
        formEl.querySelectorAll('[data-adasi-date-range]').forEach((pickerEl) => {
            pickerEl.dispatchEvent(new CustomEvent('adasi:calendar-reset'));
        });
        syncUrlState();
        syncActiveIndicators();
        notifyGridReload();
        void refreshSummary();
    });

    // Re-color charts on theme or accent change.
    const onThemeChange = () => renderSummary(currentSummary);
    window.addEventListener('adasi:theme-change', onThemeChange);
    window.addEventListener('adasi:accent-change', onThemeChange);

    renderSummary(currentSummary);
}

export function bootWorkbench360(root = document) {
    const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
    scope.querySelectorAll('[data-workbench-360]').forEach((el) => {
        initWorkbenchInstance(el);
    });
}
