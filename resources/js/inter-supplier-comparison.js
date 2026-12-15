/**
 * Price Comparison → Inter Supplier tab (`purchasing/comparison/_inter_supplier_content.blade.php`).
 *
 * Moved out of `_scripts.blade.php` unchanged in behaviour: the PR combobox, the price chart
 * (% scale, legend toggles, material filter), the benchmark period filter, the award previews
 * with PO grouping and the Order Qty controls. Keyboard cell navigation, sticky column offsets
 * and the cell validation popover come from AdasiMatrixGrid (`table[data-adasi-matrix]`).
 * Amounts, awards and ordered quantities stay server-authoritative; nothing here computes money.
 *
 * Server copy arrives through the JSON island `#interSupplierConfig`. The helpers shared with the
 * Historical and Vs Best tabs (`syncComparisonState`, `formatAnalyticMoney`, the chart/request
 * teardown on tab swaps) stay inline in `_scripts.blade.php`.
 */
import { bootAdasiMatrixGrids, getAdasiMatrixGrid } from './grid/adasi-matrix-grid.js';

const CONFIG_ID = 'interSupplierConfig';
const MATRIX_TABLE_SELECTOR = 'table.comparison-matrix-table, table[data-inter-comparison-matrix]';

// <inter-supplier-chart> Pure config builders (tests/js/inter-supplier-chart.test.mjs).
// A missing offer stays null (never 0, I-8); the lowest price per material carries a
// non-color cue (star marker + "Lowest" text) and an optional % scale makes materials
// with very different prices comparable.
const interSupplierChart = (function() {
    const isPrice = (value) => value !== null && value !== undefined && value !== '' && Number.isFinite(Number(value));

    function axisLabels(chartData) {
        const names = chartData.labels || [];
        const details = chartData.label_details || [];
        const counts = {};
        names.forEach((name) => { counts[name] = (counts[name] || 0) + 1; });

        return names.map((name, index) => (counts[name] > 1 && details[index] ? [name, details[index]] : name));
    }

    // Dataset index of the lowest price per material, or null when fewer than two offers compete.
    function lowestIndexes(priceRows, length) {
        return Array.from({ length }, (_, index) => {
            let best = null;
            let offers = 0;
            priceRows.forEach((prices, datasetIndex) => {
                const value = prices ? prices[index] : null;
                if (!isPrice(value)) return;
                offers++;
                if (best === null || Number(value) < Number(priceRows[best][index])) best = datasetIndex;
            });

            return offers > 1 ? best : null;
        });
    }

    function percentAboveLowest(priceRows, length) {
        const lowest = Array.from({ length }, (_, index) => {
            const values = priceRows.map((prices) => prices[index]).filter(isPrice).map(Number);
            return values.length ? Math.min(...values) : null;
        });

        return priceRows.map((prices) => prices.map((value, index) => (
            isPrice(value) && lowest[index] > 0 ? ((Number(value) - lowest[index]) / lowest[index]) * 100 : null
        )));
    }

    function subset(chartData, index) {
        return {
            ...chartData,
            labels: [chartData.labels[index]],
            label_details: chartData.label_details ? [chartData.label_details[index]] : [],
            datasets: chartData.datasets.map((dataset) => ({ ...dataset, data: [dataset.data[index] ?? null] })),
        };
    }

    function summary(chartData, i18n, format) {
        const prices = chartData.datasets.map((dataset) => dataset.data);
        const items = lowestIndexes(prices, chartData.labels.length)
            .map((best, index) => (best === null ? null
                : chartData.labels[index] + ' ' + chartData.datasets[best].label + ' ' + format(prices[best][index])))
            .filter(Boolean);

        return items.length ? i18n.summary.replace(':items', items.join('; ')) : '';
    }

    function build(chartData, options) {
        const { colors, palette, i18n, format, formatPercent, mode = 'price', theme = null } = options;
        const relative = mode === 'relative';
        const length = chartData.labels.length;
        const prices = chartData.datasets.map((dataset) => dataset.data.map((value) => (isPrice(value) ? Number(value) : null)));
        const percents = percentAboveLowest(prices, length);
        const lowest = lowestIndexes(prices, length);
        const yFormat = relative ? (value) => formatPercent(value) : (value) => format(value);

        const datasets = chartData.datasets.map((dataset, index) => {
            const color = palette[index % palette.length];
            // A 7th+ supplier reuses a hue, so its bars are hatched to stay distinct (never a generated hue).
            const cycle = Math.floor(index / palette.length);
            const fill = cycle > 0 && theme && theme.hatch ? theme.hatch(color, cycle) : color;
            const style = theme && theme.barDataset
                ? theme.barDataset({ index, color, fill, maxBarThickness: 36 })
                : {
                    backgroundColor: fill,
                    borderColor: color,
                    borderWidth: 0,
                    borderRadius: 3,
                    borderSkipped: 'start',
                    minBarLength: 2,
                    maxBarThickness: 40,
                    categoryPercentage: 0.72,
                    barPercentage: 0.86,
                };
            return {
                label: dataset.label,
                data: relative ? percents[index] : prices[index],
                prices: prices[index],
                percents: percents[index],
                ...style,
            };
        });

        const scales = theme && theme.scales
            ? theme.scales({ yMaxTicks: 5, yBeginAtZero: true, yFormat, xMaxRotation: 45 })
            : { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { callback: yFormat } } };
        const tooltip = {
            mode: 'index',
            intersect: false,
            itemSort: (a, b) => (a.dataset.prices[a.dataIndex] ?? Infinity) - (b.dataset.prices[b.dataIndex] ?? Infinity),
            callbacks: {
                label: (context) => {
                    const price = context.dataset.prices[context.dataIndex];
                    const percent = context.dataset.percents[context.dataIndex];
                    const parts = [context.dataset.label + ': ' + format(price)];
                    if (lowest[context.dataIndex] === context.datasetIndex) {
                        parts.push(i18n.lowest);
                    } else if (percent !== null && lowest[context.dataIndex] !== null) {
                        parts.push(i18n.aboveLowest.replace(':percent', formatPercent(percent)));
                    }
                    return ' ' + parts.join(' · ');
                },
                afterBody: (items) => {
                    if (!items.length) return [];
                    const index = items[0].dataIndex;
                    return datasets
                        .filter((dataset) => dataset.prices[index] === null)
                        .map((dataset) => dataset.label + ': ' + i18n.noOffer);
                },
            },
        };

        return {
            lowest,
            config: {
                type: 'bar',
                data: { labels: axisLabels(chartData), datasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: { duration: 250 },
                    layout: { padding: { top: 16 } },
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            display: false,
                        },
                        tooltip: theme && theme.tooltip ? theme.tooltip(tooltip) : tooltip,
                    },
                    scales,
                },
            },
        };
    }

    // Star above the lowest visible bar of each material (drawn path, not a glyph).
    function lowestMarkerPlugin(color) {
        const star = (ctx, x, y, radius) => {
            ctx.beginPath();
            for (let point = 0; point < 10; point++) {
                const r = point % 2 === 0 ? radius : radius * 0.45;
                const angle = (Math.PI / 5) * point - Math.PI / 2;
                ctx.lineTo(x + r * Math.cos(angle), y + r * Math.sin(angle));
            }
            ctx.closePath();
            ctx.fill();
        };

        return {
            id: 'adasiLowestMarker',
            afterDatasetsDraw(chart) {
                const visible = chart.data.datasets.map((dataset, index) => (chart.isDatasetVisible(index) ? dataset.prices : []));
                const lowest = lowestIndexes(visible, chart.data.labels.length);
                const ctx = chart.ctx;
                ctx.save();
                ctx.fillStyle = color;
                // Horizontal bars (chart dialog) end on the right, so the star sits past the bar end.
                const horizontal = chart.options?.indexAxis === 'y';
                lowest.forEach((datasetIndex, index) => {
                    if (datasetIndex === null) return;
                    const bar = chart.getDatasetMeta(datasetIndex).data[index];
                    if (!bar) return;
                    if (horizontal) star(ctx, bar.x + 9, bar.y, 5);
                    else star(ctx, bar.x, bar.y - 9, 5);
                });
                ctx.restore();
            },
        };
    }

    return { axisLabels, lowestIndexes, percentAboveLowest, subset, summary, build, lowestMarkerPlugin };
})();
// </inter-supplier-chart>

