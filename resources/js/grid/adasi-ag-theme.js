/**
 * ADASI AG Grid Community theme adapter (`themeQuartz.withParams`).
 *
 * Binds AG Grid's Theming API dynamically to live ADASI `--md-*` and `--ui-*` CSS custom properties
 * (Light + Dark 6-tier elevation + all 5 accent presets), enforces DESIGN.md §6.2 hybrid striping
 * (`variant="index"` full-row zebra vs `variant="detail"` uniform surface + `.ui-col-data-name`),
 * synchronizes all 5 `:root[data-density]` tiers live without recreating the grid, and extracts
 * page CSP nonces for strict style-src readiness.
 */

export const DEFAULT_DENSITY = 'comfortable';

export const DENSITY_METRICS = Object.freeze({
    spacious: Object.freeze({
        rowHeight: 44,
        headerHeight: 38,
        floatingFiltersHeight: 36,
        spacing: 7,
    }),
    comfortable: Object.freeze({
        rowHeight: 40,
        headerHeight: 34,
        floatingFiltersHeight: 34,
        spacing: 6,
    }),
    balanced: Object.freeze({
        rowHeight: 36,
        headerHeight: 32,
        floatingFiltersHeight: 32,
        spacing: 5,
    }),
    compact: Object.freeze({
        rowHeight: 32,
        headerHeight: 30,
        floatingFiltersHeight: 30,
        spacing: 4,
    }),
    dense: Object.freeze({
        rowHeight: 28,
        headerHeight: 28,
        floatingFiltersHeight: 28,
        spacing: 3,
    }),
});

export const STACKED_ROW_HEIGHTS = Object.freeze({
    spacious: 52,
    comfortable: 48,
    balanced: 44,
    compact: 40,
    dense: 36,
});

export const COARSE_FLOATING_FILTERS_HEIGHT = 48;

export const VALID_VARIANTS = Object.freeze(['index', 'detail']);

export function isCoarsePointer(win = typeof window !== 'undefined' ? window : null) {
    try {
        return Boolean(win?.matchMedia?.('(pointer: coarse)')?.matches);
    } catch {
        return false;
    }
}

export function normalizeGridVariant(variant) {
    return String(variant || '').trim().toLowerCase() === 'detail' ? 'detail' : 'index';
}

export function resolveDensityKey(rootEl = typeof document !== 'undefined' ? document.documentElement : null) {
    const raw = String(
        rootEl?.dataset?.density
        ?? rootEl?.getAttribute?.('data-density')
        ?? ''
    ).trim().toLowerCase();

    return Object.prototype.hasOwnProperty.call(DENSITY_METRICS, raw) ? raw : DEFAULT_DENSITY;
}

export function resolveDensityMetrics(densityKey = DEFAULT_DENSITY, { stacked = false, coarsePointer = false } = {}) {
    const key = Object.prototype.hasOwnProperty.call(DENSITY_METRICS, densityKey)
        ? densityKey
        : DEFAULT_DENSITY;

    const base = DENSITY_METRICS[key];
    return {
        ...base,
        ...(stacked ? { rowHeight: STACKED_ROW_HEIGHTS[key] } : {}),
        ...(coarsePointer ? { floatingFiltersHeight: Math.max(base.floatingFiltersHeight, COARSE_FLOATING_FILTERS_HEIGHT) } : {}),
    };
}

export function resolveThemeMode(rootEl = typeof document !== 'undefined' ? document.documentElement : null) {
    const raw = String(
        rootEl?.dataset?.theme
        ?? rootEl?.getAttribute?.('data-theme')
        ?? ''
    ).trim().toLowerCase();

    return raw === 'dark' ? 'dark' : 'light';
}

/**
 * Extract the active page CSP nonce for AG Grid's `styleNonce` option.
 * Prefers an explicit `<meta name="csp-nonce">` tag, falling back to any existing
 * nonce-bearing `<script>` or `<style>` element in the document.
 */
export function extractStyleNonce(doc = typeof document !== 'undefined' ? document : null) {
    if (!doc || typeof doc.querySelector !== 'function') {
        return undefined;
    }

    const metaNonce = doc.querySelector('meta[name="csp-nonce"]')?.getAttribute?.('content')?.trim();
    if (metaNonce) {
        return metaNonce;
    }

    const nonceEl = doc.querySelector('script[nonce], style[nonce]');
    if (!nonceEl) {
        return undefined;
    }

    const propNonce = typeof nonceEl.nonce === 'string' ? nonceEl.nonce.trim() : '';
    if (propNonce) {
        return propNonce;
    }

    const attrNonce = nonceEl.getAttribute?.('nonce')?.trim() || '';
    return attrNonce || undefined;
}

