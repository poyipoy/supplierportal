import {
    compactTicks,
    createHatchPattern,
    currentChartColors,
    formatChartNumber,
    hexToRgba,
    prefersReducedMotion,
} from '../../chart-theme.js';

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
    if (window.document?.documentElement?.dataset?.workspaceEmbed === 'true') return true;
    try {
        const embedVal = new URL(window.location.href, window.location.origin).searchParams.get('_embed');
        return embedVal === '1' || embedVal === 'true';
    } catch {
        return false;
    }
}

function navigateChartUrl(url, label = '') {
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

function readI18n(frameEl) {
    try {
        const node = frameEl.closest('[data-ops-analytics-root]')?.querySelector('script[data-ops-analytics-i18n]')
            || document.querySelector('script[data-ops-analytics-i18n]');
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

function motion() {
    return prefersReducedMotion() ? false : { duration: 150, easing: 'easeOutCubic' };
}

function truncate(text, max = 30) {
    const s = String(text || '');
    return s.length > max ? `${s.slice(0, max - 1)}...` : s;
}

function setPlotHeight(canvas, px) {
    const plot = canvas?.closest?.('[data-adasi-chart-plot]');
    if (plot) plot.style.height = `${px}px`;
}

function createLegendItem(swatchClass, text, style = null) {
    const item = document.createElement('span');
    item.className = 'ui-chart-aa__legend-item';
    const dot = document.createElement('span');
    dot.className = swatchClass;
    dot.setAttribute('aria-hidden', 'true');
    if (style) Object.assign(dot.style, style);
    const label = document.createElement('span');
    label.textContent = text;
    item.append(dot, label);
    return item;
}

function populateTable(frameEl, rows, cellsFn) {
    const tbody = frameEl.querySelector('[data-adasi-chart-table-body]');
    if (!tbody) return;
    const frag = document.createDocumentFragment();
    rows.forEach((row) => {
        const tr = document.createElement('tr');
        cellsFn(row).forEach((val, idx) => {
            const el = document.createElement(idx === 0 ? 'th' : 'td');
            if (idx === 0) el.setAttribute('scope', 'row');
            el.textContent = String(val ?? '-');
            tr.appendChild(el);
        });
        frag.appendChild(tr);
    });
    tbody.replaceChildren(frag);
}

/**
 * C9a: Supplier Audit Section Achievement Horizontal Bar (hatched when > 30% N/A or empty).
 */
async function renderAuditSections({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const rawSections = Array.isArray(payload?.data?.sections) ? payload.data.sections : [];
    const scope = payload?.meta?.scope || {};
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        const avg = scope.overall_avg_pct !== null && scope.overall_avg_pct !== undefined
            ? `Avg ${formatChartNumber(scope.overall_avg_pct)}%`
            : `${scope.scored_sections ?? 0}/${scope.section_count ?? 0}`;
        scopeEl.textContent = avg;
    }

    if (rawSections.length === 0) return { empty: true };

    if (frameEl.dataset.auditBound !== 'true') {
        frameEl.dataset.auditBound = 'true';
        frameEl.addEventListener('click', (event) => {
            const btn = event.target instanceof Element ? event.target.closest('[data-audit-sort]') : null;
            if (!btn || !frameEl.contains(btn)) return;
            frameEl.dataset.auditSort = btn.dataset.auditSort;
            frameEl.querySelectorAll('[data-audit-sort]').forEach((b) => {
                b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
            });
            frameEl.dispatchEvent(new CustomEvent('adasi:chart:reload'));
        });
    }

    const sortMode = frameEl.dataset.auditSort || 'lowest';
    const sections = sortMode === 'lowest'
        ? [...rawSections].sort((a, b) => (a.achievement_pct ?? -1) - (b.achievement_pct ?? -1))
        : rawSections;

    const colors = currentChartColors();
    setPlotHeight(canvas, Math.max(220, sections.length * 32 + 56));

    const barHue = (sec) => {
        if (sec.achievement_pct === null) return colors.onSurfaceVariant;
        if (sec.achievement_pct >= 80) return colors.ok;
        if (sec.achievement_pct < 60) return colors.ng;
        return colors.series[0];
    };

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');
    if (legendEl) {
        legendEl.hidden = false;
        const items = [
            createLegendItem('ui-chart-aa__legend-dot', '>= 80%', { backgroundColor: colors.ok }),
            createLegendItem('ui-chart-aa__legend-dot', '60% - 79%', { backgroundColor: colors.series[0] }),
            createLegendItem('ui-chart-aa__legend-dot', '< 60%', { backgroundColor: colors.ng }),
        ];
        if (sections.some((s) => s.is_low_coverage)) {
            items.push(createLegendItem('ui-chart-aa__legend-hatch', t(dict, 'low_coverage_hatched', 'More than 30% N/A or empty')));
        }
        legendEl.replaceChildren(...items);
    }

    const values = sections.map((s) => Number(s.achievement_pct ?? 0));
    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: sections.map((s) => truncate(`${s.code} ${s.title}`, 30)),
            datasets: [{
                label: t(dict, 'col_achievement', 'Achievement %'),
                data: values,
                backgroundColor: sections.map((s) => {
                    const hue = barHue(s);
                    return s.is_low_coverage ? createHatchPattern(hue, 1, colors.surface) : hue;
                }),
                borderRadius: { topRight: 3, bottomRight: 3 },
                borderSkipped: false,
                maxBarThickness: 22,
            }],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            layout: { padding: { right: 52 } },
            scales: {
                x: {
                    min: 0,
                    max: 100,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, stepSize: 20, callback: (v) => `${v}%` },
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
                        title: (list) => {
                            const sec = sections[list?.[0]?.dataIndex ?? -1];
                            return sec ? `${sec.code} ${sec.title}` : '';
                        },
                        label: (item) => {
                            const sec = sections[item.dataIndex];
                            if (!sec) return '';
                            const pct = sec.achievement_pct !== null ? `${sec.achievement_pct}%` : 'N/A';
                            return `${pct} (${sec.raw_score}/${sec.max_score} | ${sec.scored_count}/${sec.criteria_count} scored, ${sec.na_count} N/A)`;
                        },
                    },
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'bar-values',
                    totals: values,
                    format: (_v, idx) => {
                        const sec = sections[idx];
                        return sec?.achievement_pct !== null ? `${sec.achievement_pct}%` : 'N/A';
                    },
                },
            },
        },
        plugins: [kit.plugins.adasiDirectLabels],
    });

    populateTable(frameEl, sections, (s) => [
        `${s.code} ${s.title}`,
        s.achievement_pct !== null ? `${s.achievement_pct}%` : 'N/A',
        `${s.raw_score} / ${s.max_score}`,
        `${s.scored_count} / ${s.criteria_count} (${s.na_count} N/A)`,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Section Achievement Breakdown',
            subtitle: `${payload?.meta?.period_label || ''} | ${payload?.meta?.template_mode || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'supplier-audit-sections',
            legendItems: [
                { label: '>= 80%', color: colors.ok },
                { label: '60% - 79%', color: colors.series[0] },
                { label: '< 60%', color: colors.ng },
            ],
        }),
        csvData: () => ({
            columns: ['Code', 'Section', 'Achievement %', 'Score', 'Max Score', 'Scored', 'N/A', 'Empty', 'Low Coverage'],
            rows: sections.map((s) => [
                s.code,
                s.title,
                s.achievement_pct ?? '',
                s.raw_score,
                s.max_score,
                s.scored_count,
                s.na_count,
                s.empty_count,
                s.is_low_coverage ? 'Yes' : 'No',
            ]),
        }),
    };
}

/**
 * C9b (Line): Monthly QC Defect Rate % (WIB buckets).
 */
async function renderQcDefectRate({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const months = Array.isArray(payload?.data?.monthly_defect) ? payload.data.monthly_defect : [];
    const scope = payload?.meta?.scope || {};
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl && scope.overall_defect_rate_pct !== null && scope.overall_defect_rate_pct !== undefined) {
        scopeEl.textContent = t(dict, 'scope_6m_defect', ':rate% over 6 months (:ng NG)', {
            rate: formatChartNumber(scope.overall_defect_rate_pct),
            ng: formatChartNumber(scope.total_ng_qty),
        });
    }

    if (months.length === 0 || !months.some((m) => m.inspected_qty > 0)) {
        return { empty: true };
    }

    const colors = currentChartColors();
    const seriesValues = months.map((m) => (m.defect_rate_pct === null ? null : Number(m.defect_rate_pct)));
    const finiteValues = seriesValues.filter((v) => v !== null && Number.isFinite(v));
    const maxVal = finiteValues.length > 0 ? Math.max(...finiteValues) : 0;
    const chart = new Chart(canvas, {
        type: 'line',
        data: {
            labels: months.map((m) => m.label),
            datasets: [{
                label: t(dict, 'col_defect_rate', 'Defect Rate %'),
                data: seriesValues,
                borderColor: colors.ng,
                backgroundColor: hexToRgba(colors.ng, 0.1),
                borderWidth: 2,
                pointRadius: 4,
                pointHoverRadius: 6,
                pointBackgroundColor: colors.ng,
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
            animation: motion(),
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
                    suggestedMax: maxVal === 0 ? 5 : undefined,
                    grace: maxVal > 0 ? '10%' : 0,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, padding: 6, callback: (v) => `${formatChartNumber(v)}%` },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (item) => {
                            const m = months[item.dataIndex];
                            if (!m) return '';
                            return `${m.defect_rate_pct ?? 0}% (${formatChartNumber(m.ng_qty)} NG / ${formatChartNumber(m.inspected_qty)} pcs)`;
                        },
                    },
                },
                adasiCrosshairXY: {
                    enabled: true,
                    formatX: (v) => months[Math.round(v)]?.label || '',
                    formatY: (v) => `${Number(v).toFixed(1)}%`,
                },
            },
        },
        plugins: [kit.plugins.adasiCrosshairXY],
    });

    populateTable(frameEl, months, (m) => [
        m.label,
        formatChartNumber(m.good_qty),
        formatChartNumber(m.ng_qty),
        m.defect_rate_pct !== null ? `${formatChartNumber(m.defect_rate_pct)}%` : '-',
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Monthly QC Defect Rate (%)',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'qc-monthly-defect-rate',
            legendItems: [{ label: t(dict, 'col_defect_rate', 'Defect Rate %'), color: colors.ng }],
        }),
        csvData: () => ({
            columns: ['Month', 'Good Qty', 'NG Qty', 'Inspected Qty', 'Defect Rate (%)'],
            rows: months.map((m) => [m.month, m.good_qty, m.ng_qty, m.inspected_qty, m.defect_rate_pct ?? '']),
        }),
    };
}

/**
 * C9b (Bar): Top-10 NG Suppliers Horizontal Ranked Bar.
 */
async function renderQcTopNg({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const rows = Array.isArray(payload?.data?.top_ng_suppliers) ? payload.data.top_ng_suppliers : [];
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = rows.length > 0 ? t(dict, 'top_count', 'Top :count', { count: rows.length }) : '';
    }

    if (rows.length === 0) return { empty: true };

    const colors = currentChartColors();
    setPlotHeight(canvas, Math.max(200, rows.length * 32 + 52));
    const values = rows.map((r) => Number(r.ng_qty));

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: rows.map((r) => truncate(r.name, 26)),
            datasets: [{
                label: t(dict, 'col_ng_qty', 'NG Qty'),
                data: values,
                backgroundColor: colors.ng,
                borderRadius: { topRight: 3, bottomRight: 3 },
                borderSkipped: false,
                maxBarThickness: 22,
            }],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            layout: { padding: { right: 96 } },
            scales: {
                x: {
                    min: 0,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, precision: 0 },
                },
                y: { border: { display: false }, grid: { display: false }, ticks: { color: colors.onSurface, autoSkip: false } },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title: (list) => rows[list?.[0]?.dataIndex ?? -1]?.name || '',
                        label: (item) => {
                            const r = rows[item.dataIndex];
                            return r ? `${formatChartNumber(r.ng_qty)} NG (${r.defect_rate_pct}% across ${r.inspection_count} inspections)` : '';
                        },
                    },
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'bar-values',
                    totals: values,
                    format: (v, idx) => `${formatChartNumber(v)} (${rows[idx]?.defect_rate_pct ?? 0}%)`,
                },
            },
        },
        plugins: [kit.plugins.adasiDirectLabels],
    });

    populateTable(frameEl, rows, (r) => [
        r.name,
        formatChartNumber(r.ng_qty),
        formatChartNumber(r.good_qty),
        `${formatChartNumber(r.defect_rate_pct)}%`,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Suppliers with Most NG Units',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            filename: frameEl.dataset.exportFilename || 'qc-top-ng-suppliers',
        }),
        csvData: () => ({
            columns: ['Supplier', 'NG Qty', 'Good Qty', 'Defect Rate (%)', 'Inspections'],
            rows: rows.map((r) => [r.name, r.ng_qty, r.good_qty, r.defect_rate_pct, r.inspection_count]),
        }),
    };
}

/** Splits a label into two lines of about the same length. A single word stays on one line. */
function twoLines(label) {
    const words = label.split(' ');
    const longest = (lines) => Math.max(...lines.map((line) => line.length));
    return words.slice(1)
        .map((_, i) => [words.slice(0, i + 1).join(' '), words.slice(i + 1).join(' ')])
        .sort((a, b) => longest(a) - longest(b))[0] ?? label;
}

/** Space after the longest bar for its value. A phone has less to give. */
const valueRoom = (chart) => (chart.width < 480 ? 72 : 96);

/**
 * C9c (Bar): NG units per defect type, in one colour because the bar length already ranks the types.
 * The scope text says how many NG units have a type, so the units without one are never hidden.
 */
async function renderQcDefectTypes({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const rows = Array.isArray(payload?.data?.defect_types) ? payload.data.defect_types : [];
    const scope = payload?.meta?.scope || {};
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = t(dict, 'scope_typed_ng', 'Covers :typed of :total NG units', {
            typed: formatChartNumber(scope.typed_ng_qty ?? 0),
            total: formatChartNumber(scope.total_ng_qty ?? 0),
        });
    }

    if (rows.length === 0) return { empty: true };

    const colors = currentChartColors();
    const typeLabel = t(dict, 'col_defect_type', 'Defect Type');
    const unitsLabel = t(dict, 'col_ng_qty', 'NG Qty');
    const materialsLabel = t(dict, 'col_ng_materials', 'NG Materials');
    const shareLabel = t(dict, 'col_ng_share', 'Share %');
    const unitsWithShare = (r) => `${formatChartNumber(r.ng_qty)} (${formatChartNumber(r.share_pct)}%)`;
    const values = rows.map((r) => Number(r.ng_qty));
    setPlotHeight(canvas, Math.max(200, rows.length * 32 + 52));

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: rows.map((r) => r.label),
            datasets: [{
                label: unitsLabel,
                data: values,
                backgroundColor: colors.ng,
                borderRadius: { topRight: 3, bottomRight: 3 },
                borderSkipped: false,
                maxBarThickness: 22,
            }],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            layout: { padding: ({ chart: drawn }) => ({ right: valueRoom(drawn) }) },
            scales: {
                x: {
                    min: 0,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, precision: 0 },
                },
                y: {
                    border: { display: false },
                    grid: { display: false },
                    ticks: {
                        color: colors.onSurface,
                        autoSkip: false,
                        // Chart.js gives this axis at most half of the plot and cuts the start of a longer label.
                        // A character needs less than 6px, and 12px separate the label from the bars.
                        callback(value) {
                            const label = this.getLabelForValue(value);
                            const room = (this.chart.width - valueRoom(this.chart)) / 2 - 12;
                            return label.length * 6 > room ? twoLines(label) : label;
                        },
                    },
                },
            },
            plugins: {
                adasiA11y: { summary: 'distribution' },
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title: (list) => rows[list?.[0]?.dataIndex ?? -1]?.label || '',
                        label: (item) => {
                            const r = rows[item.dataIndex];
                            return r ? [`${unitsLabel}: ${unitsWithShare(r)}`, `${materialsLabel}: ${formatChartNumber(r.material_count)}`] : '';
                        },
                    },
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'bar-values',
                    totals: values,
                    format: (v, idx) => (rows[idx] ? unitsWithShare(rows[idx]) : formatChartNumber(v)),
                },
            },
        },
        plugins: [kit.plugins.adasiDirectLabels],
    });

    populateTable(frameEl, rows, (r) => [
        r.label,
        formatChartNumber(r.ng_qty),
        formatChartNumber(r.material_count),
        `${formatChartNumber(r.share_pct)}%`,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'NG Units by Defect Type',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'qc-ng-by-defect-type',
        }),
        csvData: () => ({
            columns: [typeLabel, unitsLabel, materialsLabel, shareLabel],
            rows: rows.map((r) => [r.label, r.ng_qty, r.material_count, r.share_pct]),
        }),
    };
}

/**
 * C10 (Stacked): Finance Dashboard DPP + Verified PPN Tonal Monochromatic Stacked Bar.
 */
async function renderFinanceDppPpn({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const months = Array.isArray(payload?.data?.monthly_dpp_ppn) ? payload.data.monthly_dpp_ppn : [];
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = `${payload?.meta?.scope?.invoice_count ?? 0} ${t(dict, 'col_invoices', 'Invoices')}`;
    }

    if (months.length === 0 || !months.some((m) => m.total_amount > 0)) {
        return { empty: true };
    }

    const colors = currentChartColors();
    const baseHue = colors.series[0] || colors.primary;
    const components = [
        { key: 'dpp_amount', label: t(dict, 'label_dpp', 'DPP (Base)') },
        { key: 'ppn_amount', label: t(dict, 'label_ppn', 'Verified PPN') },
    ];

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');
    if (legendEl) {
        legendEl.hidden = false;
        kit.renderGrayscaleLegend(legendEl, components);
    }

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: months.map((m) => m.label),
            datasets: [
                {
                    label: components[0].label,
                    stack: 'payable',
                    data: months.map((m) => Number(m.dpp_amount)),
                    backgroundColor: baseHue,
                    borderColor: colors.surface,
                    borderWidth: { top: 1, right: 0, bottom: 0, left: 0 },
                    maxBarThickness: 36,
                },
                {
                    label: components[1].label,
                    stack: 'payable',
                    data: months.map((m) => Number(m.ppn_amount)),
                    backgroundColor: hexToRgba(baseHue, 0.48),
                    borderColor: colors.surface,
                    borderWidth: 0,
                    borderRadius: { topLeft: 3, topRight: 3 },
                    borderSkipped: false,
                    maxBarThickness: 36,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            layout: { padding: { top: 8 } },
            scales: {
                x: { stacked: true, border: { display: false }, grid: { display: false }, ticks: { color: colors.onSurfaceVariant } },
                y: {
                    stacked: true,
                    min: 0,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, callback: compactTicks('Rp ') },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    mode: 'index',
                    intersect: false,
                    callbacks: {
                        label: (item) => `${item.dataset.label}: Rp ${formatChartNumber(Math.round(item.parsed.y))}`,
                        footer: (items) => {
                            const m = months[items?.[0]?.dataIndex ?? -1];
                            return m ? `Total: Rp ${formatChartNumber(Math.round(m.total_amount))} (${m.invoice_count} ${t(dict, 'col_invoices', 'Invoices')})` : '';
                        },
                    },
                },
            },
        },
    });

    populateTable(frameEl, months, (m) => [
        m.label,
        m.invoice_count,
        `Rp ${formatChartNumber(Math.round(m.dpp_amount))}`,
        `Rp ${formatChartNumber(Math.round(m.ppn_amount))}`,
        `Rp ${formatChartNumber(Math.round(m.total_amount))}`,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Monthly Ready-to-Pay Breakdown',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'finance-dpp-ppn-breakdown',
            legendItems: [
                { label: components[0].label, color: baseHue },
                { label: components[1].label, color: hexToRgba(baseHue, 0.48) },
            ],
        }),
        csvData: () => ({
            columns: ['Month', 'Invoices', 'DPP (IDR)', 'Verified PPN (IDR)', 'Total (IDR)'],
            rows: months.map((m) => [m.month, m.invoice_count, m.dpp_amount, m.ppn_amount, m.total_amount]),
        }),
    };
}

/**
 * C10 (Bar): Cashier->RTP & RTP->Paid Average Processing Time (days, last 90 days).
 */
async function renderFinanceLeadtime({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const stages = (Array.isArray(payload?.data?.verification_lead_time) ? payload.data.verification_lead_time : [])
        .filter((s) => (s.sample_n || 0) > 0 && s.avg_days !== null && s.avg_days !== undefined);

    if (stages.length === 0) return { empty: true };

    const colors = currentChartColors();
    const barHue = colors.series[0] || colors.primary;
    setPlotHeight(canvas, Math.max(150, stages.length * 48 + 56));

    const values = stages.map((s) => Number(s.avg_days));
    const maxVal = Math.max(5, ...values);
    const fmtDays = (v) => t(dict, 'days_unit', ':value d', { value: formatChartNumber(Number(v).toFixed(1)) });

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: stages.map((s) => `${s.label} (${formatChartNumber(s.sample_n)})`),
            datasets: [{
                label: t(dict, 'col_average_days', 'Average (d)'),
                data: values,
                backgroundColor: barHue,
                borderColor: colors.surface,
                borderWidth: 0,
                borderRadius: { topRight: 3, bottomRight: 3 },
                borderSkipped: false,
                maxBarThickness: 24,
            }],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            layout: { padding: { right: 64 } },
            scales: {
                x: {
                    min: 0,
                    suggestedMax: Math.ceil(maxVal / 5) * 5,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: {
                        color: colors.onSurfaceVariant,
                        callback: (v) => t(dict, 'days_unit', ':value d', { value: formatChartNumber(v) }),
                    },
                },
                y: { border: { display: false }, grid: { display: false }, ticks: { color: colors.onSurface, autoSkip: false } },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    mode: 'index',
                    axis: 'y',
                    intersect: false,
                    callbacks: {
                        title: (items) => {
                            const row = stages[items?.[0]?.dataIndex ?? -1];
                            if (!row) return '';
                            return `${row.label} (${formatChartNumber(row.sample_n)} ${t(dict, 'tooltip_invoices', 'invoices')})`;
                        },
                        label: (item) => {
                            const row = stages[item.dataIndex];
                            if (!row) return '';
                            return `${t(dict, 'tooltip_average', 'Average')}: ${fmtDays(row.avg_days)} | ${t(dict, 'tooltip_fastest', 'Fastest')}: ${fmtDays(row.min_days)} | ${t(dict, 'tooltip_slowest', 'Slowest')}: ${fmtDays(row.max_days)}`;
                        },
                    },
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'bar-values',
                    totals: values,
                    format: (v) => fmtDays(v),
                },
            },
        },
        plugins: [kit.plugins.adasiDirectLabels],
    });

    populateTable(frameEl, stages, (s) => [
        s.label,
        formatChartNumber(s.sample_n),
        formatChartNumber(s.avg_days),
        formatChartNumber(s.min_days),
        formatChartNumber(s.max_days),
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Average Invoice Verification & Payment Time',
            subtitle: 'Last 90 days (WIB)',
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            filename: frameEl.dataset.exportFilename || 'finance-verification-lead-time',
            legendItems: [{ label: t(dict, 'col_average_days', 'Average (d)'), color: barHue }],
        }),
        csvData: () => ({
            columns: ['Stage', 'Invoices', 'Average (d)', 'Fastest (d)', 'Slowest (d)'],
            rows: stages.map((s) => [s.label, s.sample_n, s.avg_days, s.min_days, s.max_days]),
        }),
    };
}

/**
 * Purchasing Dashboard (Combo): 6-Month PR Inflow count + PO Conversion Rate %.
 */
async function renderPurchasingPrInflow({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const months = Array.isArray(payload?.data?.pr_inflow) ? payload.data.pr_inflow : [];
    const scope = payload?.meta?.scope || {};
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = `${formatChartNumber(scope.pr_total ?? 0)} PR (${formatChartNumber(scope.conversion_rate_pct ?? 0)}% PO)`;
    }

    if (months.length === 0 || !months.some((m) => (m.pr_count || 0) > 0)) {
        return { empty: true };
    }

    const colors = currentChartColors();
    const barHue = colors.series[0] || colors.primary;
    const lineHue = colors.series[2] || colors.ok;

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');
    if (legendEl) {
        legendEl.hidden = false;
        legendEl.replaceChildren(
            createLegendItem('ui-chart-aa__legend-dot', t(dict, 'label_pr_count', 'PR Count'), { backgroundColor: barHue }),
            createLegendItem('ui-chart-aa__legend-dot', t(dict, 'label_po_conversion', 'PO Conversion %'), { backgroundColor: lineHue }),
        );
    }

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: months.map((m) => m.label),
            datasets: [
                {
                    type: 'bar',
                    label: t(dict, 'label_pr_count', 'PR Count'),
                    data: months.map((m) => Number(m.pr_count || 0)),
                    backgroundColor: hexToRgba(barHue, 0.85),
                    borderRadius: { topLeft: 3, topRight: 3 },
                    borderSkipped: false,
                    maxBarThickness: 32,
                    yAxisID: 'y',
                    order: 2,
                },
                {
                    type: 'line',
                    label: t(dict, 'label_po_conversion', 'PO Conversion %'),
                    data: months.map((m) => Number(m.conversion_rate_pct || 0)),
                    borderColor: lineHue,
                    backgroundColor: lineHue,
                    borderWidth: 2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    pointBackgroundColor: lineHue,
                    pointBorderColor: colors.surface,
                    pointBorderWidth: 1.5,
                    tension: 0,
                    clip: false,
                    yAxisID: 'y1',
                    order: 1,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            layout: { padding: { top: 10, right: 10, bottom: 4 } },
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    border: { display: false },
                    grid: { display: false },
                    ticks: { color: colors.onSurfaceVariant, padding: 10 },
                },
                y: {
                    position: 'left',
                    min: 0,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, precision: 0 },
                },
                y1: {
                    position: 'right',
                    min: 0,
                    max: 100,
                    border: { display: false },
                    grid: { display: false },
                    ticks: { color: colors.onSurfaceVariant, stepSize: 25, callback: (v) => `${v}%` },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (item) => {
                            const m = months[item.dataIndex];
                            if (!m) return '';
                            if (item.dataset.yAxisID === 'y1') {
                                return `${item.dataset.label}: ${formatChartNumber(m.conversion_rate_pct)}% (${formatChartNumber(m.converted_po_count)}/${formatChartNumber(m.pr_count)})`;
                            }
                            return `${item.dataset.label}: ${formatChartNumber(m.pr_count)}`;
                        },
                    },
                },
                adasiCrosshairXY: {
                    enabled: true,
                    formatX: (v) => months[Math.round(v)]?.label || '',
                    formatY: (v) => `${formatChartNumber(Math.round(v))}`,
                },
            },
        },
        plugins: [kit.plugins.adasiCrosshairXY],
    });

    populateTable(frameEl, months, (m) => [
        m.label,
        formatChartNumber(m.pr_count),
        formatChartNumber(m.converted_po_count),
        `${formatChartNumber(m.conversion_rate_pct)}%`,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Monthly PR Volume & PO Conversion',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'purchasing-pr-inflow',
            legendItems: [
                { label: t(dict, 'label_pr_count', 'PR Count'), color: barHue },
                { label: t(dict, 'label_po_conversion', 'PO Conversion %'), color: lineHue },
            ],
        }),
        csvData: () => ({
            columns: ['Month', 'PR Count', 'Converted to PO', 'Conversion Rate (%)'],
            rows: months.map((m) => [m.month, m.pr_count, m.converted_po_count, m.conversion_rate_pct]),
        }),
    };
}

/**
 * Purchasing Dashboard (Horizontal Ranked Bar): PO Workload by Status with click-to-filter drilldown.
 */
async function renderPurchasingPoWorkload({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const rows = Array.isArray(payload?.data?.po_workload) ? payload.data.po_workload : [];
    const scope = payload?.meta?.scope || {};
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = `${formatChartNumber(scope.po_total ?? 0)} PO`;
    }

    if (rows.length === 0) return { empty: true };

    const colors = currentChartColors();
    setPlotHeight(canvas, Math.max(190, rows.length * 32 + 48));
    const values = rows.map((r) => Number(r.count || 0));

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: rows.map((r) => truncate(r.label, 24)),
            datasets: [{
                label: t(dict, 'col_po_count', 'PO Count'),
                data: values,
                backgroundColor: rows.map((r) => (r.severity === 'alert' ? colors.ng : (colors.series[0] || colors.primary))),
                borderRadius: { topRight: 3, bottomRight: 3 },
                borderSkipped: false,
                maxBarThickness: 22,
            }],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            interaction: { mode: 'index', axis: 'y', intersect: false },
            layout: { padding: { right: 96 } },
            onClick: (_event, elements) => {
                const idx = elements?.[0]?.index;
                const row = typeof idx === 'number' ? rows[idx] : null;
                if (row?.filter_url && typeof window !== 'undefined') {
                    navigateChartUrl(row.filter_url, row.label || '');
                }
            },
            scales: {
                x: {
                    min: 0,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, precision: 0 },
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
                        title: (list) => rows[list?.[0]?.dataIndex ?? -1]?.label || '',
                        label: (item) => {
                            const r = rows[item.dataIndex];
                            return r ? `${formatChartNumber(r.count)} PO (${formatChartNumber(r.share_pct)}%)` : '';
                        },
                    },
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'bar-values',
                    totals: values,
                    format: (v, idx) => `${formatChartNumber(v)} (${rows[idx]?.share_pct ?? 0}%)`,
                },
            },
        },
        plugins: [kit.plugins.adasiDirectLabels],
    });

    populateTable(frameEl, rows, (r) => [
        r.label,
        formatChartNumber(r.count),
        `${formatChartNumber(r.share_pct)}%`,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'PO Workload by Status',
            subtitle: t(dict, 'total_pos', ':count total POs', { count: formatChartNumber(scope.po_total ?? 0) }),
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'purchasing-po-workload',
        }),
        csvData: () => ({
            columns: ['Status', 'PO Count', 'Share (%)'],
            rows: rows.map((r) => [r.label, r.count, r.share_pct]),
        }),
    };
}

/**
 * Local Supplier Dashboard (Tonal Monochromatic Stacked Bar): Own 6-Month Billing by Status (IDR).
 */
async function renderLocalSupplierBilling({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const months = Array.isArray(payload?.data?.monthly_billing) ? payload.data.monthly_billing : [];
    const scope = payload?.meta?.scope || {};
    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = `${formatChartNumber(scope.invoice_count ?? 0)} ${t(dict, 'col_invoices', 'Invoices')}`;
    }

    if (months.length === 0 || !months.some((m) => (m.total_amount || 0) > 0)) {
        return { empty: true };
    }

    const colors = currentChartColors();
    const baseHue = colors.series[0] || colors.primary;
    const components = [
        { key: 'paid_amount', label: t(dict, 'label_paid', 'Paid'), color: baseHue },
        { key: 'ready_amount', label: t(dict, 'label_ready_to_pay', 'Ready to Pay'), color: hexToRgba(baseHue, 0.62) },
        { key: 'in_progress_amount', label: t(dict, 'label_in_progress', 'In Verification'), color: hexToRgba(baseHue, 0.30) },
    ];

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');
    if (legendEl) {
        legendEl.hidden = false;
        kit.renderGrayscaleLegend(legendEl, components);
    }

    const chart = new Chart(canvas, {
        type: 'bar',
        data: {
            labels: months.map((m) => m.label),
            datasets: [
                {
                    label: components[0].label,
                    stack: 'billing',
                    data: months.map((m) => Number(m.paid_amount || 0)),
                    backgroundColor: components[0].color,
                    borderColor: colors.surface,
                    borderWidth: { top: 1, right: 0, bottom: 0, left: 0 },
                    maxBarThickness: 36,
                },
                {
                    label: components[1].label,
                    stack: 'billing',
                    data: months.map((m) => Number(m.ready_amount || 0)),
                    backgroundColor: components[1].color,
                    borderColor: colors.surface,
                    borderWidth: { top: 1, right: 0, bottom: 0, left: 0 },
                    maxBarThickness: 36,
                },
                {
                    label: components[2].label,
                    stack: 'billing',
                    data: months.map((m) => Number(m.in_progress_amount || 0)),
                    backgroundColor: components[2].color,
                    borderColor: colors.surface,
                    borderWidth: 0,
                    borderRadius: { topLeft: 3, topRight: 3 },
                    borderSkipped: false,
                    maxBarThickness: 36,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            layout: { padding: { top: 8 } },
            scales: {
                x: { stacked: true, border: { display: false }, grid: { display: false }, ticks: { color: colors.onSurfaceVariant } },
                y: {
                    stacked: true,
                    min: 0,
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, callback: compactTicks('Rp ') },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    mode: 'index',
                    intersect: false,
                    callbacks: {
                        label: (item) => `${item.dataset.label}: Rp ${formatChartNumber(Math.round(item.parsed.y))}`,
                        footer: (items) => {
                            const m = months[items?.[0]?.dataIndex ?? -1];
                            return m ? `Total: Rp ${formatChartNumber(Math.round(m.total_amount))} (${m.invoice_count} ${t(dict, 'col_invoices', 'Invoices')})` : '';
                        },
                    },
                },
            },
        },
    });

    populateTable(frameEl, months, (m) => [
        m.label,
        m.invoice_count,
        `Rp ${formatChartNumber(Math.round(m.paid_amount))}`,
        `Rp ${formatChartNumber(Math.round(m.ready_amount))}`,
        `Rp ${formatChartNumber(Math.round(m.in_progress_amount))}`,
        `Rp ${formatChartNumber(Math.round(m.total_amount))}`,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Monthly Billing by Payment Status',
            subtitle: `${payload?.meta?.window?.start_date || ''} to ${payload?.meta?.window?.end_date || ''}`,
            formulaVersion: payload?.meta?.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'local-supplier-monthly-billing',
            legendItems: components.map(({ label, color }) => ({ label, color })),
        }),
        csvData: () => ({
            columns: ['Month', 'Invoices', 'Paid (IDR)', 'Ready to Pay (IDR)', 'In Verification (IDR)', 'Total (IDR)'],
            rows: months.map((m) => [m.month, m.invoice_count, m.paid_amount, m.ready_amount, m.in_progress_amount, m.total_amount]),
        }),
    };
}

export function register(registerFn) {
    registerFn('operations-audit-sections', renderAuditSections);
    registerFn('operations-qc-defect-rate', renderQcDefectRate);
    registerFn('operations-qc-top-ng', renderQcTopNg);
    registerFn('operations-qc-defect-types', renderQcDefectTypes);
    registerFn('operations-finance-dpp-ppn', renderFinanceDppPpn);
    registerFn('operations-finance-leadtime', renderFinanceLeadtime);
    registerFn('operations-purchasing-pr-inflow', renderPurchasingPrInflow);
    registerFn('operations-purchasing-po-workload', renderPurchasingPoWorkload);
    registerFn('operations-local-supplier-billing', renderLocalSupplierBilling);
}