/**
 * Client hint for one Order Qty value; the server re-validates under the award locks.
 * Returns 'required', 'range' or null. `max` is the offered quantity (the input max).
 */
export function orderQtyProblem(rawValue, max) {
    const text = String(rawValue ?? '').trim();
    if (text === '') return 'required';
    const value = Number(text);
    const ceiling = Number(max);
    if (!Number.isInteger(value) || value < 1) return 'range';
    if (Number.isFinite(ceiling) && ceiling > 0 && value > ceiling) return 'range';
    return null;
}

export function readInterSupplierConfig(doc = document) {
    const node = doc.getElementById(CONFIG_ID);
    if (!node) return null;
    try {
        const parsed = JSON.parse(node.textContent || '{}');
        return parsed && typeof parsed === 'object' ? parsed : null;
    } catch (error) {
        window.AdasiDebug?.error('Invalid interSupplierConfig JSON', error);
        return null;
    }
}

// One live instance: a server-tab swap (or a re-init) disposes the previous listeners and observers.
let disposeActive = null;
// The chart re-renders on theme/accent changes; the listener is registered once per page.
let renderActiveChart = null;
if (typeof window !== 'undefined') {
    ['adasi:theme-change', 'adasi:accent-change', 'adasi:chartjs-ready'].forEach((name) => {
        window.addEventListener(name, () => renderActiveChart?.());
    });
}

