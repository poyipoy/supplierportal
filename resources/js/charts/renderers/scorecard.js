import {
    createHatchPattern,
    currentChartColors,
    formatChartNumber,
    hexToRgba,
    prefersReducedMotion,
} from '../../chart-theme.js';

const KPI_COMPONENTS = [
    { key: 'price', weight: 25, weightLabel: '25%' },
    { key: 'quality', weight: 20, weightLabel: '20%' },
    { key: 'delivery', weight: 20, weightLabel: '20%' },
    { key: 'quantity', weight: 15, weightLabel: '15%' },
    { key: 'after_sales', weight: 15, weightLabel: '15%' },
    { key: 'legality', weight: 5, weightLabel: '5%' },
];

const DEFAULT_CAP = 15;
const h2hCache = new Map();

function readI18n(frameEl) {
    try {
        const node = frameEl.closest('[data-scorecard-analytics-root]')?.querySelector('script[data-scorecard-analytics-i18n]')
            || document.querySelector('script[data-scorecard-analytics-i18n]');
        if (node) return JSON.parse(node.textContent || '{}');
    } catch {
        // Ignore malformed inline JSON.
    }
    return {};
}

function t(dict, key, fallback, vars = {}) {
    const template = dict[key] ?? fallback;
    return String(template).replace(/:([a-z_]+)/g, (match, name) => (
        Object.prototype.hasOwnProperty.call(vars, name) ? String(vars[name]) : match
    ));
}

function isSafeLocalUrl(url) {
    if (typeof url !== 'string' || url === '') return false;
    try {
        const parsed = new URL(url, window.location.origin);
        return (parsed.protocol === 'http:' || parsed.protocol === 'https:')
            && parsed.origin === window.location.origin;
    } catch {
        return false;
    }
}

function isEmbeddedWorkspaceFrame() {
    try {
        if (window.self === window.top) return false;
    } catch {
        return true;
    }

    if (window.document?.documentElement?.dataset?.workspaceEmbed === 'true') {
        return true;
    }

    try {
        const params = new URL(window.location.href, window.location.origin).searchParams;
        const embedVal = params.get('_embed');
        return embedVal === '1' || embedVal === 'true';
    } catch {
        return false;
    }
}

function navigateToSupplierDetail(url, label = '') {
    if (!isSafeLocalUrl(url)) return;
    if (typeof window.AdasiDrillNavigate === 'function') {
        void window.AdasiDrillNavigate(url, { label, replaceAtChildDepth: true });
        return;
    }
    if (typeof window.AdasiNavigateUrl === 'function') {
        void window.AdasiNavigateUrl(url, { label });
        return;
    }
    if (isEmbeddedWorkspaceFrame()) {
        const target = new URL(url, window.location.origin);
        if (!target.searchParams.has('_embed')) {
            target.searchParams.set('_embed', '1');
        }
        window.location.assign(target.toString());
        return;
    }
    window.location.assign(url);
}

function truncateLabel(text, max = 28) {
    const clean = String(text || '');
    return clean.length > max ? `${clean.slice(0, max - 1)}...` : clean;
}

function gradeColor(grade, colors) {
    if (grade === 'A') return colors.ok;
    if (grade === 'C') return colors.ng;
    return colors.series[0] || colors.primary;
}

function setPlotHeight(canvas, px) {
    const plot = canvas?.closest?.('[data-adasi-chart-plot]');
    if (plot) {
        plot.style.height = `${px}px`;
    }
}

function renderWarnings(frameEl, warnings) {
    const el = frameEl.querySelector('[data-adasi-chart-warnings]');
    if (!el) return;
    el.replaceChildren();
    const list = Array.isArray(warnings) ? warnings : [];
    if (list.length === 0) {
        el.hidden = true;
        return;
    }
    el.hidden = false;
    list.forEach((item) => {
        const p = document.createElement('p');
        p.className = 'tw:m-0';
        p.textContent = String(item?.message || '');
        el.appendChild(p);
    });
}

function populateTableBody(frameEl, rows, buildCells) {
    const tbody = frameEl.querySelector('[data-adasi-chart-table-body]');
    if (!tbody) return;
    const frag = document.createDocumentFragment();
    rows.forEach((row) => {
        const tr = document.createElement('tr');
        buildCells(row).forEach((cell, idx) => {
            const el = document.createElement(idx === 0 ? 'th' : 'td');
            if (idx === 0) el.setAttribute('scope', 'row');
            if (cell && typeof cell === 'object' && cell.href && isSafeLocalUrl(cell.href)) {
                const a = document.createElement('a');
                a.href = cell.href;
                a.className = 'tw:text-primary tw:underline tw:underline-offset-2';
                a.textContent = String(cell.text ?? '');
                el.appendChild(a);
            } else {
                el.textContent = String(cell ?? '-');
            }
            tr.appendChild(el);
        });
        frag.appendChild(tr);
    });
    tbody.replaceChildren(frag);
}

function createLegendPill(swatchClass, labelText, swatchStyle = null) {
    const item = document.createElement('span');
    item.className = 'ui-chart-aa__legend-item';
    const swatch = document.createElement('span');
    swatch.className = swatchClass;
    swatch.setAttribute('aria-hidden', 'true');
    if (swatchStyle) Object.assign(swatch.style, swatchStyle);
    const label = document.createElement('span');
    label.textContent = labelText;
    item.append(swatch, label);
    return item;
}

function getMotionConfig() {
    return prefersReducedMotion() ? false : { duration: 150, easing: 'easeOutCubic' };
}

