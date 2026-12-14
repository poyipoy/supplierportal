/**
 * Price Comparison on the Flush surface (x-purchasing.comparison-toolbar):
 *
 * - The view tabs live inside the server-tab fragment, so a tab click replaces the element that had focus.
 *   After the swap, focus goes back to the tab the user activated (WCAG 2.4.3) instead of <body>.
 * - vs Best period zoom: the lookup lists Purchasing periods; the picked periods become one month range in
 *   the hidden date_from/date_to inputs (Y-m). `adasi:date-range-commit` is re-dispatched on
 *   #vsBestMonthRange so the existing vs Best script reloads its grid exactly as it did for the calendar.
 *
 * Listeners are bound once on document; every fragment swap reuses them.
 */

const pad = (value) => String(value).padStart(2, '0');

/**
 * Month range covered by picked periods. A period with month null is annual (Jan..Dec).
 * Returns null when no item carries a usable year.
 *
 * @param {Array<{meta?: {year?: number|string, month?: number|string|null}}>} items
 * @returns {{from: string, to: string}|null}
 */
export function periodRange(items) {
    let min = null;
    let max = null;
    (items || []).forEach((item) => {
        const year = Number(item?.meta?.year);
        if (!Number.isInteger(year) || year < 1900 || year > 9999) return;
        const rawMonth = item?.meta?.month;
        const month = rawMonth === null || rawMonth === undefined || rawMonth === '' ? null : Number(rawMonth);
        if (month !== null && (!Number.isInteger(month) || month < 1 || month > 12)) return;
        const start = year * 100 + (month ?? 1);
        const end = year * 100 + (month ?? 12);
        if (min === null || start < min) min = start;
        if (max === null || end > max) max = end;
    });
    if (min === null || max === null) return null;

    return {
        from: `${Math.floor(min / 100)}-${pad(min % 100)}`,
        to: `${Math.floor(max / 100)}-${pad(max % 100)}`,
    };
}

/** "Sep 2025" (or "Sep 2025 – Dec 2026") in the document language; '' for an empty or invalid range. */
export function formatPeriodRange(from, to, locale) {
    const label = (value) => {
        const match = /^(\d{4})-(\d{2})$/.exec(String(value || ''));
        if (!match) return null;
        const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, 1));
        try {
            return new Intl.DateTimeFormat(locale || undefined, { month: 'short', year: 'numeric', timeZone: 'UTC' }).format(date);
        } catch {
            return `${match[2]}/${match[1]}`;
        }
    };
    const start = label(from);
    const end = label(to);
    if (!start || !end) return '';

    return start === end ? start : `${start} – ${end}`;
}

// Period meta by lookup value: seeded rows (re-opened zoom) carry no meta, so keep what earlier picks returned.
const periodMeta = new Map();

function applyPeriod(root, range) {
    const fromInput = root.querySelector('input[name="date_from"]');
    const toInput = root.querySelector('input[name="date_to"]');
    const display = root.querySelector('[data-vs-best-period-display]');
    const from = range?.from || '';
    const to = range?.to || '';
    if (fromInput) fromInput.value = from;
    if (toInput) toInput.value = to;
    if (display) {
        const label = formatPeriodRange(from, to, document.documentElement.lang);
        display.value = label;
        display.title = label;
    }
    root.dispatchEvent(new CustomEvent('adasi:date-range-commit', { bubbles: true, detail: { start: from, end: to } }));
}

function onLookupPicked(event) {
    const root = event.target instanceof Element ? event.target.closest('[data-vs-best-period]') : null;
    if (!root) return;
    const items = (event.detail?.items || []).map((item) => {
        const key = String(item?.value ?? '');
        if (item?.meta && item.meta.year !== undefined) {
            periodMeta.set(key, item.meta);
            return item;
        }
        return { ...item, meta: periodMeta.get(key) || {} };
    });
    applyPeriod(root, items.length ? periodRange(items) : null);
}

function isZoomActivationKey(event) {
    return event.key === 'Enter'
        || event.key === ' '
        || (event.altKey && event.key === 'ArrowDown')
        || ((event.ctrlKey || event.metaKey) && !event.altKey && String(event.key).toLowerCase() === 'b');
}

function onPeriodDisplayActivate(event) {
    const display = event.target instanceof Element ? event.target.closest('[data-vs-best-period-display], [data-comparison-zoom-display]') : null;
    if (!display || display.disabled) return;
    if (event.type === 'keydown') {
        if (!isZoomActivationKey(event)) return;
        event.preventDefault();
    }
    const trigger = display.closest('[data-vs-best-period], .ui-comparison-zoom')?.querySelector('[data-ui-browse-trigger]');
    if (!trigger || trigger.disabled) return;
    const fieldEl = trigger.closest('[data-ui-browse-field]');
    if (fieldEl?.classList.contains('is-disabled')) return;
    if (fieldEl && typeof window !== 'undefined' && typeof window.AdasiLookupModal?.openForField === 'function') {
        window.AdasiLookupModal.openForField(fieldEl, display);
        return;
    }
    trigger.click();
}

let pendingTabFocus = null;

function onToolbarTabClick(event) {
    const tab = event.target instanceof Element ? event.target.closest('[data-comparison-toolbar] [data-server-tab][data-tab-name]') : null;
    if (tab) pendingTabFocus = tab.dataset.tabName;
}

function onServerTabsUpdated() {
    const name = pendingTabFocus;
    pendingTabFocus = null;
    if (!name) return;
    const active = document.activeElement;
    if (active && active !== document.body && document.contains(active)) return;
    const tab = [...document.querySelectorAll('[data-comparison-toolbar] [data-server-tab][data-tab-name]')]
        .find((el) => el.dataset.tabName === name);
    tab?.focus({ preventScroll: true });
}

let bound = false;

export function bootComparisonFlush() {
    if (bound || typeof document === 'undefined') return;
    bound = true;
    document.addEventListener('adasi:lookup-picked', onLookupPicked);
    document.addEventListener('click', onPeriodDisplayActivate);
    document.addEventListener('keydown', onPeriodDisplayActivate);
    document.addEventListener('click', onToolbarTabClick, true);
    document.addEventListener('adasi:server-tabs:updated', onServerTabsUpdated);
}
