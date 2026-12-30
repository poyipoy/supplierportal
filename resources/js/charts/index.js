import { ensureChartJs, ensureRadarController } from './chartjs-runtime.js';
import { adasiCrosshairXY } from './plugins/crosshair-xy.js';
import { adasiDirectLabels } from './plugins/direct-labels.js';
import { adasiReferenceLines } from './plugins/reference-lines.js';
import { buildTonalStackDatasets, renderGrayscaleLegend } from './tonal-stack.js';
import { downloadCsvFile, exportChartFramePng } from './export-frame.js';
import { bootChartToolbar, syncChartTableDialog } from './toolbar.js';

// Chart instances live strictly in WeakMap (never inside Alpine reactive Proxy state).
const controllers = new WeakMap();
const deferredCleanups = new WeakMap();
const renderers = new Map();
const payloadCache = new Map();
const PAYLOAD_CACHE_MS = 10000;
const loaderRegistry = [
    ['scorecard-', () => import('./renderers/scorecard.js')],
    ['pricing-', () => import('./renderers/pricing.js')],
    ['operations-', () => import('./renderers/operations.js')],
];

export function registerAnalyticsChartRenderer(kind, renderFn) {
    if (typeof kind === 'string' && typeof renderFn === 'function') {
        renderers.set(kind, renderFn);
    }
}

export function registerAnalyticsLoader(prefix, importer) {
    if (typeof prefix === 'string' && typeof importer === 'function') {
        loaderRegistry.push([prefix, importer]);
    }
}

async function ensureRendererForKind(kind) {
    if (renderers.has(kind)) return renderers.get(kind);
    const match = loaderRegistry.find(([prefix]) => kind.startsWith(prefix));
    if (match) {
        const mod = await match[1]();
        if (typeof mod?.register === 'function') {
            mod.register(registerAnalyticsChartRenderer);
        }
    }
    return renderers.get(kind) || null;
}

async function fetchPayload(urlString, { bypassCache = false } = {}) {
    const now = Date.now();
    if (!bypassCache) {
        const cached = payloadCache.get(urlString);
        if (cached && cached.expiresAt > now) {
            return cached.promise;
        }
    }

    const promise = fetch(urlString, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
    }).then((response) => {
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        return response.json();
    }).catch((error) => {
        if (payloadCache.get(urlString)?.promise === promise) {
            payloadCache.delete(urlString);
        }
        throw error;
    });

    payloadCache.set(urlString, { promise, expiresAt: now + PAYLOAD_CACHE_MS });
    return promise;
}

export async function yieldToMain() {
    if (typeof window !== 'undefined' && window.scheduler && typeof window.scheduler.yield === 'function') {
        return window.scheduler.yield();
    }
    return new Promise((resolve) => setTimeout(resolve, 0));
}

export function getAnalyticsChartKit() {
    return {
        ensureChartJs,
        ensureRadarController,
        plugins: {
            adasiCrosshairXY,
            adasiDirectLabels,
            adasiReferenceLines,
        },
        buildTonalStackDatasets,
        renderGrayscaleLegend,
        exportChartFramePng,
        downloadCsvFile,
        yieldToMain,
    };
}

function setFrameState(frameEl, state, message = '', { hasCsvData, hasRenderedChart = false } = {}) {
    frameEl.dataset.chartState = state;
    const progressEl = frameEl.querySelector('[data-adasi-chart-progress]');
    const errorEl = frameEl.querySelector('[data-adasi-chart-error]');
    const emptyEl = frameEl.querySelector('[data-adasi-chart-empty]');
    const plotEl = frameEl.querySelector('[data-adasi-chart-plot]');
    const customEl = frameEl.querySelector('[data-adasi-chart-custom]');
    const canvas = frameEl.querySelector('canvas');

    if (progressEl) progressEl.hidden = state !== 'loading';
    if (errorEl) {
        errorEl.hidden = state !== 'error';
        const msgNode = errorEl.querySelector('[data-adasi-chart-error-text]');
        if (msgNode && message) msgNode.textContent = message;
    }
    const hidePlot = state === 'empty' || (state === 'error' && !hasRenderedChart);
    if (emptyEl) emptyEl.hidden = state !== 'empty';
    if (plotEl) plotEl.hidden = hidePlot;
    if (customEl) customEl.hidden = hidePlot;
    if (canvas) canvas.hidden = hidePlot;

    if (state === 'empty') {
        const tbody = frameEl.querySelector('[data-adasi-chart-table-body]');
        if (tbody) tbody.replaceChildren();
    }

    const csvEnabled = state === 'ready' && hasCsvData !== false;
    frameEl.querySelectorAll('[data-chart-action="export-png"]').forEach((btn) => {
        btn.setAttribute('aria-disabled', state === 'ready' ? 'false' : 'true');
    });
    frameEl.querySelectorAll('[data-chart-action="export-csv"]').forEach((btn) => {
        btn.setAttribute('aria-disabled', csvEnabled ? 'false' : 'true');
    });
    syncChartTableDialog(frameEl, { hasCsvData: csvEnabled });
}