function resolveComponents(dict) {
    return KPI_COMPONENTS.map((c) => ({
        ...c,
        label: dict[`kpi_${c.key}`] || c.key,
    }));
}

/**
 * C1: Horizontal Ranked Score Bar <-> 6-KPI Tonal Stacked Breakdown.
 */
async function renderScorecardRanked({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const allRows = Array.isArray(payload?.data?.ranked_bars) ? payload.data.ranked_bars : [];
    const scope = payload?.meta?.scope || {};
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = t(dict, 'scope_summary', ':visible of :total suppliers (:rated rated)', {
            visible: scope.visible_count ?? allRows.length,
            total: scope.total_suppliers ?? allRows.length,
            rated: scope.rated_count ?? allRows.length,
        });
    }
    renderWarnings(frameEl, payload?.warnings?.filter((w) => w.code === 'low_sample_hatched') || []);

    if (allRows.length === 0) {
        return { empty: true };
    }

    const mode = frameEl.dataset.scorecardMode || 'ranked';
    const showAll = frameEl.dataset.scorecardShowAll === 'true';
    const visibleRows = showAll ? allRows : allRows.slice(0, DEFAULT_CAP);
    const colors = currentChartColors();
    const components = resolveComponents(dict);

    // Wire toolbar controls once per frame mount.
    if (frameEl.dataset.scorecardRankedBound !== 'true') {
        frameEl.dataset.scorecardRankedBound = 'true';
        frameEl.addEventListener('click', (event) => {
            const modeBtn = event.target instanceof Element ? event.target.closest('[data-scorecard-mode]') : null;
            if (modeBtn && frameEl.contains(modeBtn)) {
                frameEl.dataset.scorecardMode = modeBtn.dataset.scorecardMode || 'ranked';
                frameEl.querySelectorAll('[data-scorecard-mode]').forEach((btn) => {
                    btn.setAttribute('aria-pressed', btn === modeBtn ? 'true' : 'false');
                });
                frameEl.dispatchEvent(new CustomEvent('adasi:chart:reload'));
                return;
            }
            const capBtn = event.target instanceof Element ? event.target.closest('[data-scorecard-cap]') : null;
            if (capBtn && frameEl.contains(capBtn)) {
                const nextAll = frameEl.dataset.scorecardShowAll !== 'true';
                frameEl.dataset.scorecardShowAll = nextAll ? 'true' : 'false';
                capBtn.setAttribute('aria-pressed', nextAll ? 'true' : 'false');
                frameEl.dispatchEvent(new CustomEvent('adasi:chart:reload'));
            }
        });
    }

    const capBtn = frameEl.querySelector('[data-scorecard-cap]');
    if (capBtn) {
        capBtn.hidden = allRows.length <= DEFAULT_CAP;
        capBtn.textContent = showAll
            ? t(dict, 'show_top_15', 'Top 15')
            : t(dict, 'show_all', 'Show all (:count)', { count: allRows.length });
    }

    setPlotHeight(canvas, Math.max(240, visibleRows.length * 32 + 56));

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');
    let datasets;
    let exportLegend = [];

    if (mode === 'stacked') {
        datasets = kit.buildTonalStackDatasets(visibleRows, components, {
            colors: {
                ok: colors.ok,
                ng: colors.ng,
                series1: colors.series[0],
                primary: colors.primary,
                surface: colors.surface,
            },
            hatch: (base) => createHatchPattern(base, 1, colors.surface),
        });
        if (legendEl) {
            legendEl.hidden = false;
            kit.renderGrayscaleLegend(legendEl, components);
            if (visibleRows.some((r) => r.is_low_sample || r.is_normalized)) {
                legendEl.appendChild(createLegendPill(
                    'ui-chart-aa__legend-hatch',
                    t(dict, 'low_sample_hatched', 'Fewer than :min POs or adjusted weight', { min: scope.min_low_sample ?? 3 }),
                ));
            }
        }
        exportLegend = components.map((c, idx) => ({
            label: `${c.label} (${c.weightLabel})`,
            color: getComputedStyle(document.documentElement).getPropertyValue(`--md-chart-tone-gray-${Math.min(6, idx + 1)}`).trim() || '#555',
        }));
    } else {
        datasets = [{
            label: t(dict, 'col_total', 'Total'),
            data: visibleRows.map((r) => Number(r.total_score)),
            backgroundColor: visibleRows.map((r) => {
                const base = gradeColor(r.grade, colors);
                return (r.is_low_sample || r.is_normalized)
                    ? createHatchPattern(base, 1, colors.surface)
                    : base;
            }),
            borderColor: colors.surface,
            borderWidth: 0,
            borderRadius: { topRight: 3, bottomRight: 3 },
            borderSkipped: false,
            maxBarThickness: 22,
        }];
        if (legendEl) {
            legendEl.hidden = false;
            legendEl.replaceChildren(
                createLegendPill('ui-chart-aa__legend-dot', 'Grade A', { backgroundColor: colors.ok }),
                createLegendPill('ui-chart-aa__legend-dot', 'Grade B', { backgroundColor: colors.series[0] }),
                createLegendPill('ui-chart-aa__legend-dot', 'Grade C', { backgroundColor: colors.ng }),
            );
            if (visibleRows.some((r) => r.is_low_sample || r.is_normalized)) {
                legendEl.appendChild(createLegendPill(
                    'ui-chart-aa__legend-hatch',
                    t(dict, 'low_sample_hatched', 'Fewer than :min POs or adjusted weight', { min: scope.min_low_sample ?? 3 }),
                ));
            }
        }
        exportLegend = [
            { label: 'Grade A', color: colors.ok },
            { label: 'Grade B', color: colors.series[0] },
            { label: 'Grade C', color: colors.ng },
        ];
    }

    const totals = visibleRows.map((r) => Number(r.total_score));
    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: visibleRows.map((r) => truncateLabel(r.supplier_name, 28)),
            datasets,
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: getMotionConfig(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            layout: { padding: { right: 44 } },
            onClick: (_event, elements) => {
                const hit = elements?.[0];
                if (!hit) return;
                const row = visibleRows[hit.index];
                if (row && isSafeLocalUrl(row.detail_url)) {
                    navigateToSupplierDetail(row.detail_url, row.supplier_name);
                }
            },
            scales: {
                x: {
                    stacked: mode === 'stacked',
                    min: 0,
                    max: 100,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, stepSize: 20 },
                },
                y: {
                    stacked: mode === 'stacked',
                    border: { display: false },
                    grid: { display: false },
                    ticks: { color: colors.onSurface, autoSkip: false },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    mode: 'index',
                    axis: 'y',
                    intersect: false,
                    callbacks: {
                        title: (items) => {
                            const idx = items?.[0]?.dataIndex ?? -1;
                            const row = visibleRows[idx];
                            return row ? `${row.supplier_name} (Grade ${row.grade}, ${row.po_count} POs)` : '';
                        },
                        footer: (items) => {
                            const idx = items?.[0]?.dataIndex ?? -1;
                            const row = visibleRows[idx];
                            if (!row) return '';
                            const flags = [];
                            if (row.is_low_sample) flags.push(t(dict, 'flag_low_po', 'Under :min POs (:count)', { count: row.po_count, min: scope.min_low_sample ?? 3 }));
                            if (row.is_normalized) flags.push(t(dict, 'flag_adjusted_weights', 'Adjusted weights'));
                            return flags.join(' | ');
                        },
                    },
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'bar-values',
                    totals,
                    format: (v) => formatChartNumber(Number(v).toFixed(1)),
                },
            },
        },
        plugins: [kit.plugins.adasiDirectLabels],
    });

    populateTableBody(frameEl, allRows, (row) => [
        { text: row.supplier_name, href: row.detail_url },
        row.grade,
        formatChartNumber(row.total_score),
        row.po_count,
        ...KPI_COMPONENTS.map((c) => (row.raw_kpis?.[c.key] !== null && row.raw_kpis?.[c.key] !== undefined
            ? formatChartNumber(row.raw_kpis[c.key])
            : '-')),
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || payload?.title || 'Scorecard Ranking',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'import-scorecard-ranking',
            legendItems: exportLegend,
        }),
        csvData: () => ({
            columns: ['Supplier', 'Grade', 'Total Score', 'PO Count', 'Low Volume', ...components.map((c) => `${c.label} (${c.weightLabel})`)],
            rows: allRows.map((row) => [
                row.supplier_name,
                row.grade,
                row.total_score,
                row.po_count,
                row.is_low_sample ? 'Yes' : 'No',
                ...KPI_COMPONENTS.map((c) => row.weighted_kpis?.[c.key] ?? ''),
            ]),
        }),
    };
}