/**
 * Build pure-token AG Grid v36 `themeQuartz.withParams()` parameters.
 * Zero raw hex colors, zero decorative gradients or glows.
 */
export function buildAdasiThemeParams({
    variant = 'index',
    density = DEFAULT_DENSITY,
    mode = 'light',
    stacked = false,
} = {}) {
    const resolvedVariant = normalizeGridVariant(variant);
    const metrics = resolveDensityMetrics(density, { stacked });
    const isDark = mode === 'dark';

    return {
        backgroundColor: 'var(--md-surface)',
        foregroundColor: 'var(--md-on-surface)',
        textColor: 'var(--md-on-surface)',
        subtleTextColor: 'var(--md-on-surface-variant)',
        cellTextColor: 'var(--md-on-surface)',
        accentColor: 'var(--md-primary)',
        chromeBackgroundColor: 'var(--ui-table-header-bg)',
        headerBackgroundColor: 'var(--ui-table-header-bg)',
        headerTextColor: 'var(--md-on-surface)',
        headerCellHoverBackgroundColor: 'var(--md-surface-container-high)',
        headerFontFamily: 'var(--ui-font-sans)',
        headerFontSize: 13,
        headerFontWeight: 700,
        fontFamily: 'var(--ui-font-sans)',
        fontSize: 13,
        borderColor: 'var(--md-outline-variant)',
        wrapperBorder: false,
        wrapperBorderRadius: 0,
        rowBorder: { style: 'solid', width: 1, color: 'var(--md-outline-variant)' },
        headerRowBorder: { style: 'solid', width: 1, color: 'var(--md-outline)' },
        pinnedColumnBorder: { style: 'solid', width: 1, color: 'var(--md-outline-variant)' },
        pinnedRowBackgroundColor: 'var(--md-surface-container-low)',
        pinnedRowBorder: { style: 'solid', width: 1, color: 'var(--md-outline)' },
        pinnedRowFontWeight: 700,
        pinnedRowTextColor: 'var(--md-on-surface)',
        oddRowBackgroundColor: resolvedVariant === 'index'
            ? 'var(--ui-table-row-stripe-bg)'
            : 'var(--md-surface)',
        rowHoverColor: 'var(--ui-table-row-hover-bg)',
        selectedRowBackgroundColor: 'var(--md-primary-container)',
        focusShadow: 'inset 0 0 0 2px var(--md-primary)',
        inputBorder: { style: 'solid', width: 1, color: 'var(--ui-input-border)' },
        inputBackgroundColor: 'var(--md-surface)',
        inputTextColor: 'var(--md-on-surface)',
        inputFocusBorder: { style: 'solid', width: 1, color: 'var(--md-primary)' },
        inputFocusShadow: '0 0 0 2px color-mix(in srgb, var(--md-primary) 24%, transparent)',
        inputBorderRadius: 'var(--ui-radius-control)',
        menuBackgroundColor: 'var(--ui-menu-bg)',
        menuTextColor: 'var(--md-on-surface)',
        menuBorder: { style: 'solid', width: 1, color: 'var(--md-outline)' },
        menuShadow: 'var(--ui-shadow-2)',
        popupShadow: 'var(--ui-shadow-2)',
        dropdownShadow: 'var(--ui-shadow-2)',
        checkboxCheckedBackgroundColor: 'var(--md-primary)',
        checkboxCheckedBorderColor: 'var(--md-primary)',
        checkboxCheckedShapeColor: 'var(--md-on-primary)',
        checkboxUncheckedBackgroundColor: 'var(--md-surface)',
        checkboxUncheckedBorderColor: 'var(--md-outline-strong)',
        iconColor: 'var(--md-on-surface)',
        browserColorScheme: isDark ? 'dark' : 'light',
        rowHeight: metrics.rowHeight,
        headerHeight: metrics.headerHeight,
        spacing: metrics.spacing,
        cellHorizontalPaddingScale: 1,
        // autoHeight grids wrap their rows; the empty and no-match states live outside AG (adasi-ag-dom.js).
        autoHeightMinBodyHeight: 0,
    };
}

