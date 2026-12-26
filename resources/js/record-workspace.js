/**
 * Infor LN record workspace controller (x-ui.record-workspace, detail pages).
 *
 * - Fixed-height split on the flush surface: measures the space below the workspace top edge,
 *   sets --ui-record-ws-height and data-record-fill="true" (record.css only splits when set),
 *   so no-JS, phones and short windows keep the stacked flow.
 * - Horizontal splitter via bindPaneSplitter() (pointer + ArrowUp/ArrowDown/Home/End/Enter,
 *   double-click reset), ratio persisted per record type in localStorage.
 * - Header and satellite tabs (AdasiTabs panes): remembers the active tab per record type in
 *   sessionStorage, opens the tab a URL hash points into, and opens the tab that holds a field
 *   reported by async-form-submit (adasi:reveal-field) or native validation (invalid).
 * - Satellite grids marked <x-ui.record-pane fill> get --ui-record-grid-height = the pane height.
 *
 * No HTML string injection: text only through textContent.
 */
import { bindPaneSplitter } from './splitter.js';

const BOOTED = new WeakSet();
const MIN_FILL_WIDTH = 768;
const MIN_FILL_HEIGHT = 480;
const MIN_GRID_HEIGHT = 160;
const TAB_STORAGE_PREFIX = 'adasi.record.';

/** Workspace height (px) so its bottom meets the viewport bottom, or null when the window is too small. */
export function resolveRecordFillHeight({ viewportWidth, viewportHeight, offsetTop, extraBelow = 0 }) {
    if (!(viewportWidth >= MIN_FILL_WIDTH) || !(viewportHeight >= MIN_FILL_HEIGHT)) return null;
    const height = Math.floor(viewportHeight - Math.max(0, offsetTop) - Math.max(0, extraBelow));
    return height >= 320 ? height : null;
}

/** Grid viewport height (px) that ends at the pane host bottom, never below MIN_GRID_HEIGHT. */
export function resolveRecordGridHeight({ hostBottom, viewportTop, footerHeight = 0 }) {
    if (![hostBottom, viewportTop].every(Number.isFinite)) return null;
    return Math.max(MIN_GRID_HEIGHT, Math.floor(hostBottom - viewportTop - Math.max(0, footerHeight) - 1));
}

/** Height under a scrolling viewport that belongs to its grid (status bar). A plain scroll region has none. */
export function recordFillFooter(viewport) {
    const grid = viewport.closest('[data-adasi-ag-grid]');
    return grid ? Math.max(0, grid.getBoundingClientRect().bottom - viewport.getBoundingClientRect().bottom) : 0;
}

export function recordTabStorageKey(recordKey, region) {
    return `${TAB_STORAGE_PREFIX}${recordKey}.tab.${region === 'top' ? 'top' : 'bottom'}`;
}