/**
 * C3: Horizontal Average Delivery Time Bar (sorted fastest average first + SLA 60d/90d guides).
 */
async function renderScorecardDelivery({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const allRows = Array.isArray(payload?.data?.delivery_averages) ? payload.data.delivery_averages : [];
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = `${allRows.length} ${t(dict, 'col_supplier', 'Supplier')}`;
    }

    if (allRows.length === 0) {
        return { empty: true };
    }

    if (frameEl.dataset.scorecardDeliveryBound !== 'true') {
        frameEl.dataset.scorecardDeliveryBound = 'true';
        frameEl.addEventListener('click', (event) => {
            const capBtn = event.target instanceof Element ? event.target.closest('[data-scorecard-delivery-cap]') : null;
            if (!capBtn || !frameEl.contains(capBtn)) return;
            const nextAll = frameEl.dataset.scorecardDeliveryShowAll !== 'true';
            frameEl.dataset.scorecardDeliveryShowAll = nextAll ? 'true' : 'false';
            capBtn.setAttribute('aria-pressed', nextAll ? 'true' : 'false');
            frameEl.dispatchEvent(new CustomEvent('adasi:chart:reload'));
        });
    }

    const showAll = frameEl.dataset.scorecardDeliveryShowAll === 'true';
    const visible = showAll ? allRows : allRows.slice(0, DEFAULT_CAP);
    const capBtn = frameEl.querySelector('[data-scorecard-delivery-cap]');
    if (capBtn) {
        capBtn.hidden = allRows.length <= DEFAULT_CAP;
        capBtn.textContent = showAll
            ? t(dict, 'show_top_15', 'Top 15')
            : t(dict, 'show_all', 'Show all (:count)', { count: allRows.length });
    }

    const colors = currentChartColors();
    const seriesPrimary = colors.series[0] || colors.primary;
    setPlotHeight(canvas, Math.max(240, visible.length * 32 + 56));

    const values = visible.map((r) => Number(r.avg_days));
    const maxVal = Math.max(95, ...values);
    const fmtDays = (v) => t(dict, 'days_unit', ':value d', { value: formatChartNumber(Number(v).toFixed(1)) });
    const slaBandColor = (days) => {
        if (days <= 60) return colors.ok;
        if (days <= 90) return seriesPrimary;
        return colors.ng;
    };

    const bandOnTime = t(dict, 'sla_band_on_time', 'Up to 60 days');
    const bandWatch = t(dict, 'sla_band_watch', '61 to 90 days');
    const bandLate = t(dict, 'sla_band_late', 'Over 90 days');

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');
    if (legendEl) {
        legendEl.hidden = false;
        legendEl.replaceChildren(
            createLegendPill('ui-chart-aa__legend-dot', bandOnTime, { backgroundColor: colors.ok }),
            createLegendPill('ui-chart-aa__legend-dot', bandWatch, { backgroundColor: seriesPrimary }),
            createLegendPill('ui-chart-aa__legend-dot', bandLate, { backgroundColor: colors.ng }),
        );
    }

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: visible.map((r) => `${truncateLabel(r.supplier_name, 24)} (${r.sample_n})`),
            datasets: [{
                label: t(dict, 'col_average', 'Average (d)'),
                data: values,
                backgroundColor: values.map((v) => slaBandColor(v)),
                borderColor: colors.surface,
                borderWidth: 0,
                borderRadius: { topRight: 3, bottomRight: 3 },
                borderSkipped: false,
                maxBarThickness: 22,
            }],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: getMotionConfig(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            layout: { padding: { right: 56 } },
            onClick: (_event, elements) => {
                const hit = elements?.[0];
                if (!hit) return;
                const row = visible[hit.index];
                if (row && isSafeLocalUrl(row.detail_url)) {
                    navigateToSupplierDetail(row.detail_url, row.supplier_name);
                }
            },
            scales: {
                x: {
                    min: 0,
                    suggestedMax: Math.ceil(maxVal / 10) * 10,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: {
                        color: colors.onSurfaceVariant,
                        callback: (v) => t(dict, 'days_unit', ':value d', { value: formatChartNumber(v) }),
                    },
                },
                y: {
                    border: { display: false },
                    grid: { display: false },
                    ticks: { color: colors.onSurface, autoSkip: false },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    mode: 'index',
                    axis: 'y',
                    intersect: false,
                    callbacks: {
                        title: (items) => {
                            const row = visible[items?.[0]?.dataIndex ?? -1];
                            if (!row) return '';
                            return `${row.supplier_name} (${formatChartNumber(row.sample_n)} ${t(dict, 'tooltip_shipments', 'shipments')})`;
                        },
                        label: (item) => {
                            const row = visible[item.dataIndex];
                            if (!row) return '';
                            return `${t(dict, 'tooltip_average', 'Average')}: ${fmtDays(row.avg_days)} | ${t(dict, 'tooltip_fastest', 'Fastest')}: ${fmtDays(row.min_days)} | ${t(dict, 'tooltip_slowest', 'Slowest')}: ${fmtDays(row.max_days)}`;
                        },
                    },
                },
                adasiReferenceLines: {
                    enabled: true,
                    lines: [
                        { value: 60, label: t(dict, 'sla_60d', '60d SLA') },
                        { value: 90, label: t(dict, 'sla_90d', '90d SLA') },
                    ],
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'bar-values',
                    totals: values,
                    format: (v) => fmtDays(v),
                },
            },
        },
        plugins: [kit.plugins.adasiReferenceLines, kit.plugins.adasiDirectLabels],
    });

    populateTableBody(frameEl, allRows, (row) => [
        { text: row.supplier_name, href: row.detail_url },
        formatChartNumber(row.sample_n),
        formatChartNumber(row.avg_days),
        formatChartNumber(row.min_days),
        formatChartNumber(row.max_days),
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Average Delivery Time',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'import-scorecard-delivery-time',
            legendItems: [
                { label: bandOnTime, color: colors.ok },
                { label: bandWatch, color: seriesPrimary },
                { label: bandLate, color: colors.ng },
            ],
        }),
        csvData: () => ({
            columns: ['Supplier', 'Shipments', 'Average (d)', 'Fastest (d)', 'Slowest (d)'],
            rows: allRows.map((r) => [r.supplier_name, r.sample_n, r.avg_days, r.min_days, r.max_days]),
        }),
    };
}

