import {
    currentChartColors,
    formatChartNumber,
    hexToRgba,
    prefersReducedMotion,
} from '../../chart-theme.js';

function toFiniteNumber(value) {
    if (value === null || value === undefined || value === '' || typeof value === 'boolean') return null;
    const num = Number(value);
    return Number.isFinite(num) ? num : null;
}

function readI18n(frameEl) {
    try {
        const node = frameEl.closest('[data-pricing-analytics-root]')?.querySelector('script[data-pricing-analytics-i18n]')
            || document.querySelector('script[data-pricing-analytics-i18n]');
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
 * C7: Historical Best-Price Step-Line Frontier (Internal Purchasing view).
 */
async function renderHistoricalFrontier({ frameEl, canvas, Chart, payload, kit }) {
    const dict = readI18n(frameEl);
    const meta = payload?.meta || {};
    const data = payload?.data || {};
    const points = Array.isArray(data.points) ? data.points : [];
    const currency = meta.currency || 'IDR';
    const refPrice = toFiniteNumber(data.reference_price);

    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        const bestText = meta.scope?.best_price
            ? ` | ${t(dict, 'scope_best', 'Best: :value', { value: `${currency} ${formatChartNumber(meta.scope.best_price)}` })}`
            : '';
        scopeEl.textContent = `${t(dict, 'scope_po_count', ':count POs', { count: points.length })}${bestText}`;
    }

    if (points.length === 0) {
        return { empty: true };
    }

    const colors = currentChartColors();
    const labels = points.map((p) => `${p.date} (${p.po_number})`);
    const datasets = [
        {
            label: t(dict, 'series_frontier', 'Best Price Record'),
            data: points.map((p) => Number(p.frontier_best_price)),
            stepped: 'after',
            borderColor: colors.ok,
            backgroundColor: hexToRgba(colors.ok, 0.08),
            fill: false,
            borderWidth: 2.25,
            pointStyle: 'rect',
            pointRadius: points.map((p) => (p.is_new_best ? 5 : 0)),
            pointHoverRadius: 7,
            pointBackgroundColor: colors.ok,
            pointBorderColor: colors.surface,
            pointBorderWidth: 1.5,
            clip: false,
        },
        {
            label: t(dict, 'series_observed', 'PO Unit Price'),
            data: points.map((p) => Number(p.observed_price)),
            borderColor: colors.series[0],
            backgroundColor: colors.series[0],
            borderWidth: 1.25,
            borderDash: [4, 4],
            pointStyle: 'circle',
            pointRadius: 3.5,
            pointHoverRadius: 6,
            pointBackgroundColor: colors.series[0],
            pointBorderColor: colors.surface,
            pointBorderWidth: 1,
            tension: 0,
            clip: false,
        },
    ];

    if (refPrice !== null) {
        datasets.push({
            label: t(dict, 'series_reference', 'Company Reference'),
            data: points.map(() => refPrice),
            borderColor: colors.warning,
            borderWidth: 1.5,
            borderDash: [6, 4],
            pointRadius: 0,
            fill: false,
        });
    }

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');
    if (legendEl) {
        legendEl.hidden = false;
        const items = [
            createLegendItem('ui-chart-aa__legend-dot', t(dict, 'series_frontier', 'Best Price Record'), { backgroundColor: colors.ok, borderRadius: '1px' }),
            createLegendItem('ui-chart-aa__legend-dot', t(dict, 'series_observed', 'PO Unit Price'), { backgroundColor: colors.series[0] }),
        ];
        if (refPrice !== null) {
            items.push(createLegendItem('ui-chart-aa__legend-dot', `${t(dict, 'series_reference', 'Company Reference')} (${currency} ${formatChartNumber(refPrice)})`, { backgroundColor: colors.warning }));
        }
        legendEl.replaceChildren(...items);
    }

    const chart = new Chart(canvas, {
        type: 'line',
        data: { labels, datasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            layout: { padding: { top: 10, right: 12, bottom: 4 } },
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    offset: true,
                    border: { display: false },
                    grid: { display: false },
                    ticks: {
                        color: colors.onSurfaceVariant,
                        padding: 10,
                        maxRotation: 0,
                        autoSkip: true,
                        maxTicksLimit: 8,
                        callback(_val, idx) {
                            return points[idx]?.date || '';
                        },
                    },
                },
                y: {
                    grace: '10%',
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: {
                        color: colors.onSurfaceVariant,
                        padding: 6,
                        callback: (v) => formatChartNumber(v),
                    },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title: (list) => {
                            const pt = points[list?.[0]?.dataIndex ?? -1];
                            if (!pt) return '';
                            return pt.supplier_name
                                ? `${pt.date} | ${pt.po_number} (${pt.supplier_name})`
                                : `${pt.date} | ${pt.po_number}`;
                        },
                    },
                },
                adasiCrosshairXY: {
                    enabled: true,
                    formatX: (v) => points[Math.round(v)]?.date || '',
                    formatY: (v) => formatChartNumber(Math.round(v)),
                },
            },
        },
        plugins: [kit.plugins.adasiCrosshairXY],
    });

    populateTable(frameEl, points, (p) => [
        p.date,
        p.po_number,
        `${currency} ${formatChartNumber(p.observed_price)}`,
        `${currency} ${formatChartNumber(p.frontier_best_price)}`,
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: `${frameEl.dataset.chartTitle || 'Historical Best Price Trend'} (${meta.material_name || ''})`,
            subtitle: `${currency} | ${t(dict, 'scope_po_count', ':count POs', { count: points.length })}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: meta.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'historical-best-price-frontier',
            legendItems: [
                { label: t(dict, 'series_frontier', 'Best Price Record'), color: colors.ok },
                { label: t(dict, 'series_observed', 'PO Unit Price'), color: colors.series[0] },
            ],
        }),
        csvData: () => ({
            columns: ['PO Date', 'PO Number', `PO Price (${currency}/kg)`, `Best Price (${currency}/kg)`, 'New Record'],
            rows: points.map((p) => [p.date, p.po_number, p.observed_price, p.frontier_best_price, p.is_new_best ? 'Yes' : 'No']),
        }),
    };
}

export function register(registerFn) {
    registerFn('pricing-frontier', renderHistoricalFrontier);
}