function initInterSupplierComparison(document, configEl, config) {
    disposeActive?.();
    const controller = new AbortController();
    const { signal } = controller;
    const observers = [];
    disposeActive = () => {
        controller.abort();
        observers.splice(0).forEach((observer) => observer.disconnect());
        renderActiveChart = null;
        disposeActive = null;
    };
    configEl.dataset.interSupplierReady = 'true';

    const eligiblePrOptions = config.eligiblePrOptions || [];
    const eligiblePrHasMore = Boolean(config.eligiblePrHasMore);
    const eligiblePrSearchUrl = typeof config.eligiblePrSearchUrl === 'string' && config.eligiblePrSearchUrl.startsWith('/')
        ? config.eligiblePrSearchUrl
        : '';
    const comparisonChartData = config.chartData;
    const comparisonMaterialIds = config.chartMaterialIds || [];
    const comparisonCopy = config.i18n || {};
    // Trusted Lucide markup rendered by the server (Icon::html), never user data.
    const comparisonIcons = config.icons || {};

    // Matrix cell navigation, sticky material column offsets and cell errors.
    const matrixTable = document.querySelector(MATRIX_TABLE_SELECTOR);
    if (matrixTable) bootAdasiMatrixGrids(matrixTable);

    // PUR-04: the two-row header stacks under the first row's real height (it wraps with
    // long supplier names), so the second row never slides under the first.
    const stickyScroll = matrixTable?.closest('.ui-table-sticky');
    const firstHeadRow = stickyScroll?.querySelector('thead tr');
    if (stickyScroll && firstHeadRow) {
        const setHeadOffset = () => stickyScroll.style.setProperty('--ui-table-sticky-head-row', `${firstHeadRow.getBoundingClientRect().height}px`);
        setHeadOffset();
        if ('ResizeObserver' in window) {
            const headObserver = new ResizeObserver(setHeadOffset);
            headObserver.observe(firstHeadRow);
            observers.push(headObserver);
        }
    }

    const comparisonFilterForm = document.getElementById('interSupplierFilterForm');
    const comparisonPrId = document.getElementById('comparisonPrId');
    const comparisonPrSearch = document.getElementById('comparisonPrSearch');
    const comparisonPrSuggestions = document.getElementById('comparisonPrSuggestions');
    const comparisonPrClear = document.getElementById('comparisonPrClear');
    const comparisonPrStatus = document.getElementById('comparisonPrStatus');

    if (!comparisonFilterForm || !comparisonPrId || !comparisonPrSearch) return;

    const normalizeComparisonKeyword = (value) => String(value || '').toLowerCase().trim();

    // WAI-ARIA combobox with list autocomplete: focus stays in the search box, the arrow keys move
    // aria-activedescendant over the options, Enter selects the active option, Escape and Tab close.
    let comparisonPrMatches = [];
    let comparisonPrOptionButtons = [];
    let comparisonPrActiveIndex = -1;

    const setComparisonPrActive = (index, scroll = false) => {
        comparisonPrActiveIndex = index;
        comparisonPrOptionButtons.forEach((button, position) => {
            button.setAttribute('aria-selected', position === index ? 'true' : 'false');
        });
        const active = comparisonPrOptionButtons[index];
        if (!active) {
            comparisonPrSearch.removeAttribute('aria-activedescendant');
            return;
        }
        comparisonPrSearch.setAttribute('aria-activedescendant', active.id);
        if (scroll) active.scrollIntoView?.({ block: 'nearest' });
    };

    const comparisonPrSuggestionsOpen = () => Boolean(comparisonPrSuggestions)
        && !comparisonPrSuggestions.classList.contains('tw:hidden');

    const showComparisonPrSuggestions = () => {
        comparisonPrSuggestions.classList.remove('tw:hidden');
        comparisonPrSearch.setAttribute('aria-expanded', 'true');
    };

    const hideComparisonPrSuggestions = () => {
        if (comparisonPrSuggestions) comparisonPrSuggestions.classList.add('tw:hidden');
        comparisonPrSearch.setAttribute('aria-expanded', 'false');
        setComparisonPrActive(-1);
    };

    const toggleComparisonClear = () => {
        if (comparisonPrClear) {
            comparisonPrClear.classList.toggle('tw:hidden', comparisonPrSearch.value.trim() === '');
        }
    };

    const selectComparisonPr = (option) => {
        comparisonPrId.value = option.id;
        comparisonPrSearch.value = option.label;
        comparisonPrSearch.classList.remove('is-invalid');
        toggleComparisonClear();
        hideComparisonPrSuggestions();
        comparisonFilterForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    };

    let remotePrAbortController = null;
    let remotePrTimer = null;
    let remotePrSeq = 0;
    if (typeof signal !== 'undefined' && signal && typeof signal.addEventListener === 'function') {
        signal.addEventListener('abort', () => {
            if (remotePrTimer) {
                clearTimeout(remotePrTimer);
                remotePrTimer = null;
            }
            remotePrAbortController?.abort();
        }, { once: true });
    }

    const paintComparisonPrSuggestions = (matches) => {
        if (!comparisonPrSuggestions) return;
        const sliced = Array.isArray(matches) ? matches.slice(0, 8) : [];
        comparisonPrSuggestions.replaceChildren();
        comparisonPrMatches = sliced;
        comparisonPrOptionButtons = [];
        setComparisonPrActive(-1);
        if (comparisonPrStatus) comparisonPrStatus.textContent = '';

        if (sliced.length === 0) {
            const empty = document.createElement('div');
            empty.setAttribute('role', 'option');
            empty.setAttribute('aria-disabled', 'true');
            empty.className = 'tw:block tw:w-full tw:border-b tw:border-outline-variant tw:px-3 tw:py-2 tw:text-left tw:text-ui-xs tw:text-on-surface-variant';
            empty.textContent = comparisonCopy.noMatchingPr;
            comparisonPrSuggestions.appendChild(empty);
            // The search box keeps focus, so announce the empty result through the live region.
            if (comparisonPrStatus) comparisonPrStatus.textContent = empty.textContent;
            showComparisonPrSuggestions();
            return;
        }

        sliced.forEach((option, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.id = `comparisonPrOption-${index}`;
            button.tabIndex = -1;
            button.setAttribute('role', 'option');
            button.setAttribute('aria-selected', 'false');
            button.className = 'tw:block tw:w-full tw:border-b tw:border-outline-variant tw:bg-surface tw:px-3 tw:py-2 tw:text-left tw:transition-colors tw:cursor-pointer tw:aria-selected:bg-surface-container-high tw:aria-selected:ring-2 tw:aria-selected:ring-inset tw:aria-selected:ring-primary';

            const title = document.createElement('div');
            title.className = 'tw:font-semibold tw:text-ui-xs tw:text-on-surface';
            title.textContent = option.prNumber;

            const meta = document.createElement('div');
            meta.className = 'tw:text-on-surface-variant';
            meta.style.fontSize = '.75rem';
            meta.textContent = `${option.period} - ${option.quotationCountLabel}`;

            const preview = document.createElement('div');
            preview.className = 'tw:text-on-surface-variant tw:mt-1';
            preview.style.fontSize = '.7rem';
            // Material names are user data (Material Master codes): append them as text, never as HTML.
            const previewIcon = document.createElement('span');
            previewIcon.className = 'tw:me-1';
            previewIcon.innerHTML = comparisonIcons.package;
            preview.append(previewIcon, option.previewMaterials || '');

            button.appendChild(title);
            button.appendChild(meta);
            button.appendChild(preview);
            // mousedown keeps focus in the search box; the pointer highlights the option it is over.
            button.addEventListener('mousedown', (event) => event.preventDefault());
            button.addEventListener('mouseenter', () => setComparisonPrActive(index));
            button.addEventListener('click', () => selectComparisonPr(option));

            comparisonPrSuggestions.appendChild(button);
            comparisonPrOptionButtons.push(button);
        });

        showComparisonPrSuggestions();
    };

    const renderComparisonPrSuggestions = () => {
        if (!comparisonPrSuggestions) return;
        const keyword = normalizeComparisonKeyword(comparisonPrSearch.value);
        const localMatches = keyword === ''
            ? eligiblePrOptions
            : eligiblePrOptions.filter((option) => option.search && option.search.includes(keyword));
        const hasRemoteSearch = typeof eligiblePrHasMore !== 'undefined' && eligiblePrHasMore
            && typeof eligiblePrSearchUrl !== 'undefined' && eligiblePrSearchUrl !== '';

        if (!hasRemoteSearch || keyword === '') {
            if (remotePrTimer) {
                clearTimeout(remotePrTimer);
                remotePrTimer = null;
            }
            remotePrAbortController?.abort();
            paintComparisonPrSuggestions(localMatches);
            return;
        }

        if (localMatches.length > 0) {
            paintComparisonPrSuggestions(localMatches);
        }

        if (remotePrTimer) clearTimeout(remotePrTimer);
        remotePrTimer = setTimeout(async () => {
            remotePrTimer = null;
            remotePrAbortController?.abort();
            const reqController = typeof AbortController === 'function' ? new AbortController() : null;
            remotePrAbortController = reqController;
            const seq = ++remotePrSeq;
            try {
                const sep = eligiblePrSearchUrl.includes('?') ? '&' : '?';
                const res = await fetch(`${eligiblePrSearchUrl}${sep}q=${encodeURIComponent(keyword)}&limit=8`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    ...(reqController ? { signal: reqController.signal } : {}),
                });
                const disposed = typeof signal !== 'undefined' && Boolean(signal?.aborted);
                if (disposed || seq !== remotePrSeq || reqController?.signal?.aborted) return;
                if (res.status === 401 || res.status === 419) {
                    window.AdasiSessionSync?.handleActionResponse?.(res);
                    return;
                }
                if (!res.ok) return;
                const payload = await res.json();
                if (disposed || seq !== remotePrSeq || reqController?.signal?.aborted) return;
                paintComparisonPrSuggestions(Array.isArray(payload?.data) ? payload.data : localMatches);
            } catch {
                // Keep local matches rendered on transient network abort/failure.
            }
        }, 180);
    };

    comparisonPrSearch.addEventListener('focus', renderComparisonPrSuggestions);
    comparisonPrSearch.addEventListener('input', () => {
        comparisonPrId.value = '';
        comparisonPrSearch.classList.remove('is-invalid');
        toggleComparisonClear();
        renderComparisonPrSuggestions();
    });

    comparisonPrSearch.addEventListener('keydown', (event) => {
        if (event.isComposing || event.keyCode === 229) return;

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (!comparisonPrSuggestionsOpen()) renderComparisonPrSuggestions();
            const total = comparisonPrOptionButtons.length;
            if (total === 0) return;
            const step = event.key === 'ArrowDown' ? 1 : -1;
            const next = comparisonPrActiveIndex === -1
                ? (step === 1 ? 0 : total - 1)
                : (comparisonPrActiveIndex + step + total) % total;
            setComparisonPrActive(next, true);
            return;
        }

        if (event.key === 'Enter' && comparisonPrSuggestionsOpen() && comparisonPrMatches[comparisonPrActiveIndex]) {
            event.preventDefault();
            selectComparisonPr(comparisonPrMatches[comparisonPrActiveIndex]);
            return;
        }

        if (event.key === 'Escape' && comparisonPrSuggestionsOpen()) {
            // Close only the list; do not let an enclosing dialog or drawer also react.
            event.preventDefault();
            event.stopPropagation();
            hideComparisonPrSuggestions();
            return;
        }

        if (event.key === 'Tab') hideComparisonPrSuggestions();
    });

    if (comparisonPrClear) {
        comparisonPrClear.addEventListener('click', () => {
            comparisonPrId.value = '';
            comparisonPrSearch.value = '';
            comparisonPrSearch.classList.remove('is-invalid');
            toggleComparisonClear();
            renderComparisonPrSuggestions();
            comparisonPrSearch.focus();
        });
    }

    comparisonFilterForm.addEventListener('submit', (event) => {
        if (comparisonPrId.value) {
            return;
        }

        const keyword = normalizeComparisonKeyword(comparisonPrSearch.value);
        const exact = eligiblePrOptions.find((option) =>
            normalizeComparisonKeyword(option.label) === keyword
            || normalizeComparisonKeyword(option.prNumber) === keyword
        );

        if (exact) {
            comparisonPrId.value = exact.id;
            return;
        }

        event.preventDefault();
        comparisonPrSearch.classList.add('is-invalid');
        renderComparisonPrSuggestions();
    });

    document.addEventListener('click', (event) => {
        if (comparisonPrSuggestions && !comparisonPrSuggestions.contains(event.target) && event.target !== comparisonPrSearch) {
            hideComparisonPrSuggestions();
        }
    }, { signal });

    // Comparison Bar Chart (builders: <inter-supplier-chart> above)
    const chartCanvas = document.getElementById('comparisonChart');
    if (comparisonChartData && chartCanvas) {
        const chartLib = interSupplierChart;
        const chartI18n = config.chartI18n || {};
        const formatPrice = (value) => window.formatAnalyticMoney(value, comparisonChartData.currency);
        const formatPercent = (value) => {
            const number = Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 });
            const display = window.AdasiPreferences?.displayNumber ? window.AdasiPreferences.displayNumber(number, 'indonesian') : number;
            return (Number(value) > 0 ? '+' : '') + display + '%';
        };
        const tokenColors = () => {
            const css = getComputedStyle(document.documentElement);
            const token = (name) => css.getPropertyValue(name).trim();
            return {
                primary: token('--md-chart-primary'),
                warning: token('--md-chart-warning') || token('--md-warning'),
                secondary: token('--md-secondary'),
                success: token('--md-success'),
                info: token('--md-info'),
                error: token('--md-error'),
                onSurfaceVariant: token('--md-on-surface-variant'),
                series: [1, 2, 3, 4, 5, 6].map((slot) => token('--md-chart-series-' + slot)),
            };
        };
        const scaleButtons = document.querySelectorAll('[data-comparison-chart-scale]');
        const chartState = {
            materialIndex: -1,
            mode: new URLSearchParams(window.location.search).get('chart_scale') === 'relative' ? 'relative' : 'price',
        };

        // One config for the page chart and the enlarged chart dialog (same bars, star, tooltip, readout).
        const buildComparisonConfig = (data) => {
            const colors = window.AdasiChart ? window.AdasiChart.getColors() : tokenColors();
            const palette = window.AdasiChart?.getSeriesPalette
                ? window.AdasiChart.getSeriesPalette(colors)
                : colors.series;
            const built = chartLib.build(data, {
                colors,
                palette,
                i18n: chartI18n,
                format: formatPrice,
                formatPercent,
                mode: chartState.mode,
                theme: window.AdasiChart ? { scales: window.AdasiChart.getScales, tooltip: window.AdasiChart.getTooltip, hatch: window.AdasiChart.hatch, barDataset: window.AdasiChart.barDataset } : null,
            });
            built.config.plugins = [chartLib.lowestMarkerPlugin(colors.success)];
            // Keyboard readout reads prices (also in % mode) and names the lowest offer, like the tooltip.
            built.config.options.plugins.adasiA11y = {
                valueText: (datasetIndex, index, instance) => {
                    const price = instance.data.datasets[datasetIndex].prices[index];
                    if (price === null || price === undefined) return chartI18n.noOffer;
                    return formatPrice(price) + (built.lowest[index] === datasetIndex ? ' · ' + chartI18n.lowest : '');
                },
            };
            return { built, colors, palette };
        };

        const renderComparisonChart = () => {
            if (!document.body.contains(chartCanvas) || typeof window.Chart === 'undefined') return;
            const data = chartState.materialIndex === -1
                ? comparisonChartData
                : chartLib.subset(comparisonChartData, chartState.materialIndex);
            const { built, colors, palette } = buildComparisonConfig(data);

            window._activeComparisonChart?.destroy();
            window.AdasiChart?.fitScrollWidth?.(chartCanvas, {
                categories: data.labels?.length || 0,
                series: data.datasets?.length || 0,
            });
            window._activeComparisonChart = new window.Chart(chartCanvas, built.config);
            chartCanvas.setAttribute('aria-label', [chartI18n.title, chartLib.summary(data, chartI18n, formatPrice)].filter(Boolean).join('. '));
            scaleButtons.forEach((button) => {
                button.setAttribute('aria-pressed', button.dataset.comparisonChartScale === chartState.mode ? 'true' : 'false');
            });

            // B3: Render supplier legend items with Total Price/kg (IDR) below each supplier icon
            const legendContainer = document.getElementById('comparisonChartLegend');
            if (legendContainer) {
                legendContainer.replaceChildren();
                const rawDatasets = comparisonChartData.datasets || [];
                const compactLegend = legendContainer.dataset.legendVariant === 'compact';
                rawDatasets.forEach((rawDs, dsIdx) => {
                    const listItem = document.createElement('div');
                    listItem.setAttribute('role', 'listitem');
                    listItem.className = 'tw:flex';

                    if (compactLegend) {
                        // Infor chart legend: square swatch + supplier name; the totals live in the key figures
                        // and the Commercial Overview tab. A hidden series is struck through, not dimmed.
                        const toggle = document.createElement('button');
                        toggle.type = 'button';
                        toggle.setAttribute('aria-pressed', 'true');
                        toggle.className = 'ui-focus-ring tw:inline-flex tw:min-h-6 tw:items-center tw:gap-1.5 tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:px-1.5 tw:text-ui-xs tw:text-on-surface tw:cursor-pointer tw:hover:bg-surface-container';
                        const square = document.createElement('span');
                        square.className = 'tw:inline-block tw:h-2.5 tw:w-2.5 tw:shrink-0';
                        square.setAttribute('aria-hidden', 'true');
                        square.style.backgroundColor = palette[dsIdx % palette.length] || colors.primary;
                        const name = document.createElement('span');
                        name.textContent = rawDs.label || ('Supplier ' + (dsIdx + 1));
                        toggle.append(square, name);
                        toggle.addEventListener('click', () => {
                            const chartInstance = window._activeComparisonChart;
                            if (!chartInstance) return;
                            const nextVisible = !chartInstance.isDatasetVisible(dsIdx);
                            chartInstance.setDatasetVisibility(dsIdx, nextVisible);
                            chartInstance.update();
                            toggle.setAttribute('aria-pressed', nextVisible ? 'true' : 'false');
                            toggle.classList.toggle('tw:line-through', !nextVisible);
                            square.style.opacity = nextVisible ? '1' : '0.35';
                        });
                        listItem.appendChild(toggle);
                        legendContainer.appendChild(listItem);
                        return;
                    }

                    const itemBtn = document.createElement('button');
                    itemBtn.type = 'button';
                    itemBtn.setAttribute('aria-pressed', 'true');
                    const isBest = Boolean(rawDs.is_best_total);
                    itemBtn.className = 'ui-focus-ring tw:flex tw:flex-col tw:items-start tw:gap-1 tw:rounded-ui-sm tw:border tw:px-3 tw:py-2 tw:text-left tw:transition-colors '
                        + (isBest ? 'ui-best-price-cell tw:border-success' : 'tw:border-outline-variant tw:bg-surface-container-low tw:hover:bg-surface-container');

                    const topRow = document.createElement('div');
                    topRow.className = 'tw:flex tw:items-center tw:gap-2';

                    const swatch = document.createElement('span');
                    swatch.className = 'tw:inline-block tw:h-3 tw:w-3 tw:shrink-0 tw:rounded-xs';
                    swatch.style.backgroundColor = palette[dsIdx % palette.length] || colors.primary;

                    const nameEl = document.createElement('span');
                    nameEl.className = 'tw:text-ui-xs tw:font-bold' + (isBest ? '' : ' tw:text-on-surface');
                    nameEl.textContent = rawDs.label || ('Supplier ' + (dsIdx + 1));

                    topRow.appendChild(swatch);
                    topRow.appendChild(nameEl);

                    if (isBest) {
                        const bestChip = document.createElement('span');
                        bestChip.className = 'ui-status-chip ui-status-chip--success tw:ms-1';
                        bestChip.textContent = comparisonCopy.bestTotal;
                        topRow.appendChild(bestChip);
                    }

                    const bottomRow = document.createElement('div');
                    bottomRow.className = 'ui-tabular-nums tw:text-ui-xs tw:font-semibold' + (isBest ? '' : ' tw:text-on-surface-variant');
                    const totalPerKg = rawDs.total_price_per_kg_idr;
                    bottomRow.textContent = totalPerKg != null && totalPerKg > 0
                        ? (comparisonCopy.totalPricePerKgIdr + ': ' + window.formatAnalyticMoney(totalPerKg, 'IDR'))
                        : '-';

                    itemBtn.appendChild(topRow);
                    itemBtn.appendChild(bottomRow);

                    itemBtn.addEventListener('click', () => {
                        const chartInstance = window._activeComparisonChart;
                        if (!chartInstance) return;
                        const visible = chartInstance.isDatasetVisible(dsIdx);
                        const nextVisible = !visible;
                        chartInstance.setDatasetVisibility(dsIdx, nextVisible);
                        chartInstance.update();
                        itemBtn.setAttribute('aria-pressed', nextVisible ? 'true' : 'false');
                        itemBtn.style.opacity = nextVisible ? '1' : '0.45';
                    });

                    listItem.appendChild(itemBtn);
                    legendContainer.appendChild(listItem);
                });
            }
        };

        // Bar colors are resolved at build time, so a theme/accent switch rebuilds the chart.
        renderActiveChart = renderComparisonChart;

        // Infor "Show Chart" dialog (resources/js/chart-dialog.js): record 1 is every material, then one
        // record per material; it opens on the material the page filter shows.
        const prNumber = typeof config.prNumber === 'string' ? config.prNumber : '';
        const materialRecords = () => [
            { label: chartI18n.allMaterials || '' },
            ...chartLib.axisLabels(comparisonChartData).map((label) => ({ label: Array.isArray(label) ? label.join(' ') : String(label ?? '') })),
        ];
        window.AdasiChartDialogProviders = window.AdasiChartDialogProviders || {};
        window.AdasiChartDialogProviders.interSupplierChartDialog = {
            records: materialRecords,
            index: () => chartState.materialIndex + 1,
            type: () => 'bar',
            types: () => ['bar', 'barH'],
            axes: () => [],
            ownTooltip: true,
            title: () => chartI18n.title || '',
            subtitle: (index) => {
                const scale = document.querySelector(`[data-comparison-chart-scale="${chartState.mode}"]`)?.textContent?.trim() || '';
                return [prNumber, materialRecords()[index]?.label, scale].filter(Boolean).join(' · ');
            },
            formatValue: formatPrice,
            build: ({ index }) => {
                const data = index <= 0 ? comparisonChartData : chartLib.subset(comparisonChartData, index - 1);
                return buildComparisonConfig(data).built.config;
            },
        };
        signal.addEventListener('abort', () => {
            if (window.AdasiChartDialogProviders) delete window.AdasiChartDialogProviders.interSupplierChartDialog;
        });

        scaleButtons.forEach((button) => {
            button.addEventListener('click', () => {
                chartState.mode = button.dataset.comparisonChartScale === 'relative' ? 'relative' : 'price';
                renderComparisonChart();
                const url = new URL(window.location.href);
                if (chartState.mode === 'relative') {
                    url.searchParams.set('chart_scale', 'relative');
                } else {
                    url.searchParams.delete('chart_scale');
                }
                window.syncComparisonState(url.toString());
            });
        });

        renderComparisonChart();

        if ('ResizeObserver' in window && chartCanvas.parentElement) {
            const chartResizeObserver = new ResizeObserver((entries) => {
                for (const entry of entries) {
                    if (entry.contentRect.width > 0 && entry.contentRect.height > 0 && window._activeComparisonChart) {
                        window._activeComparisonChart.resize();
                    }
                }
            });
            chartResizeObserver.observe(chartCanvas.parentElement);
            observers.push(chartResizeObserver);
        }

        const materialFilter = document.getElementById('comparisonMaterialFilter');
        if (materialFilter) {
            // PUR-05: the shared material state travels in the URL across tabs.
            materialFilter.addEventListener('change', function() {
                const option = this.selectedOptions[0];
                const url = new URL(window.location.href);
                if (this.value && option?.dataset.materialName) {
                    url.searchParams.set('material_name', option.dataset.materialName);
                    url.searchParams.set('shape', option.dataset.shape || '');
                } else {
                    url.searchParams.delete('material_name');
                    url.searchParams.delete('shape');
                }
                window.syncComparisonState(url.toString());
            });
            materialFilter.addEventListener('change', function() {
                const materialId = this.value;
                // Flush matrix composes Material, Find, and Views filters in inter-supplier-offer-grid.js.
                if (!document.querySelector('[data-inter-comparison-matrix]')) {
                    document.querySelectorAll('[data-comparison-row]').forEach((row) => {
                        row.classList.toggle('tw:hidden', materialId !== '' && row.dataset.materialId !== materialId);
                    });
                }

                // A supplier without an offer for the material stays a gap (subset keeps null).
                chartState.materialIndex = materialId === '' ? -1 : comparisonMaterialIds.indexOf(materialId);
                renderComparisonChart();
            });

            // Preselect from the shared URL state (another tab may have chosen the material).
            const params = new URLSearchParams(window.location.search);
            const wanted = params.get('material_name');
            if (wanted) {
                const options = [...materialFilter.options];
                const match = options.find((o) => o.dataset.materialName === wanted && (o.dataset.shape || '') === (params.get('shape') || ''))
                    || options.find((o) => o.dataset.materialName === wanted);
                if (match) {
                    materialFilter.value = match.value;
                    if (typeof window.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
                        window.dispatchEvent(new CustomEvent('set-select-value', {
                            detail: { id: 'comparisonMaterialFilter', value: match.value, silent: true },
                        }));
                    }
                    materialFilter.dispatchEvent(new Event('change'));
                }
            }
        }
    }

    // B5: Price Benchmark Year & Month filter controls
    const benchmarkYearSelect = document.getElementById('benchmarkYearSelect');
    const benchmarkMonthSelect = document.getElementById('benchmarkMonthSelect');
    const benchmarkResetBtn = document.getElementById('benchmarkPeriodResetBtn');
    const benchmarkYearInput = document.getElementById('comparisonBenchmarkYearInput');
    const benchmarkMonthInput = document.getElementById('comparisonBenchmarkMonthInput');

    const submitBenchmarkPeriodFilter = () => {
        if (benchmarkYearInput && benchmarkYearSelect) {
            benchmarkYearInput.value = benchmarkYearSelect.value;
        }
        if (benchmarkMonthInput && benchmarkMonthSelect) {
            benchmarkMonthInput.value = benchmarkMonthSelect.value;
        }
        comparisonFilterForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    };

    benchmarkYearSelect?.addEventListener('change', submitBenchmarkPeriodFilter);
    benchmarkMonthSelect?.addEventListener('change', submitBenchmarkPeriodFilter);
    benchmarkResetBtn?.addEventListener('click', () => {
        if (benchmarkYearSelect) benchmarkYearSelect.value = '';
        if (benchmarkMonthSelect) benchmarkMonthSelect.value = '';
        if (typeof window.dispatchEvent === 'function' && typeof CustomEvent === 'function') {
            window.dispatchEvent(new CustomEvent('set-select-value', { detail: { id: 'benchmarkYearSelect', value: '', silent: true } }));
            window.dispatchEvent(new CustomEvent('set-select-value', { detail: { id: 'benchmarkMonthSelect', value: '', silent: true } }));
        }
        submitBenchmarkPeriodFilter();
    });

    // Award previews & PO grouping
    const expandedSupplierGroups = new Set();
    const previewI18n = comparisonCopy.preview || {};
    const MAX_COLLAPSED_GROUP_ITEMS = 5;

    const applyPreviewSearchFilter = () => {
        const searchInput = document.getElementById('awardPreviewSearch');
        const previewContainer = document.getElementById('awardPreviewItems');
        if (!searchInput || !previewContainer) return;

        const query = searchInput.value.trim().toLowerCase();
        const rows = previewContainer.querySelectorAll('tbody tr[data-preview-row]');
        if (rows.length === 0) return;

        let visibleCount = 0;
        rows.forEach(row => {
            const haystack = row.dataset.searchText || '';
            const matched = query === '' || haystack.includes(query);
            row.hidden = !matched;
            if (matched) visibleCount++;
        });

        const emptyFilterRow = previewContainer.querySelector('[data-preview-empty-filter]');
        if (emptyFilterRow) {
            emptyFilterRow.hidden = visibleCount > 0;
        }
    };

    const updateAwardPreviews = () => {
        const radios = document.querySelectorAll('.award-radio:checked');
        const previewContainer = document.getElementById('awardPreviewItems');
        const groupContainer = document.getElementById('supplierGroupPreview');
        const searchInput = document.getElementById('awardPreviewSearch');
        const countBadge = document.getElementById('awardPreviewCountBadge');
        const groupCountBadge = document.getElementById('supplierGroupCountBadge');
        const footerSummary = document.getElementById('awardPreviewFooterSummary');

        if (!previewContainer || !groupContainer) return;

        const textElement = (tag, className, text) => {
            const element = document.createElement(tag);
            if (className) element.className = className;
            element.textContent = text;
            return element;
        };

        if (radios.length === 0) {
            if (searchInput) {
                searchInput.value = '';
                searchInput.disabled = true;
            }
            if (countBadge) countBadge.classList.add('tw:hidden');
            if (groupCountBadge) groupCountBadge.classList.add('tw:hidden');
            if (footerSummary) footerSummary.textContent = previewI18n.summaryEmpty;

            previewContainer.replaceChildren(textElement('div', 'tw:p-3 tw:text-on-surface-variant', previewI18n.emptyOffers));
            groupContainer.replaceChildren(textElement('div', 'tw:p-0.5 tw:text-on-surface-variant', previewI18n.emptyGroups));
            return;
        }

        if (searchInput) {
            searchInput.disabled = false;
        }

        const itemsList = textElement('table', 'ui-table ui-table--sm ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs', '');
        const thead = textElement('thead', 'tw:bg-surface-container-low tw:sticky tw:top-0 tw:z-1', '');
        const headRow = document.createElement('tr');
        const thNum = textElement('th', 'tw:text-end tw:w-8', '#');
        thNum.scope = 'col';
        const thMaterial = textElement('th', '', previewI18n.colMaterial);
        thMaterial.scope = 'col';
        const thSupplier = textElement('th', '', previewI18n.colSupplier);
        thSupplier.scope = 'col';
        const thPrice = textElement('th', 'tw:text-end tw:whitespace-nowrap', previewI18n.colPrice);
        thPrice.scope = 'col';
        headRow.append(thNum, thMaterial, thSupplier, thPrice);
        thead.append(headRow);

        const tbody = document.createElement('tbody');
        const supplierMap = new Map();

        radios.forEach((radio, index) => {
            const itemName = radio.dataset.prItemName || '';
            const supplierName = radio.dataset.supplierName || '';
            const supplierId = radio.dataset.supplierId || '';
            const price = radio.dataset.priceDisplay || '';

            const tr = document.createElement('tr');
            tr.dataset.previewRow = '1';
            tr.dataset.searchText = `${itemName} ${supplierName}`.toLowerCase();

            const tdNum = textElement('td', 'tw:text-end tw:text-on-surface-variant ui-tabular-nums', String(index + 1));
            const tdMaterial = textElement('td', 'tw:font-semibold tw:text-on-surface', itemName);
            const tdSupplier = textElement('td', 'tw:text-primary tw:font-semibold', supplierName);
            const tdPrice = textElement('td', 'tw:text-end ui-tabular-nums tw:whitespace-nowrap tw:text-on-surface', price);
            tr.append(tdNum, tdMaterial, tdSupplier, tdPrice);
            tbody.append(tr);

            if (!supplierMap.has(supplierId)) {
                supplierMap.set(supplierId, { id: supplierId, name: supplierName, items: [] });
            }
            supplierMap.get(supplierId).items.push(itemName);
        });

        const emptyFilterRow = document.createElement('tr');
        emptyFilterRow.dataset.previewEmptyFilter = '1';
        emptyFilterRow.hidden = true;
        const emptyFilterCell = textElement('td', 'tw:text-center tw:py-4 tw:text-on-surface-variant', previewI18n.noMatches);
        emptyFilterCell.colSpan = 4;
        emptyFilterRow.append(emptyFilterCell);
        tbody.append(emptyFilterRow);

        itemsList.append(thead, tbody);
        previewContainer.replaceChildren(itemsList);
        applyPreviewSearchFilter();

        const groups = textElement('div', 'tw:space-y-2', '');
        let poCount = 0;
        for (const supplier of supplierMap.values()) {
            poCount++;
            const group = textElement('div', 'tw:p-2.5 tw:rounded-ui-sm tw:bg-surface tw:border tw:border-outline-variant', '');

            const header = textElement('div', 'tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:mb-2', '');
            const title = textElement('div', 'tw:font-bold tw:text-ui-xs tw:text-primary', `PO #${poCount} · ${supplier.name}`);
            const itemCountChip = textElement(
                'span',
                'ui-status-chip ui-status-chip--neutral',
                window.AdasiI18n.choice('purchasing.js.item_count', supplier.items.length, { count: supplier.items.length })
            );
            header.append(title, itemCountChip);

            const chipsWrap = textElement('div', 'tw:flex tw:flex-wrap tw:gap-1', '');
            const hasOverflow = supplier.items.length > MAX_COLLAPSED_GROUP_ITEMS;
            const isExpanded = expandedSupplierGroups.has(supplier.id);
            const visibleItems = hasOverflow && !isExpanded
                ? supplier.items.slice(0, MAX_COLLAPSED_GROUP_ITEMS)
                : supplier.items;

            visibleItems.forEach(itemName => {
                chipsWrap.append(
                    textElement('span', 'tw:inline-flex tw:items-center tw:rounded-ui-xs tw:border tw:border-outline-variant tw:bg-surface-low tw:px-1.5 tw:py-0.5 tw:text-ui-xs tw:text-on-surface', itemName)
                );
            });

            group.append(header, chipsWrap);

            if (hasOverflow) {
                const toggleBtn = document.createElement('button');
                toggleBtn.type = 'button';
                toggleBtn.className = 'ui-focus-ring tw:border-0 tw:bg-transparent tw:p-0 tw:mt-1.5 tw:text-ui-xs tw:font-semibold tw:text-primary-text tw:hover:underline tw:cursor-pointer';
                toggleBtn.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
                toggleBtn.textContent = isExpanded
                    ? previewI18n.showLess
                    : previewI18n.moreTemplate.replace(':count', String(supplier.items.length - MAX_COLLAPSED_GROUP_ITEMS));
                toggleBtn.addEventListener('click', () => {
                    if (expandedSupplierGroups.has(supplier.id)) {
                        expandedSupplierGroups.delete(supplier.id);
                    } else {
                        expandedSupplierGroups.add(supplier.id);
                    }
                    updateAwardPreviews();
                });
                group.append(toggleBtn);
            }

            groups.append(group);
        }
        groupContainer.replaceChildren(groups);

        if (countBadge) {
            countBadge.textContent = window.AdasiI18n.choice('purchasing.js.item_count', radios.length, { count: radios.length });
            countBadge.classList.remove('tw:hidden');
        }
        if (groupCountBadge) {
            groupCountBadge.textContent = window.AdasiI18n.choice('purchasing.js.purchase_order_count', poCount, { count: poCount });
            groupCountBadge.classList.remove('tw:hidden');
        }
        if (footerSummary) {
            footerSummary.textContent = previewI18n.summaryTemplate
                .replace(':items', String(radios.length))
                .replace(':pos', String(poCount));
        }

        const arrivalInput = document.getElementById('poEstimatedArrival');
        const warningEl = document.getElementById('targetArrivalWarning');
        if (arrivalInput && warningEl) {
            const arrivalVal = arrivalInput.value;
            let isEarlier = false;
            if (arrivalVal) {
                radios.forEach(radio => {
                    const readyDate = radio.dataset.supplierEstimatedReady;
                    if (readyDate && arrivalVal < readyDate) {
                        isEarlier = true;
                    }
                });
            }
            warningEl.classList.toggle('tw:hidden', !isEarlier);
        }
    };

    const awardPreviewSearchInput = document.getElementById('awardPreviewSearch');
    if (awardPreviewSearchInput) {
        awardPreviewSearchInput.addEventListener('input', applyPreviewSearchFilter);
    }

    // M04-W: only the chosen offer's Order Qty / acceptance controls are
    // active; disabled inputs are not submitted, so one value per PR item.
    const matrixGrid = () => getAdasiMatrixGrid(matrixTable);
    // Inline cell hint (aria-invalid + popover); the server error stays authoritative on save.
    const validateOrderQty = (input) => {
        const grid = matrixGrid();
        if (!grid) return;
        const problem = input.disabled ? null : orderQtyProblem(input.value, input.max);
        if (problem === null) {
            if (input.dataset.matrixErrorId) grid.clearCellError(input);
            return;
        }
        grid.setCellError(input, problem === 'required' ? input.dataset.requiredMessage : input.dataset.rangeMessage);
    };
    const syncOrderQtyControls = () => {
        document.querySelectorAll('.award-radio').forEach(radio => {
            const control = radio.closest('td')?.querySelector('[data-order-qty-control]');
            if (!control) return;
            control.hidden = !radio.checked;
            control.querySelectorAll('input').forEach(input => { input.disabled = !radio.checked; });
            // A deselected offer is not submitted, so its hint no longer applies.
            if (!radio.checked) control.querySelectorAll('[data-order-qty-input]').forEach(validateOrderQty);
        });
    };
    const refreshOrderQtyHint = (input) => {
        const control = input.closest('[data-order-qty-control]');
        const hint = control?.querySelector('[data-order-qty-hint]');
        if (!hint) return;
        const value = Number(input.value);
        const delta = Number.isInteger(value) ? value - Number(control.dataset.requested) : null;
        hint.textContent = hint.dataset.template.replace('__DELTA__', delta === null ? '—' : (delta > 0 ? `+${delta}` : String(delta)));
    };
    document.querySelectorAll('[data-order-qty-input]').forEach(input => {
        input.addEventListener('input', () => refreshOrderQtyHint(input));
        input.addEventListener('input', () => validateOrderQty(input));
    });

    document.querySelectorAll('.award-radio').forEach(radio => {
        radio.addEventListener('change', updateAwardPreviews);
        radio.addEventListener('change', syncOrderQtyControls);
    });
    syncOrderQtyControls();

    const poEstimatedArrivalInput = document.getElementById('poEstimatedArrival');
    if (poEstimatedArrivalInput) {
        poEstimatedArrivalInput.addEventListener('change', updateAwardPreviews);
        poEstimatedArrivalInput.addEventListener('input', updateAwardPreviews);
    }

    updateAwardPreviews();
}

/** Releases the document listeners and observers of the current instance (tab swap). */
export function disposeInterSupplierComparison() {
    disposeActive?.();
}

/**
 * Initialises the tab once per rendered `#interSupplierConfig` (initial load and every
 * server-tab swap create a new one), so app.js and the inline tab dispatcher may both call it.
 */
export function bootInterSupplierComparison(doc = document) {
    const configEl = doc.getElementById(CONFIG_ID);
    if (!configEl || configEl.dataset.interSupplierReady === 'true') return false;
    const config = readInterSupplierConfig(doc);
    if (!config) return false;
    initInterSupplierComparison(doc, configEl, config);
    return true;
}

if (typeof window !== 'undefined') {
    window.AdasiInterSupplierComparison = Object.freeze({
        boot: bootInterSupplierComparison,
        dispose: disposeInterSupplierComparison,
        chart: interSupplierChart,
    });
}


export { interSupplierChart };
