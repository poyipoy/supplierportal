/**
 * Shift+Click range selection for row checkboxes.
 *
 *   <tbody data-range-select=".bulk-progress-checkbox">…</tbody>
 *
 * A plain click sets the anchor; Shift+Click on another checkbox applies that checkbox's new
 * state to every enabled checkbox between the two (document order) and fires `change` on each
 * one it flips, so the page's existing selection logic (counters, hidden inputs) stays the
 * single source of truth.
 */
const CONTAINER_SELECTOR = '[data-range-select]';

/** Items strictly between `anchor` and `target` in list order; [] when either is missing. */
export function itemsBetween(items, anchor, target) {
    const from = items.indexOf(anchor);
    const to = items.indexOf(target);
    if (from < 0 || to < 0 || from === to) return [];
    const [start, end] = from < to ? [from, to] : [to, from];
    return items.slice(start + 1, end);
}

const anchors = new WeakMap();

function itemsOf(container) {
    const selector = container.getAttribute('data-range-select') || 'input[type="checkbox"]';
    return Array.from(container.querySelectorAll(selector))
        .filter((item) => item.tagName === 'INPUT' && item.type === 'checkbox');
}

function onClick(event) {
    const target = event.target;
    if (!(target instanceof Element) || target.tagName !== 'INPUT' || target.type !== 'checkbox') return;
    const container = target.closest(CONTAINER_SELECTOR);
    if (!container) return;
    const items = itemsOf(container);
    if (!items.includes(target)) return;

    const anchor = anchors.get(container);
    if (event.shiftKey && anchor && anchor.isConnected && anchor !== target) {
        itemsBetween(items, anchor, target).forEach((item) => {
            if (item.disabled || item.checked === target.checked) return;
            item.checked = target.checked;
            item.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }
    anchors.set(container, target);
}

let bound = false;

export function bootCheckboxRangeSelect(doc = document) {
    if (bound) return;
    bound = true;
    doc.addEventListener('click', onClick);
}