/** Hash target id: "#tab-lines" opens pane "lines"; "#anything" opens the pane that contains it. */
export function resolveHashTarget(hash) {
    const raw = String(hash || '').replace(/^#/, '');
    if (!raw || !/^[A-Za-z][\w:.-]*$/.test(raw)) return null;
    return raw.startsWith('tab-') ? { paneId: raw.slice(4), elementId: null } : { paneId: null, elementId: raw };
}

function readSession(win, key) {
    try {
        return win.sessionStorage?.getItem(key) || null;
    } catch {
        return null;
    }
}

function writeSession(win, key, value) {
    try {
        win.sessionStorage?.setItem(key, value);
    } catch {
        // Private mode: the tab still opens, it is just not remembered.
    }
}

function paneRegion(pane) {
    return pane?.closest?.('[data-record-top]') ? 'top' : 'bottom';
}

function showPane(doc, win, pane) {
    if (!pane?.id) return false;
    const tab = doc.getElementById(`${pane.id}-tab`);
    if (!tab) return false;
    if (tab.getAttribute('aria-selected') === 'true' && !pane.hidden) return true;
    if (win.AdasiTabs?.show) win.AdasiTabs.show(tab);
    else tab.click();
    return true;
}

export function bootRecordWorkspace(rootEl, { doc = document, win = window } = {}) {
    if (!rootEl || BOOTED.has(rootEl)) return null;
    BOOTED.add(rootEl);

    const recordKey = rootEl.dataset.recordKey || rootEl.id || 'record';
    const isFlush = doc.documentElement?.dataset?.surface === 'flush';
    const isSplit = rootEl.dataset.recordVariant === 'split';
    const topEl = rootEl.querySelector('[data-record-top]');
    const bottomEl = rootEl.querySelector('[data-record-bottom]');
    const splitterEl = rootEl.querySelector('[data-record-splitter]');
    const liveEl = rootEl.querySelector('[data-record-live]');
    const resizedTemplate = rootEl.dataset.resizedTemplate || '';
    let frame = null;
    let splitter = null;
    const parseBound = (raw, fallback) => {
        if (raw === undefined || raw === null || raw === '') return fallback;
        const num = Number(raw);
        return Number.isFinite(num) && num >= 0 ? num : fallback;
    };

    const announce = (ratio) => {
        if (!liveEl || !resizedTemplate) return;
        liveEl.textContent = '';
        win.requestAnimationFrame?.(() => {
            liveEl.textContent = resizedTemplate.replace('__RATIO__', String(ratio));
        });
    };

    const fitGrids = () => {
        const fillOn = rootEl.dataset.recordFill === 'true';
        rootEl.querySelectorAll('[data-record-fill-pane]').forEach((pane) => {
            if (!fillOn || pane.hidden) {
                if (!fillOn) pane.style.removeProperty('--ui-record-grid-height');
                return;
            }
            const host = pane.closest('.ui-record-ws__panes') || pane;
            const viewport = pane.querySelector('.ui-ag-grid__viewport, [data-record-fill-scroll]');
            if (!viewport) return;
            const height = resolveRecordGridHeight({
                hostBottom: host.getBoundingClientRect().bottom,
                viewportTop: viewport.getBoundingClientRect().top,
                footerHeight: recordFillFooter(viewport),
            });
            if (height !== null) pane.style.setProperty('--ui-record-grid-height', `${height}px`);
        });
    };

    const fit = () => {
        frame = null;
        if (!isFlush || !isSplit || !topEl || !bottomEl) return;
        const viewportWidth = win.innerWidth || doc.documentElement.clientWidth || 0;
        const viewportHeight = win.innerHeight || doc.documentElement.clientHeight || 0;
        const offsetTop = rootEl.getBoundingClientRect().top + (win.scrollY || 0);
        let height = resolveRecordFillHeight({ viewportWidth, viewportHeight, offsetTop });
        if (height === null) {
            delete rootEl.dataset.recordFill;
            rootEl.style.removeProperty('--ui-record-ws-height');
        } else {
            rootEl.style.setProperty('--ui-record-ws-height', `${height}px`);
            rootEl.dataset.recordFill = 'true';
            // Ancestor padding/borders below the workspace would still scroll the page: take them off once.
            const overflow = doc.documentElement.scrollHeight - viewportHeight;
            if (overflow > 0 && overflow < height / 2) {
                height -= overflow;
                rootEl.style.setProperty('--ui-record-ws-height', `${height}px`);
            }
        }
        splitter?.sync?.();
        fitGrids();
    };

    const scheduleFit = () => {
        if (frame !== null) return;
        frame = typeof win.requestAnimationFrame === 'function' ? win.requestAnimationFrame(fit) : (fit(), null);
    };

    splitter = isFlush && isSplit && splitterEl && topEl && bottomEl
        ? bindPaneSplitter({
            rootEl,
            splitterEl,
            firstEl: topEl,
            secondEl: bottomEl,
            storageKey: `record.${recordKey}`,
            defaultRatio: parseBound(rootEl.dataset.defaultRatio, 40),
            minRatio: parseBound(rootEl.dataset.minRatio, 0),
            maxRatio: parseBound(rootEl.dataset.maxRatio, 100),
            cssVar: '--ui-record-top-ratio',
            isEnabled: () => rootEl.dataset.recordFill === 'true',
            announce,
            onChange: () => win.requestAnimationFrame?.(fitGrids),
            windowRef: win,
        })
        : null;

    // Tabs: remember per region, refit grids when a pane appears.
    rootEl.addEventListener('adasi:tab-shown', (event) => {
        const pane = event.detail?.pane;
        if (!pane || !rootEl.contains(pane) || !pane.matches?.('[data-record-pane]')) return;
        writeSession(win, recordTabStorageKey(recordKey, paneRegion(pane)), pane.id);
        scheduleFit();
    });

    const openPaneFor = (element) => {
        const pane = element?.closest?.('[data-record-pane]');
        if (!pane || !rootEl.contains(pane) || !pane.hidden) return false;
        return showPane(doc, win, pane);
    };

    rootEl.addEventListener('adasi:reveal-field', (event) => openPaneFor(event.detail?.element), true);
    rootEl.addEventListener('invalid', (event) => openPaneFor(event.target), true);

    // Initial tabs: a URL hash wins, then the tab remembered for this record type.
    const restoreTabs = () => {
        const target = resolveHashTarget(win.location?.hash);
        let hashPane = null;
        if (target?.paneId) {
            const pane = doc.getElementById(target.paneId);
            if (pane && rootEl.contains(pane) && pane.matches('[data-record-pane]') && showPane(doc, win, pane)) hashPane = pane;
        } else if (target?.elementId) {
            const element = doc.getElementById(target.elementId);
            if (element && rootEl.contains(element)) {
                const pane = element.matches('[data-record-pane]') ? element : element.closest('[data-record-pane]');
                if (pane && showPane(doc, win, pane)) {
                    hashPane = pane;
                    win.requestAnimationFrame?.(() => element.scrollIntoView?.({ block: 'start' }));
                }
            }
        }
        [['top', topEl], ['bottom', bottomEl]].forEach(([region, regionEl]) => {
            if (!regionEl || (hashPane && regionEl.contains(hashPane))) return;
            const stored = readSession(win, recordTabStorageKey(recordKey, region));
            const pane = stored ? doc.getElementById(stored) : null;
            if (pane && regionEl.contains(pane) && pane.matches('[data-record-pane]')) showPane(doc, win, pane);
        });
    };

    restoreTabs();
    fit();
    win.addEventListener('resize', scheduleFit);
    win.addEventListener('load', scheduleFit, { once: true });
    doc.fonts?.ready?.then?.(scheduleFit).catch?.(() => {});

    return {
        fit,
        splitter,
        destroy: () => {
            win.removeEventListener('resize', scheduleFit);
            splitter?.destroy();
            BOOTED.delete(rootEl);
        },
    };
}

export function bootRecordWorkspaces(root = document) {
    const scope = root?.querySelectorAll ? root : document;
    return [...scope.querySelectorAll('[data-record-workspace]')].map((el) => bootRecordWorkspace(el));
}
