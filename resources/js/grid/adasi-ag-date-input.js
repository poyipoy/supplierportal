/**
 * Pure-DOM ADASI single-date calendar component (`agDateInput`) for AG Grid Community v36.
 *
 * Replaces AG Grid's built-in native browser date input across BOTH the QBE floating
 * filter bar (`location === 'floatingFilter'`) and the operator filter popup
 * (`location === 'filter'`: equals, notEqual, lessThan, greaterThan, inRange From/To).
 */

import { formatTemplate } from './adasi-ag-dom.js';
import {
    addDaysToIso,
    buildCalendarPanelDom,
    buildDateTriggerDom,
    formatGridIsoDate,
    formatTriggerAriaLabel,
    getTodayLocalIso,
    pad2,
    parseGridDateInput,
    renderCalendarDaysGrid,
    renderCalendarYearGrid,
    repositionCalendarPanel,
    resolveCalendarLabels,
    toLocalIsoDate,
} from './adasi-ag-calendar-dom.js';

export { formatGridIsoDate, getTodayLocalIso, parseGridDateInput, toLocalIsoDate };

const PANEL_CLASS_NAME = 'ui-calendar-panel ui-calendar-panel--single ui-calendar-panel--popover ag-custom-component-popup ui-ag-calendar-panel';

let instanceCounter = 0;
let activeDatePopup = null;

/**
 * Factory creating an AG Grid v36 `IDateComp` class bound to the grid's host, i18n, and DOM context.
 */