/**
 * Create an AG Grid Theme instance from a base theme (such as `themeQuartz`).
 */
export function createAdasiAgTheme({
    themeBase,
    variant = 'index',
    rootEl = typeof document !== 'undefined' ? document.documentElement : null,
    stacked = false,
} = {}) {
    if (!themeBase || typeof themeBase.withParams !== 'function') {
        throw new TypeError('createAdasiAgTheme requires a valid AG Grid themeBase with withParams().');
    }

    const density = resolveDensityKey(rootEl);
    const mode = resolveThemeMode(rootEl);
    return themeBase.withParams(buildAdasiThemeParams({ variant, density, mode, stacked }));
}

/**
 * Update live row/header/floating-filter geometry on an active AG Grid instance
 * when `:root[data-density]` changes, without destroying or recreating the grid.
 */
export function syncGridDensity(gridApi, densityKey = DEFAULT_DENSITY, { stacked = false, coarsePointer = false } = {}) {
    if (!gridApi || typeof gridApi.setGridOption !== 'function') {
        return null;
    }

    const metrics = resolveDensityMetrics(densityKey, { stacked, coarsePointer });
    gridApi.setGridOption('rowHeight', metrics.rowHeight);
    gridApi.setGridOption('headerHeight', metrics.headerHeight);
    gridApi.setGridOption('floatingFiltersHeight', metrics.floatingFiltersHeight);

    if (typeof gridApi.resetRowHeights === 'function') {
        gridApi.resetRowHeights();
    }

    return metrics;
}

/**
 * Observe `:root[data-density]` and `:root[data-theme]` mutations (plus Workspace Shell
 * `adasi:density-change` custom events) so live preference changes apply instantaneously.
 */
export function observeRootThemeAndDensity({
    rootEl = typeof document !== 'undefined' ? document.documentElement : null,
    win = typeof window !== 'undefined' ? window : null,
    onDensityChange = null,
    onThemeChange = null,
} = {}) {
    if (!rootEl) {
        return () => {};
    }

    let currentDensity = resolveDensityKey(rootEl);
    let currentMode = resolveThemeMode(rootEl);

    const handleSync = (forcedDensity = null) => {
        const nextDensity = forcedDensity && Object.prototype.hasOwnProperty.call(DENSITY_METRICS, forcedDensity)
            ? forcedDensity
            : resolveDensityKey(rootEl);
        const nextMode = resolveThemeMode(rootEl);

        if (nextDensity !== currentDensity) {
            currentDensity = nextDensity;
            if (typeof onDensityChange === 'function') {
                onDensityChange(nextDensity, resolveDensityMetrics(nextDensity));
            }
        }

        if (nextMode !== currentMode) {
            currentMode = nextMode;
            if (typeof onThemeChange === 'function') {
                onThemeChange(nextMode);
            }
        }
    };

    const ObserverCtor = win?.MutationObserver || (typeof MutationObserver !== 'undefined' ? MutationObserver : null);
    let observer = null;
    if (typeof ObserverCtor === 'function') {
        observer = new ObserverCtor(() => handleSync());
        observer.observe(rootEl, {
            attributes: true,
            attributeFilter: ['data-density', 'data-theme'],
        });
    }

    const onDensityEvent = (event) => {
        const eventDensity = String(event?.detail?.density || '').trim().toLowerCase();
        handleSync(eventDensity || null);
    };

    if (win && typeof win.addEventListener === 'function') {
        win.addEventListener('adasi:density-change', onDensityEvent);
    }

    let coarseMql = null;
    const onPointerChange = () => {
        if (typeof onDensityChange === 'function') {
            onDensityChange(currentDensity, resolveDensityMetrics(currentDensity, { coarsePointer: isCoarsePointer(win) }));
        }
    };
    try {
        coarseMql = typeof win?.matchMedia === 'function' ? win.matchMedia('(pointer: coarse)') : null;
        coarseMql?.addEventListener?.('change', onPointerChange);
    } catch {
        coarseMql = null;
    }

    return () => {
        observer?.disconnect?.();
        coarseMql?.removeEventListener?.('change', onPointerChange);
        if (win && typeof win.removeEventListener === 'function') {
            win.removeEventListener('adasi:density-change', onDensityEvent);
        }
    };
}
