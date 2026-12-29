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
 * C6: Single-PR Inter-Supplier Price/kg vs Availability % Pareto Scatter.
 */
async function renderInterSupplierScatter({ frameEl, canvas, Chart, payload, kit, reload }) {
    const dict = readI18n(frameEl);
    const meta = payload?.meta || {};
    const data = payload?.data || {};
    const points = Array.isArray(data.points) ? data.points : [];
    const items = Array.isArray(data.items) ? data.items : [];
    const currency = meta.currency || 'IDR';

    // Sync PR item filter selector without losing current selection.
    const itemSelect = frameEl.querySelector('[data-pricing-item-select]');
    if (itemSelect && items.length > 0 && itemSelect.options.length !== items.length + 1) {
        const frag = document.createDocumentFragment();
        const allOpt = document.createElement('option');
        allOpt.value = '';
        allOpt.textContent = t(dict, 'all_pr_items', 'All PR items');
        frag.appendChild(allOpt);
        items.forEach((item) => {
            const opt = document.createElement('option');
            opt.value = String(item.id);
            opt.textContent = item.label;
            frag.appendChild(opt);
        });
        itemSelect.replaceChildren(frag);
    }
    if (itemSelect) {
        itemSelect.value = meta.pr_item_id ? String(meta.pr_item_id) : '';
    }

    const canLog = points.length >= 2 && points.every((p) => Number(p.x) > 0);
    const wantsLog = canLog && (frameEl.dataset.pricingXScale === 'log'
        || (!frameEl.dataset.pricingXScale && data.recommended_x_scale === 'log'));

    const logBtn = frameEl.querySelector('[data-pricing-scale="log"]');
    if (logBtn) {
        logBtn.setAttribute('aria-disabled', canLog ? 'false' : 'true');
        logBtn.setAttribute('aria-pressed', wantsLog ? 'true' : 'false');
    }

    if (frameEl.dataset.pricingScatterBound !== 'true') {
        frameEl.dataset.pricingScatterBound = 'true';
        itemSelect?.addEventListener('change', (event) => {
            reload({ pr_item_id: event.target.value || null });
        });
        frameEl.addEventListener('click', (event) => {
            const btn = event.target instanceof Element ? event.target.closest('[data-pricing-scale="log"]') : null;
            if (!btn || !frameEl.contains(btn) || btn.getAttribute('aria-disabled') === 'true') return;
            const isCurrentlyLog = btn.getAttribute('aria-pressed') === 'true';
            frameEl.dataset.pricingXScale = isCurrentlyLog ? 'linear' : 'log';
            frameEl.dispatchEvent(new CustomEvent('adasi:chart:reload'));
        });
    }

    const warningsEl = frameEl.querySelector('[data-adasi-chart-warnings]');
    if (warningsEl) {
        warningsEl.replaceChildren();
        const warns = Array.isArray(payload?.warnings) ? payload.warnings : [];
        warningsEl.hidden = warns.length === 0;
        warns.forEach((w) => {
            const p = document.createElement('p');
            p.className = 'tw:m-0';
            p.textContent = String(w.message || '');
            warningsEl.appendChild(p);
        });
    }

    const scopeEl = frameEl.querySelector('[data-adasi-chart-scope]');
    if (scopeEl) {
        scopeEl.textContent = `${meta.pr_number || ''} (${points.length})`;
    }

    if (points.length === 0) {
        return { empty: true };
    }

    const colors = currentChartColors();
    const awarded = points.filter((p) => p.is_awarded);
    const pareto = points.filter((p) => !p.is_awarded && p.is_pareto);
    const standard = points.filter((p) => !p.is_awarded && !p.is_pareto);

    const mapPoint = (p) => ({
        x: Number(p.x),
        y: Number(p.y),
        label: p.supplier_name,
        is_pareto: Boolean(p.is_pareto),
        is_pinned: Boolean(p.is_awarded),
        available_items: p.available_items,
        requested_items: p.requested_items,
        source_currency: p.source_currency,
        estimated_delivery: p.estimated_delivery,
    });

    const datasets = [
        {
            label: t(dict, 'offer_awarded', 'Awarded offer'),
            data: awarded.map(mapPoint),
            pointStyle: 'rectRot',
            pointRadius: 7.5,
            pointHoverRadius: 9,
            pointBackgroundColor: colors.ok,
            pointBorderColor: colors.surface,
            pointBorderWidth: 1.75,
        },
        {
            label: t(dict, 'offer_pareto', 'Best-value offer'),
            data: pareto.map(mapPoint),
            pointStyle: 'circle',
            pointRadius: 6.5,
            pointHoverRadius: 8,
            pointBackgroundColor: colors.series[0],
            pointBorderColor: colors.surface,
            pointBorderWidth: 1.5,
        },
        {
            label: t(dict, 'offer_standard', 'Other offer'),
            data: standard.map(mapPoint),
            pointStyle: 'triangle',
            pointRadius: 5.5,
            pointHoverRadius: 7.5,
            pointBackgroundColor: colors.onSurfaceVariant,
            pointBorderColor: colors.surface,
            pointBorderWidth: 1.25,
        },
    ].filter((ds) => ds.data.length > 0);

    const legendEl = frameEl.querySelector('[data-adasi-chart-legend]');
    if (legendEl) {
        legendEl.hidden = false;
        legendEl.replaceChildren(
            createLegendItem('ui-chart-aa__legend-quadrant', t(dict, 'attractive_quadrant', 'Target zone')),
            createLegendItem('ui-chart-aa__legend-pareto', t(dict, 'pareto_line', 'Best-value line')),
            createLegendItem('ui-chart-aa__legend-dot', t(dict, 'offer_awarded', 'Awarded offer'), { backgroundColor: colors.ok, transform: 'rotate(45deg)', borderRadius: '1px' }),
            createLegendItem('ui-chart-aa__legend-dot', t(dict, 'offer_pareto', 'Best-value offer'), { backgroundColor: colors.series[0] }),
        );
    }

    const xTitle = t(dict, 'axis_price_kg', 'Price / kg (:currency, lower is better)', { currency });
    const yTitle = t(dict, 'axis_availability_pct', 'Availability (%, higher is better)');

    const chart = new Chart(canvas, {
        type: 'scatter',
        data: { datasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: motion(),
            interaction: { mode: 'nearest', intersect: true },
            scales: {
                x: {
                    type: wantsLog ? 'logarithmic' : 'linear',
                    title: { display: true, text: xTitle, color: colors.onSurfaceVariant },
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, callback: (v) => formatChartNumber(v) },
                },
                y: {
                    min: 0,
                    max: 105,
                    title: { display: true, text: yTitle, color: colors.onSurfaceVariant },
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: { color: colors.onSurfaceVariant, stepSize: 20, callback: (v) => `${v}%` },
                },
            },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title: (itemsList) => itemsList?.[0]?.raw?.label || '',
                        label: (item) => {
                            const r = item.raw;
                            return `${currency} ${formatChartNumber(r.x)}/kg | ${r.y}% (${r.available_items}/${r.requested_items} items)`;
                        },
                    },
                },
                adasiParetoQuadrant: {
                    enabled: true,
                    xDir: 'lower_is_better',
                    yDir: 'higher_is_better',
                    thresholdX: data.quadrant_thresholds?.x,
                    thresholdY: data.quadrant_thresholds?.y,
                    frontierPoints: Array.isArray(data.pareto_frontier) ? data.pareto_frontier : [],
                    watermark: 'ADASI Portal Supplier',
                },
                adasiCrosshairXY: {
                    enabled: true,
                    formatX: (v) => formatChartNumber(Math.round(v)),
                    formatY: (v) => `${Math.round(v)}%`,
                },
                adasiDirectLabels: {
                    enabled: true,
                    mode: 'scatter',
                    maxLabels: 8,
                },
            },
        },
        plugins: [kit.plugins.adasiParetoQuadrant, kit.plugins.adasiCrosshairXY, kit.plugins.adasiDirectLabels],
    });

    populateTable(frameEl, points, (p) => [
        p.supplier_name,
        `${currency} ${formatChartNumber(p.x)}`,
        `${formatChartNumber(p.y)}%`,
        `${p.available_items}/${p.requested_items}`,
        p.is_awarded ? t(dict, 'offer_awarded', 'Awarded offer') : (p.is_pareto ? t(dict, 'offer_pareto', 'Best-value offer') : '-'),
    ]);

    return {
        chart,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || 'Price vs Availability Comparison',
            subtitle: `${meta.pr_number || ''} | ${currency}`,
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: meta.formula_version || '',
            scopeText: scopeEl?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || 'comparison-price-availability-pareto',
            legendItems: [
                { label: t(dict, 'offer_awarded', 'Awarded offer'), color: colors.ok },
                { label: t(dict, 'offer_pareto', 'Best-value offer'), color: colors.series[0] },
            ],
        }),
        csvData: () => ({
            columns: ['Supplier', `Price/kg (${currency})`, 'Availability (%)', 'Items Covered', 'Best Value', 'Awarded'],
            rows: points.map((p) => [
                p.supplier_name,
                p.x,
                p.y,
                `${p.available_items}/${p.requested_items}`,
                p.is_pareto ? 'Yes' : 'No',
                p.is_awarded ? 'Yes' : 'No',
            ]),
        }),
    };
}

/**
 * C7: Historical Best-Price Step-Line Frontier (Internal Purchasing + External Supplier own-only).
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
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: {
                    border: { display: false },
                    grid: { display: false },
                    ticks: {
                        color: colors.onSurfaceVariant,
                        maxRotation: 0,
                        autoSkip: true,
                        maxTicksLimit: 8,
                        callback(_val, idx) {
                            return points[idx]?.date || '';
                        },
                    },
                },
                y: {
                    border: { display: false, dash: [2, 4] },
                    grid: { color: colors.gridLine, drawTicks: false },
                    ticks: {
                        color: colors.onSurfaceVariant,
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
    registerFn('pricing-inter-scatter', renderInterSupplierScatter);
    registerFn('pricing-frontier', renderHistoricalFrontier);
}
