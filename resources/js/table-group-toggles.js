/**
 * Collapsible groups for grouped tables and cards (multi-PR PO detail, PO-grouped shipment
 * allocation). Markup contract:
 *
 *   <button type="button" data-group-toggle aria-expanded="true" aria-controls="groupBodyId">…</button>
 *   <tbody id="groupBodyId" data-group-body>…</tbody>      (or any element)
 *
 * The button is a disclosure (WAI-ARIA APG): `aria-expanded` carries the state and the
 * controlled element gets `hidden`. Collapsing only hides rows: inputs inside stay in the form,
 * so a collapsed group still submits. A group opens again when one of its fields needs the user
 * (native constraint validation, or `adasi:reveal-field` from the async submit).
 */
const TOGGLE_SELECTOR = 'button[data-group-toggle]';

function controlledElements(toggle) {
    const doc = toggle.ownerDocument || document;
    return String(toggle.getAttribute('aria-controls') || '')
        .split(/\s+/)
        .filter(Boolean)
        .map((id) => doc.getElementById(id))
        .filter(Boolean);
}

export function isExpanded(toggle) {
    return toggle?.getAttribute('aria-expanded') !== 'false';
}

export function setGroupExpanded(toggle, expanded) {
    if (!toggle) return false;
    const next = Boolean(expanded);
    const changed = isExpanded(toggle) !== next;
    toggle.setAttribute('aria-expanded', next ? 'true' : 'false');
    controlledElements(toggle).forEach((element) => { element.hidden = !next; });
    if (changed) {
        toggle.dispatchEvent(new CustomEvent('adasi:group-toggle', { bubbles: true, detail: { expanded: next } }));
    }
    return changed;
}

/** Opens every collapsed group that contains `element`; returns true when one opened. */
export function expandGroupContaining(element) {
    const doc = element?.ownerDocument || document;
    let opened = false;
    let body = element?.closest?.('[data-group-body][hidden]');
    while (body) {
        const toggle = body.id ? doc.querySelector(`${TOGGLE_SELECTOR}[aria-controls~="${CSS.escape(body.id)}"]`) : null;
        if (!toggle) break;
        opened = setGroupExpanded(toggle, true) || opened;
        body = body.parentElement?.closest('[data-group-body][hidden]');
    }
    return opened;
}

let bound = false;

export function bootGroupToggles(doc = document) {
    // Server-rendered state wins over a stale `hidden` (back/forward cache, partial swaps).
    doc.querySelectorAll(TOGGLE_SELECTOR).forEach((toggle) => {
        controlledElements(toggle).forEach((element) => { element.hidden = !isExpanded(toggle); });
    });
    if (bound) return;
    bound = true;

    doc.addEventListener('click', (event) => {
        const toggle = event.target instanceof Element ? event.target.closest(TOGGLE_SELECTOR) : null;
        if (!toggle || toggle.disabled) return;
        setGroupExpanded(toggle, !isExpanded(toggle));
    });
    // `invalid` and `adasi:reveal-field` do not bubble; capture reaches them on the way down,
    // before the browser (or the async submit) tries to focus the field.
    doc.addEventListener('invalid', (event) => {
        if (event.target instanceof Element) expandGroupContaining(event.target);
    }, true);
    doc.addEventListener('adasi:reveal-field', (event) => {
        const element = event.detail?.element;
        if (element instanceof Element) expandGroupContaining(element);
    }, true);
}

if (typeof window !== 'undefined' && !window.AdasiGroupToggles) {
    window.AdasiGroupToggles = Object.freeze({
        boot: bootGroupToggles,
        setExpanded: setGroupExpanded,
        isExpanded,
        expandContaining: expandGroupContaining,
    });
}