/**
 * C8a: Sortable KPI Percentile Heatmap Matrix (pure accessible DOM table, zero canvas).
 */
async function renderScorecardHeatmap({ frameEl, payload, kit }) {
    const dict = readI18n(frameEl);
    const rows = Array.isArray(payload?.data?.ranked_bars) ? [...payload.data.ranked_bars] : [];
    const host = frameEl.querySelector('[data-adasi-chart-custom]');
    if (!host || rows.length === 0) {
        return { empty: true };
    }

    const components = resolveComponents(dict);
    let sortKey = frameEl.dataset.heatmapSortKey || 'total';
    let sortDir = frameEl.dataset.heatmapSortDir || 'desc';

    const valueFor = (row, key) => {
        if (key === 'supplier') return String(row.supplier_name || '').toLowerCase();
        if (key === 'total') return Number(row.total_score ?? -1);
        if (key === 'pos') return Number(row.po_count ?? -1);
        const val = row.raw_kpis?.[key];
        return val === null || val === undefined ? -1 : Number(val);
    };

    const drawTable = async (restoreFocusKey = null) => {
        const sorted = [...rows].sort((a, b) => {
            const va = valueFor(a, sortKey);
            const vb = valueFor(b, sortKey);
            if (typeof va === 'string' && typeof vb === 'string') {
                return sortDir === 'asc' ? va.localeCompare(vb) : vb.localeCompare(va);
            }
            return sortDir === 'asc' ? va - vb : vb - va;
        });

        const wrap = document.createElement('div');
        wrap.className = 'ui-chart-table-wrap';
        wrap.tabIndex = 0;
        wrap.setAttribute('role', 'region');
        wrap.setAttribute('aria-label', frameEl.dataset.chartTitle || 'KPI Score Matrix');

        const table = document.createElement('table');
        const thead = document.createElement('thead');
        const headTr = document.createElement('tr');

        const cols = [
            { key: 'supplier', label: t(dict, 'col_supplier', 'Supplier'), align: 'left' },
            { key: 'total', label: t(dict, 'col_total', 'Total'), align: 'right' },
            ...components.map((c) => ({ key: c.key, label: `${c.label} (${c.weightLabel})`, align: 'right' })),
            { key: 'pos', label: t(dict, 'col_pos', 'POs'), align: 'right' },
        ];

        cols.forEach((col) => {
            const th = document.createElement('th');
            th.scope = 'col';
            if (col.align === 'right') th.className = 'tw:text-end';
            const isSorted = sortKey === col.key;
            th.setAttribute('aria-sort', isSorted ? (sortDir === 'asc' ? 'ascending' : 'descending') : 'none');

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ui-chart-aa__sort-btn';
            btn.dataset.heatmapSort = col.key;
            btn.textContent = isSorted ? `${col.label} ${sortDir === 'asc' ? '^' : 'v'}` : col.label;
            btn.addEventListener('click', () => {
                if (sortKey === col.key) {
                    sortDir = sortDir === 'desc' ? 'asc' : 'desc';
                } else {
                    sortKey = col.key;
                    sortDir = col.key === 'supplier' ? 'asc' : 'desc';
                }
                frameEl.dataset.heatmapSortKey = sortKey;
                frameEl.dataset.heatmapSortDir = sortDir;
                void drawTable(col.key);
            });
            th.appendChild(btn);
            headTr.appendChild(th);
        });
        thead.appendChild(headTr);

        const tbody = document.createElement('tbody');
        for (let i = 0; i < sorted.length; i += 1) {
            if (i > 0 && i % 50 === 0) await kit.yieldToMain();
            const row = sorted[i];
            const tr = document.createElement('tr');

            const nameTh = document.createElement('th');
            nameTh.scope = 'row';
            if (isSafeLocalUrl(row.detail_url)) {
                const a = document.createElement('a');
                a.href = row.detail_url;
                a.className = 'tw:text-primary tw:underline tw:underline-offset-2';
                a.textContent = row.supplier_name;
                nameTh.appendChild(a);
            } else {
                nameTh.textContent = row.supplier_name;
            }
            tr.appendChild(nameTh);

            const totalTd = document.createElement('td');
            totalTd.className = 'tw:text-end tw:font-semibold ui-tabular-nums';
            if (row.heat_buckets?.total) totalTd.dataset.heat = String(row.heat_buckets.total);
            totalTd.textContent = `${formatChartNumber(row.total_score)} (${row.grade})`;
            tr.appendChild(totalTd);

            components.forEach((c) => {
                const td = document.createElement('td');
                td.className = 'tw:text-end ui-tabular-nums';
                const val = row.raw_kpis?.[c.key];
                const bucket = row.heat_buckets?.[c.key];
                if (bucket) td.dataset.heat = String(bucket);
                td.textContent = val !== null && val !== undefined ? formatChartNumber(val) : '-';
                tr.appendChild(td);
            });

            const poTd = document.createElement('td');
            poTd.className = 'tw:text-end ui-tabular-nums';
            poTd.textContent = String(row.po_count ?? 0);
            tr.appendChild(poTd);

            tbody.appendChild(tr);
        }

        table.append(thead, tbody);
        wrap.appendChild(table);
        host.replaceChildren(wrap);
        if (restoreFocusKey) {
            host.querySelector(`[data-heatmap-sort="${CSS.escape(restoreFocusKey)}"]`)?.focus?.();
        }
    };

    await drawTable();

    return {
        chart: null,
        csvData: () => ({
            columns: ['Supplier', 'Grade', 'Total', ...components.map((c) => c.label), 'POs'],
            rows: rows.map((row) => [
                row.supplier_name,
                row.grade,
                row.total_score,
                ...components.map((c) => row.raw_kpis?.[c.key] ?? ''),
                row.po_count,
            ]),
        }),
    };
}

