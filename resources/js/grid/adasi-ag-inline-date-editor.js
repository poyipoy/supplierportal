/**
 * Pure-DOM ADASI Calendar inline cell editor for AG Grid v36 (`AdasiCalendar`).
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, `eval`,
 * and ZERO native browser date or time inputs.
 */

import { cloneGridIcon, formatTemplate } from './adasi-ag-dom.js';
import {
    addDaysToIso,
    buildCalendarPanelDom,
    getTodayLocalIso,
    parseGridDateInput,
    renderCalendarDaysGrid,
    renderCalendarYearGrid,
    repositionCalendarPanel,
    resolveCalendarLabels,
} from './adasi-ag-calendar-dom.js';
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

let inlineCalSeq = 0;

export function createInlineDateEditorClass({
    hostEl = null,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    onSaveShortcut = null,
    onTabMove = null,
} = {}) {
    const inlineT = i18n?.inline || {};
    const labels = resolveCalendarLabels(i18n);

    return class AdasiInlineDateEditor {
        init(params) {
            this.params = params || {};
            this.ownerDoc = doc || params?.eGridDiv?.ownerDocument || document;
            this.ownerWin = win || this.ownerDoc?.defaultView || (typeof window !== 'undefined' ? window : null);
            this.hostEl = hostEl || params?.eGridDiv || null;
            this.cancelled = false;
            this.blocked = !shouldAllowEditorStartKey(this.params.eventKey);
            this.yearPanelOpen = false;

            const ctx = resolveEditorContext(this.params);
            this.ctx = ctx;
            const parsed = parseGridDateInput(ctx.initialValue);
            this.selectedIso = parsed ? parsed.iso : '';
            const seed = parsed ? parsed.date : new Date();
            this.viewYear = seed.getFullYear();
            this.viewMonth = seed.getMonth();

            inlineCalSeq += 1;
            const panelId = `ui-ag-inline-cal-${inlineCalSeq}`;

            const wrap = this.ownerDoc.createElement('div');
            wrap.className = 'ui-ag-inline-editor ui-ag-inline-editor--date ui-tabular-nums';
            if (ctx.cellError) wrap.classList.add('is-invalid');

            const input = this.ownerDoc.createElement('input');
            input.type = 'text';
            input.className = 'ui-ag-inline-editor__input ui-focus-ring';
            input.placeholder = 'YYYY-MM-DD';
            input.maxLength = 10;
            input.autocomplete = 'off';
            input.spellcheck = false;
            input.value = this.selectedIso || ctx.initialValue;
            input.setAttribute('aria-label', formatTemplate(inlineT.edit_input_label || 'Edit :column', { column: ctx.headerName }));
            if (ctx.inlineCfg?.required) input.setAttribute('aria-required', 'true');

            const calBtn = this.ownerDoc.createElement('button');
            calBtn.type = 'button';
            calBtn.className = 'ui-ag-inline-editor__cal-btn ui-focus-ring';
            calBtn.setAttribute('aria-label', labels.chooseDate);
            calBtn.setAttribute('aria-controls', panelId);
            const icon = cloneGridIcon(this.hostEl, 'calendar-days', this.ownerDoc);
            if (icon) calBtn.appendChild(icon);

            wrap.appendChild(input);
            wrap.appendChild(calBtn);

            const calDom = buildCalendarPanelDom({
                doc: this.ownerDoc,
                hostEl: this.hostEl,
                panelId,
                panelClassName: 'ui-calendar-panel ui-calendar-panel--single ui-calendar-panel--popover ag-custom-component-popup ui-ag-calendar-panel',
                labels,
            });
            calDom.panel.setAttribute('popover', 'manual');
            if (!ctx.inlineCfg?.nullable) {
                calDom.footerClearBtn.hidden = true;
            }

            this.gui = wrap;
            this.input = input;
            this.calBtn = calBtn;
            Object.assign(this, calDom);

            this.renderDays();
            this.bindEvents();
        }

        renderDays(focusIso = null) {
            renderCalendarDaysGrid({
                doc: this.ownerDoc,
                daysGridEl: this.daysGridEl,
                monthLabelEl: this.monthLabelEl,
                yearLabelEl: this.yearLabelEl,
                yearToggleBtn: this.yearToggleBtn,
                todayBtn: this.todayBtn,
                viewYear: this.viewYear,
                viewMonth: this.viewMonth,
                selectedIso: this.selectedIso,
                isIsoDisabled: () => false,
                labels,
                focusIso,
            });
        }

        toggleYearPanel(force) {
            const next = force !== undefined ? Boolean(force) : !this.yearPanelOpen;
            this.yearPanelOpen = next;
            this.yearPanelEl.hidden = !next;
            this.bodyEl.hidden = next;
            this.yearToggleBtn.setAttribute('aria-expanded', next ? 'true' : 'false');
            if (next) {
                renderCalendarYearGrid({
                    doc: this.ownerDoc,
                    yearPanelEl: this.yearPanelEl,
                    yearLabelEl: this.yearLabelEl,
                    yearToggleBtn: this.yearToggleBtn,
                    monthLabelEl: this.monthLabelEl,
                    labels,
                    centerYear: this.viewYear,
                });
            }
        }

        stepMonth(delta) {
            if (this.yearPanelOpen) {
                this.viewYear += delta * 9;
                this.toggleYearPanel(true);
                return;
            }
            const next = new Date(this.viewYear, this.viewMonth + delta, 1);
            this.viewYear = next.getFullYear();
            this.viewMonth = next.getMonth();
            this.renderDays();
        }

        commitIso(iso) {
            this.selectedIso = iso;
            this.input.value = iso;
            this.cancelled = false;
            this.params.api?.stopEditing?.(false);
            restoreCellFocus(this.params);
        }

        openCalendar() {
            const mountTarget = this.ownerDoc?.body || this.hostEl;
            if (mountTarget && !this.panel.isConnected) {
                mountTarget.appendChild(this.panel);
            }
            this.panel.hidden = false;
            this.panel.classList?.add?.('is-open');
            this.calBtn?.setAttribute?.('aria-expanded', 'true');
            try {
                if (typeof this.panel.showPopover === 'function' && !this.panel.matches?.(':popover-open')) {
                    this.panel.showPopover();
                }
            } catch { /* ignore */ }
            repositionCalendarPanel({ panel: this.panel, triggerBtn: this.gui, win: this.ownerWin });
        }

        closeCalendar() {
            this.panel.classList?.remove?.('is-open');
            this.panel.hidden = true;
            this.calBtn?.setAttribute?.('aria-expanded', 'false');
            try {
                if (this.panel?.matches?.(':popover-open')) this.panel.hidePopover?.();
            } catch { /* ignore */ }
        }

        bindEvents() {
            this.onInputKeydown = (event) => {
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
                if (event.key === 'Enter') {
                    event.preventDefault();
                    event.stopPropagation();
                    this.cancelled = false;
                    this.params.api?.stopEditing?.(false);
                    restoreCellFocus(this.params);
                    return;
                }
                if (event.key === 'ArrowDown' && event.altKey) {
                    event.preventDefault();
                    if (this.panel.hidden) this.openCalendar();
                    this.daysGridEl.querySelector?.('.ui-calendar-day[tabindex="0"]')?.focus?.();
                    return;
                }
                if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'Backspace', 'Delete'].includes(event.key)) {
                    event.stopPropagation();
                }
            };
            this.onDaysClick = (event) => {
                const btn = event.target?.closest?.('[data-calendar-day]');
                if (!btn || btn.disabled) return;
                event.preventDefault();
                event.stopPropagation();
                const iso = btn.getAttribute('data-calendar-day') || '';
                if (iso) this.commitIso(iso);
            };
            this.onDaysKeydown = (event) => {
                if (isCancelKey(event)) {
                    event.preventDefault();
                    event.stopPropagation();
                    cancelEditSession(this.params, () => { this.cancelled = true; });
                    return;
                }
                const btn = event.target?.closest?.('[data-calendar-day]');
                if (!btn) return;
                const iso = btn.getAttribute('data-calendar-day');
                const deltaMap = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
                if (iso && deltaMap[event.key] !== undefined) {
                    event.preventDefault();
                    const nextIso = addDaysToIso(iso, deltaMap[event.key]);
                    if (nextIso) {
                        const parsed = parseGridDateInput(nextIso);
                        if (parsed) {
                            this.viewYear = parsed.date.getFullYear();
                            this.viewMonth = parsed.date.getMonth();
                            this.renderDays(nextIso);
                        }
                    }
                }
            };
            this.onPrev = (e) => { e.stopPropagation(); this.stepMonth(-1); };
            this.onNext = (e) => { e.stopPropagation(); this.stepMonth(1); };
            this.onYearToggle = (e) => { e.stopPropagation(); this.toggleYearPanel(); };
            this.onYearPick = (e) => {
                const btn = e.target?.closest?.('[data-calendar-pick-year]');
                if (!btn || btn.disabled) return;
                e.stopPropagation();
                const picked = Number(btn.getAttribute('data-calendar-pick-year'));
                if (!Number.isInteger(picked)) return;
                this.viewYear = picked;
                this.toggleYearPanel(false);
                this.renderDays();
            };
            this.onToday = (e) => { e.stopPropagation(); this.commitIso(getTodayLocalIso()); };
            this.onClear = (e) => { e.stopPropagation(); this.commitIso(''); };
            this.onClose = (e) => {
                e.stopPropagation();
                this.closeCalendar();
                this.input?.focus?.();
            };
            this.onPanelKeydown = (event) => {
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
                    if (this.yearPanelOpen) {
                        this.toggleYearPanel(false);
                        this.yearToggleBtn?.focus?.();
                        return;
                    }
                    cancelEditSession(this.params, () => { this.cancelled = true; });
                }
            };
            this.onReposition = (e) => {
                if (this.panel.hidden) return;
                if (e?.target && this.panel.contains?.(e.target)) return;
                repositionCalendarPanel({ panel: this.panel, triggerBtn: this.gui, win: this.ownerWin });
            };

            this.input.addEventListener('keydown', this.onInputKeydown);
            this.daysGridEl.addEventListener('click', this.onDaysClick);
            this.daysGridEl.addEventListener('keydown', this.onDaysKeydown);
            this.prevBtn.addEventListener('click', this.onPrev);
            this.nextBtn.addEventListener('click', this.onNext);
            this.yearToggleBtn.addEventListener('click', this.onYearToggle);
            this.yearPanelEl.addEventListener('click', this.onYearPick);
            this.todayBtn.addEventListener('click', this.onToday);
            this.footerClearBtn.addEventListener('click', this.onClear);
            this.closeBtn.addEventListener('click', this.onClose);
            this.panel.addEventListener('keydown', this.onPanelKeydown);
            this.calBtn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                if (this.panel.hidden) {
                    this.openCalendar();
                } else {
                    this.closeCalendar();
                    this.input?.focus?.();
                }
            });
            this.ownerWin?.addEventListener?.('resize', this.onReposition);
            this.ownerWin?.addEventListener?.('scroll', this.onReposition, true);
        }

        afterGuiAttached() {
            if (this.blocked) return;
            this.openCalendar();
            this.input.focus?.();
            this.input.select?.();
        }

        getGui() {
            return this.gui;
        }

        getValue() {
            const raw = String(this.input?.value ?? '').trim();
            if (raw === '') return this.ctx.inlineCfg?.nullable ? null : '';
            const parsed = parseGridDateInput(raw);
            return parsed ? parsed.iso : raw;
        }

        isCancelBeforeStart() {
            return this.blocked;
        }

        isCancelAfterEnd() {
            return this.cancelled;
        }

        destroy() {
            this.input?.removeEventListener('keydown', this.onInputKeydown);
            this.daysGridEl?.removeEventListener('click', this.onDaysClick);
            this.daysGridEl?.removeEventListener('keydown', this.onDaysKeydown);
            this.prevBtn?.removeEventListener('click', this.onPrev);
            this.nextBtn?.removeEventListener('click', this.onNext);
            this.yearToggleBtn?.removeEventListener('click', this.onYearToggle);
            this.yearPanelEl?.removeEventListener('click', this.onYearPick);
            this.todayBtn?.removeEventListener('click', this.onToday);
            this.footerClearBtn?.removeEventListener('click', this.onClear);
            this.closeBtn?.removeEventListener('click', this.onClose);
            this.panel?.removeEventListener('keydown', this.onPanelKeydown);
            this.ownerWin?.removeEventListener?.('resize', this.onReposition);
            this.ownerWin?.removeEventListener?.('scroll', this.onReposition, true);
            this.closeCalendar();
            this.panel?.remove?.();
        }
    };
}
