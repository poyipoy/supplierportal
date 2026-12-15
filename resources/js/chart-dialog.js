/**
 * Infor LN chart dialog (`<x-ui.chart-dialog>`): an enlarged view of a page chart with Close,
 * Modify Chart, Refresh Chart, First/Previous/Next/Last record and a chart type list.
 *
 * The dialog owns no data. A page registers a provider under the dialog id before the user can
 * open it, and the dialog asks it for the records and a fresh Chart.js config on every render:
 *
 *   window.AdasiChartDialogProviders = window.AdasiChartDialogProviders || {};
 *   window.AdasiChartDialogProviders.historicalChartDialog = {
 *       records: () => [{ label: 'All selected materials' }, { label: 'SKD11' }],
 *       index: () => 0,                       // record shown first
 *       type: () => 'bar',                    // 'bar' | 'barH' | 'line'
 *       types: (index) => ['bar', 'barH', 'line'], // types offered for that record
 *       axes: (index, type) => [{ value: 'period', label: 'By Period' }],  // optional (Modify Chart)
 *       axis: () => 'period',
 *       title: (index) => '...', subtitle: (index) => '...',
 *       build: ({ index, type, axis }) => chartJsConfig | null,
 *       formatValue: (value) => 'Rp 1.000',
 *       refresh: async () => {},              // optional (Refresh Chart)
 *       ownTooltip: false,                    // true keeps the page tooltip callbacks
 *   };
 *
 * Opening and closing go through AdasiModal (`data-ui-modal-open`), so focus return, Escape and
 * the top-layer contract stay the shared ones.
 */

export const CHART_DIALOG_TYPES = ['bar', 'barH', 'line'];

/**
 * Dialog presentation of a page chart config, without mutating it.
 * - barH: Chart.js horizontal bars (indexAxis y); the value and category scales swap places, so
 *   the value axis keeps its title, dotted grid and money ticks.
 * - bars get square legend swatches; lines keep their point shapes (series stay distinguishable
 *   without color, DESIGN.md §7).
 * - the page's custom bar tooltip reads the vertical value, so the dialog uses the themed
 *   default tooltip with the value from the active value axis. A provider whose tooltip reads its
 *   own dataset fields (not the parsed axis) keeps it with `ownTooltip: true`.
 */
export function presentDialogConfig(config, { type = 'bar', formatValue = (value) => String(value ?? '-'), reducedMotion = false, ownTooltip = false } = {}) {
    if (!config || typeof config !== 'object') return null;
    const isBar = (config.type || 'bar') === 'bar';
    const horizontal = type === 'barH' && isBar;
    const options = { ...(config.options || {}) };
    const plugins = { ...(options.plugins || {}) };
    const scales = { ...(options.scales || {}) };

    if (horizontal) {
        options.indexAxis = 'y';
        const { x, y, ...rest } = scales;
        options.scales = { ...rest, ...(y ? { x: y } : {}), ...(x ? { y: x } : {}) };
        options.interaction = { mode: 'nearest', axis: 'y', intersect: true };
        // Room past the longest bar for value markers drawn at the bar end.
        const padding = options.layout?.padding;
        if (padding && typeof padding === 'object') {
            options.layout = { ...options.layout, padding: { ...padding, right: Math.max(Number(padding.right) || 0, 16) } };
        }
    } else {
        options.scales = scales;
    }

    const valueAxis = horizontal ? 'x' : 'y';
    const baseTooltip = plugins.tooltip && typeof plugins.tooltip === 'object' ? plugins.tooltip : {};
    if (!ownTooltip) {
        plugins.tooltip = {
            ...baseTooltip,
            enabled: true,
            external: undefined,
            callbacks: {
                ...(baseTooltip.callbacks || {}),
                label: (context) => ' ' + String(context?.dataset?.label ?? '') + ': ' + formatValue(context?.parsed?.[valueAxis]),
            },
        };
    }

    const legend = plugins.legend && typeof plugins.legend === 'object' ? plugins.legend : {};
    plugins.legend = {
        ...legend,
        display: true,
        position: 'bottom',
        align: 'center',
        labels: {
            ...(legend.labels || {}),
            ...(isBar ? { usePointStyle: true, pointStyle: 'rect' } : {}),
        },
    };

    options.plugins = plugins;
    options.responsive = true;
    options.maintainAspectRatio = false;
    if (reducedMotion) options.animation = false;

    return { ...config, options };
}