export function destroyAnalyticsChart(frameEl) {
    if (!frameEl) return;
    const cancelDeferred = deferredCleanups.get(frameEl);
    if (cancelDeferred) {
        deferredCleanups.delete(frameEl);
        cancelDeferred();
    }
    const state = controllers.get(frameEl);
    if (!state) return;
    state.destroyed = true;
    state.abort?.abort();
    state.abort = null;
    state.listenerAbort?.abort();
    state.listenerAbort = null;
    if (state.resizeRaf) {
        cancelAnimationFrame(state.resizeRaf);
        state.resizeRaf = 0;
    }
    state.resizeObserver?.disconnect?.();
    state.resizeObserver = null;
    if (state.onThemeChange) {
        window.removeEventListener('adasi:theme-change', state.onThemeChange);
        window.removeEventListener('adasi:accent-change', state.onThemeChange);
        state.onThemeChange = null;
    }
    if (state.chart) {
        try {
            state.chart.destroy();
        } catch {
            // Ignore errors tearing down detached canvases.
        }
        state.chart = null;
    }
    controllers.delete(frameEl);
}

async function mountAnalyticsFrame(frameEl) {
    if (!frameEl || controllers.has(frameEl)) return;

    const canvas = frameEl.querySelector('canvas');
    const kind = frameEl.dataset.analyticsKind || '';
    const endpoint = frameEl.dataset.analyticsEndpoint || '';
    const state = {
        chart: null,
        abort: null,
        listenerAbort: typeof AbortController === 'function' ? new AbortController() : null,
        payload: null,
        lastParams: null,
        resizeObserver: null,
        resizeRaf: 0,
        onThemeChange: null,
        destroyed: false,
        hasRendered: false,
        exportMeta: () => ({
            title: frameEl.dataset.chartTitle || canvas?.getAttribute('aria-label') || 'Chart',
            subtitle: frameEl.dataset.chartSubtitle || '',
            directionLabel: frameEl.dataset.chartDirectionLabel || '',
            formulaVersion: frameEl.dataset.chartFormulaVersion || '',
            scopeText: frameEl.querySelector('[data-adasi-chart-scope]')?.textContent?.trim() || '',
            filename: frameEl.dataset.exportFilename || frameEl.dataset.chartTitle || 'adasi-chart',
            legendItems: [],
        }),
        csvData: () => ({ columns: [], rows: [] }),
    };
    controllers.set(frameEl, state);

    const hasCsvRows = () => {
        const csv = state.csvData();
        return Array.isArray(csv?.columns) && csv.columns.length > 0
            && Array.isArray(csv?.rows) && csv.rows.length > 0;
    };

    bootChartToolbar(frameEl, {
        hasCsvData: hasCsvRows,
        onExportPng: async () => {
            if (!canvas) return false;
            const ok = await exportChartFramePng(canvas, state.exportMeta());
            if (ok) {
                document.dispatchEvent(new CustomEvent('adasi:chart:exported', {
                    detail: { chartId: canvas.id || '', format: 'png' },
                }));
            }
            return ok;
        },
        onExportCsv: () => {
            const { columns, rows } = state.csvData();
            if (Array.isArray(columns) && columns.length > 0 && Array.isArray(rows) && rows.length > 0) {
                downloadCsvFile(columns, rows, `${frameEl.dataset.exportFilename || 'adasi-chart'}.csv`);
                document.dispatchEvent(new CustomEvent('adasi:chart:exported', {
                    detail: { chartId: canvas?.id || '', format: 'csv' },
                }));
                return true;
            }
            return false;
        },
    });

    if (!endpoint || !kind) return;

    const renderPayload = async (payload, abort, { emitEvent = true } = {}) => {
        const needsCanvas = frameEl.dataset.analyticsNoCanvas !== 'true';
        const [ChartCtor, renderer] = await Promise.all([
            needsCanvas ? Promise.resolve(ensureChartJs()) : Promise.resolve(null),
            ensureRendererForKind(kind),
        ]);

        if (abort.signal.aborted || state.destroyed || !frameEl.isConnected) return;

        if (!renderer) {
            throw new Error(`Unknown analytics chart renderer: ${kind}`);
        }

        if (state.chart) {
            state.chart.destroy();
            state.chart = null;
            state.hasRendered = false;
        }

        const result = await renderer({
            frameEl,
            canvas,
            Chart: ChartCtor,
            payload,
            kit: getAnalyticsChartKit(),
            reload: (params, opts) => loadAndRender(params, opts),
        });

        if (abort.signal.aborted || state.destroyed || !frameEl.isConnected) {
            result?.chart?.destroy?.();
            return;
        }

        if (!result || result.empty) {
            state.hasRendered = false;
            state.csvData = () => ({ columns: [], rows: [] });
            setFrameState(frameEl, 'empty', '', { hasCsvData: false });
            return;
        }

        state.chart = result.chart || null;
        state.hasRendered = true;
        if (typeof result.exportMeta === 'function') state.exportMeta = result.exportMeta;
        if (typeof result.csvData === 'function') state.csvData = result.csvData;
        setFrameState(frameEl, 'ready', '', { hasCsvData: hasCsvRows() });
        if (emitEvent) {
            document.dispatchEvent(new CustomEvent('adasi:chart:rendered', {
                detail: { chartId: canvas?.id || '', kind },
            }));
        }
    };

    const loadAndRender = async (extraParams = undefined, { bypassCache = false } = {}) => {
        if (state.destroyed || !frameEl.isConnected) {
            destroyAnalyticsChart(frameEl);
            return;
        }
        state.abort?.abort();
        const abort = new AbortController();
        state.abort = abort;
        if (extraParams !== undefined) {
            state.lastParams = extraParams && typeof extraParams === 'object'
                ? { ...(state.lastParams || {}), ...extraParams }
                : null;
        }
        const activeParams = state.lastParams;
        setFrameState(frameEl, 'loading');

        try {
            const url = new URL(endpoint, window.location.origin);
            if (activeParams && typeof activeParams === 'object') {
                Object.entries(activeParams).forEach(([k, v]) => {
                    if (v === null || v === undefined || v === '') url.searchParams.delete(k);
                    else url.searchParams.set(k, String(v));
                });
            }

            const payload = await fetchPayload(url.toString(), { bypassCache });
            if (abort.signal.aborted || state.destroyed || !frameEl.isConnected) return;
            state.payload = payload;
            await renderPayload(payload, abort, { emitEvent: true });
        } catch (err) {
            if (err?.name === 'AbortError' || state.destroyed) return;
            setFrameState(frameEl, 'error', frameEl.dataset.errorFallback || 'Could not load the latest data.', {
                hasCsvData: false,
                hasRenderedChart: state.hasRendered,
            });
            document.dispatchEvent(new CustomEvent('adasi:chart:failed', {
                detail: { chartId: canvas?.id || '', kind },
            }));
        }
    };

    const rerenderFromState = async () => {
        if (state.destroyed || !frameEl.isConnected) {
            destroyAnalyticsChart(frameEl);
            return;
        }
        if (!state.payload) {
            await loadAndRender(undefined);
            return;
        }
        state.abort?.abort();
        const abort = new AbortController();
        state.abort = abort;
        try {
            await renderPayload(state.payload, abort, { emitEvent: false });
        } catch (err) {
            if (err?.name === 'AbortError' || state.destroyed) return;
            setFrameState(frameEl, 'error', frameEl.dataset.errorFallback || 'Could not load the latest data.', {
                hasCsvData: false,
                hasRenderedChart: state.hasRendered,
            });
        }
    };

    state.reload = loadAndRender;

    const listenerOpts = state.listenerAbort ? { signal: state.listenerAbort.signal } : undefined;
    frameEl.querySelector('[data-adasi-chart-retry]')?.addEventListener(
        'click',
        () => loadAndRender(undefined, { bypassCache: true }),
        listenerOpts,
    );
    frameEl.addEventListener('adasi:chart:reload', (event) => {
        const hasParams = Boolean(event.detail && Object.prototype.hasOwnProperty.call(event.detail, 'params'));
        const bypassCache = Boolean(event.detail?.bypassCache);
        if (!hasParams && !bypassCache && state.payload) {
            void rerenderFromState();
            return;
        }
        void loadAndRender(hasParams ? event.detail.params : undefined, { bypassCache });
    }, listenerOpts);

    const onThemeChange = () => {
        if (!frameEl.isConnected) {
            destroyAnalyticsChart(frameEl);
            return;
        }
        if (state.payload && renderers.has(kind)) {
            void rerenderFromState();
        }
    };
    state.onThemeChange = onThemeChange;
    window.addEventListener('adasi:theme-change', onThemeChange, listenerOpts);
    window.addEventListener('adasi:accent-change', onThemeChange, listenerOpts);

    if ('ResizeObserver' in window && canvas?.parentElement) {
        state.resizeObserver = new ResizeObserver(() => {
            if (!frameEl.isConnected) {
                destroyAnalyticsChart(frameEl);
                return;
            }
            if (!state.chart) return;
            cancelAnimationFrame(state.resizeRaf);
            state.resizeRaf = requestAnimationFrame(() => state.chart?.resize());
        });
        state.resizeObserver.observe(canvas.parentElement);
    }

    await loadAndRender();
}