export function createAdasiAgDateInputClass({
    hostEl = null,
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
} = {}) {
    const labels = resolveCalendarLabels(i18n);

    return class AdasiAgDateInput {
        init(params) {
            this.params = params || {};
            this.ownerDoc = doc || params?.eGridDiv?.ownerDocument || document;
            this.ownerWin = win || this.ownerDoc?.defaultView || (typeof window !== 'undefined' ? window : null);
            this.hostEl = hostEl || params?.eGridDiv || null;

            instanceCounter += 1;
            this.panelId = `ui-ag-cal-${instanceCounter}`;
            this.location = this.params.location === 'filter' ? 'filter' : 'floatingFilter';
            this.selectedDate = null;
            this.selectedIso = '';
            this.disabled = false;
            this.isOpen = false;
            this.yearPanelOpen = false;
            this.destroyed = false;
            this.repositionRaf = null;
            this.placeholder = labels.placeholder;
            this.baseAriaLabel = labels.chooseDate;

            const today = new Date();
            this.viewYear = today.getFullYear();
            this.viewMonth = today.getMonth();

            this.syncBoundsFromParams(this.params);
            Object.assign(this, buildDateTriggerDom({
                doc: this.ownerDoc,
                hostEl: this.hostEl,
                panelId: this.panelId,
                location: this.location,
                placeholder: this.placeholder,
                ariaLabel: this.baseAriaLabel,
                clearLabel: labels.clearDate,
            }));
            Object.assign(this, buildCalendarPanelDom({
                doc: this.ownerDoc,
                hostEl: this.hostEl,
                panelId: this.panelId,
                panelClassName: PANEL_CLASS_NAME,
                labels,
            }));
            this.bindEvents();
            this.syncDisplay();
        }

        syncBoundsFromParams(params) {
            const fp = params?.filterParams || {};
            const minParsed = parseGridDateInput(fp.minValidDate);
            const maxParsed = parseGridDateInput(fp.maxValidDate);
            const minYear = Number.isFinite(Number(fp.minValidYear)) ? Number(fp.minValidYear) : 1000;
            const maxYear = Number.isFinite(Number(fp.maxValidYear)) ? Number(fp.maxValidYear) : 9999;

            this.minIso = minParsed ? minParsed.iso : `${String(Math.max(1000, minYear)).padStart(4, '0')}-01-01`;
            this.maxIso = maxParsed ? maxParsed.iso : `${String(Math.min(9999, maxYear)).padStart(4, '0')}-12-31`;
            this.minYear = Number(this.minIso.slice(0, 4)) || 1000;
            this.maxYear = Number(this.maxIso.slice(0, 4)) || 9999;
        }

        isIsoDisabled(iso) {
            if (!iso) return true;
            if (this.minIso && iso < this.minIso) return true;
            if (this.maxIso && iso > this.maxIso) return true;
            return false;
        }

        bindEvents() {
            this.onGuiFocusIn = () => this.params?.onFocusIn?.();
            this.onTriggerClick = (event) => {
                event.preventDefault();
                event.stopPropagation();
                if (this.disabled) return;
                if (this.isOpen) this.close({ restoreFocus: false });
                else this.open();
            };
            this.onTriggerKeydown = (event) => {
                if (this.disabled) return;
                if (event.key === 'ArrowDown' && !this.isOpen) {
                    event.preventDefault();
                    this.open();
                } else if ((event.key === 'Backspace' || event.key === 'Delete') && !this.isOpen && this.selectedIso) {
                    event.preventDefault();
                    this.clearValue({ restoreFocus: true });
                }
            };
            this.onClearClick = (event) => {
                event.preventDefault();
                event.stopPropagation();
                if (!this.disabled) this.clearValue({ restoreFocus: true });
            };
            this.onCloseClick = (event) => {
                event.stopPropagation();
                this.close({ restoreFocus: true });
            };
            this.onPrevClick = (event) => {
                event.stopPropagation();
                this.stepMonthOrYear(-1);
            };
            this.onNextClick = (event) => {
                event.stopPropagation();
                this.stepMonthOrYear(1);
            };
            this.onYearToggleClick = (event) => {
                event.stopPropagation();
                this.toggleYearPanel();
            };
            this.onTodayClick = (event) => {
                event.stopPropagation();
                const todayIso = getTodayLocalIso();
                if (!this.isIsoDisabled(todayIso)) this.commitIso(todayIso);
            };
            this.onFooterClearClick = (event) => {
                event.stopPropagation();
                this.clearValue({ restoreFocus: true });
            };
            this.onDaysClick = (event) => {
                const btn = event.target?.closest?.('[data-calendar-day]');
                if (!btn || btn.disabled) return;
                event.stopPropagation();
                const iso = btn.getAttribute('data-calendar-day') || '';
                if (iso) this.commitIso(iso);
            };
            this.onDaysKeydown = (event) => this.handleDayGridKeydown(event);
            this.onYearPanelClick = (event) => {
                const btn = event.target?.closest?.('[data-calendar-pick-year]');
                if (!btn || btn.disabled) return;
                event.stopPropagation();
                const picked = Number(btn.getAttribute('data-calendar-pick-year'));
                if (!Number.isInteger(picked)) return;
                this.viewYear = picked;
                this.toggleYearPanel(false);
                this.renderDays();
                this.announce(formatTemplate(labels.yearSelected, { year: picked }));
                this.yearToggleBtn?.focus?.();
            };
            this.onYearPanelKeydown = (event) => this.handleYearGridKeydown(event);
            this.onDocumentPointerDown = (event) => {
                if (!this.isOpen) return;
                if (this.panel.contains?.(event.target) || this.gui.contains?.(event.target)) return;
                this.close({ restoreFocus: false });
            };
            this.onDocumentFocusIn = (event) => {
                if (!this.isOpen) return;
                const target = event?.target;
                if (!target || target === this.ownerDoc?.body || target === this.ownerDoc?.documentElement) return;
                if (this.panel.contains?.(target) || this.gui.contains?.(target)) return;
                this.close({ restoreFocus: false });
            };
            this.onDocumentKeydown = (event) => {
                if (!this.isOpen || event.key !== 'Escape') return;
                event.preventDefault();
                event.stopPropagation();
                event.stopImmediatePropagation?.();
                if (this.yearPanelOpen) {
                    this.toggleYearPanel(false);
                    this.yearToggleBtn?.focus?.();
                    return;
                }
                this.close({ restoreFocus: true });
            };
            this.onViewportMove = (event) => {
                if (!this.isOpen) return;
                if (event?.target && this.panel.contains?.(event.target)) return;
                this.reposition();
                if (this.isOpen && !this.repositionRaf && typeof this.ownerWin?.requestAnimationFrame === 'function') {
                    this.repositionRaf = this.ownerWin.requestAnimationFrame(() => {
                        this.repositionRaf = null;
                        if (this.isOpen && !this.destroyed) this.reposition();
                    });
                }
            };

            this.eventBindings = [
                [this.gui, 'focusin', this.onGuiFocusIn],
                [this.triggerBtn, 'click', this.onTriggerClick],
                [this.triggerBtn, 'keydown', this.onTriggerKeydown],
                [this.clearBtn, 'click', this.onClearClick],
                [this.closeBtn, 'click', this.onCloseClick],
                [this.prevBtn, 'click', this.onPrevClick],
                [this.nextBtn, 'click', this.onNextClick],
                [this.yearToggleBtn, 'click', this.onYearToggleClick],
                [this.todayBtn, 'click', this.onTodayClick],
                [this.footerClearBtn, 'click', this.onFooterClearClick],
                [this.daysGridEl, 'click', this.onDaysClick],
                [this.daysGridEl, 'keydown', this.onDaysKeydown],
                [this.yearPanelEl, 'click', this.onYearPanelClick],
                [this.yearPanelEl, 'keydown', this.onYearPanelKeydown],
            ];
            for (const [el, evt, fn] of this.eventBindings) {
                el?.addEventListener?.(evt, fn);
            }
        }

        attachGlobalListeners() {
            this.ownerDoc?.addEventListener?.('pointerdown', this.onDocumentPointerDown, true);
            this.ownerDoc?.addEventListener?.('focusin', this.onDocumentFocusIn, true);
            this.ownerDoc?.addEventListener?.('keydown', this.onDocumentKeydown, true);
            this.ownerWin?.addEventListener?.('resize', this.onViewportMove);
            this.ownerWin?.addEventListener?.('scroll', this.onViewportMove, true);
        }

        detachGlobalListeners() {
            this.ownerDoc?.removeEventListener?.('pointerdown', this.onDocumentPointerDown, true);
            this.ownerDoc?.removeEventListener?.('focusin', this.onDocumentFocusIn, true);
            this.ownerDoc?.removeEventListener?.('keydown', this.onDocumentKeydown, true);
            this.ownerWin?.removeEventListener?.('resize', this.onViewportMove);
            this.ownerWin?.removeEventListener?.('scroll', this.onViewportMove, true);
        }

        announce(message) {
            if (this.liveEl && message) this.liveEl.textContent = String(message);
        }

        syncDisplay() {
            const hasValue = this.selectedIso !== '';
            const formatted = hasValue
                ? formatGridIsoDate(this.selectedIso, { doc: this.ownerDoc, win: this.ownerWin })
                : '';

            const visibleText = hasValue ? formatted : this.placeholder;
            const baseLabel = this.triggerBtn.getAttribute?.('data-adasi-base-label') || this.baseAriaLabel;
            this.gui.setAttribute('data-has-value', hasValue ? 'true' : 'false');
            this.valueSpan.textContent = visibleText;
            this.valueSpan.classList.toggle('is-placeholder', !hasValue);
            this.clearBtn.hidden = !hasValue || this.disabled;
            this.triggerBtn.setAttribute('aria-label', formatTriggerAriaLabel(baseLabel, visibleText));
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
                isIsoDisabled: (iso) => this.isIsoDisabled(iso),
                labels,
                focusIso,
            });
        }

        toggleYearPanel(force) {
            const nextOpen = force !== undefined ? Boolean(force) : !this.yearPanelOpen;
            this.yearPanelOpen = nextOpen;
            if (nextOpen) {
                renderCalendarYearGrid({
                    doc: this.ownerDoc,
                    yearPanelEl: this.yearPanelEl,
                    yearLabelEl: this.yearLabelEl,
                    yearToggleBtn: this.yearToggleBtn,
                    monthLabelEl: this.monthLabelEl,
                    labels,
                    centerYear: this.viewYear,
                    minYear: this.minYear,
                    maxYear: this.maxYear,
                });
            } else {
                const monthName = labels.months[this.viewMonth] || '';
                const heading = `${monthName} ${this.viewYear}`.trim();
                this.yearToggleBtn.setAttribute('aria-label', heading ? `${heading}, ${labels.toggleYear}` : labels.toggleYear);
            }
            this.yearPanelEl.hidden = !nextOpen;
            this.bodyEl.hidden = nextOpen;
            this.yearToggleBtn.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
            this.yearToggleBtn.classList.toggle('is-active', nextOpen);
            if (nextOpen) {
                const focusTarget = this.yearPanelEl.querySelector?.('.ui-calendar-year-btn.is-current:not([disabled])')
                    || this.yearPanelEl.querySelector?.('.ui-calendar-year-btn:not([disabled])');
                focusTarget?.focus?.();
            }
        }

        stepMonthOrYear(direction) {
            if (this.yearPanelOpen) {
                this.viewYear = Math.max(this.minYear, Math.min(this.maxYear, this.viewYear + direction * 9));
                renderCalendarYearGrid({
                    doc: this.ownerDoc,
                    yearPanelEl: this.yearPanelEl,
                    yearLabelEl: this.yearLabelEl,
                    yearToggleBtn: this.yearToggleBtn,
                    monthLabelEl: this.monthLabelEl,
                    labels,
                    centerYear: this.viewYear,
                    minYear: this.minYear,
                    maxYear: this.maxYear,
                });
                this.announce(formatTemplate(labels.years, { start: this.viewYear - 4, end: this.viewYear + 4 }));
                return;
            }
            const next = new Date(this.viewYear, this.viewMonth + direction, 1);
            this.viewYear = next.getFullYear();
            this.viewMonth = next.getMonth();
            this.renderDays();
            this.announce(`${labels.months[this.viewMonth] || ''} ${this.viewYear}.`);
        }

        handleDayGridKeydown(event) {
            const btn = event.target?.closest?.('[data-calendar-day]');
            const currentIso = btn?.getAttribute?.('data-calendar-day') || '';
            if (!btn || !currentIso) return;

            const deltaMap = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 7, ArrowUp: -7 };
            if (Object.prototype.hasOwnProperty.call(deltaMap, event.key)) {
                event.preventDefault();
                this.focusIsoDate(addDaysToIso(currentIso, deltaMap[event.key]));
                return;
            }
            if (event.key === 'Home') {
                event.preventDefault();
                this.focusIsoDate(`${this.viewYear}-${pad2(this.viewMonth + 1)}-01`);
                return;
            }
            if (event.key === 'End') {
                event.preventDefault();
                const lastDay = new Date(this.viewYear, this.viewMonth + 1, 0).getDate();
                this.focusIsoDate(`${this.viewYear}-${pad2(this.viewMonth + 1)}-${pad2(lastDay)}`);
                return;
            }
            if (event.key === 'PageUp' || event.key === 'PageDown') {
                event.preventDefault();
                const parsed = parseGridDateInput(currentIso);
                if (!parsed) return;
                const first = new Date(this.viewYear, this.viewMonth + (event.key === 'PageUp' ? -1 : 1), 1);
                const maxDay = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
                this.focusIsoDate(toLocalIsoDate(new Date(first.getFullYear(), first.getMonth(), Math.min(parsed.date.getDate(), maxDay))));
                return;
            }
            if ((event.key === 'Enter' || event.key === ' ') && !event.isComposing && event.keyCode !== 229) {
                event.preventDefault();
                if (!btn.disabled) this.commitIso(currentIso);
            }
        }

        focusIsoDate(targetIso) {
            const parsed = parseGridDateInput(targetIso);
            if (!parsed || this.isIsoDisabled(parsed.iso)) return;
            if (parsed.date.getFullYear() !== this.viewYear || parsed.date.getMonth() !== this.viewMonth) {
                this.viewYear = parsed.date.getFullYear();
                this.viewMonth = parsed.date.getMonth();
                this.renderDays(parsed.iso);
                return;
            }
            const targetBtn = this.daysGridEl.querySelector?.(`[data-calendar-day="${parsed.iso}"]`);
            if (!targetBtn || targetBtn.disabled) return;
            for (const dayBtn of this.daysGridEl.querySelectorAll?.('[data-calendar-day]') || []) {
                dayBtn.tabIndex = dayBtn === targetBtn ? 0 : -1;
            }
            targetBtn.focus?.();
        }

        handleYearGridKeydown(event) {
            const btn = event.target?.closest?.('[data-calendar-pick-year]');
            if (!btn) return;
            const buttons = [...(this.yearPanelEl.querySelectorAll?.('[data-calendar-pick-year]') || [])];
            const index = buttons.indexOf(btn);
            if (index < 0) return;

            let targetBtn = null;
            if (event.key === 'Home') {
                targetBtn = buttons.find((b) => !b.disabled) || null;
            } else if (event.key === 'End') {
                targetBtn = [...buttons].reverse().find((b) => !b.disabled) || null;
            } else {
                const deltaMap = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 3, ArrowUp: -3 };
                if (!Object.prototype.hasOwnProperty.call(deltaMap, event.key)) return;
                const nextIndex = index + deltaMap[event.key];
                if (nextIndex >= 0 && nextIndex < buttons.length && !buttons[nextIndex].disabled) {
                    targetBtn = buttons[nextIndex];
                }
            }
            event.preventDefault();
            if (!targetBtn) return;
            for (const b of buttons) b.tabIndex = b === targetBtn ? 0 : -1;
            targetBtn.focus?.();
        }

        reposition() {
            if (!this.isOpen || this.panel.hidden) return;
            const visible = repositionCalendarPanel({
                panel: this.panel,
                triggerBtn: this.triggerBtn,
                win: this.ownerWin,
            });
            if (!visible) {
                this.close({ restoreFocus: false });
            }
        }

        open() {
            if (this.isOpen || this.disabled || this.destroyed) return;
            if (activeDatePopup && activeDatePopup !== this) {
                activeDatePopup.close({ restoreFocus: false });
            }
            activeDatePopup = this;

            let anchor = this.selectedDate || new Date();
            const anchorIso = toLocalIsoDate(anchor);
            if (this.minIso && anchorIso < this.minIso) {
                anchor = parseGridDateInput(this.minIso)?.date || anchor;
            } else if (this.maxIso && anchorIso > this.maxIso) {
                anchor = parseGridDateInput(this.maxIso)?.date || anchor;
            }
            this.viewYear = anchor.getFullYear();
            this.viewMonth = anchor.getMonth();
            this.toggleYearPanel(false);
            this.renderDays();

            const layerHost = this.gui?.closest?.('.ui-ag-operator-menu, dialog[open]') || this.ownerDoc?.body || null;
            if (layerHost && this.panel.parentNode !== layerHost) {
                layerHost.appendChild(this.panel);
            }

            this.isOpen = true;
            this.panel.hidden = false;
            this.triggerBtn.setAttribute('aria-expanded', 'true');
            this.gui.setAttribute('data-calendar-open', 'true');
            this.attachGlobalListeners();
            this.reposition();

            const focusTargetDay = () => {
                if (!this.isOpen || this.destroyed) return;
                this.panel.classList.add('is-open');
                this.reposition();
                const target = this.daysGridEl.querySelector?.('.ui-calendar-day.is-selected:not([disabled])')
                    || this.daysGridEl.querySelector?.('.ui-calendar-day.is-today:not([disabled])')
                    || this.daysGridEl.querySelector?.('.ui-calendar-day:not([disabled])');
                target?.focus?.();
            };

            if (typeof this.ownerWin?.requestAnimationFrame === 'function') {
                this.ownerWin.requestAnimationFrame(focusTargetDay);
            } else {
                focusTargetDay();
            }
        }

        close({ restoreFocus = false } = {}) {
            if (this.repositionRaf && typeof this.ownerWin?.cancelAnimationFrame === 'function') {
                this.ownerWin.cancelAnimationFrame(this.repositionRaf);
            }
            this.repositionRaf = null;
            if (!this.isOpen) return;
            this.isOpen = false;
            this.panel.classList.remove('is-open');
            this.panel.hidden = true;
            this.toggleYearPanel(false);
            this.triggerBtn.setAttribute('aria-expanded', 'false');
            this.gui.removeAttribute('data-calendar-open');
            this.detachGlobalListeners();

            if (activeDatePopup === this) activeDatePopup = null;
            if (restoreFocus && !this.disabled) this.triggerBtn.focus?.();
        }

        commitIso(iso) {
            const parsed = parseGridDateInput(iso);
            if (!parsed || this.isIsoDisabled(parsed.iso)) return;

            this.selectedDate = parsed.date;
            this.selectedIso = parsed.iso;
            this.syncDisplay();
            const formatted = formatGridIsoDate(parsed.iso, { doc: this.ownerDoc, win: this.ownerWin });
            this.announce(formatTemplate(labels.dateSelected, { date: formatted }));
            this.close({ restoreFocus: true });
            this.params?.onDateChanged?.();
        }

        clearValue({ restoreFocus = false } = {}) {
            const hadValue = this.selectedIso !== '';
            this.selectedDate = null;
            this.selectedIso = '';
            this.syncDisplay();
            this.close({ restoreFocus });
            if (!hadValue) return;
            this.announce(labels.dateCleared);
            if (typeof this.params?.onDateCleared === 'function') {
                this.params.onDateCleared();
            } else {
                this.params?.onDateChanged?.();
            }
        }

        // ── AG Grid IDateComp contract ──

        getGui() {
            return this.gui;
        }

        getDate() {
            if (!this.selectedDate) return null;
            return new Date(this.selectedDate.getFullYear(), this.selectedDate.getMonth(), this.selectedDate.getDate());
        }

        setDate(date) {
            const parsed = parseGridDateInput(date);
            this.selectedDate = parsed ? parsed.date : null;
            this.selectedIso = parsed ? parsed.iso : '';
            if (parsed) {
                this.viewYear = parsed.date.getFullYear();
                this.viewMonth = parsed.date.getMonth();
            }
            this.syncDisplay();
            if (!parsed && this.isOpen) {
                this.close({ restoreFocus: false });
                return;
            }
            if (this.isOpen) {
                this.reposition();
                if (this.isOpen && !this.yearPanelOpen) this.renderDays();
            }
        }

        setDisabled(disabled) {
            this.disabled = Boolean(disabled);
            this.triggerBtn.disabled = this.disabled;
            this.gui.classList.toggle('is-disabled', this.disabled);
            if (this.disabled) this.close({ restoreFocus: false });
            this.syncDisplay();
        }

        setInputPlaceholder(placeholder) {
            const clean = typeof placeholder === 'string' ? placeholder.trim() : '';
            this.placeholder = clean && !/^yyyy-mm-dd$/i.test(clean) ? clean : labels.placeholder;
            this.syncDisplay();
        }

        setInputAriaLabel(label) {
            const clean = typeof label === 'string' ? label.trim() : '';
            if (clean) {
                this.baseAriaLabel = clean;
                this.syncDisplay();
            }
        }

        refresh(newParams) {
            this.params = newParams || this.params;
            this.syncBoundsFromParams(this.params);
            if (this.isOpen) {
                this.reposition();
                if (this.isOpen && !this.yearPanelOpen) this.renderDays();
            }
        }

        afterGuiAttached() {
            // Focus stays passive until the operator explicitly activates the date trigger.
        }

        destroy() {
            if (this.destroyed) return;
            this.destroyed = true;
            this.close({ restoreFocus: false });
            for (const [el, evt, fn] of this.eventBindings || []) {
                el?.removeEventListener?.(evt, fn);
            }
            this.panel?.remove?.();
        }
    };
}