/**
 * Pixel height a horizontal bar chart needs so every category keeps a readable row: one row per
 * category (taller when several series share it) plus the value axis and legend band. The dialog
 * body scrolls, so a long period list grows downwards instead of squeezing bars to hairlines.
 */
export function horizontalPlotHeight(categories, seriesCount = 1) {
    const count = Math.max(0, Math.trunc(Number(categories) || 0));
    if (count === 0) return 0;
    const series = Math.max(1, Math.trunc(Number(seriesCount) || 1));
    const row = Math.min(48, 14 + 6 * (series - 1));
    return count * row + 96;
}

/** Clamps a record index into [0, count - 1]; an empty list maps to 0. */
export function clampRecordIndex(index, count) {
    const total = Math.max(0, Number(count) || 0);
    if (total === 0) return 0;
    const value = Math.trunc(Number(index) || 0);
    return Math.min(total - 1, Math.max(0, value));
}

/** Resolves Modify Chart axis options for the active record and chart type. */
export function resolveDialogAxes(provider, index, type) {
    const axes = typeof provider?.axes === 'function' ? provider.axes(index, type) : undefined;
    return Array.isArray(axes) ? axes : [];
}

const providerFor = (dialog) => {
    const registry = typeof window !== 'undefined' ? window.AdasiChartDialogProviders : null;
    return registry && dialog?.id ? registry[dialog.id] || null : null;
};

const call = (fn, ...args) => (typeof fn === 'function' ? fn(...args) : undefined);

function setNavDisabled(button, disabled) {
    button?.setAttribute('aria-disabled', disabled ? 'true' : 'false');
}