/**
 * Detail C1-own: Single-Supplier 6-KPI Weighted Contribution Bar (Internal & External own-only).
 */
async function renderScorecardDetailKpi({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const kpis = Array.isArray(payload?.data?.kpi_breakdown) ? payload.data.kpi_breakdown : [];
    if (kpis.length === 0) return { empty: true };

    const colors = currentChartColors();
    const baseHue = gradeColor(payload?.data?.summary?.grade, colors);
    const alphas = [1.0, 0.85, 0.72, 0.60, 0.48, 0.36];

    setPlotHeight(canvas, 232);

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: kpis.map((k) => `${k.label} (${k.weight}%)`),
            datasets: [
                {
                    label: 'Weighted Score',
                    data: kpis.map((k) => (k.is_available ? Number(k.weighted_score) : 0)),
                    backgroundColor: kpis.map((k, idx) => (k.is_available
                        ? hexToRgba(baseHue, alphas[idx % alphas.length])
                        : createHatchPattern(colors.onSurfaceVariant, 1, colors.surface))),
                    borderRadius: { topRight: 3, bottomRight: 3 },
                    borderSkipped: false,
                    maxBarThickness: 22,
                },
            ],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: getMotionConfig(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            layout: { padding: { right: 56 } },
            scales: {
                x: {
                    min: 0,
                    max: 25,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, stepSize: 5 },
                },
                y: {
                    border: { display: false },
                    grid: { display: false },
                    ticks: { color: colors.onSurface, autoSkip: false },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (item) => {
                            const k = kpis[item.dataIndex];
                            if (!k?.is_available) return t(dict, 'weight_adjusted', 'N/A (weight adjusted)');
                            return `Weighted: ${k.weighted_score} / ${k.weight} (Raw: ${k.raw_score})`;
                        },
                    },
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'bar-values',
                    totals: kpis.map((k) => (k.is_available ? Number(k.weighted_score) : 0)),
                    format: (v, idx) => {
                        const k = kpis[idx];
                        return k?.is_available ? `${Number(v).toFixed(1)} / ${k.weight}` : 'N/A';
                    },
                },
            },
        },
        plugins: [kit.plugins.adasiDirectLabels],
    });

    populateTableBody(frameEl, kpis, (k) => [
        k.label,
        `${k.weight}%`,
        k.is_available ? formatChartNumber(k.raw_score) : 'N/A',
        k.is_available ? formatChartNumber(k.weighted_score) : 'N/A',
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Weighted KPI Contribution',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: `${payload?.data?.summary?.po_count ?? 0} POs`,
            filename: frameEl.dataset.exportFilename || 'supplier-kpi-contribution',
        }),
        csvData: () => ({
            columns: ['KPI', 'Weight (%)', 'Raw Score', 'Weighted Score', 'Available'],
            rows: kpis.map((k) => [k.label, k.weight, k.raw_score ?? '', k.weighted_score, k.is_available ? 'Yes' : 'No']),
        }),
    };
}

