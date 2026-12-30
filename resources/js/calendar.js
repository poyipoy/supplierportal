import { t } from './i18n.js';
import {
    addLocalMonths,
    compareIso,
    formatDateDisplay,
    formatMonthDisplay,
    isIsoDate,
    isIsoMonth,
    localToday,
    normalizeRange,
    rangePresets,
} from './calendar-core';

const MOBILE_BREAKPOINT = window.matchMedia('(max-width: 991.98px)');
const FOCUSABLE = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';
const instances = new WeakMap();
let activeController = null;
let engineReady = false;
let bootPromise = null;
let mobileScrim = null;

const asIsoDate = (value) => {
    if (typeof value === 'string') return value;
    if (value instanceof Date) return `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`;
    if (value && typeof value.toString === 'function') return value.toString();
    return '';
};

const isoForGranularity = (value, granularity) => granularity === 'month'
    ? (isIsoMonth(value) ? value : '')
    : (isIsoDate(value) ? value : '');

const escapeAttribute = (value) => String(value).replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character]);
const panelFocusables = (panel) => [...panel.querySelectorAll(FOCUSABLE)]
    .filter((element) => !element.hidden && element.getClientRects().length > 0);

function ensureMobileScrim(hostEl = null) {
    const host = hostEl || activeController?.resolveLayerHost?.() || document.body;
    if (!mobileScrim) {
        mobileScrim = document.createElement('div');
        mobileScrim.className = 'ui-calendar-mobile-scrim';
        mobileScrim.hidden = true;
        mobileScrim.addEventListener('click', () => activeController?.close({ restoreFocus: true }));
    }
    if (mobileScrim.parentNode !== host) {
        host.append(mobileScrim);
    }

    return mobileScrim;
}

class CalendarController {
    constructor(wrapper, type) {
        this.wrapper = wrapper;
        this.type = type;
        this.granularity = wrapper.dataset.calendarGranularity || 'day';
        this.native = [...wrapper.querySelectorAll('[data-calendar-native-input]')];
        this.nativeContainer = wrapper.querySelector('[data-calendar-native]');
        this.enhanced = wrapper.querySelector('[data-calendar-enhanced]');
        this.panel = wrapper.querySelector('[data-calendar-panel]');
        this.placeholder = document.createComment('adasi-calendar-panel');
        this.trigger = wrapper.querySelector('[data-calendar-trigger]');
        this.boundaryTriggers = [...wrapper.querySelectorAll('[data-calendar-boundary]')];
        this.dayGrid = wrapper.querySelector('[data-calendar-day-grid]');
        this.monthGrid = wrapper.querySelector('[data-calendar-month-grid]');
        this.yearSelect = wrapper.querySelector('[data-calendar-year]');
        this.error = wrapper.querySelector('[data-calendar-error]');
        this.errorMessage = wrapper.querySelector('[data-calendar-error-message]');
        this.liveRegion = wrapper.querySelector('[data-calendar-live]');
        this.context = wrapper.querySelector('[data-calendar-context]');
        this.rangeSummary = wrapper.querySelector('[data-calendar-range-summary]') || this.panel.querySelector('[data-calendar-range-summary]');
        this.monthLabel = wrapper.querySelector('[data-calendar-month-label]');
        this.yearLabel = wrapper.querySelector('[data-calendar-year-label]');
        this.prevBtn = wrapper.querySelector('[data-calendar-prev]');
        this.nextBtn = wrapper.querySelector('[data-calendar-next]');
        this.yearToggleBtn = wrapper.querySelector('[data-calendar-year-toggle]');
        this.yearPanel = wrapper.querySelector('[data-calendar-year-panel]');
        this.calendarBody = wrapper.querySelector('[data-calendar-body]');
        this.daysGrid = wrapper.querySelector('[data-calendar-days-grid]');
        this.todayBtn = wrapper.querySelector('[data-calendar-today]');
        this.viewDate = new Date();
        this.isOpen = false;
        this.activeBoundary = 'start';
        this.displayYear = new Date().getFullYear();
        this.committed = this.readNative();
        this.draft = this.cloneValue(this.committed);
        this.allowedDays = this.parseAllowedDays(wrapper.dataset.calendarAllowedDays);
        this.allowedDaysMessage = wrapper.dataset.calendarAllowedDaysMessage || '';
        this.closedDates = this.parseClosedDates(wrapper.dataset.calendarClosedDates);
        this.closedMessage = wrapper.dataset.calendarClosedMessage || '';
        this.closedDayLabel = wrapper.dataset.calendarClosedDayLabel || '';
        this.closedListLabel = wrapper.dataset.calendarClosedListLabel || '';

        this.panel.before(this.placeholder);
    }

    /** `{ "Y-m-d": "holiday name" }`, or null when there is nothing readable. */
    parseClosedDates(raw) {
        if (!raw) return null;
        try {
            const parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : null;
        } catch {
            return null;
        }
    }

    closureName(iso) {
        return this.closedDates && Object.hasOwn(this.closedDates, iso) ? String(this.closedDates[iso]) : null;
    }

    closedError(iso) {
        return this.closedMessage
            .replace(':date', () => formatDateDisplay(iso))
            .replace(':name', () => this.closureName(iso));
    }

    parseAllowedDays(raw) {
        if (!raw) return null;
        const nameMap = {
            sunday: 0, sun: 0, minggu: 0,
            monday: 1, mon: 1, senin: 1,
            tuesday: 2, tue: 2, selasa: 2,
            wednesday: 3, wed: 3, rabu: 3,
            thursday: 4, thu: 4, kamis: 4,
            friday: 5, fri: 5, jumat: 5,
            saturday: 6, sat: 6, sabtu: 6,
        };
        const parts = String(raw).toLowerCase().split(',').map((s) => s.trim()).filter(Boolean);
        const result = [];
        for (const part of parts) {
            if (part in nameMap) {
                result.push(nameMap[part]);
            } else {
                const num = parseInt(part, 10);
                if (!isNaN(num) && num >= 0 && num <= 6) {
                    result.push(num);
                }
            }
        }
        return result.length ? result : null;
    }

    initialize() {
        if (!this.native.length || !this.panel || !this.enhanced || this.wrapper.dataset.calendarEnhanced === 'true') return;

        this.native.forEach((input) => {
            input.dataset.calendarRequired = input.required ? 'true' : 'false';
            input.required = false;
            input.addEventListener('change', () => this.syncFromNative());
        });

        this.nativeContainer.hidden = true;
        this.enhanced.hidden = false;
        this.wrapper.dataset.calendarEnhanced = 'true';
        this.syncExternalLabels();
        this.wrapper.closest('form')?.querySelectorAll('[data-calendar-native-submit]').forEach((button) => {
            button.hidden = true;
        });
        this.updateDisplay();
        const initialError = this.validationError();
        if (initialError) {
            this.setError(initialError);
        }
        this.installListeners();
        this.installFormValidation();
    }

