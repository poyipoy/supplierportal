/**
 * ADASI custom select floating filter (`AdasiSelect`-backed) for fixed-option columns.
 * Compatible with AG Grid v36 `enableFilterHandlers: true` (`FilterDisplay` + `IFloatingFilterComp`).
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { cloneGridIcon, formatTemplate } from './adasi-ag-dom.js';
import { syncFloatingFilterActiveIndicator } from './adasi-ag-qbe-indicators.js';

function appendSelectOptions(selectEl, options, allOptionLabel, ownerDoc) {
    const blankOpt = ownerDoc.createElement('option');
    blankOpt.value = '';
    blankOpt.textContent = allOptionLabel;
    selectEl.appendChild(blankOpt);

    for (const opt of options) {
        const value = typeof opt === 'string' ? opt : String(opt?.value ?? '');
        const label = typeof opt === 'string' ? opt : String(opt?.label ?? value);
        if (!value) continue;
        const el = ownerDoc.createElement('option');
        el.value = value;
        el.textContent = label;
        selectEl.appendChild(el);
    }
}

export function createAdasiSelectFloatingFilterClass({
    hostEl = null,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    return class AdasiSelectFloatingFilter {
        init(params) {
            const ownerDoc = doc || params.eGridDiv?.ownerDocument || document;
            const ownerWin = win || ownerDoc?.defaultView || (typeof window !== 'undefined' ? window : null);
            const colName = params.column?.getColDef?.()?.headerName || params.column?.getColId?.() || '';
            const filterLabel = formatTemplate(i18n?.qbe?.filter_column || 'Filter :column', { column: colName });
            const allOptionLabel = i18n?.qbe?.all_option || 'All';
            const options = Array.isArray(params.filterParams?.options) ? params.filterParams.options : [];

            const wrap = ownerDoc.createElement('div');
            wrap.className = 'ui-ag-select-filter';
            wrap.setAttribute('data-has-value', 'false');

            const select = ownerDoc.createElement('select');
            select.className = 'ui-ag-select-filter__input ui-focus-ring';
            select.setAttribute('aria-label', filterLabel);
            select.setAttribute('data-select-fixed-position', 'true');
            appendSelectOptions(select, options, allOptionLabel, ownerDoc);

            // Kept strictly as non-JS fallback indicator; hidden whenever AdasiSelect enhances the select.
            const chevron = ownerDoc.createElement('span');
            chevron.className = 'ui-ag-select-filter__chevron';
            chevron.setAttribute('aria-hidden', 'true');
            const chevronSvg = cloneGridIcon(hostEl || params.eGridDiv, 'chevron-down', ownerDoc);
            if (chevronSvg) chevron.appendChild(chevronSvg);

            this.params = params;
            this.win = ownerWin;
            this.doc = ownerDoc;
            this.iconHost = hostEl || params.eGridDiv;
            this.select = select;
            this.chevron = chevron;
            this.gui = wrap;
            this.selectEnhanced = false;
            wrap.appendChild(select);
            wrap.appendChild(chevron);

            this.onChange = () => {
                const nextVal = select.value;
                this.gui.setAttribute('data-has-value', nextVal ? 'true' : 'false');
                this.syncActiveIndicator(Boolean(nextVal));
                const nextModel = nextVal ? { filterType: 'text', type: 'equals', filter: nextVal } : null;
                if (typeof params.onModelChange === 'function') {
                    params.onModelChange(nextModel);
                } else if (typeof params.parentFilterInstance === 'function') {
                    params.parentFilterInstance((instance) => {
                        instance?.setModel?.(nextModel);
                        params.api?.onFilterChanged?.();
                    });
                }
            };
            this.onKeyDown = (event) => {
                if (event.key !== 'Backspace' && event.key !== 'Delete') return;
                if (this.select?.disabled || !this.select?.value) return;
                if (event.target?.closest?.('.ui-custom-select__search-input')) return;
                const openTrigger = this.gui?.querySelector?.('[data-ui-select-open="true"]');
                if (openTrigger) return;
                event.preventDefault?.();
                event.stopPropagation?.();
                this.select.value = '';
                this.onChange();
                this.win?.AdasiSelect?.sync?.(this.select);
            };
            select.addEventListener('change', this.onChange);
            wrap.addEventListener('keydown', this.onKeyDown);

            this.ensureEnhanced();
            this.syncFromModel(params.model);
        }

        syncActiveIndicator(isActive) {
            const target = this.gui?.closest?.('.ag-header-cell') || this.gui;
            syncFloatingFilterActiveIndicator(target, {
                isActive: Boolean(isActive),
                hostEl: this.iconHost,
                doc: this.doc,
            });
        }

        ensureEnhanced() {
            if (!this.select || this.selectEnhanced) return;
            const adasiSelect = this.win?.AdasiSelect;
            if (!adasiSelect) return;

            const existing = typeof adasiSelect.getInstance === 'function' ? adasiSelect.getInstance(this.select) : null;
            const enhanced = existing || (typeof adasiSelect.enhance === 'function' ? adasiSelect.enhance(this.select) : null);
            const isUnverifiedMock = typeof adasiSelect.getInstance !== 'function' && typeof adasiSelect.enhance === 'function';
            if (enhanced || isUnverifiedMock) {
                this.selectEnhanced = true;
                if (this.chevron) this.chevron.hidden = true;
                this.gui?.setAttribute?.('data-adasi-select-enhanced', 'true');
            }
        }

        afterGuiAttached() {
            const adasiSelect = this.win?.AdasiSelect;
            if (adasiSelect && typeof adasiSelect.getInstance === 'function' && !adasiSelect.getInstance(this.select)) {
                this.selectEnhanced = false;
            }
            this.ensureEnhanced();
            adasiSelect?.sync?.(this.select);
            this.syncActiveIndicator(Boolean(this.select?.value));
        }

        syncFromModel(model) {
            if (!this.select) return;
            const nextVal = model && typeof model === 'object' ? String(model.filter ?? model.val ?? '') : '';
            if (this.select.value !== nextVal) {
                this.select.value = nextVal;
            }
            this.gui?.setAttribute?.('data-has-value', nextVal ? 'true' : 'false');
            this.win?.AdasiSelect?.sync?.(this.select);
            this.syncActiveIndicator(Boolean(nextVal));
        }

        onParentModelChanged(parentModel) {
            this.syncFromModel(parentModel);
        }

        refresh(newParams) {
            this.params = newParams;
            this.syncFromModel(newParams.model);
        }

        getGui() {
            return this.gui;
        }

        destroy() {
            if (this.select && this.onChange) {
                this.select.removeEventListener('change', this.onChange);
            }
            if (this.gui && this.onKeyDown) {
                this.gui.removeEventListener('keydown', this.onKeyDown);
            }
            if (this.select && this.selectEnhanced && typeof this.win?.AdasiSelect?.destroy === 'function') {
                this.win.AdasiSelect.destroy(this.select);
            }
            this.selectEnhanced = false;
        }
    };
}