/**
 * C4: Single-Supplier Monthly Operational Trend (Single-Axis toggle: Defect Rate % | Average Delivery Days).
 */
async function renderScorecardDetailTrend({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const months = Array.isArray(payload?.data?.monthly_trend) ? payload.data.monthly_trend : [];

    if (frameEl.dataset.scorecardTrendBound !== 'true') {
        frameEl.dataset.scorecardTrendBound = 'true';
        frameEl.addEventListener('click', (event) => {
            const btn = event.target instanceof Element ? event.target.closest('[data-detail-trend-metric]') : null;
            if (!btn || !frameEl.contains(btn)) return;
            frameEl.dataset.detailTrendMetric = btn.dataset.detailTrendMetric;
            frameEl.querySelectorAll('[data-detail-trend-metric]').forEach((b) => {
                b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
            });
            frameEl.dispatchEvent(new CustomEvent('adasi:chart:reload'));
        });
    }

    const metric = frameEl.dataset.detailTrendMetric || 'defect_rate_pct';
    const hasAnyValue = months.some((m) => m[metric] !== null && m[metric] !== undefined);
    if (months.length === 0 || !hasAnyValue) {
        return { empty: true };
    }

    const colors = currentChartColors();
    const isDefect = metric === 'defect_rate_pct';
    const stroke = isDefect ? colors.ng : colors.series[0];
    const seriesLabel = isDefect
        ? t(dict, 'metric_defect_rate', 'Defect Rate (%)')
        : t(dict, 'metric_delivery_days', 'Delivery Days');
    const seriesValues = months.map((m) => (m[metric] === null ? null : Number(m[metric])));
    const finiteValues = seriesValues.filter((v) => v !== null && Number.isFinite(v));
    const maxVal = finiteValues.length > 0 ? Math.max(...finiteValues) : 0;

    const chart = new Chart(canvas, {
        type: 'line',
        data: {
            labels: months.map((m) => m.label),
            datasets: [{
                label: seriesLabel,
                data: seriesValues,
                borderColor: stroke,
                backgroundColor: hexToRgba(stroke, 0.1),
                borderWidth: 2,
                pointRadius: 4,
                pointHoverRadius: 6,
                pointBackgroundColor: stroke,
                pointBorderColor: colors.surface,
                pointBorderWidth: 1.5,
                spanGaps: true,
                tension: 0,
                clip: false,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: getMotionConfig(),
            layout: { padding: { top: 10, right: 12, bottom: 4 } },
            scales: {
                x: {
                    offset: true,
                    border: { display: false },
                    grid: { display: false },
                    ticks: { color: colors.onSurfaceVariant, padding: 10 },
                },
                y: {
                    min: 0,
                    suggestedMax: maxVal === 0 ? (isDefect ? 5 : 10) : undefined,
                    grace: maxVal > 0 ? '10%' : 0,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: {
                        color: colors.onSurfaceVariant,
                        padding: 6,
                        callback: (v) => (isDefect ? `${formatChartNumber(v)}%` : t(dict, 'days_unit', ':value d', { value: formatChartNumber(v) })),
                    },
                },
            },
            plugins: {
                legend: { display: false },
                adasiCrosshairXY: {
                    enabled: true,
                    formatX: (v) => months[Math.round(v)]?.label || '',
                    formatY: (v) => (isDefect ? `${Number(v).toFixed(1)}%` : t(dict, 'days_unit', ':value d', { value: formatChartNumber(Number(v).toFixed(1)) })),
                },
            },
        },
        plugins: [kit.plugins.adasiCrosshairXY],
    });

    populateTableBody(frameEl, months, (m) => [
        m.label,
        m.defect_rate_pct !== null ? `${formatChartNumber(m.defect_rate_pct)}%` : '-',
        m.avg_delivery_days !== null ? formatChartNumber(m.avg_delivery_days) : '-',
        m.shipment_count ?? 0,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: `${frameEl.dataset.chartTitle || 'Monthly Operational Trend'} (${seriesLabel})`,
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            filename: frameEl.dataset.exportFilename || 'supplier-monthly-trend',
            legendItems: [{ label: seriesLabel, color: stroke }],
        }),
        csvData: () => ({
            columns: ['Month', 'Defect Rate (%)', 'Average Delivery Days', 'Shipments'],
            rows: months.map((m) => [m.month, m.defect_rate_pct ?? '', m.avg_delivery_days ?? '', m.shipment_count]),
        }),
    };
}

/**
 * C5: Head-to-Head Diverging Bar (Supplier A minus Supplier B) + lazy unweighted Radar (2-3 max).
 */
async function renderScorecardHeadToHead({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const ranked = Array.isArray(payload?.data?.ranked_bars) ? payload.data.ranked_bars : [];
    const selA = frameEl.querySelector('[data-h2h-select="a"]');
    const selB = frameEl.querySelector('[data-h2h-select="b"]');
    const selC = frameEl.querySelector('[data-h2h-select="c"]');
    const h2hEndpoint = frameEl.dataset.h2hEndpoint || '';

    if (ranked.length < 2) {
        return { empty: true };
    }

    const populateSelect = (selectEl, includeNone = false) => {
        if (!selectEl) return;
        const desiredLen = ranked.length + (includeNone ? 1 : 0);
        if (selectEl.options.length === desiredLen) return;
        const frag = document.createDocumentFragment();
        if (includeNone) {
            const noneOpt = document.createElement('option');
            noneOpt.value = '';
            noneOpt.textContent = t(dict, 'h2h_none_option', 'None');
            frag.appendChild(noneOpt);
        }
        ranked.forEach((row) => {
            const opt = document.createElement('option');
            opt.value = row.supplier_hashid;
            opt.textContent = `${row.supplier_name} (${formatChartNumber(row.total_score)})`;
            frag.appendChild(opt);
        });
        selectEl.replaceChildren(frag);
    };

    populateSelect(selA, false);
    populateSelect(selB, false);
    populateSelect(selC, true);

    if (selA && !selA.value) selA.value = ranked[0].supplier_hashid;
    if (selB && (!selB.value || selB.value === selA?.value)) {
        const distinct = ranked.find((r) => r.supplier_hashid !== selA?.value);
        if (distinct) selB.value = distinct.supplier_hashid;
    }

    if (frameEl.dataset.h2hBound !== 'true') {
        frameEl.dataset.h2hBound = 'true';
        const onPickChange = () => frameEl.dispatchEvent(new CustomEvent('adasi:chart:reload'));
        selA?.addEventListener('change', onPickChange);
        selB?.addEventListener('change', onPickChange);
        selC?.addEventListener('change', onPickChange);
        frameEl.addEventListener('click', (event) => {
            const modeBtn = event.target instanceof Element ? event.target.closest('[data-h2h-mode]') : null;
            if (!modeBtn || !frameEl.contains(modeBtn)) return;
            frameEl.dataset.h2hMode = modeBtn.dataset.h2hMode || 'diverging';
            frameEl.querySelectorAll('[data-h2h-mode]').forEach((b) => {
                b.setAttribute('aria-pressed', b === modeBtn ? 'true' : 'false');
            });
            frameEl.dispatchEvent(new CustomEvent('adasi:chart:reload'));
        });
    }

    const picked = [...new Set([selA?.value, selB?.value, selC?.value].filter(Boolean))].slice(0, 3);
    if (picked.length < 2) return { empty: true };

    // Fetch authoritative head-to-head deltas from backend endpoint (cached per vendor tuple for instant mode toggle).
    let h2hData = null;
    if (h2hEndpoint) {
        const cacheKey = `${h2hEndpoint}|${picked.join(',')}`;
        if (h2hCache.has(cacheKey)) {
            h2hData = h2hCache.get(cacheKey);
        } else {
            const url = new URL(h2hEndpoint, window.location.origin);
            picked.forEach((h) => url.searchParams.append('vendors[]', h));
            const res = await fetch(url.toString(), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (res.ok) {
                h2hData = await res.json();
                h2hCache.set(cacheKey, h2hData);
            }
        }
    }

    const suppliers = Array.isArray(h2hData?.data?.suppliers) ? h2hData.data.suppliers : [];
    const deltas = Array.isArray(h2hData?.data?.diverging_deltas) ? h2hData.data.diverging_deltas : [];
    if (suppliers.length < 2 || deltas.length === 0) return { empty: true };

    const mode = frameEl.dataset.h2hMode || 'diverging';
    const colors = currentChartColors();
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = suppliers.map((s) => s.supplier_name).join(' vs ');
    }

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');

    const setTableHeaders = (labels) => {
        const theadRow = frameEl.querySelector('dialog[data-adasi-chart-table-dialog] thead tr')
            || frameEl.querySelector('table thead tr');
        if (!theadRow || typeof document === 'undefined') return;
        theadRow.replaceChildren(...labels.map((label) => {
            const th = document.createElement('th');
            th.scope = 'col';
            th.textContent = String(label ?? '');
            return th;
        }));
    };

    if (mode === 'radar') {
        await kit.ensureRadarController();
        setPlotHeight(canvas, 310);

        const radarSuppliers = suppliers.slice(0, 3);
        const palette = [colors.series[0], colors.ok, colors.warning];
        const datasets = radarSuppliers.map((sup, idx) => ({
            label: sup.supplier_name,
            data: KPI_COMPONENTS.map((c) => Number(sup.raw_kpis?.[c.key] ?? 0)),
            borderColor: palette[idx % palette.length],
            backgroundColor: hexToRgba(palette[idx % palette.length], 0.14),
            borderWidth: 2,
            pointRadius: 3.5,
            pointBackgroundColor: palette[idx % palette.length],
        }));

        if (legendEl) {
            legendEl.hidden = false;
            legendEl.replaceChildren(...datasets.map((ds) => (
                createLegendPill('ui-chart-aa__legend-dot', ds.label, { backgroundColor: ds.borderColor })
            )));
        }

        const chart = new Chart(canvas, {
            type: 'radar',
            data: {
                labels: deltas.map((d) => d.label),
                datasets,
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: getMotionConfig(),
                scales: {
                    r: {
                        min: 0,
                        max: 100,
                        ticks: { stepSize: 20, color: colors.onSurfaceVariant, backdropColor: 'transparent' },
                        grid: { color: colors.gridLine },
                        angleLines: { color: colors.gridLine },
                        pointLabels: { color: colors.onSurface, font: { size: 11, weight: '600' } },
                    },
                },
                plugins: { legend: { display: false } },
            },
        });

        setTableHeaders(['KPI', ...radarSuppliers.map((s) => s.supplier_name)]);
        populateTableBody(frameEl, deltas, (d) => [
            d.label,
            ...radarSuppliers.map((sup) => {
                const val = sup.raw_kpis?.[d.key];
                return val !== null && val !== undefined ? formatChartNumber(val) : '-';
            }),
        ]);

        return {
            chart,
            exportMeta: () => ({
                title: frameEl.dataset.chartTitle || 'Head-to-Head Comparison',
                subtitle: radarSuppliers.map((s) => s.supplier_name).join(' vs '),
                formulaVersion: h2hData?.meta?.formula_version || '',
                filename: 'import-scorecard-head-to-head-radar',
            }),
            csvData: () => ({
                columns: ['KPI', ...radarSuppliers.map((s) => s.supplier_name)],
                rows: deltas.map((d) => [d.label, ...radarSuppliers.map((s) => s.raw_kpis?.[d.key] ?? '')]),
            }),
        };
    }

    // Default: Center-Zero Diverging Bar (Supplier A minus Supplier B).
    setPlotHeight(canvas, 252);
    const supA = suppliers[0];
    const supB = suppliers[1];
    const values = deltas.map((d) => Number(d.delta ?? 0));
    const maxAbs = Math.max(20, ...values.map((v) => Math.abs(v)));
    const axisBound = Math.min(100, Math.ceil(maxAbs / 10) * 10);

    if (legendEl) {
        legendEl.hidden = false;
        legendEl.replaceChildren(
            createLegendPill('ui-chart-aa__legend-dot', `+ ${supA.supplier_name} leads`, { backgroundColor: colors.ok }),
            createLegendPill('ui-chart-aa__legend-dot', `- ${supB.supplier_name} leads`, { backgroundColor: colors.ng }),
        );
    }

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: deltas.map((d) => d.label),
            datasets: [{
                label: `${supA.supplier_name} - ${supB.supplier_name}`,
                data: values,
                backgroundColor: values.map((v) => (v >= 0 ? colors.ok : colors.ng)),
                borderRadius: 3,
                maxBarThickness: 22,
            }],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: getMotionConfig(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            scales: {
                x: {
                    min: -axisBound,
                    max: axisBound,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: {
                        color: colors.onSurfaceVariant,
                        callback: (v) => (Number(v) > 0 ? `+${v}` : String(v)),
                    },
                },
                y: {
                    border: { display: false },
                    grid: { display: false },
                    ticks: { color: colors.onSurface, autoSkip: false },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (item) => {
                            const d = deltas[item.dataIndex];
                            if (!d) return '';
                            const sign = (d.delta ?? 0) > 0 ? '+' : '';
                            return `${supA.supplier_name}: ${d.supplier_a_score ?? '-'} | ${supB.supplier_name}: ${d.supplier_b_score ?? '-'} (${t(dict, 'diff_label', 'Difference')}: ${sign}${d.delta ?? '-'})`;
                        },
                    },
                },
            },
        },
    });

    setTableHeaders(['KPI', supA.supplier_name, supB.supplier_name, t(dict, 'col_difference_ab', 'Difference (A - B)')]);
    populateTableBody(frameEl, deltas, (d) => [
        d.label,
        d.supplier_a_score !== null ? formatChartNumber(d.supplier_a_score) : '-',
        d.supplier_b_score !== null ? formatChartNumber(d.supplier_b_score) : '-',
        d.delta !== null ? `${d.delta > 0 ? '+' : ''}${formatChartNumber(d.delta)}` : '-',
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Head-to-Head Comparison',
            subtitle: `${supA.supplier_name} vs ${supB.supplier_name}`,
            formulaVersion: h2hData?.meta?.formula_version || '',
            filename: 'import-scorecard-head-to-head',
        }),
        csvData: () => ({
            columns: ['KPI', supA.supplier_name, supB.supplier_name, t(dict, 'col_difference_ab', 'Difference (A - B)')],
            rows: deltas.map((d) => [d.label, d.supplier_a_score ?? '', d.supplier_b_score ?? '', d.delta ?? '']),
        }),
    };
}

export function register(registerFn) {
    registerFn('scorecard-ranked', renderScorecardRanked);
    registerFn('scorecard-delivery', renderScorecardDelivery);
    registerFn('scorecard-heatmap', renderScorecardHeatmap);
    registerFn('scorecard-h2h', renderScorecardHeadToHead);
    registerFn('scorecard-detail-kpi', renderScorecardDetailKpi);
    registerFn('scorecard-detail-trend', renderScorecardDetailTrend);
}