    /** Preserve screen-reader association without retargeting external `<label for>` onto the button trigger (which would open the calendar on label clicks). */
    syncExternalLabels() {
        const nativeId = this.native[0]?.id;
        if (!nativeId || !this.trigger) return;
        if (this.trigger.hasAttribute('aria-label') || this.trigger.hasAttribute('aria-labelledby')) return;
        const scope = this.wrapper.closest('form') || document;
        const escaped = typeof CSS !== 'undefined' && CSS.escape ? CSS.escape(nativeId) : nativeId.replace(/["\\]/g, '\\$&');
        const labelIds = [];
        scope.querySelectorAll(`label[for="${escaped}"]`).forEach((label, index) => {
            if (this.nativeContainer && this.nativeContainer.contains(label)) return;
            if (!label.id) label.id = `${nativeId}-external-label-${index}`;
            labelIds.push(label.id);
        });
        if (labelIds.length) {
            this.trigger.setAttribute('aria-labelledby', labelIds.join(' '));
        }
    }

    installListeners() {
        this.trigger?.addEventListener('click', (event) => {
            if (this.isDisabled()) {
                event.preventDefault();
                event.stopPropagation();
                return;
            }
            this.open();
        });
        this.boundaryTriggers.forEach((button) => {
            button.addEventListener('click', (event) => {
                if (this.isDisabled() || button.disabled) {
                    event.preventDefault();
                    event.stopPropagation();
                    return;
                }
                this.activeBoundary = button.dataset.calendarBoundary || 'start';
                this.open();
            });
        });
        this.panel.querySelector('[data-calendar-close]')?.addEventListener('click', () => this.close({ restoreFocus: true }));
        this.panel.querySelector('[data-calendar-cancel]')?.addEventListener('click', () => this.close({ restoreFocus: true }));
        this.panel.querySelector('[data-calendar-clear]')?.addEventListener('click', () => this.clearDraft());
        this.panel.querySelector('[data-calendar-today]')?.addEventListener('click', () => this.onTodayClick());
        this.panel.querySelector('[data-calendar-apply]')?.addEventListener('click', () => this.commitRange());
        this.wrapper.addEventListener('adasi:calendar-reset', () => this.syncFromNative());
        this.wrapper.addEventListener('adasi:calendar-close', () => this.close({ restoreFocus: false }));

        if (this.type === 'single') {
            this.installSingleCalendar();
        } else {
            if (this.dayGrid) this.installDayGrid();
            if (this.monthGrid) this.installMonthGrid();
        }

        document.addEventListener('pointerdown', (event) => {
            if (!this.isOpen || this.isMobile() || this.panel.contains(event.target) || this.wrapper.contains(event.target)) return;
            this.close({ restoreFocus: false });
        });
        document.addEventListener('keydown', (event) => this.onKeydown(event));
        window.addEventListener('resize', () => this.reposition());
        MOBILE_BREAKPOINT.addEventListener('change', () => this.handleViewportChange());
    }

    installFormValidation() {
        const form = this.wrapper.closest('form');
        if (!form) return;

        // Mirror native constraint validation: skipped for formnovalidate submitters (Save draft)
        // and for controls barred by a disabled ancestor fieldset (hidden conditional sections).
        const skipsValidation = (event) => form.noValidate
            || Boolean(event.submitter?.formNoValidate)
            || this.isDisabled();

        form.addEventListener('submit', (event) => {
            if (skipsValidation(event) || !this.isRequired() || this.hasRequiredValue()) return;
            event.preventDefault();
            this.setError(t('js.calendar.required'));
            this.focusTrigger({ reveal: true });
        });

        form.addEventListener('submit', (event) => {
            if (skipsValidation(event)) return;
            const error = this.validationError();
            if (!error) return;
            event.preventDefault();
            this.setError(error);
            this.focusTrigger({ reveal: true });
        });
    }

    installSingleCalendar() {
        this.prevBtn?.addEventListener('click', () => this.onPrevClick());
        this.nextBtn?.addEventListener('click', () => this.onNextClick());
        this.yearToggleBtn?.addEventListener('click', () => this.toggleYearPanel());
        this.daysGrid?.addEventListener('click', (event) => {
            const button = event.target.closest('[data-calendar-day]');
            if (!button || button.disabled) return;
            if (button.getAttribute('aria-disabled') === 'true') {
                this.announce(this.closedError(button.dataset.calendarDay));
                return;
            }
            this.draft = button.dataset.calendarDay || '';
            this.commitSingle();
        });
    }

    onPrevClick() {
        if (this.yearPanel && !this.yearPanel.hidden) {
            this.viewDate = new Date(this.viewDate.getFullYear() - 9, this.viewDate.getMonth(), 1);
            this.buildYearPanel();
            if (this.yearLabel) this.yearLabel.textContent = this.viewDate.getFullYear();
            this.announce(t('js.calendar.years', { start: this.viewDate.getFullYear() - 4, end: this.viewDate.getFullYear() + 4 }));
            return;
        }
        this.viewDate = new Date(this.viewDate.getFullYear(), this.viewDate.getMonth() - 1, 1);
        this.renderSingleCalendar();
        this.announce(`${this.monthLabel?.textContent} ${this.viewDate.getFullYear()}.`);
    }

    onNextClick() {
        if (this.yearPanel && !this.yearPanel.hidden) {
            this.viewDate = new Date(this.viewDate.getFullYear() + 9, this.viewDate.getMonth(), 1);
            this.buildYearPanel();
            if (this.yearLabel) this.yearLabel.textContent = this.viewDate.getFullYear();
            this.announce(t('js.calendar.years', { start: this.viewDate.getFullYear() - 4, end: this.viewDate.getFullYear() + 4 }));
            return;
        }
        this.viewDate = new Date(this.viewDate.getFullYear(), this.viewDate.getMonth() + 1, 1);
        this.renderSingleCalendar();
        this.announce(`${this.monthLabel?.textContent} ${this.viewDate.getFullYear()}.`);
    }

    buildYearPanel() {
        if (!this.yearPanel) return;
        const centerYear = this.viewDate.getFullYear();
        const startYear = centerYear - 4;
        const fragment = document.createDocumentFragment();
        for (let y = startYear; y < startYear + 9; y++) {
            const isCurrent = (y === centerYear);
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = `ui-calendar-year-btn${isCurrent ? ' is-current' : ''}`;
            btn.dataset.calendarPickYear = String(y);
            btn.textContent = String(y);
            btn.addEventListener('click', () => {
                const selectedYear = parseInt(btn.dataset.calendarPickYear, 10);
                this.viewDate = new Date(selectedYear, this.viewDate.getMonth(), 1);
                this.toggleYearPanel(false);
                this.renderSingleCalendar();
                this.announce(t('js.calendar.year_selected', { year: selectedYear }));
            });
            fragment.appendChild(btn);
        }
        this.yearPanel.replaceChildren(fragment);
    }

    toggleYearPanel(force) {
        if (!this.yearPanel || !this.calendarBody) return;
        const willOpen = force !== undefined ? force : this.yearPanel.hidden;
        if (willOpen) this.buildYearPanel();
        this.yearPanel.hidden = !willOpen;
        this.calendarBody.hidden = willOpen;
        this.yearToggleBtn?.setAttribute('aria-expanded', String(willOpen));
        this.yearToggleBtn?.classList.toggle('is-active', willOpen);
    }

    renderSingleCalendar() {
        if (!this.daysGrid) return;
        const MONTH_NAMES = Array.from({ length: 12 }, (_, index) => t('js.calendar.month_' + (index + 1)));
        const year = this.viewDate.getFullYear();
        const month = this.viewDate.getMonth();

        if (this.monthLabel) this.monthLabel.textContent = MONTH_NAMES[month];
        if (this.yearLabel) this.yearLabel.textContent = year;

        // Monday-first grid
        const firstOfMonth = new Date(year, month, 1);
        const startOffset = (firstOfMonth.getDay() + 6) % 7; // 0 = Monday
        const daysInMonth = new Date(year, month + 1, 0).getDate();
        const daysInPrev = new Date(year, month, 0).getDate();

        const today = new Date();
        const isToday = (d) => year === today.getFullYear() && month === today.getMonth() && d === today.getDate();

        const fragment = document.createDocumentFragment();

        // Trailing days of previous month
        for (let i = startOffset; i > 0; i--) {
            const dayNum = daysInPrev - i + 1;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ui-calendar-day is-outside is-disabled';
            btn.disabled = true;
            btn.tabIndex = -1;
            btn.textContent = String(dayNum);
            fragment.appendChild(btn);
        }

        // Current month days
        const closedShown = [];
        for (let d = 1; d <= daysInMonth; d++) {
            const iso = `${year}-${String(month + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
            const classes = ['ui-calendar-day'];
            const todayMatch = isToday(d);
            const selectedMatch = (this.draft === iso);
            const offerable = this.isDayOfferable(iso);
            const closure = offerable ? this.closureName(iso) : null;

            if (todayMatch) classes.push('is-today');
            if (selectedMatch) classes.push('is-selected');
            if (!offerable) classes.push('is-disabled');
            if (closure !== null) classes.push('is-closed');

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = classes.join(' ');
            btn.dataset.calendarDay = iso;
            const dateName = `${d} ${MONTH_NAMES[month]} ${year}`;
            btn.setAttribute('aria-label', closure === null
                ? dateName
                : `${dateName}, ${this.closedDayLabel.replace(':name', () => closure)}`);
            if (!offerable) {
                btn.disabled = true;
                btn.tabIndex = -1;
            } else {
                btn.tabIndex = 0;
            }
            // Closed days stay focusable so keyboard users can reach the reason.
            if (closure !== null) {
                btn.setAttribute('aria-disabled', 'true');
                closedShown.push(iso);
            }
            if (selectedMatch) {
                btn.setAttribute('aria-selected', 'true');
            }
            btn.textContent = String(d);
            fragment.appendChild(btn);
        }

        // Leading days of next month to fill grid to multiple of 7
        const totalCells = startOffset + daysInMonth;
        const trailing = (7 - (totalCells % 7)) % 7;
        for (let d = 1; d <= trailing; d++) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'ui-calendar-day is-outside is-disabled';
            btn.disabled = true;
            btn.tabIndex = -1;
            btn.textContent = String(d);
            fragment.appendChild(btn);
        }

        this.daysGrid.replaceChildren(fragment);
        this.renderClosedList(closedShown);

        // A closed today keeps the button usable: pressing it says why.
        if (this.todayBtn) {
            const todayDisallowed = !this.isDayOfferable(localToday());
            this.todayBtn.disabled = todayDisallowed;
            this.todayBtn.classList.toggle('is-disabled', todayDisallowed);
        }
    }

    /** One line under the grid naming the closed days of the shown month. */
    renderClosedList(dates) {
        if (!this.closedDates || !this.calendarBody) return;
        if (!this.closedLine) {
            this.closedLine = document.createElement('p');
            this.closedLine.className = 'ui-calendar-closed';
            this.calendarBody.appendChild(this.closedLine);
        }
        const list = dates.map((iso) => `${formatDateDisplay(iso)} (${this.closureName(iso)})`).join(', ');
        this.closedLine.hidden = list === '';
        this.closedLine.textContent = list === '' ? '' : `${this.closedListLabel} ${list}`;
        if (this.isOpen) this.reposition();
    }

    onTodayClick() {
        const todayIso = localToday();
        const [y, m, d] = todayIso.split('-').map(Number);
        if (!this.isDayOfferable(todayIso)) {
            this.setError(this.allowedDaysMessage || t('js.calendar.today_outside'));
            return;
        }
        if (this.closureName(todayIso) !== null) {
            this.viewDate = new Date(y, m - 1, 1);
            this.renderSingleCalendar();
            this.setError(this.closedError(todayIso));
            return;
        }
        this.draft = todayIso;
        this.viewDate = new Date(y, m - 1, d);
        this.commitSingle();
    }

    onDayGridKeydown(event) {
        const button = event.target.closest('[data-calendar-day]');
        if (!button) return;
        const buttons = [...this.daysGrid.querySelectorAll('[data-calendar-day]:not([disabled])')];
        const current = buttons.indexOf(button);
        if (current < 0) return;
        const movement = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 7, ArrowUp: -7 }[event.key];
        if (movement !== undefined) {
            event.preventDefault();
            const nextIndex = current + movement;
            if (nextIndex >= 0 && nextIndex < buttons.length) {
                buttons[nextIndex]?.focus();
            }
            return;
        }
        if (event.key === 'Enter' || event.key === ' ') {
            if (event.isComposing || event.keyCode === 229) return;
            event.preventDefault();
            button.click();
        }
    }

    installDayGrid() {
        this.dayGrid.addEventListener('change', () => {
            if (this.type !== 'single') return;
            const value = isoForGranularity(this.dayGrid.value, 'day');
            if (!value) return;
            this.draft = value;
            this.commitSingle();
        });

        this.dayGrid.addEventListener('rangestart', (event) => this.selectRangeStart(asIsoDate(event.detail)));
        this.dayGrid.addEventListener('rangeend', (event) => this.selectRangeEnd(asIsoDate(event.detail)));

        const yearToggleBtn = this.dayGrid.querySelector('[data-calendar-year-toggle]') || this.panel.querySelector('[data-calendar-year-toggle]');
        yearToggleBtn?.addEventListener('click', (event) => {
            event.stopPropagation();
            this.toggleDayYearPanel();
        });

        const yearCloseBtn = this.panel.querySelector('[data-calendar-year-close]');
        yearCloseBtn?.addEventListener('click', (event) => {
            event.stopPropagation();
            this.toggleDayYearPanel(false);
        });

        const yearView = this.panel.querySelector('[data-calendar-year-view]');
        yearView?.querySelector('[data-calendar-year-panel]')?.addEventListener('keydown', (event) => this.onYearGridKeydown(event));
        yearView?.querySelector('[data-calendar-year-previous]')?.addEventListener('click', () => {
            this.displayYear -= 10;
            this.buildDayYearPanel();
            const startDecade = Math.floor(this.displayYear / 10) * 10;
            this.announce(t('js.calendar.years', { start: startDecade, end: startDecade + 9 }));
        });

        yearView?.querySelector('[data-calendar-year-next]')?.addEventListener('click', () => {
            this.displayYear += 10;
            this.buildDayYearPanel();
            const startDecade = Math.floor(this.displayYear / 10) * 10;
            this.announce(t('js.calendar.years', { start: startDecade, end: startDecade + 9 }));
        });

        this.dayGrid.addEventListener('focusday', (event) => {
            const dateIso = asIsoDate(event.detail);
            if (!dateIso) return;
            const year = Number(dateIso.slice(0, 4));
            if (year && year !== this.displayYear) {
                this.displayYear = year;
                const label = this.dayGrid.querySelector('[data-calendar-year-label]');
                if (label) label.textContent = String(year);
            }
        });
    }

    buildDayYearPanel() {
        const yearView = this.panel.querySelector('[data-calendar-year-view]');
        const panel = yearView?.querySelector('[data-calendar-year-panel]');
        if (!panel) return;
        const startDecade = Math.floor(this.displayYear / 10) * 10 - 1;
        const fragment = document.createDocumentFragment();
        for (let y = startDecade; y < startDecade + 12; y++) {
            const isCurrent = (y === this.displayYear);
            const isOutside = (y === startDecade || y === startDecade + 11);
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = `ui-month-grid__year-cell${isCurrent ? ' is-current' : ''}${isOutside ? ' is-outside' : ''}`;
            btn.dataset.calendarPickYear = String(y);
            btn.setAttribute('role', 'gridcell');
            btn.setAttribute('aria-pressed', String(isCurrent));
            btn.textContent = String(y);
            btn.addEventListener('click', () => {
                const pickedYear = parseInt(btn.dataset.calendarPickYear, 10);
                this.selectDayYear(pickedYear);
            });
            fragment.appendChild(btn);
        }
        panel.replaceChildren(fragment);
        panel.hidden = false;

        const decadeLabel = yearView.querySelector('[data-calendar-decade-label]');
        if (decadeLabel) decadeLabel.textContent = `${startDecade + 1}–${startDecade + 10}`;
    }

    selectDayYear(pickedYear) {
        this.displayYear = pickedYear;
        const currentFocus = this.dayGrid.focusedDate || this.draft.start || this.draft.end || localToday();
        const monthPart = currentFocus && currentFocus.length >= 7 ? currentFocus.slice(5, 7) : '01';
        const dayPart = currentFocus && currentFocus.length >= 10 ? currentFocus.slice(8, 10) : '01';

        const lastDay = new Date(pickedYear, Number(monthPart), 0).getDate();
        const clampedDay = String(Math.min(Number(dayPart), lastDay)).padStart(2, '0');
        this.dayGrid.focusedDate = `${pickedYear}-${monthPart}-${clampedDay}`;

        const label = this.dayGrid.querySelector('[data-calendar-year-label]');
        if (label) label.textContent = String(pickedYear);

        this.toggleDayYearPanel(false);
        this.announce(t('js.calendar.year_selected', { year: pickedYear }));

        const toggleBtn = this.dayGrid.querySelector('[data-calendar-year-toggle]');
        toggleBtn?.focus({ preventScroll: true });
    }

    toggleDayYearPanel(force) {
        const yearView = this.panel.querySelector('[data-calendar-year-view]');
        const toggleBtn = this.dayGrid?.querySelector('[data-calendar-year-toggle]');
        if (!yearView || !this.dayGrid) return;

        const willOpen = force !== undefined ? force : yearView.hidden;
        if (willOpen) {
            const currentFocus = this.dayGrid.focusedDate || this.draft.start || this.draft.end || localToday();
            this.displayYear = Number(currentFocus.slice(0, 4)) || new Date().getFullYear();
            this.buildDayYearPanel();
            this.dayGrid.hidden = true;
            yearView.hidden = false;
            toggleBtn?.setAttribute('aria-expanded', 'true');
            toggleBtn?.classList.add('is-active');

            const currentBtn = yearView.querySelector('.ui-month-grid__year-cell.is-current')
                || yearView.querySelector('.ui-month-grid__year-cell');
            currentBtn?.focus({ preventScroll: true });
        } else {
            yearView.hidden = true;
            this.dayGrid.hidden = false;
            toggleBtn?.setAttribute('aria-expanded', 'false');
            toggleBtn?.classList.remove('is-active');
            const label = this.dayGrid.querySelector('[data-calendar-year-label]');
            if (label) label.textContent = String(this.displayYear);
        }
    }

    installMonthGrid() {
        this.panel.querySelector('[data-calendar-year-previous]')?.addEventListener('click', () => {
            const panel = this.panel.querySelector('[data-calendar-year-panel]') || this.yearPanel;
            if (panel && !panel.hidden) {
                this.displayYear -= 10;
                this.buildMonthYearPanel();
                return;
            }
            this.displayYear -= 1;
            this.renderMonthGrid();
            this.announce(t('js.calendar.year', { year: this.displayYear }));
        });
        this.panel.querySelector('[data-calendar-year-next]')?.addEventListener('click', () => {
            const panel = this.panel.querySelector('[data-calendar-year-panel]') || this.yearPanel;
            if (panel && !panel.hidden) {
                this.displayYear += 10;
                this.buildMonthYearPanel();
                return;
            }
            this.displayYear += 1;
            this.renderMonthGrid();
            this.announce(t('js.calendar.year', { year: this.displayYear }));
        });
        const toggleBtn = this.panel.querySelector('[data-calendar-year-toggle]') || this.yearToggleBtn;
        toggleBtn?.addEventListener('click', () => this.toggleMonthYearPanel());
        this.yearSelect?.addEventListener('change', () => {
            this.displayYear = Number(this.yearSelect.value);
            this.renderMonthGrid();
            this.announce(t('js.calendar.year', { year: this.displayYear }));
        });
        this.monthGrid.addEventListener('click', (event) => {
            const button = event.target.closest('[data-calendar-month]');
            if (!button || button.disabled) return;
            this.selectMonth(button.dataset.calendarMonth || '');
        });
        this.monthGrid.addEventListener('keydown', (event) => this.onMonthGridKeydown(event));
    }

    buildMonthYearPanel() {
        const panel = this.panel.querySelector('[data-calendar-year-panel]') || this.yearPanel;
        if (!panel) return;
        const startDecade = Math.floor(this.displayYear / 10) * 10 - 1;
        const fragment = document.createDocumentFragment();
        for (let y = startDecade; y < startDecade + 12; y++) {
            const isCurrent = (y === this.displayYear);
            const isOutside = (y === startDecade || y === startDecade + 11);
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = `ui-month-grid__year-cell${isCurrent ? ' is-current' : ''}${isOutside ? ' is-outside' : ''}`;
            btn.dataset.calendarPickYear = String(y);
            btn.setAttribute('role', 'gridcell');
            btn.setAttribute('aria-pressed', String(isCurrent));
            btn.textContent = String(y);
            btn.addEventListener('click', () => {
                this.displayYear = parseInt(btn.dataset.calendarPickYear, 10);
                this.toggleMonthYearPanel(false);
                this.renderMonthGrid();
                this.announce(t('js.calendar.year_selected', { year: this.displayYear }));
            });
            fragment.appendChild(btn);
        }
        panel.replaceChildren(fragment);
        const yearLabel = this.panel.querySelector('[data-calendar-year-label]') || this.yearLabel;
        if (yearLabel) yearLabel.textContent = `${startDecade + 1}–${startDecade + 10}`;
        if (!panel.dataset.yearKeydownBound) {
            panel.dataset.yearKeydownBound = 'true';
            panel.addEventListener('keydown', (event) => this.onYearGridKeydown(event));
        }
    }

    toggleMonthYearPanel(force) {
        const panel = this.panel.querySelector('[data-calendar-year-panel]') || this.yearPanel;
        const toggleBtn = this.panel.querySelector('[data-calendar-year-toggle]') || this.yearToggleBtn;
        if (!panel || !this.monthGrid) return;
        const willOpen = force !== undefined ? force : panel.hidden;
        if (willOpen) this.buildMonthYearPanel();
        panel.hidden = !willOpen;
        this.monthGrid.hidden = willOpen;
        toggleBtn?.setAttribute('aria-expanded', String(willOpen));
        toggleBtn?.classList.toggle('is-active', willOpen);
        if (!willOpen) {
            const yearLabel = this.panel.querySelector('[data-calendar-year-label]') || this.yearLabel;
            if (yearLabel) yearLabel.textContent = String(this.displayYear);
        }
    }

    onYearGridKeydown(event) {
        const button = event.target.closest('[data-calendar-pick-year]');
        const panel = this.panel.querySelector('[data-calendar-year-panel]') || this.yearPanel;
        if (!button || !panel) return;
        const buttons = [...panel.querySelectorAll('[data-calendar-pick-year]:not([disabled])')];
        const current = buttons.indexOf(button);
        if (current < 0) return;
        const movement = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 4, ArrowUp: -4 }[event.key];
        if (movement === undefined) return;
        event.preventDefault();
        buttons[(current + movement + buttons.length) % buttons.length]?.focus();
    }

    onKeydown(event) {
        if (!this.isOpen) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            const monthYearPanel = this.panel.querySelector('[data-calendar-year-panel]') || this.yearPanel;
            if (monthYearPanel && !monthYearPanel.hidden) {
                if (this.type === 'single') this.toggleYearPanel(false);
                if (this.granularity === 'month') this.toggleMonthYearPanel(false);
                if (this.granularity === 'day') this.toggleDayYearPanel(false);
                return;
            }
            this.close({ restoreFocus: true });
            return;
        }
        if (this.type === 'single' && this.daysGrid && this.daysGrid.contains(document.activeElement)) {
            this.onDayGridKeydown(event);
            return;
        }
        if (event.key !== 'Tab' || !this.isMobile()) return;

        const items = panelFocusables(this.panel);
        if (!items.length) return;
        const first = items[0];
        const last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    onMonthGridKeydown(event) {
        const button = event.target.closest('[data-calendar-month]');
        if (!button) return;
        const buttons = [...this.monthGrid.querySelectorAll('[data-calendar-month]:not([disabled])')];
        const current = buttons.indexOf(button);
        if (current < 0) return;
        const movement = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 4, ArrowUp: -4 }[event.key];
        if (movement === undefined) return;
        event.preventDefault();
        buttons[(current + movement + buttons.length) % buttons.length]?.focus();
    }

    open() {
        if (this.isOpen || this.isDisabled()) {
            if (this.isOpen) {
                this.updateTriggerBoundaries();
                this.reposition();
            }
            return;
        }

        activeController?.close({ restoreFocus: false });
        activeController = this;
        this.committed = this.readNative();
        this.draft = this.cloneValue(this.committed);
        this.activeBoundary = this.type === 'range' ? this.activeBoundary : 'start';
        this.clearError();
        this.movePanelToLayer();
        this.isOpen = true;
        this.wrapper.dataset.calendarOpen = 'true';
        this.panel.hidden = false;
        this.syncPopoverLayer();
        this.syncPanel();
        this.updateTriggerBoundaries();
        this.reposition();
        this.bindHostDialogClose();
        this.announce(this.type === 'range' ? t('js.calendar.select_' + this.activeBoundary + '_' + (this.granularity === 'month' ? 'month' : 'date')) : t('js.calendar.select_date'));

        window.requestAnimationFrame(() => {
            this.panel.classList.add('is-open');
            this.focusInitialCalendarTarget();
        });
    }

    close({ restoreFocus = false } = {}) {
        if (!this.isOpen) return;

        this.isOpen = false;
        this.unbindHostDialogClose();
        this.wrapper.dataset.calendarOpen = 'false';
        this.panel.classList.remove('is-open');
        this.hidePopoverLayer();
        this.trigger?.setAttribute('aria-expanded', 'false');
        this.boundaryTriggers.forEach((button) => {
            button.setAttribute('aria-expanded', 'false');
            button.classList.remove('is-active');
        });
        if (this.type === 'single') {
            this.toggleYearPanel(false);
        }
        if (this.granularity === 'month') {
            this.toggleMonthYearPanel(false);
        }
        if (this.granularity === 'day') {
            this.toggleDayYearPanel(false);
        }
        if (this.isMobile()) {
            document.body.classList.remove('ui-calendar-sheet-open');
            const scrim = ensureMobileScrim();
            scrim.classList.remove('is-open');
            window.setTimeout(() => { scrim.hidden = true; }, 220);
        }
        window.setTimeout(() => {
            if (!this.isOpen) {
                this.panel.hidden = true;
                if (this.placeholder && this.placeholder.parentNode) {
                    this.placeholder.after(this.panel);
                } else if (this.panel.parentNode && this.panel.parentNode !== this.placeholder?.parentNode) {
                    this.panel.remove();
                }
            }
        }, this.prefersReducedMotion() ? 0 : 160);
        if (activeController === this) activeController = null;
        if (restoreFocus) this.focusTrigger();
    }

    supportsPopover(el = this.panel) {
        return typeof el?.showPopover === 'function' && typeof el?.hidePopover === 'function';
    }

    syncPopoverLayer() {
        if (!this.supportsPopover(this.panel)) return;
        if (this.isMobile()) {
            this.hidePopoverLayer();
            this.panel.removeAttribute('popover');
            return;
        }
        if (!this.panel.hasAttribute('popover')) {
            this.panel.setAttribute('popover', 'manual');
        }
        try {
            if (!this.panel.matches?.(':popover-open')) this.panel.showPopover();
        } catch {}
    }

    hidePopoverLayer() {
        if (!this.supportsPopover(this.panel)) return;
        try {
            if (this.panel.matches?.(':popover-open')) this.panel.hidePopover();
        } catch {}
    }

    bindHostDialogClose() {
        this.unbindHostDialogClose();
        const dialog = this.wrapper?.closest?.('dialog[open]') || null;
        if (!dialog) return;
        this._hostDialog = dialog;
        this._onHostDialogClose = () => this.close({ restoreFocus: false });
        dialog.addEventListener('close', this._onHostDialogClose);
        dialog.addEventListener('adasi:dialog-drag-start', this._onHostDialogClose);
    }

    unbindHostDialogClose() {
        if (!this._hostDialog || !this._onHostDialogClose) return;
        this._hostDialog.removeEventListener('close', this._onHostDialogClose);
        this._hostDialog.removeEventListener('adasi:dialog-drag-start', this._onHostDialogClose);
        this._hostDialog = null;
        this._onHostDialogClose = null;
    }

    resolveLayerHost() {
        return this.wrapper?.closest?.('dialog[open]')
            || this.boundaryTriggers?.[0]?.closest?.('dialog[open]')
            || this.trigger?.closest?.('dialog[open]')
            || this.native?.[0]?.closest?.('dialog[open]')
            || document.body;
    }

    movePanelToLayer() {
        const host = this.resolveLayerHost();
        host.append(this.panel);
        if (this.isMobile()) {
            const scrim = ensureMobileScrim(host);
            scrim.hidden = false;
            document.body.classList.add('ui-calendar-sheet-open');
            window.requestAnimationFrame(() => scrim.classList.add('is-open'));
        }
    }

    reposition() {
        if (!this.isOpen || this.panel.hidden) return;
        const mobile = this.isMobile();
        this.panel.classList.toggle('ui-calendar-panel--sheet', mobile);
        this.panel.classList.toggle('ui-calendar-panel--popover', !mobile);
        this.panel.setAttribute('aria-modal', String(mobile));
        this.dayGrid?.setAttribute('months', mobile ? '1' : this.type === 'range' ? '2' : '1');
        this.trigger?.setAttribute('aria-expanded', 'true');
        this.boundaryTriggers.forEach((button) => button.setAttribute('aria-expanded', 'true'));
        if (mobile) {
            this.panel.style.top = '';
            this.panel.style.left = '';
            this.panel.style.right = '';
            this.panel.style.maxWidth = '';
            return;
        }

        const anchor = this.type === 'single'
            ? this.trigger
            : (this.wrapper.querySelector('.ui-date-range-trigger') || this.boundaryTriggers[0]);
        if (!anchor) return;

        const gap = parseFloat(getComputedStyle(this.panel).getPropertyValue('--ui-calendar-anchor-gap')) || 8;
        const maxViewportWidth = Math.max(0, window.innerWidth - (gap * 2));
        if (maxViewportWidth > 0) {
            this.panel.style.maxWidth = `${Math.round(maxViewportWidth)}px`;
        }
        const rect = anchor.getBoundingClientRect();
        const panelRect = this.panel.getBoundingClientRect();
        const maxTop = Math.max(gap, window.innerHeight - panelRect.height - gap);
        const maxLeft = Math.max(gap, window.innerWidth - panelRect.width - gap);
        const preferredTop = rect.bottom + panelRect.height + gap > window.innerHeight && rect.top > panelRect.height
            ? rect.top - panelRect.height - gap
            : rect.bottom + gap;
        const top = Math.max(gap, Math.min(preferredTop, maxTop));
        const left = Math.max(gap, Math.min(rect.left, maxLeft));
        const movedHost = !this.supportsPopover(this.panel) ? this.panel.closest?.('[data-dialog-moved]') : null;
        const offsetTop = movedHost ? movedHost.getBoundingClientRect().top : 0;
        const offsetLeft = movedHost ? movedHost.getBoundingClientRect().left : 0;
        this.panel.style.top = `${Math.round(top - offsetTop)}px`;
        this.panel.style.left = `${Math.round(left - offsetLeft)}px`;
    }

    handleViewportChange() {
        if (!this.isOpen) return;
        if (this.isMobile()) {
            this.hidePopoverLayer();
            this.panel.removeAttribute('popover');
            this.movePanelToLayer();
        } else {
            document.body.classList.remove('ui-calendar-sheet-open');
            const scrim = ensureMobileScrim();
            scrim.classList.remove('is-open');
            scrim.hidden = true;
            this.syncPopoverLayer();
        }
        this.reposition();
    }

    readNative() {
        if (this.type === 'single') return isoForGranularity(this.native[0]?.value, 'day');
        return normalizeRange(
            isoForGranularity(this.native[0]?.value, this.granularity),
            isoForGranularity(this.native[1]?.value, this.granularity),
        );
    }

    cloneValue(value) {
        return this.type === 'single' ? value : { ...value };
    }

    isDisabled() {
        return this.wrapper.isConnected === false
            || this.wrapper.classList.contains('is-disabled')
            || this.wrapper.dataset.calendarDisabled === 'true'
            || Boolean(this.trigger?.disabled)
            || Boolean(this.native[0]?.matches?.(':disabled'));
    }

    isRequired() {
        return this.wrapper.dataset.calendarRequired === 'true';
    }

    hasRequiredValue() {
        return this.type === 'single'
            ? Boolean(this.native[0]?.value)
            : Boolean(this.native[0]?.value && this.native[1]?.value);
    }

    validationError() {
        const values = this.type === 'single'
            ? [this.native[0]?.value]
            : [this.native[0]?.value, this.native[1]?.value];

        for (const [index, value] of values.entries()) {
            if (!value) continue;
            const input = this.native[index];
            if (input?.min && compareIso(value, input.min) < 0) return t('js.calendar.allowed_range');
            if (input?.max && compareIso(value, input.max) > 0) return t('js.calendar.allowed_range');
            if (this.allowedDays && this.allowedDays.length) {
                const [y, m, d] = value.split('-').map(Number);
                const dayOfWeek = new Date(y, m - 1, d).getDay();
                if (!this.allowedDays.includes(dayOfWeek)) {
                    return this.allowedDaysMessage || t('js.calendar.allowed_day');
                }
            }
            if (this.closureName(value) !== null) return this.closedError(value);
        }
        if (this.type === 'range' && values[0] && values[1] && compareIso(values[1], values[0]) < 0) {
            return t('js.calendar.end_before_start');
        }
        return '';
    }

    isDayDisallowed(value) {
        return !this.isDayOfferable(value) || this.closureName(value) !== null;
    }

    /** Within the picker's own range and weekday rules, holidays aside. */
    isDayOfferable(value) {
        if (!isIsoDate(value)) return false;
        const input = this.type === 'single'
            ? this.native[0]
            : this.native[this.activeBoundary === 'end' ? 1 : 0];
        if (input?.min && compareIso(value, input.min) < 0) return false;
        if (input?.max && compareIso(value, input.max) > 0) return false;
        if (this.allowedDays && this.allowedDays.length) {
            const [y, m, d] = value.split('-').map(Number);
            const dayOfWeek = new Date(y, m - 1, d).getDay();
            if (!this.allowedDays.includes(dayOfWeek)) return false;
        }
        return !(this.type === 'range'
            && this.activeBoundary === 'end'
            && Boolean(this.draft.start)
            && compareIso(value, this.draft.start) < 0);
    }

    setNativeValue(input, value) {
        if (!input) return;
        input.value = value || '';
    }

    emitNativeCommit(input) {
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    commitSingle() {
        this.setNativeValue(this.native[0], this.draft);
        this.committed = this.draft;
        this.updateDisplay();
        this.emitNativeCommit(this.native[0]);
        const error = this.validationError();
        if (error) {
            this.setError(error);
        } else {
            this.clearError();
        }
        this.close({ restoreFocus: true });
    }

    commitRange() {
        if (this.draft.start && this.draft.end && compareIso(this.draft.end, this.draft.start) < 0) {
            this.setError(t('js.calendar.end_before_start'));
            return;
        }
        this.setNativeValue(this.native[0], this.draft.start);
        this.setNativeValue(this.native[1], this.draft.end);
        this.committed = this.cloneValue(this.draft);
        this.updateDisplay();
        this.clearError();
        this.wrapper.dispatchEvent(new CustomEvent('adasi:date-range-commit', {
            bubbles: true,
            detail: { start: this.committed.start, end: this.committed.end, granularity: this.granularity },
        }));
        this.close({ restoreFocus: true });
    }

    clearDraft() {
        if (this.type === 'single') {
            this.draft = '';
            this.commitSingle();
            return;
        }
        this.draft = { start: '', end: '' };
        this.activeBoundary = 'start';
        this.syncPanel();
        this.announce(t('js.calendar.cleared'));
    }

    selectRangeStart(value) {
        if (!isIsoDate(value)) return;
        if (this.activeBoundary === 'end') {
            if (this.draft.start && compareIso(value, this.draft.start) < 0) return;
            this.draft.end = value;
            this.dayGrid.value = this.draft.start ? `${this.draft.start}/${value}` : `${value}/${value}`;
            this.dayGrid.tentative = '';
            this.activeBoundary = 'start';
            this.syncPanel();
            this.announce(t('js.calendar.end_selected'));
            return;
        }
        const next = value;
        const oldEnd = this.draft.end;
        this.draft.start = next;
        this.draft.end = oldEnd && compareIso(next, oldEnd) > 0 ? '' : oldEnd;
        this.activeBoundary = 'end';
        this.dayGrid.tentative = next;
        this.dayGrid.value = this.draft.end ? `${this.draft.start}/${this.draft.end}` : '';
        this.syncPanel();
        this.announce(this.draft.end ? t('js.calendar.start_updated') : t('js.calendar.start_selected'));
    }

    selectRangeEnd(value) {
        if (!isIsoDate(value)) return;
        if (!this.draft.start) {
            this.draft.end = value;
            this.dayGrid.value = `${value}/${value}`;
        } else if (compareIso(value, this.draft.start) >= 0) {
            this.draft.end = value;
            this.dayGrid.value = `${this.draft.start}/${value}`;
        }
        this.dayGrid.tentative = '';
        this.activeBoundary = 'start';
        this.syncPanel();
        this.announce(this.draft.start ? t('js.calendar.end_selected') : t('js.calendar.end_selected'));
    }

    selectMonth(value) {
        if (!isIsoMonth(value)) return;
        if (this.activeBoundary === 'start') {
            this.draft.start = value;
            if (this.draft.end && compareIso(value, this.draft.end) > 0) this.draft.end = '';
            this.activeBoundary = 'end';
            this.announce(t('js.calendar.start_month_selected'));
        } else {
            if (this.draft.start && compareIso(value, this.draft.start) < 0) return;
            this.draft.end = value;
            this.activeBoundary = 'start';
            this.announce(t('js.calendar.end_month_selected'));
        }
        this.renderMonthGrid();
        this.updatePanelContext();
        this.updateRangeSummary();
        this.updateActivePreset();
        this.updateTriggerBoundaries();
    }

    syncPanel() {
        if (this.type === 'single') {
            if (this.draft && isIsoDate(this.draft)) {
                const [y, m, d] = this.draft.split('-').map(Number);
                this.viewDate = new Date(y, m - 1, d);
            } else {
                this.viewDate = new Date();
            }
            this.toggleYearPanel(false);
            this.renderSingleCalendar();
            return;
        }

        this.updatePanelContext();
        this.updateRangeSummary();
        this.updateActivePreset();
        this.updateTriggerBoundaries();
        this.renderPresets();
        if (this.granularity === 'month') {
            const focused = this.activeBoundary === 'end' ? this.draft.end : this.draft.start;
            this.displayYear = Number((focused || `${new Date().getFullYear()}-01`).slice(0, 4));
            this.toggleMonthYearPanel(false);
            this.renderMonthGrid();
            return;
        }
        if (this.dayGrid) {
            this.toggleDayYearPanel(false);
            const activeDate = this.draft[this.activeBoundary] || this.draft.start || this.draft.end || localToday();
            this.displayYear = Number(activeDate.slice(0, 4)) || new Date().getFullYear();
            const yearLabel = this.dayGrid.querySelector('[data-calendar-year-label]');
            if (yearLabel) yearLabel.textContent = String(this.displayYear);

            this.dayGrid.value = this.draft.start && this.draft.end ? `${this.draft.start}/${this.draft.end}` : '';
            this.dayGrid.tentative = this.draft.start && !this.draft.end ? this.draft.start : '';
            this.dayGrid.focusedDate = this.draft[this.activeBoundary] || this.draft.start || this.draft.end || localToday();
            this.dayGrid.isDateDisallowed = (date) => this.isDayDisallowed(asIsoDate(date));
        }
    }

    updatePanelContext() {
        if (!this.context) return;
        const label = t(this.activeBoundary === 'end' ? 'js.calendar.end' : 'js.calendar.start');
        this.context.textContent = t('js.calendar.select_boundary', { label, unit: t(this.granularity === 'month' ? 'js.calendar.month' : 'js.calendar.date') });
    }

    updateRangeSummary() {
        if (!this.rangeSummary || this.type !== 'range') return;
        if (!this.draft.start && !this.draft.end) {
            this.rangeSummary.textContent = '';
            this.rangeSummary.style.display = 'none';
            return;
        }
        this.rangeSummary.style.display = '';
        if (this.draft.start && this.draft.end) {
            if (this.granularity === 'month') {
                const [y1, m1] = this.draft.start.split('-').map(Number);
                const [y2, m2] = this.draft.end.split('-').map(Number);
                const monthsCount = (y2 - y1) * 12 + (m2 - m1) + 1;
                this.rangeSummary.textContent = t('js.calendar.range_months', { start: formatMonthDisplay(this.draft.start), end: formatMonthDisplay(this.draft.end), count: monthsCount });
            } else {
                const d1 = new Date(this.draft.start);
                const d2 = new Date(this.draft.end);
                const daysCount = Math.round((d2 - d1) / (1000 * 60 * 60 * 24)) + 1;
                this.rangeSummary.textContent = t('js.calendar.range_days', { start: formatDateDisplay(this.draft.start), end: formatDateDisplay(this.draft.end), count: daysCount });
            }
        } else if (this.draft.start) {
            const startLabel = this.granularity === 'month' ? formatMonthDisplay(this.draft.start) : formatDateDisplay(this.draft.start);
            this.rangeSummary.textContent = t('js.calendar.from', { start: startLabel });
        } else if (this.draft.end) {
            const endLabel = this.granularity === 'month' ? formatMonthDisplay(this.draft.end) : formatDateDisplay(this.draft.end);
            this.rangeSummary.textContent = t('js.calendar.until', { end: endLabel });
        }
    }

    updateActivePreset() {
        const presets = this.panel.querySelectorAll('.ui-calendar-preset');
        presets.forEach((btn) => {
            const isMatch = btn.dataset.presetStart === this.draft.start && btn.dataset.presetEnd === this.draft.end;
            btn.classList.toggle('is-active', Boolean(isMatch && this.draft.start && this.draft.end));
        });
    }

    updateTriggerBoundaries() {
        this.boundaryTriggers.forEach((btn) => {
            const isActive = this.isOpen && btn.dataset.calendarBoundary === this.activeBoundary;
            btn.classList.toggle('is-active', isActive);
        });
    }

    renderPresets() {
        const container = this.panel.querySelector('[data-calendar-presets]');
        if (!container || container.dataset.calendarBound === 'true') {
            this.updateActivePreset();
            return;
        }
        container.dataset.calendarBound = 'true';
        rangePresets(this.granularity).forEach((preset) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'ui-calendar-preset';
            button.textContent = preset.label;
            button.dataset.presetStart = preset.start;
            button.dataset.presetEnd = preset.end;
            button.addEventListener('click', () => {
                this.draft = { start: preset.start, end: preset.end };
                this.activeBoundary = 'start';
                this.syncPanel();
                this.announce(t('js.calendar.preset_selected', { label: preset.label }));
            });
            container.append(button);
        });
        this.updateActivePreset();
    }

    renderMonthGrid() {
        if (!this.monthGrid) return;
        const yearLabel = this.panel.querySelector('[data-calendar-year-label]') || this.yearLabel;
        if (yearLabel) yearLabel.textContent = String(this.displayYear);

        if (this.yearSelect) {
            const currentYear = new Date().getFullYear();
            const minYear = Number((this.native[0]?.min || '').slice(0, 4)) || currentYear - 40;
            const maxYear = Number((this.native[1]?.max || this.native[0]?.max || '').slice(0, 4)) || currentYear + 40;
            const lower = Math.min(minYear, this.displayYear - 10);
            const upper = Math.max(maxYear, this.displayYear + 10);
            this.yearSelect.replaceChildren(...Array.from({ length: upper - lower + 1 }, (_, index) => {
                const option = document.createElement('option');
                option.value = String(lower + index);
                option.textContent = String(lower + index);
                option.selected = lower + index === this.displayYear;
                return option;
            }));
        }

        const formatter = new Intl.DateTimeFormat(window.AdasiI18n.locale === 'id' ? 'id-ID' : 'en-US', { month: 'short' });
        this.monthGrid.replaceChildren(...Array.from({ length: 12 }, (_, index) => {
            const value = `${this.displayYear}-${String(index + 1).padStart(2, '0')}`;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'ui-month-grid__month';
            button.dataset.calendarMonth = value;
            button.textContent = formatter.format(new Date(this.displayYear, index, 1));
            button.setAttribute('role', 'gridcell');
            const selectedStart = this.draft.start === value;
            const selectedEnd = this.draft.end === value;
            const inRange = this.draft.start && this.draft.end && compareIso(value, this.draft.start) > 0 && compareIso(value, this.draft.end) < 0;
            if (selectedStart) button.dataset.rangeStart = 'true';
            if (selectedEnd) button.dataset.rangeEnd = 'true';
            if (inRange) button.dataset.rangeInner = 'true';
            const min = this.activeBoundary === 'end' && this.draft.start ? this.draft.start : (this.native[this.activeBoundary === 'end' ? 1 : 0]?.min || '');
            const max = this.native[this.activeBoundary === 'end' ? 1 : 0]?.max || '';
            button.disabled = Boolean((min && compareIso(value, min) < 0) || (max && compareIso(value, max) > 0));
            button.setAttribute('aria-pressed', String(selectedStart || selectedEnd || inRange));
            return button;
        }));
    }

    updateDisplay() {
        if (this.type === 'single') {
            const display = this.wrapper.querySelector('[data-calendar-display]');
            const displayValue = formatDateDisplay(this.committed);
            if (display) display.textContent = displayValue;
            const label = this.trigger?.dataset.calendarLabel || t('js.calendar.choose_date');
            this.trigger?.setAttribute('aria-label', this.committed ? `${label}: ${displayValue}` : label);
            return;
        }
        this.wrapper.querySelector('[data-calendar-display="start"]')?.replaceChildren(document.createTextNode(this.formatRangeValue(this.committed.start)));
        this.wrapper.querySelector('[data-calendar-display="end"]')?.replaceChildren(document.createTextNode(this.formatRangeValue(this.committed.end)));
    }

    formatRangeValue(value) {
        if (!value) return t('js.calendar.any_time');
        return this.granularity === 'month' ? formatMonthDisplay(value) : formatDateDisplay(value);
    }

    syncFromNative() {
        this.committed = this.readNative();
        this.draft = this.cloneValue(this.committed);
        this.updateDisplay();
        if (this.isOpen) this.syncPanel();
        const error = this.validationError();
        if (error) {
            this.setError(error);
        } else {
            this.clearError();
        }
    }

    syncErrorDescribedBy(includeError) {
        const errorId = this.error?.id;
        if (!errorId) return;
        const targets = this.type === 'single'
            ? [this.trigger, this.native[0]].filter(Boolean)
            : [this.wrapper.querySelector('.ui-date-range-trigger'), ...this.native].filter(Boolean);
        for (const el of targets) {
            const tokens = (el.getAttribute('aria-describedby') || '').trim().split(/\s+/).filter(Boolean).filter((t) => t !== errorId);
            if (includeError) tokens.push(errorId);
            if (tokens.length) el.setAttribute('aria-describedby', tokens.join(' '));
            else el.removeAttribute('aria-describedby');
        }
    }

    setError(message) {
        if (!this.error || !this.errorMessage) return;
        this.errorMessage.textContent = message;
        this.error.classList.remove('tw:hidden');
        this.wrapper.dataset.calendarInvalid = 'true';
        const target = this.type === 'single' ? this.trigger : this.boundaryTriggers[0];
        target?.setAttribute('aria-invalid', 'true');
        this.syncErrorDescribedBy(true);
    }

    clearError() {
        this.error?.classList.add('tw:hidden');
        this.wrapper.dataset.calendarInvalid = 'false';
        this.trigger?.removeAttribute('aria-invalid');
        this.boundaryTriggers.forEach((button) => button.removeAttribute('aria-invalid'));
        this.syncErrorDescribedBy(false);
    }

    announce(message) {
        if (this.liveRegion) this.liveRegion.textContent = message;
    }

    focusInitialCalendarTarget() {
        if (this.granularity === 'month') {
            this.monthGrid?.querySelector('[aria-pressed="true"]:not([disabled]), [data-calendar-month]:not([disabled])')?.focus();
            return;
        }
        if (this.type === 'single') {
            const target = this.daysGrid?.querySelector('.ui-calendar-day.is-selected:not([disabled]), .ui-calendar-day.is-today:not([disabled]), .ui-calendar-day:not([disabled])');
            target?.focus({ preventScroll: true });
            return;
        }
        const date = this.draft[this.activeBoundary] || this.draft.start || this.draft.end;
        if (date && this.dayGrid) this.dayGrid.focusedDate = date;
        window.setTimeout(() => this.dayGrid?.focus({ target: 'day', preventScroll: true }), 40);
    }

    /** `reveal` scrolls a blocking validation error into view, as native validation does. */
    focusTrigger({ reveal = false } = {}) {
        const trigger = this.type === 'single'
            ? this.trigger
            : this.boundaryTriggers.find((button) => button.dataset.calendarBoundary === this.activeBoundary) || this.boundaryTriggers[0];
        trigger?.focus({ preventScroll: true });
        if (reveal) this.wrapper.scrollIntoView?.({ block: 'center' });
    }

    isMobile() {
        return MOBILE_BREAKPOINT.matches;
    }

    prefersReducedMotion() {
        return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    }
}

export function initializeAdasiCalendars(root = document) {
    if (!engineReady) {
        bootAdasiCalendars().then(() => initializeAdasiCalendars(root));
        return;
    }
    const singleElements = [
        ...(root.matches?.('[data-adasi-date-picker]') ? [root] : []),
        ...(root.querySelectorAll?.('[data-adasi-date-picker]') || []),
    ];
    singleElements.forEach((wrapper) => {
        if (!instances.has(wrapper)) {
            const controller = new CalendarController(wrapper, 'single');
            instances.set(wrapper, controller);
            controller.initialize();
        }
    });

    const rangeElements = [
        ...(root.matches?.('[data-adasi-date-range]') ? [root] : []),
        ...(root.querySelectorAll?.('[data-adasi-date-range]') || []),
    ];
    rangeElements.forEach((wrapper) => {
        if (!instances.has(wrapper)) {
            const controller = new CalendarController(wrapper, 'range');
            instances.set(wrapper, controller);
            controller.initialize();
        }
    });
}

export function resetAdasiCalendar(target) {
    const wrapper = target instanceof Element
        ? target.closest('[data-adasi-date-picker], [data-adasi-date-range]') || target
        : null;
    const controller = wrapper ? instances.get(wrapper) : null;
    controller?.syncFromNative();
}

export function closeActiveCalendar() {
    activeController?.close({ restoreFocus: false });
}

window.AdasiCalendar = Object.freeze({
    initialize: initializeAdasiCalendars,
    reset: resetAdasiCalendar,
    closeActive: closeActiveCalendar,
});

export function bootAdasiCalendars() {
    // Every caller shares the one in-flight load. A bare early return settled immediately, so
    // initializeAdasiCalendars() re-queued itself on every microtask while 'cally' was still downloading,
    // which starved the event loop and froze any page that initialized calendars on DOMContentLoaded.
    bootPromise ??= (async () => {
        try {
            await import('cally');
            engineReady = true;
            initializeAdasiCalendars();
        } catch (error) {
            engineReady = true;
            initializeAdasiCalendars();
        }
    })();

    return bootPromise;
}