export function bootAnalyticsCharts(root = document) {
    const frames = [...root.querySelectorAll('[data-adasi-analytics-chart]')];
    if (frames.length === 0) return;

    const supportsContentVisibility = typeof document !== 'undefined'
        && 'contentVisibility' in document.documentElement.style;

    frames.forEach((frameEl) => {
        if (controllers.has(frameEl) || deferredCleanups.has(frameEl)) return;
        const isDeferred = frameEl.dataset.adasiChartDeferred === 'true';
        if (!isDeferred) {
            mountAnalyticsFrame(frameEl);
            return;
        }

        // Guard with single-shot bootOnce wired to contentvisibilityautostatechange,
        // IntersectionObserver, and an idle fallback so charts inside nested ERP scroll
        // panes never stay permanently unmounted while still protecting initial LCP.
        let booted = false;
        let disposed = false;
        let io = null;
        let idleId = 0;
        const cvAbort = typeof AbortController === 'function' ? new AbortController() : null;
        const tableDialog = frameEl.querySelector('dialog[data-adasi-chart-table-dialog]');
        const stopPendingTriggers = () => {
            io?.disconnect();
            io = null;
            tableDialog?.removeEventListener('adasi:modal-show', bootOnce);
            if (idleId) {
                if (typeof window.cancelIdleCallback === 'function') window.cancelIdleCallback(idleId);
                else clearTimeout(idleId);
                idleId = 0;
            }
        };
        const cleanupDeferred = () => {
            disposed = true;
            stopPendingTriggers();
            cvAbort?.abort();
        };
        deferredCleanups.set(frameEl, cleanupDeferred);

        const bootOnce = () => {
            if (booted || disposed || !frameEl.isConnected) return;
            booted = true;
            stopPendingTriggers();
            mountAnalyticsFrame(frameEl);
        };

        tableDialog?.addEventListener('adasi:modal-show', bootOnce, { once: true });
        if (supportsContentVisibility) {
            frameEl.addEventListener('contentvisibilityautostatechange', (event) => {
                if (disposed || event.skipped) return;
                if (!booted) {
                    bootOnce();
                    return;
                }
                const mounted = controllers.get(frameEl);
                if (!mounted?.chart || mounted.destroyed || !frameEl.isConnected) return;
                if (typeof requestAnimationFrame === 'function') {
                    cancelAnimationFrame(mounted.resizeRaf);
                    mounted.resizeRaf = requestAnimationFrame(() => mounted.chart?.resize());
                } else {
                    mounted.chart.resize();
                }
            }, cvAbort ? { signal: cvAbort.signal } : undefined);
        }
        if ('IntersectionObserver' in window) {
            io = new IntersectionObserver((entries) => {
                if (entries.some((entry) => entry.isIntersecting)) {
                    bootOnce();
                }
            }, { rootMargin: '350px' });
            io.observe(frameEl);
        }
        const rect = frameEl.getBoundingClientRect();
        if (rect.top < window.innerHeight + 350 || (!supportsContentVisibility && !('IntersectionObserver' in window))) {
            bootOnce();
        } else if (typeof window.requestIdleCallback === 'function') {
            idleId = window.requestIdleCallback(() => bootOnce(), { timeout: 1500 });
        } else {
            idleId = setTimeout(() => bootOnce(), 1200);
        }
    });
}

if (typeof window !== 'undefined') {
    window.AdasiAnalyticsCharts = Object.freeze({
        boot: bootAnalyticsCharts,
        destroy: destroyAnalyticsChart,
        register: registerAnalyticsChartRenderer,
        kit: getAnalyticsChartKit,
    });
}
