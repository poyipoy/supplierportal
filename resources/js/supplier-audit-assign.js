/**
 * Purchasing -> Assign Supplier Audit on the Flush surface (Create PR layout).
 *
 * The lines table is the selection: each row carries its `supplier_ids[]` checkbox. Rows come from the
 * `audit_suppliers` zoom (only suppliers without an active audit) or from "Add all available".
 * Also keeps the counts in step.
 */
const ROOT = '[data-supplier-audit-assign]';
const LOOKUP_ENTITY = 'audit_suppliers';

/**
 * @param {string[]} current ids already on the lines, in line order
 * @param {string[]} picked ids the zoom returned (the full selection, not only the new ones)
 * @returns {string[]} lines to show: kept lines stay in place, new picks are appended
 */
export function mergePicked(current, picked) {
    const wanted = new Set(picked);
    const kept = current.filter((id) => wanted.has(id));
    const known = new Set(kept);

    return [...kept, ...[...wanted].filter((id) => !known.has(id))];
}

function suppliers(root) {
    if (!root.__auditSuppliers) {
        let list = [];
        try {
            list = JSON.parse(root.querySelector('[data-audit-suppliers]')?.textContent || '[]');
        } catch {
            list = [];
        }
        root.__auditSuppliers = new Map(list.map((row) => [String(row.value), row]));
    }

    return root.__auditSuppliers;
}

const lineIds = (root) => [...root.querySelectorAll('[data-audit-rows] input[name="supplier_ids[]"]')].map((input) => input.value);

function buildRow(root, row) {
    const fragment = root.querySelector('[data-audit-row-template]').content.cloneNode(true);
    const tr = fragment.querySelector('tr');
    tr.dataset.auditRow = row.value;
    ['label', 'email', 'last'].forEach((key) => {
        tr.querySelector(`[data-cell="${key}"]`).textContent = row[key] || '';
    });
    const input = tr.querySelector('input');
    input.value = row.value;
    input.checked = true;
    tr.querySelector('[data-audit-remove]').setAttribute('aria-label', String(root.dataset.removeTemplate || '').replace(':name', row.label));

    return tr;
}

function render(root) {
    const ids = lineIds(root);
    const count = ids.length;
    const badge = root.querySelector('[data-audit-count]');
    if (badge) badge.textContent = count ? `(${count})` : '';
    const zoomCount = root.querySelector('[data-audit-zoom-count]');
    if (zoomCount) zoomCount.textContent = String(count);
    const summary = root.querySelector('[data-audit-summary]');
    if (summary) summary.textContent = String(root.dataset.summaryTemplate || '').replace(':selected', String(count));
    const empty = root.querySelector('[data-audit-empty]');
    if (empty) empty.hidden = count > 0;
    // The zoom seeds its ticks from this, so it opens with the current lines checked.
    const field = root.querySelector(`[data-lookup-entity="${LOOKUP_ENTITY}"]`);
    if (field) field.dataset.lookupMultiValues = JSON.stringify(ids);
}

/** @param {Map<string, object>} [extra] rows the zoom returned that the page did not know at load */
function setLines(root, ids, extra = new Map()) {
    const body = root.querySelector('[data-audit-rows]');
    if (!body) return;
    const existing = new Map([...body.querySelectorAll('tr[data-audit-row]')].map((tr) => [tr.dataset.auditRow, tr]));
    const known = suppliers(root);
    const rows = ids.map((id) => {
        if (existing.has(id)) return existing.get(id);
        const data = known.get(id) || extra.get(id);

        return data ? buildRow(root, data) : null;
    }).filter(Boolean);

    body.replaceChildren(...rows);
    render(root);
    // Tell the unsaved-changes guard; lines are checkboxes so it can compare them.
    body.querySelector('input')?.dispatchEvent(new Event('change', { bubbles: true }));
    root.ownerDocument.defaultView?.AdasiUnsaved?.isDirty?.();
}

function removeLine(root, button) {
    const tr = button.closest('tr');
    const next = tr.nextElementSibling || tr.previousElementSibling;
    setLines(root, lineIds(root).filter((id) => id !== tr.dataset.auditRow));
    // Keep keyboard users in place: the neighbouring line, or the zoom when the table is empty.
    (next?.isConnected ? next.querySelector('[data-audit-remove]') : root.querySelector('[data-ui-browse-trigger]'))?.focus();
}

function onPicked(root, detail) {
    const extra = new Map((detail.items || []).map((item) => [String(item.value), {
        value: String(item.value),
        label: item.cells?.supplier_name || item.label || String(item.value),
        email: item.cells?.email || '',
        last: item.cells?.last_audit || '',
    }]));
    setLines(root, mergePicked(lineIds(root), (detail.values || []).map(String)), extra);
}

let bound = false;

export function bootSupplierAuditAssign(doc = document) {
    const root = () => doc.querySelector(ROOT);

    if (!bound) {
        bound = true;
        doc.addEventListener('adasi:lookup-picked', (event) => {
            const host = root();
            if (host && event.detail?.entity === LOOKUP_ENTITY) onPicked(host, event.detail);
        });
        doc.addEventListener('click', (event) => {
            const host = root();
            if (!host || !(event.target instanceof Element) || !host.contains(event.target)) return;

            const remove = event.target.closest('[data-audit-remove]');
            if (remove) {
                removeLine(host, remove);
            } else if (event.target.closest('[data-audit-add]')) {
                host.querySelector('[data-ui-browse-trigger]')?.click();
            } else if (event.target.closest('[data-audit-add-all]')) {
                setLines(host, mergePicked(lineIds(host), [...suppliers(host).keys()]));
            } else if (event.target.closest('[data-audit-clear]')) {
                setLines(host, []);
            }
        });
    }

    const host = root();
    if (!host) return;
    render(host);
}
