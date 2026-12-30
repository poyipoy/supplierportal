const TONES = ['success', 'info', 'warning', 'neutral'];

function textElement(tagName, className, value) {
    const element = document.createElement(tagName);
    if (className) element.className = className;
    element.textContent = value === null || value === undefined ? '' : String(value);
    return element;
}

/** Every response value is written as text, never as markup. */
export function renderProgressHistoryRows(history, copy) {
    const wrapper = textElement('div', 'tw:space-y-3', '');

    history.forEach((item) => {
        const row = textElement('div', 'tw:p-3 tw:rounded-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:text-ui-xs', '');
        const tone = TONES.includes(item.status_tone) ? item.status_tone : 'neutral';
        const header = textElement('div', 'tw:flex tw:justify-between tw:items-center tw:mb-1', '');
        header.append(
            textElement('span', `ui-status-chip ui-status-chip--${tone} tw:font-bold`, item.status_label),
            textElement('span', 'tw:text-on-surface-variant', item.created_at_display || '-'),
        );

        const details = textElement('div', 'tw:text-on-surface-variant tw:mb-1', '');
        details.append(
            textElement('strong', '', copy.history_qty),
            textElement('span', '', ` ${item.supplier_controlled_qty_snapshot} pcs`),
        );
        if (item.estimated_ready_date_display) {
            details.append(
                textElement('span', '', ' • '),
                textElement('strong', '', copy.history_estimated_ready),
                textElement('span', '', ` ${item.estimated_ready_date_display}`),
            );
        }
        details.append(
            textElement('span', '', ' • '),
            textElement('strong', '', copy.history_updated_by),
            textElement('span', '', ` ${item.updated_by ?? copy.supplier_user}`),
        );
        row.append(header, details);

        if (item.note) {
            const note = textElement('div', 'tw:p-2 tw:rounded-sm tw:bg-surface tw:border tw:border-outline-variant tw:text-on-surface tw:mt-1', '');
            note.append(textElement('em', '', `"${item.note}"`));
            row.append(note);
        }
        wrapper.append(row);
    });

    return wrapper;
}

function loadingIndicator() {
    const label = window.AdasiI18n.t('purchasing.js.loading_history');
    const loader = window.AdasiLoader?.createInlineLoader?.(label);
    if (loader) return loader;

    const fallback = textElement('div', 'ui-inline-loading', label);
    fallback.setAttribute('role', 'status');
    return fallback;
}

async function openHistory({ materialName, historyUrl, trigger }, copy) {
    const modal = document.getElementById('progressHistoryModal');
    const title = document.getElementById('progressHistoryModalLabel');
    const body = document.getElementById('progressHistoryModalBody');
    if (!modal || !title || !body || !historyUrl) return;

    title.textContent = window.AdasiI18n.t('purchasing.js.progress_history', { material: materialName });
    body.replaceChildren(loadingIndicator());
    window.AdasiModal?.getOrCreateInstance?.(modal)?.show(trigger);

    try {
        const response = await fetch(historyUrl, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!response.ok) throw new Error('Failed to load history');

        const { history } = await response.json();
        body.replaceChildren(history?.length
            ? renderProgressHistoryRows(history, copy)
            : textElement('div', 'tw:text-center tw:py-4 tw:text-on-surface-variant', window.AdasiI18n.t('purchasing.js.no_progress')));
    } catch {
        body.replaceChildren(textElement(
            'div',
            'tw:rounded-ui-sm tw:border tw:border-error/40 tw:bg-error-container tw:text-error-container-foreground tw:py-2 tw:px-3',
            window.AdasiI18n.t('purchasing.js.history_failed'),
        ));
    }
}

export function bootProgressHistory(copy) {
    document.getElementById('poMaterialProgressGrid')?.addEventListener('adasi:ag-grid:action', (event) => {
        const { action, rowData, triggerEl } = event.detail || {};
        if (action?.key !== 'history') return;
        event.preventDefault();

        openHistory({
            materialName: rowData?.meta?.material_name || '',
            historyUrl: rowData?.meta?.history_url || action.url,
            trigger: triggerEl || null,
        }, copy);
    });
}
