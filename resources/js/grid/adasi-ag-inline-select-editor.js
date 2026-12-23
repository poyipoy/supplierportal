/**
 * Pure-DOM Top-Layer Popover Select cell editor for ADASI AG Grid quick inline editing.
 * Supports nullable options, searchable filter, keyboard listbox navigation, and `ag-custom-component-popup`.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { cloneGridIcon, formatTemplate } from './adasi-ag-dom.js';
import { resolveInlineOptions } from './adasi-ag-inline-state.js';
import {
    cancelEditSession,
    commitAndMoveTab,
    isCancelKey,
    isImeComposing,
    isSaveHotkey,
    resolveEditorContext,
    restoreCellFocus,
    shouldAllowEditorStartKey,
} from './adasi-ag-inline-editors.js';

function positionPopoverRect(anchorEl, popoverEl, win, { minWidth = 180, maxWidth = 360 } = {}) {
    if (!anchorEl || !popoverEl || !win) return;
    const rect = anchorEl.getBoundingClientRect?.();
    if (!rect || (rect.width === 0 && rect.height === 0)) return;
    const vw = win.innerWidth || 1024;
    const vh = win.innerHeight || 768;
    const gap = 4;
    const width = Math.min(maxWidth, vw - (gap * 2), Math.max(minWidth, Math.round(rect.width)));
    popoverEl.style.width = `${width}px`;

    const popRect = popoverEl.getBoundingClientRect?.() || { width, height: 240 };
    const popH = popRect.height || 240;
    const top = (rect.bottom + popH + gap > vh && rect.top > popH + gap)
        ? Math.max(gap, Math.round(rect.top - popH - gap))
        : Math.min(vh - popH - gap, Math.round(rect.bottom + gap));
    const left = Math.max(gap, Math.min(vw - width - gap, Math.round(rect.left)));
    popoverEl.style.top = `${Math.max(gap, top)}px`;
    popoverEl.style.left = `${left}px`;
}

export function createInlineSelectEditorClass({
    hostEl = null,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    onSaveShortcut = null,
    onTabMove = null,
} = {}) {
    const inlineT = i18n?.inline || {};

    return class AdasiInlineSelectEditor {
        init(params) {
            this.params = params || {};
            this.ownerDoc = doc || params?.eGridDiv?.ownerDocument || document;
            this.ownerWin = win || this.ownerDoc?.defaultView || (typeof window !== 'undefined' ? window : null);
            this.hostEl = hostEl || params?.eGridDiv || null;
            this.cancelled = false;
            this.blocked = !shouldAllowEditorStartKey(this.params.eventKey);

            const ctx = resolveEditorContext(this.params);
            this.ctx = ctx;
            this.selectedValue = ctx.initialValue;

            const resolved = resolveInlineOptions(ctx.inlineCfg ? { field: ctx.colKey, inline: ctx.inlineCfg } : null, ctx.baselineMeta);
            const emptyLabel = ctx.inlineCfg?.nullLabel || inlineT.select_empty_option || '(None)';
            this.allOptions = [];
            if (ctx.inlineCfg?.nullable && !resolved.some((o) => String(o?.value ?? '') === '')) {
                this.allOptions.push({ value: '', label: String(emptyLabel ?? '(None)'), subtitle: '', tone: 'neutral' });
            }
            for (const opt of resolved) {
                if (!opt || typeof opt !== 'object') continue;
                const rawSub = opt.subtitle ?? opt.sublabel;
                this.allOptions.push({
                    value: opt.value === null || opt.value === undefined ? '' : String(opt.value),
                    label: String(opt.label ?? opt.value ?? ''),
                    subtitle: rawSub ? String(rawSub) : '',
                    tone: opt.tone ? String(opt.tone) : '',
                });
            }

            this.searchable = Boolean(ctx.inlineCfg?.searchable) || this.allOptions.length > 10;
            this.filteredOptions = [...this.allOptions];
            this.highlightedIdx = Math.max(0, this.filteredOptions.findIndex((o) => o.value === this.selectedValue));

            const wrap = this.ownerDoc.createElement('div');
            wrap.className = 'ui-ag-inline-editor ui-ag-inline-editor--select';

            const trigger = this.ownerDoc.createElement('button');
            trigger.type = 'button';
            trigger.className = 'ui-ag-inline-editor__select-trigger ui-focus-ring';
            trigger.setAttribute('aria-haspopup', 'listbox');
            trigger.setAttribute('aria-expanded', 'true');
            trigger.setAttribute('aria-label', formatTemplate(inlineT.edit_input_label || 'Edit :column', { column: ctx.headerName }));

            const triggerText = this.ownerDoc.createElement('span');
            triggerText.className = 'ui-ag-cell__ellipsis';
            const currentOpt = this.allOptions.find((o) => o.value === this.selectedValue);
            triggerText.textContent = currentOpt ? currentOpt.label : (ctx.initialValue || emptyLabel);
            trigger.appendChild(triggerText);

            const chevWrap = this.ownerDoc.createElement('span');
            chevWrap.className = 'ui-ag-inline-editor__select-chev';
            chevWrap.setAttribute('aria-hidden', 'true');
            const chev = cloneGridIcon(this.hostEl, 'chevron-down', this.ownerDoc);
            if (chev) chevWrap.appendChild(chev);
            trigger.appendChild(chevWrap);
            wrap.appendChild(trigger);

            // Top-Layer Popover with `ag-custom-component-popup` so AG Grid does not close editor on click inside.
            const pop = this.ownerDoc.createElement('div');
            pop.className = 'ui-ag-inline-select-popover ag-custom-component-popup';
            pop.setAttribute('popover', 'manual');
            pop.tabIndex = -1;

            if (this.searchable) {
                const searchWrap = this.ownerDoc.createElement('div');
                searchWrap.className = 'ui-ag-inline-select-popover__search';
                const searchInput = this.ownerDoc.createElement('input');
                searchInput.type = 'text';
                searchInput.className = 'ui-ag-inline-select-popover__search-input ui-focus-ring';
                searchInput.placeholder = inlineT.select_search_placeholder || 'Search options...';
                searchInput.autocomplete = 'off';
                searchInput.setAttribute('aria-label', inlineT.select_search_placeholder || 'Search options');
                searchWrap.appendChild(searchInput);
                pop.appendChild(searchWrap);
                this.searchInput = searchInput;
            }

            const listbox = this.ownerDoc.createElement('div');
            listbox.className = 'ui-ag-inline-select-popover__list';
            listbox.setAttribute('role', 'listbox');
            listbox.setAttribute('aria-label', ctx.headerName);
            listbox.tabIndex = 0;
            pop.appendChild(listbox);

            this.gui = wrap;
            this.trigger = trigger;
            this.triggerText = triggerText;
            this.popover = pop;
            this.listbox = listbox;

            this.renderOptions();
            this.bindEvents();
        }

        renderOptions() {
            const items = this.filteredOptions;
            const nodes = [];
            if (items.length === 0) {
                const empty = this.ownerDoc.createElement('div');
                empty.className = 'ui-ag-inline-select-popover__empty';
                empty.textContent = inlineT.select_no_options || 'No matching options.';
                nodes.push(empty);
            } else {
                items.forEach((opt, idx) => {
                    const optionBtn = this.ownerDoc.createElement('button');
                    optionBtn.type = 'button';
                    optionBtn.className = 'ui-ag-inline-select-popover__option';
                    optionBtn.setAttribute('role', 'option');
                    optionBtn.setAttribute('data-option-index', String(idx));
                    const isSelected = opt.value === this.selectedValue;
                    optionBtn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                    if (idx === this.highlightedIdx) optionBtn.classList.add('is-highlighted');
                    if (isSelected) optionBtn.classList.add('is-selected');

                    const textGroup = this.ownerDoc.createElement('span');
                    textGroup.className = 'ui-ag-inline-select-popover__content';

                    const labelSpan = this.ownerDoc.createElement('span');
                    labelSpan.className = 'ui-ag-inline-select-popover__label';
                    labelSpan.textContent = opt.label;
                    textGroup.appendChild(labelSpan);

                    if (opt.subtitle) {
                        const subSpan = this.ownerDoc.createElement('span');
                        subSpan.className = 'ui-ag-inline-select-popover__subtitle';
                        subSpan.textContent = opt.subtitle;
                        textGroup.appendChild(subSpan);
                    }
                    optionBtn.appendChild(textGroup);

                    if (isSelected) {
                        const checkWrap = this.ownerDoc.createElement('span');
                        checkWrap.className = 'ui-ag-inline-select-popover__check';
                        checkWrap.setAttribute('aria-hidden', 'true');
                        const checkIcon = cloneGridIcon(this.hostEl, 'check', this.ownerDoc);
                        if (checkIcon) checkWrap.appendChild(checkIcon);
                        optionBtn.appendChild(checkWrap);
                    }
                    nodes.push(optionBtn);
                });
            }
            if (typeof this.listbox.replaceChildren === 'function') {
                this.listbox.replaceChildren(...nodes);
            } else {
                while (this.listbox.firstChild) this.listbox.removeChild(this.listbox.firstChild);
                nodes.forEach((n) => this.listbox.appendChild(n));
            }
        }

        selectOptionAt(idx) {
            const opt = this.filteredOptions[idx];
            if (!opt) return;
            this.selectedValue = opt.value;
            this.triggerText.textContent = opt.label;
            this.cancelled = false;
            this.params.api?.stopEditing?.(false);
            restoreCellFocus(this.params);
        }

        moveHighlight(delta) {
            if (this.filteredOptions.length === 0) return;
            const next = Math.min(this.filteredOptions.length - 1, Math.max(0, this.highlightedIdx + delta));
            this.highlightedIdx = next;
            this.renderOptions();
            const targetEl = this.listbox.querySelector?.(`[data-option-index="${next}"]`);
            targetEl?.scrollIntoView?.({ block: 'nearest' });
        }

        handleSharedKeydown(event) {
            if (isImeComposing(event)) return;
            if (isSaveHotkey(event)) {
                event.preventDefault();
                event.stopPropagation();
                this.cancelled = false;
                onSaveShortcut?.();
                return;
            }
            if (isCancelKey(event)) {
                event.preventDefault();
                event.stopPropagation();
                cancelEditSession(this.params, () => { this.cancelled = true; });
                return;
            }
            if (event.key === 'Tab') {
                event.preventDefault();
                event.stopPropagation();
                commitAndMoveTab(this.params, Boolean(event.shiftKey), this.ownerWin, () => { this.cancelled = false; }, onTabMove);
                return;
            }
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                event.stopPropagation();
                this.moveHighlight(1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                event.stopPropagation();
                this.moveHighlight(-1);
            } else if (event.key === 'Home' && !this.searchInput) {
                event.preventDefault();
                this.highlightedIdx = 0;
                this.renderOptions();
            } else if (event.key === 'End' && !this.searchInput) {
                event.preventDefault();
                this.highlightedIdx = Math.max(0, this.filteredOptions.length - 1);
                this.renderOptions();
            } else if (event.key === 'Enter') {
                event.preventDefault();
                event.stopPropagation();
                if (this.filteredOptions[this.highlightedIdx]) {
                    this.selectOptionAt(this.highlightedIdx);
                } else {
                    this.cancelled = false;
                    this.params.api?.stopEditing?.(false);
                    restoreCellFocus(this.params);
                }
            }
        }

        bindEvents() {
            this.onSearchInput = () => {
                const q = String(this.searchInput?.value ?? '').trim().toLowerCase();
                this.filteredOptions = q
                    ? this.allOptions.filter((o) => String(o?.label ?? '').toLowerCase().includes(q)
                        || String(o?.value ?? '').toLowerCase().includes(q)
                        || String(o?.subtitle ?? '').toLowerCase().includes(q))
                    : [...this.allOptions];
                this.highlightedIdx = 0;
                this.renderOptions();
                positionPopoverRect(this.trigger, this.popover, this.ownerWin, { minWidth: 200 });
            };
            this.onListClick = (event) => {
                const btn = event.target?.closest?.('[data-option-index]');
                if (!btn) return;
                event.preventDefault();
                event.stopPropagation();
                const idx = Number(btn.getAttribute('data-option-index'));
                if (Number.isInteger(idx)) this.selectOptionAt(idx);
            };
            this.onKeyDown = (event) => this.handleSharedKeydown(event);
            this.onViewportMove = (event) => {
                if (event?.target && this.popover.contains?.(event.target)) return;
                positionPopoverRect(this.trigger, this.popover, this.ownerWin, { minWidth: 200 });
            };
            this.onTriggerClick = (event) => {
                event.preventDefault();
                event.stopPropagation();
            };

            this.searchInput?.addEventListener('input', this.onSearchInput);
            this.searchInput?.addEventListener('keydown', this.onKeyDown);
            this.listbox.addEventListener('click', this.onListClick);
            this.listbox.addEventListener('keydown', this.onKeyDown);
            this.trigger.addEventListener('click', this.onTriggerClick);
            this.trigger.addEventListener('keydown', this.onKeyDown);
            this.ownerWin?.addEventListener?.('resize', this.onViewportMove);
            this.ownerWin?.addEventListener?.('scroll', this.onViewportMove, true);
        }

        afterGuiAttached() {
            if (this.blocked) return;
            const mountTarget = this.ownerDoc?.body || this.hostEl;
            if (mountTarget && !this.popover.isConnected) {
                mountTarget.appendChild(this.popover);
            }
            this.popover.classList?.add?.('is-open');
            try {
                if (typeof this.popover.showPopover === 'function') this.popover.showPopover();
            } catch { /* fallback positioned dialog */ }
            positionPopoverRect(this.trigger, this.popover, this.ownerWin, { minWidth: 200 });
            if (this.searchInput) {
                this.searchInput.focus?.();
            } else {
                this.listbox.focus?.();
                const selEl = this.listbox.querySelector?.(`[data-option-index="${this.highlightedIdx}"]`);
                selEl?.scrollIntoView?.({ block: 'nearest' });
            }
        }

        getGui() {
            return this.gui;
        }

        getValue() {
            return this.selectedValue;
        }

        isCancelBeforeStart() {
            return this.blocked;
        }

        isCancelAfterEnd() {
            return this.cancelled;
        }

        destroy() {
            this.searchInput?.removeEventListener('input', this.onSearchInput);
            this.searchInput?.removeEventListener('keydown', this.onKeyDown);
            this.listbox?.removeEventListener('click', this.onListClick);
            this.listbox?.removeEventListener('keydown', this.onKeyDown);
            this.trigger?.removeEventListener('click', this.onTriggerClick);
            this.trigger?.removeEventListener('keydown', this.onKeyDown);
            this.ownerWin?.removeEventListener?.('resize', this.onViewportMove);
            this.ownerWin?.removeEventListener?.('scroll', this.onViewportMove, true);
            this.popover?.classList?.remove?.('is-open');
            try {
                if (this.popover?.matches?.(':popover-open')) this.popover.hidePopover?.();
            } catch { /* ignore */ }
            this.popover?.remove?.();
        }
    };
}

