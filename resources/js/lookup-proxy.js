/**
 * Zoom proxy for Browse/Zoom lookups (Infor LN zoom on an existing control).
 *
 * A `[data-ui-browse-field]` that carries `data-lookup-proxy-for="<selector>"` owns no value of its
 * own: the lookup modal seeds its selection from the target control and writes the pick back to
 * it. Pages keep their native `<select>` / hidden input contracts (ids, names, page scripts), and
 * the zoom button is only a second way to fill them.
 *
 * - target `<select>` (single or `multiple`): picked values are selected, missing options are
 *   appended with the row label, then `input` + `change` fire (AdasiSelect mirrors native change).
 * - target `<input>`: receives the value; `data-lookup-proxy-label="<selector>"` receives the label.
 * - a single `<select>` inside `x-ui.searchable-select` is set through its `set-select-value` event.
 * - the native `<select multiple>` of `x-ui.multi-select` is set through its `set-multi-value` event.
 * - `data-lookup-proxy-submit` submits the target's form afterwards, like a combobox pick.
 */

function resolveTarget(fieldEl, attr) {
    const selector = fieldEl?.dataset?.[attr];
    if (!selector || typeof document === 'undefined') return null;
    try {
        return document.querySelector(selector);
    } catch {
        return null;
    }
}

export function isLookupProxy(fieldEl) {
    return Boolean(fieldEl?.dataset?.lookupProxyFor);
}

export function proxyTarget(fieldEl) {
    return resolveTarget(fieldEl, 'lookupProxyFor');
}

function row(value, label) {
    return { value, label: label || value, code: value, cells: {}, meta: {} };
}

/** Seeds `selectedMap` from the proxy target. Returns false when the field is not a proxy. */
export function seedProxySelection(fieldEl, selectedMap) {
    if (!isLookupProxy(fieldEl)) return false;
    selectedMap.clear();
    const target = proxyTarget(fieldEl);
    if (!target) return true;

    if (target.tagName === 'SELECT') {
        [...target.options].forEach((option) => {
            const value = String(option.value ?? '').trim();
            if (option.selected && value) selectedMap.set(value, row(value, String(option.textContent || '').trim()));
        });
        return true;
    }

    const value = String(target.value ?? '').trim();
    if (value) {
        const labelEl = resolveTarget(fieldEl, 'lookupProxyLabel');
        selectedMap.set(value, row(value, String(labelEl?.value ?? '').trim()));
    }
    return true;
}

/**
 * Writes picked rows into the proxy target. Returns false when the field is not a proxy.
 * A cancelled `adasi:lookup-picked` (page handles the pick itself) leaves the target untouched.
 */
export function applyProxySelection(fieldEl, items, mode) {
    if (!isLookupProxy(fieldEl)) return false;
    const target = proxyTarget(fieldEl);
    const picked = (items || []).filter((item) => String(item?.value ?? '').trim() !== '');
    const values = picked.map((item) => String(item.value).trim());
    const label = picked.map((item) => String(item.label ?? item.value)).join(', ');

    const event = new CustomEvent('adasi:lookup-picked', {
        bubbles: true,
        cancelable: true,
        detail: { entity: fieldEl.dataset.lookupEntity || '', mode, values, items: picked, label, proxy: true },
    });
    if (!fieldEl.dispatchEvent(event) || !target) return true;

    // x-ui.searchable-select and x-ui.multi-select keep their own Alpine state; they adopt the value
    // (and fire change) themselves, so the native control is never written directly.
    const hasWindow = typeof window !== 'undefined';
    const searchableHost = hasWindow && target.tagName === 'SELECT' && !target.multiple && target.id
        ? target.closest?.('[x-data^="searchableSelect"]')
        : null;
    const multiHost = hasWindow && target.tagName === 'SELECT' && target.multiple && target.id
        && target.getAttribute?.('x-ref') === 'nativeMultiSelect';
    const alpineOwned = Boolean(searchableHost || multiHost);
    if (searchableHost) {
        window.dispatchEvent(new CustomEvent('set-select-value', { detail: { id: target.id, value: values[0] || '' } }));
    } else if (multiHost) {
        window.dispatchEvent(new CustomEvent('set-multi-value', { detail: { id: target.id, values } }));
    } else if (target.tagName === 'SELECT') {
        const wanted = target.multiple ? values : values.slice(0, 1);
        const doc = target.ownerDocument || document;
        wanted.forEach((value) => {
            if ([...target.options].some((option) => option.value === value)) return;
            const option = doc.createElement('option');
            option.value = value;
            option.textContent = picked.find((item) => String(item.value).trim() === value)?.label || value;
            target.appendChild(option);
        });
        [...target.options].forEach((option) => {
            option.selected = wanted.includes(option.value);
        });
    } else {
        target.value = values[0] || '';
        const labelEl = resolveTarget(fieldEl, 'lookupProxyLabel');
        if (labelEl) labelEl.value = picked[0] ? String(picked[0].label ?? picked[0].value) : '';
    }

    if (!alpineOwned) {
        target.dispatchEvent(new Event('input', { bubbles: true }));
        target.dispatchEvent(new Event('change', { bubbles: true }));
    }

    if (fieldEl.dataset.lookupProxySubmit !== undefined && values.length > 0) {
        target.form?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    }
    return true;
}

/**
 * Shows the label of a value that script wrote into a browse field (an applied preset, a reset).
 * `data-lookup-labels` maps values to labels; an unknown value is shown as is.
 */
export function syncBrowseFieldDisplay(valueInput) {
    const fieldEl = valueInput?.closest?.('[data-ui-browse-field]');
    if (!fieldEl) return;
    const value = String(valueInput.value ?? '').trim();
    const display = fieldEl.querySelector('[data-ui-browse-display]');
    if (display && display !== valueInput) {
        let labels = {};
        try {
            labels = JSON.parse(fieldEl.dataset.lookupLabels || '{}') || {};
        } catch {
            labels = {};
        }
        display.value = value === '' ? '' : String(labels[value] ?? value);
    }
    const clearBtn = fieldEl.querySelector('[data-ui-browse-clear]');
    if (clearBtn) clearBtn.hidden = value === '';
}

/**
 * Lookup URL for a field, with live extra query params read when the zoom opens:
 * `data-lookup-params-from='{"supplier":"#historicalSupplierSelect"}'`. An empty control drops the
 * param, and so does a disabled one. Fields without the attribute return `data-lookup-url` unchanged.
 */
export function resolveLookupUrl(fieldEl) {
    const base = String(fieldEl?.dataset?.lookupUrl || '');
    const raw = fieldEl?.dataset?.lookupParamsFrom;
    if (!base || !raw || typeof document === 'undefined') return base;

    let map;
    try {
        map = JSON.parse(raw);
    } catch {
        return base;
    }
    if (!map || typeof map !== 'object') return base;

    const url = new URL(base, 'http://lookup.invalid');
    Object.entries(map).forEach(([param, selector]) => {
        if (!/^[a-z][a-z0-9_]*$/.test(param)) return;
        let value = '';
        try {
            const control = document.querySelector(String(selector));
            value = control?.disabled ? '' : String(control?.value ?? '').trim();
        } catch {
            value = '';
        }
        if (value) url.searchParams.set(param, value);
        else url.searchParams.delete(param);
    });

    return url.origin === 'http://lookup.invalid' ? url.pathname + url.search : url.toString();
}