function createController(dialog) {
    const q = (selector) => dialog.querySelector(selector);
    const canvas = q('[data-chart-dialog-plot] canvas');
    const plotEl = q('[data-chart-dialog-plot] .ui-chart-dialog__plot');
    const titleEl = q('[data-chart-dialog-title]');
    const subtitleEl = q('[data-chart-dialog-subtitle]');
    const positionEl = q('[data-chart-dialog-position]');
    const statusEl = q('[data-chart-dialog-status]');
    const typeSelect = q('[data-chart-dialog-type]');
    const modifyBtn = q('[data-chart-dialog-modify]');
    const modifyPanel = q('[data-chart-dialog-modify-panel]');
    const axisGroup = q('[data-chart-dialog-axes]');
    const refreshBtn = q('[data-chart-dialog-refresh]');
    const emptyEl = q('[data-chart-dialog-empty]');
    const nav = {
        first: q('[data-chart-dialog-nav="first"]'),
        previous: q('[data-chart-dialog-nav="previous"]'),
        next: q('[data-chart-dialog-nav="next"]'),
        last: q('[data-chart-dialog-nav="last"]'),
    };
    const positionTemplate = positionEl?.dataset.template || ':current / :total';

    const state = { index: 0, type: 'bar', axis: null, chart: null, open: false, refreshing: false };

    const announce = (message) => {
        if (!statusEl || !message) return;
        statusEl.textContent = '';
        window.requestAnimationFrame?.(() => { statusEl.textContent = String(message); });
    };

    const destroyChart = () => {
        if (!state.chart) return;
        try { state.chart.destroy(); } catch {}
        state.chart = null;
    };

    const records = () => {
        const list = call(providerFor(dialog)?.records);
        return Array.isArray(list) ? list : [];
    };

    const syncTypes = () => {
        if (!typeSelect) return;
        const offered = call(providerFor(dialog)?.types, state.index);
        const allowed = Array.isArray(offered) && offered.length ? offered : CHART_DIALOG_TYPES;
        [...typeSelect.options].forEach((option) => {
            const ok = allowed.includes(option.value);
            option.hidden = !ok;
            option.disabled = !ok;
        });
        if (!allowed.includes(state.type)) state.type = allowed[0];
        typeSelect.value = state.type;
    };

    const syncAxes = () => {
        const list = resolveDialogAxes(providerFor(dialog), state.index, state.type);
        if (modifyBtn) modifyBtn.hidden = list.length < 2;
        if (list.length < 2) {
            if (modifyPanel) modifyPanel.hidden = true;
            modifyBtn?.setAttribute('aria-expanded', 'false');
            return;
        }
        if (!list.some((axis) => axis.value === state.axis)) state.axis = list[0].value;
        if (!axisGroup) return;
        const name = `${dialog.id}-axis`;
        axisGroup.replaceChildren(...list.map((axis) => {
            const label = document.createElement('label');
            label.className = 'ui-chart-dialog__choice';
            const input = document.createElement('input');
            input.type = 'radio';
            input.name = name;
            input.value = String(axis.value);
            input.checked = axis.value === state.axis;
            const text = document.createElement('span');
            text.textContent = String(axis.label ?? axis.value);
            label.append(input, text);
            return label;
        }));
    };

    const render = () => {
        if (!state.open) return;
        const provider = providerFor(dialog);
        const list = records();
        state.index = clampRecordIndex(state.index, list.length);
        syncTypes();
        syncAxes();

        const total = list.length;
        setNavDisabled(nav.first, state.index <= 0);
        setNavDisabled(nav.previous, state.index <= 0);
        setNavDisabled(nav.next, state.index >= total - 1);
        setNavDisabled(nav.last, state.index >= total - 1);
        if (positionEl) {
            positionEl.textContent = total > 0
                ? positionTemplate.replace(':current', String(state.index + 1)).replace(':total', String(total))
                : '';
        }

        const title = String(call(provider?.title, state.index) ?? list[state.index]?.label ?? '');
        const subtitle = String(call(provider?.subtitle, state.index) ?? '');
        if (titleEl) titleEl.textContent = title;
        if (subtitleEl) {
            subtitleEl.textContent = subtitle;
            subtitleEl.hidden = subtitle === '';
        }
        if (canvas && title) canvas.setAttribute('aria-label', subtitle ? `${title}. ${subtitle}` : title);

        destroyChart();
        if (typeof Chart === 'undefined' && typeof window !== 'undefined' && typeof window.AdasiLoadChartJs === 'function') {
            window.AdasiLoadChartJs();
        }
        const config = typeof Chart !== 'undefined'
            ? call(provider?.build, { index: state.index, type: state.type, axis: state.axis })
            : null;
        const presented = presentDialogConfig(config, {
            type: state.type,
            formatValue: typeof provider?.formatValue === 'function' ? provider.formatValue : undefined,
            reducedMotion: Boolean(window.AdasiChart?.reducedMotion?.()),
            ownTooltip: Boolean(provider?.ownTooltip),
        });
        if (emptyEl) emptyEl.hidden = Boolean(presented);
        if (canvas) canvas.hidden = !presented;
        if (plotEl) {
            const rows = presented?.options?.indexAxis === 'y'
                ? horizontalPlotHeight(presented.data?.labels?.length, presented.data?.datasets?.length)
                : 0;
            // The stylesheet height stays the floor; only a long horizontal list grows past it.
            plotEl.style.height = rows > 0 ? `max(min(60dvh, 30rem), ${rows}px)` : '';
            // A list taller than the stylesheet height scrolls, so the value axis moves to the top
            // where it stays next to the first rows instead of below the fold.
            if (rows > plotEl.clientHeight - 1 && presented.options.scales?.x) {
                presented.options.scales = { ...presented.options.scales, x: { ...presented.options.scales.x, position: 'top' } };
            }
        }
        if (presented && canvas) {
            state.chart = new Chart(canvas, presented);
        }
    };

    const go = (where) => {
        const total = records().length;
        const target = { first: 0, previous: state.index - 1, next: state.index + 1, last: total - 1 }[where];
        const next = clampRecordIndex(target, total);
        if (next === state.index) return;
        state.index = next;
        render();
        announce(records()[state.index]?.label || '');
    };

    Object.entries(nav).forEach(([where, button]) => {
        button?.addEventListener('click', () => {
            if (button.getAttribute('aria-disabled') === 'true') return;
            go(where);
        });
    });

    typeSelect?.addEventListener('change', () => {
        state.type = typeSelect.value;
        render();
    });

    modifyBtn?.addEventListener('click', () => {
        if (!modifyPanel) return;
        const expand = modifyPanel.hidden;
        modifyPanel.hidden = !expand;
        modifyBtn.setAttribute('aria-expanded', expand ? 'true' : 'false');
        if (expand) modifyPanel.querySelector('input:checked, input')?.focus();
    });

    axisGroup?.addEventListener('change', (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || input.type !== 'radio') return;
        state.axis = input.value;
        render();
    });

    refreshBtn?.addEventListener('click', async () => {
        const provider = providerFor(dialog);
        if (state.refreshing || typeof provider?.refresh !== 'function') return;
        state.refreshing = true;
        refreshBtn.setAttribute('aria-disabled', 'true');
        dialog.setAttribute('aria-busy', 'true');
        announce(refreshBtn.dataset.busyLabel || '');
        try {
            await provider.refresh();
            render();
            announce(refreshBtn.dataset.doneLabel || '');
        } catch {
            announce(refreshBtn.dataset.failedLabel || '');
        } finally {
            state.refreshing = false;
            refreshBtn.setAttribute('aria-disabled', 'false');
            dialog.removeAttribute('aria-busy');
        }
    });

    // Home/End and PageUp/PageDown move between records, like the Infor record scrollbar; arrow
    // keys stay with the chart readout and form controls keep their own keys.
    dialog.addEventListener('keydown', (event) => {
        if (event.altKey || event.ctrlKey || event.metaKey) return;
        const target = event.target;
        if (target instanceof HTMLSelectElement || target instanceof HTMLInputElement) return;
        const where = { Home: 'first', PageUp: 'previous', PageDown: 'next', End: 'last' }[event.key];
        if (!where) return;
        event.preventDefault();
        go(where);
    });

    dialog.addEventListener('adasi:modal-shown', () => {
        const provider = providerFor(dialog);
        state.open = true;
        state.index = Number(call(provider?.index)) || 0;
        state.type = String(call(provider?.type) || 'bar');
        state.axis = call(provider?.axis) ?? null;
        if (modifyPanel) modifyPanel.hidden = true;
        modifyBtn?.setAttribute('aria-expanded', 'false');
        if (refreshBtn) refreshBtn.hidden = typeof provider?.refresh !== 'function';
        render();
    });

    dialog.addEventListener('adasi:modal-hidden', () => {
        state.open = false;
        destroyChart();
    });

    return { render };
}

const controllers = new WeakMap();

export function bootChartDialogs(root = document) {
    if (!root?.querySelectorAll) return;
    const dialogs = root.matches?.('[data-adasi-chart-dialog]') ? [root] : [...root.querySelectorAll('[data-adasi-chart-dialog]')];
    dialogs.forEach((dialog) => {
        if (controllers.has(dialog)) return;
        controllers.set(dialog, createController(dialog));
    });
}

if (typeof window !== 'undefined') {
    // Chart.js bakes theme colors into the config, so an open dialog redraws on a theme or accent switch.
    ['adasi:theme-change', 'adasi:accent-change', 'adasi:chartjs-ready'].forEach((name) => {
        window.addEventListener(name, () => {
            document.querySelectorAll('dialog[data-adasi-chart-dialog][open]').forEach((dialog) => controllers.get(dialog)?.render());
        });
    });

    window.AdasiChartDialog = Object.freeze({
        boot: bootChartDialogs,
        rerender(dialog) {
            controllers.get(dialog)?.render();
        },
    });
}
