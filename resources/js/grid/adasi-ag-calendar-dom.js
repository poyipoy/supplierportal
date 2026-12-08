/**
 * Pure-DOM calendar helpers and panel builders for ADASI AG Grid date inputs.
 *
 * Zero `innerHTML` / `outerHTML` / `insertAdjacentHTML` / raw hex / native browser date inputs.
 */

import { cloneGridIcon } from './adasi-ag-dom.js';

const ISO_DATE_RE = /^(\d{4})-(\d{2})-(\d{2})/;
const DEFAULT_MONTHS = Object.freeze([
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
]);
const DEFAULT_WEEKDAYS = Object.freeze(['M', 'T', 'W', 'T', 'F', 'S', 'S']);

export function pad2(num) {
    return String(num).padStart(2, '0');
}

export function toLocalIsoDate(date) {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return '';
    }
    return `${date.getFullYear()}-${pad2(date.getMonth() + 1)}-${pad2(date.getDate())}`;
}

export function getTodayLocalIso(now = new Date()) {
    return toLocalIsoDate(now);
}

/**
 * Safely parse a `Date` or `YYYY-MM-DD...` string into a local-calendar `{ date, iso }` pair.
 */
export function parseGridDateInput(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    if (value instanceof Date) {
        if (Number.isNaN(value.getTime())) return null;
        const local = new Date(value.getFullYear(), value.getMonth(), value.getDate());
        return { date: local, iso: toLocalIsoDate(local) };
    }

    const match = String(value).trim().match(ISO_DATE_RE);
    if (!match) return null;

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    const local = new Date(year, month - 1, day);

    if (local.getFullYear() !== year || local.getMonth() !== month - 1 || local.getDate() !== day) {
        return null;
    }

    return { date: local, iso: `${match[1]}-${match[2]}-${match[3]}` };
}

export function addDaysToIso(iso, deltaDays) {
    const parsed = parseGridDateInput(iso);
    if (!parsed) return '';
    const next = new Date(parsed.date.getFullYear(), parsed.date.getMonth(), parsed.date.getDate() + deltaDays);
    return toLocalIsoDate(next);
}

/**
 * Format an ISO `YYYY-MM-DD` date using the user's ADASI regional display preference
 * (`window.AdasiPreferences.displayDate(iso, 'human')`), falling back to `Intl.DateTimeFormat`.
 */
export function formatGridIsoDate(iso, { doc = null, win = null } = {}) {
    const parsed = parseGridDateInput(iso);
    if (!parsed) return '';

    if (typeof win?.AdasiPreferences?.displayDate === 'function') {
        const formatted = win.AdasiPreferences.displayDate(parsed.iso, 'human');
        if (typeof formatted === 'string' && formatted.trim() !== '') {
            return formatted;
        }
    }

    const lang = String(doc?.documentElement?.lang || 'en').toLowerCase();
    const locale = lang.startsWith('id') ? 'id-ID' : 'en-GB';
    try {
        return new Intl.DateTimeFormat(locale, {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
        }).format(parsed.date);
    } catch {
        return parsed.iso;
    }
}

export function resolveCalendarLabels(i18n = {}) {
    const cal = i18n?.calendar || {};
    const qbe = i18n?.qbe || {};
    const months = Array.isArray(cal.months) && cal.months.length === 12 ? cal.months : DEFAULT_MONTHS;
    const weekdays = Array.isArray(cal.weekdays) && cal.weekdays.length === 7 ? cal.weekdays : DEFAULT_WEEKDAYS;

    return {
        chooseDate: cal.choose_date || 'Choose date',
        placeholder: qbe.date_placeholder || cal.choose_date || 'Select date',
        clearDate: qbe.clear_date || cal.clear || 'Clear date',
        close: cal.close || 'Close calendar',
        previousMonth: cal.previous_month || 'Previous month',
        nextMonth: cal.next_month || 'Next month',
        toggleYear: cal.toggle_year || 'Toggle year selection',
        days: cal.days || 'Calendar days',
        today: cal.today || 'Today',
        clear: cal.clear || 'Clear',
        years: cal.years || 'Years :start to :end.',
        yearSelected: cal.year_selected || 'Year :year selected.',
        dateSelected: cal.date_selected || 'Selected :date',
        dateCleared: cal.date_cleared || 'Date cleared',
        months,
        weekdays,
    };
}

function appendIconOrText(button, hostEl, iconName, fallbackText, doc) {
    const svg = cloneGridIcon(hostEl, iconName, doc);
    if (svg) {
        button.appendChild(svg);
    } else if (fallbackText) {
        button.textContent = fallbackText;
    }
}

function replaceChildNodes(container, nodes) {
    if (typeof container.replaceChildren === 'function') {
        container.replaceChildren(...nodes);
        return;
    }
    while (container.firstChild) {
        container.removeChild(container.firstChild);
    }
    for (const node of nodes) {
        container.appendChild(node);
    }
}

export function formatTriggerAriaLabel(baseLabel, visibleText) {
    const base = String(baseLabel || '').trim();
    const visible = String(visibleText || '').trim();
    if (!visible) return base;
    if (!base) return visible;
    if (base.toLowerCase().includes(visible.toLowerCase())) return base;
    return `${base}: ${visible}`;
}

export function buildDateTriggerDom({ doc, hostEl, panelId, location, placeholder, ariaLabel, clearLabel }) {
    const gui = doc.createElement('div');
    gui.className = 'ui-ag-date-input';
    gui.setAttribute('data-adasi-ag-date-input', 'true');
    gui.setAttribute('data-location', location);
    gui.setAttribute('data-has-value', 'false');

    const triggerBtn = doc.createElement('button');
    triggerBtn.type = 'button';
    triggerBtn.className = 'ui-ag-date-input__trigger ui-focus-ring';
    triggerBtn.setAttribute('aria-haspopup', 'dialog');
    triggerBtn.setAttribute('aria-expanded', 'false');
    triggerBtn.setAttribute('aria-controls', panelId);
    triggerBtn.setAttribute('aria-label', formatTriggerAriaLabel(ariaLabel, placeholder));

    const valueSpan = doc.createElement('span');
    valueSpan.className = 'ui-ag-date-input__value is-placeholder';
    valueSpan.textContent = placeholder;
    triggerBtn.appendChild(valueSpan);

    const iconSpan = doc.createElement('span');
    iconSpan.className = 'ui-ag-date-input__icon';
    iconSpan.setAttribute('aria-hidden', 'true');
    appendIconOrText(iconSpan, hostEl, 'calendar-days', '', doc);
    triggerBtn.appendChild(iconSpan);

    const clearBtn = doc.createElement('button');
    clearBtn.type = 'button';
    clearBtn.className = 'ui-ag-date-input__clear ui-focus-ring';
    clearBtn.setAttribute('aria-label', clearLabel);
    clearBtn.hidden = true;
    appendIconOrText(clearBtn, hostEl, 'x', '×', doc);

    gui.appendChild(triggerBtn);
    gui.appendChild(clearBtn);

    return { gui, triggerBtn, valueSpan, iconSpan, clearBtn };
}

function buildPanelHeader(doc, hostEl, labels) {
    const topline = doc.createElement('div');
    topline.className = 'ui-calendar-panel__topline';

    const titleSpan = doc.createElement('span');
    titleSpan.className = 'ui-calendar-panel__title';
    titleSpan.textContent = labels.chooseDate;

    const closeBtn = doc.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'ui-calendar-panel__close';
    closeBtn.setAttribute('aria-label', labels.close);
    appendIconOrText(closeBtn, hostEl, 'x', '×', doc);

    topline.appendChild(titleSpan);
    topline.appendChild(closeBtn);
    return { topline, closeBtn };
}

function buildPanelNav(doc, hostEl, labels) {
    const nav = doc.createElement('div');
    nav.className = 'ui-calendar-nav';

    const prevBtn = doc.createElement('button');
    prevBtn.type = 'button';
    prevBtn.className = 'ui-calendar-nav-btn';
    prevBtn.setAttribute('data-calendar-prev', 'true');
    prevBtn.setAttribute('aria-label', labels.previousMonth);
    appendIconOrText(prevBtn, hostEl, 'chevron-left', '<', doc);

    const yearToggleBtn = doc.createElement('button');
    yearToggleBtn.type = 'button';
    yearToggleBtn.className = 'ui-calendar-month-year';
    yearToggleBtn.setAttribute('data-calendar-year-toggle', 'true');
    yearToggleBtn.setAttribute('aria-label', labels.toggleYear);
    yearToggleBtn.setAttribute('aria-expanded', 'false');

    const monthLabelEl = doc.createElement('span');
    monthLabelEl.className = 'ui-calendar-month-label';
    const yearLabelEl = doc.createElement('span');
    yearLabelEl.className = 'ui-calendar-year-label';
    yearToggleBtn.appendChild(monthLabelEl);
    if (typeof doc.createTextNode === 'function') {
        yearToggleBtn.appendChild(doc.createTextNode(' '));
    }
    yearToggleBtn.appendChild(yearLabelEl);

    const nextBtn = doc.createElement('button');
    nextBtn.type = 'button';
    nextBtn.className = 'ui-calendar-nav-btn';
    nextBtn.setAttribute('data-calendar-next', 'true');
    nextBtn.setAttribute('aria-label', labels.nextMonth);
    appendIconOrText(nextBtn, hostEl, 'chevron-right', '>', doc);

    nav.appendChild(prevBtn);
    nav.appendChild(yearToggleBtn);
    nav.appendChild(nextBtn);
    return { nav, prevBtn, yearToggleBtn, monthLabelEl, yearLabelEl, nextBtn };
}

export function buildCalendarPanelDom({ doc, hostEl, panelId, panelClassName, labels }) {
    const panel = doc.createElement('div');
    panel.id = panelId;
    panel.className = panelClassName;
    panel.setAttribute('data-adasi-ag-calendar-panel', 'true');
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-modal', 'false');
    panel.setAttribute('aria-label', labels.chooseDate);
    panel.tabIndex = -1;
    panel.hidden = true;

    const { topline, closeBtn } = buildPanelHeader(doc, hostEl, labels);
    const { nav, prevBtn, yearToggleBtn, monthLabelEl, yearLabelEl, nextBtn } = buildPanelNav(doc, hostEl, labels);

    const yearPanelEl = doc.createElement('div');
    yearPanelEl.className = 'ui-calendar-year-panel';
    yearPanelEl.setAttribute('data-calendar-year-panel', 'true');
    yearPanelEl.hidden = true;

    const bodyEl = doc.createElement('div');
    bodyEl.className = 'ui-calendar-body';

    const weekdaysEl = doc.createElement('div');
    weekdaysEl.className = 'ui-calendar-weekdays';
    weekdaysEl.setAttribute('aria-hidden', 'true');
    for (const wd of labels.weekdays) {
        const span = doc.createElement('span');
        span.textContent = String(wd);
        weekdaysEl.appendChild(span);
    }

    const daysGridEl = doc.createElement('div');
    daysGridEl.className = 'ui-calendar-days';
    daysGridEl.setAttribute('data-calendar-days-grid', 'true');
    daysGridEl.setAttribute('role', 'group');
    daysGridEl.setAttribute('aria-label', labels.days);
    bodyEl.appendChild(weekdaysEl);
    bodyEl.appendChild(daysGridEl);

    const footer = doc.createElement('div');
    footer.className = 'ui-calendar-panel__footer ui-calendar-panel__footer--single';

    const todayBtn = doc.createElement('button');
    todayBtn.type = 'button';
    todayBtn.className = 'ui-calendar-footer-btn';
    todayBtn.setAttribute('data-calendar-today', 'true');
    todayBtn.textContent = labels.today;

    const footerClearBtn = doc.createElement('button');
    footerClearBtn.type = 'button';
    footerClearBtn.className = 'ui-calendar-footer-btn ui-calendar-footer-btn--primary';
    footerClearBtn.setAttribute('data-calendar-clear', 'true');
    footerClearBtn.textContent = labels.clear;

    const liveEl = doc.createElement('span');
    liveEl.className = 'tw:sr-only';
    liveEl.setAttribute('aria-live', 'polite');
    liveEl.setAttribute('aria-atomic', 'true');

    footer.appendChild(todayBtn);
    footer.appendChild(footerClearBtn);
    footer.appendChild(liveEl);

    panel.appendChild(topline);
    panel.appendChild(nav);
    panel.appendChild(yearPanelEl);
    panel.appendChild(bodyEl);
    panel.appendChild(footer);

    return {
        panel,
        closeBtn,
        prevBtn,
        yearToggleBtn,
        monthLabelEl,
        yearLabelEl,
        nextBtn,
        yearPanelEl,
        bodyEl,
        daysGridEl,
        todayBtn,
        footerClearBtn,
        liveEl,
    };
}

function createOutsideDayButton(doc, dayNumber) {
    const btn = doc.createElement('button');
    btn.type = 'button';
    btn.className = 'ui-calendar-day is-outside is-disabled';
    btn.disabled = true;
    btn.tabIndex = -1;
    btn.textContent = String(dayNumber);
    return btn;
}

export function renderCalendarDaysGrid({
    doc,
    daysGridEl,
    monthLabelEl,
    yearLabelEl,
    yearToggleBtn = null,
    todayBtn,
    viewYear,
    viewMonth,
    selectedIso,
    isIsoDisabled,
    labels,
    focusIso = null,
}) {
    const monthName = labels.months[viewMonth] || '';
    monthLabelEl.textContent = monthName;
    yearLabelEl.textContent = String(viewYear);
    if (yearToggleBtn) {
        const heading = `${monthName} ${viewYear}`.trim();
        yearToggleBtn.setAttribute('aria-label', heading ? `${heading}, ${labels.toggleYear}` : labels.toggleYear);
    }

    const startOffset = (new Date(viewYear, viewMonth, 1).getDay() + 6) % 7;
    const daysInMonth = new Date(viewYear, viewMonth + 1, 0).getDate();
    const daysInPrev = new Date(viewYear, viewMonth, 0).getDate();
    const todayIso = getTodayLocalIso();

    const dayEntries = [];
    let firstEnabledIso = '';
    for (let day = 1; day <= daysInMonth; day += 1) {
        const iso = `${viewYear}-${pad2(viewMonth + 1)}-${pad2(day)}`;
        const isDisabled = isIsoDisabled(iso);
        if (!isDisabled && !firstEnabledIso) firstEnabledIso = iso;
        dayEntries.push({ day, iso, isDisabled });
    }

    const isInMonthEnabled = (candidate) => Boolean(
        candidate && dayEntries.some((entry) => entry.iso === candidate && !entry.isDisabled),
    );
    const activeIso = (isInMonthEnabled(focusIso) && focusIso)
        || (isInMonthEnabled(selectedIso) && selectedIso)
        || (isInMonthEnabled(todayIso) && todayIso)
        || firstEnabledIso;

    const nodes = [];
    let focusTarget = null;

    for (let i = startOffset; i > 0; i -= 1) {
        nodes.push(createOutsideDayButton(doc, daysInPrev - i + 1));
    }

    for (const { day, iso, isDisabled } of dayEntries) {
        const isSelected = iso === selectedIso;
        const isToday = iso === todayIso;

        const btn = doc.createElement('button');
        btn.type = 'button';
        const classes = ['ui-calendar-day'];
        if (isToday) classes.push('is-today');
        if (isSelected) classes.push('is-selected');
        if (isDisabled) classes.push('is-disabled');
        btn.className = classes.join(' ');
        btn.setAttribute('data-calendar-day', iso);
        btn.setAttribute('aria-label', `${day} ${monthName} ${viewYear}`.trim());
        btn.disabled = isDisabled;
        btn.tabIndex = (!isDisabled && iso === activeIso) ? 0 : -1;
        if (!isDisabled) btn.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
        if (isToday) btn.setAttribute('aria-current', 'date');
        btn.textContent = String(day);
        nodes.push(btn);

        if (focusIso && iso === focusIso && !isDisabled) {
            focusTarget = btn;
        }
    }

    const trailing = (7 - ((startOffset + daysInMonth) % 7)) % 7;
    for (let day = 1; day <= trailing; day += 1) {
        nodes.push(createOutsideDayButton(doc, day));
    }

    replaceChildNodes(daysGridEl, nodes);

    const todayDisabled = isIsoDisabled(todayIso);
    todayBtn.disabled = todayDisabled;
    todayBtn.classList.toggle('is-disabled', todayDisabled);

    if (focusTarget) {
        focusTarget.focus?.();
    }
}

export function renderCalendarYearGrid({
    doc,
    yearPanelEl,
    yearLabelEl,
    yearToggleBtn = null,
    monthLabelEl = null,
    labels = null,
    centerYear,
    minYear = 1000,
    maxYear = 9999,
    focusYear = null,
}) {
    const startYear = centerYear - 4;
    const years = [];
    let firstEnabledYear = null;
    for (let y = startYear; y < startYear + 9; y += 1) {
        const isDisabled = y < minYear || y > maxYear;
        if (!isDisabled && firstEnabledYear === null) firstEnabledYear = y;
        years.push({ y, isDisabled });
    }

    const isEnabled = (target) => years.some((entry) => entry.y === target && !entry.isDisabled);
    const activeYear = (focusYear !== null && isEnabled(focusYear) ? focusYear : null)
        ?? (isEnabled(centerYear) ? centerYear : firstEnabledYear);

    const nodes = [];
    let focusTarget = null;
    for (const { y, isDisabled } of years) {
        const btn = doc.createElement('button');
        btn.type = 'button';
        const classes = ['ui-calendar-year-btn'];
        if (y === centerYear) classes.push('is-current');
        if (isDisabled) classes.push('is-disabled');
        btn.className = classes.join(' ');
        btn.setAttribute('data-calendar-pick-year', String(y));
        btn.disabled = isDisabled;
        btn.tabIndex = (!isDisabled && y === activeYear) ? 0 : -1;
        btn.textContent = String(y);
        nodes.push(btn);
        if (focusYear !== null && y === focusYear && !isDisabled) {
            focusTarget = btn;
        }
    }
    replaceChildNodes(yearPanelEl, nodes);
    yearLabelEl.textContent = String(centerYear);
    if (yearToggleBtn && labels) {
        const heading = `${monthLabelEl?.textContent || ''} ${centerYear}`.trim();
        yearToggleBtn.setAttribute('aria-label', heading ? `${heading}, ${labels.toggleYear}` : labels.toggleYear);
    }
    if (focusTarget) {
        focusTarget.focus?.();
    }
}

export function repositionCalendarPanel({ panel, triggerBtn, win }) {
    if (!triggerBtn || triggerBtn.isConnected === false) return false;
    const rect = triggerBtn.getBoundingClientRect?.();
    if (!rect || !win) return true;
    if (rect.width === 0 && rect.height === 0) return false;

    const gap = 8;
    const vw = win.innerWidth || 1024;
    const vh = win.innerHeight || 768;
    if (rect.bottom <= 0 || rect.top >= vh || rect.right <= 0 || rect.left >= vw) {
        return false;
    }

    let clipLeft = 0;
    let clipRight = vw;
    const legacyVp = triggerBtn.closest?.('.ag-header-viewport');
    if (legacyVp) {
        const vpRect = legacyVp.getBoundingClientRect?.();
        if (vpRect && vpRect.width > 0) {
            clipLeft = Math.max(clipLeft, vpRect.left);
            clipRight = Math.min(clipRight, vpRect.right);
        }
    } else if (triggerBtn.closest?.('.ag-grid-scrolling-cells')) {
        const header = triggerBtn.closest?.('.ag-header');
        const headerRect = header?.getBoundingClientRect?.();
        if (headerRect && headerRect.width > 0) {
            clipLeft = Math.max(clipLeft, headerRect.left);
            clipRight = Math.min(clipRight, headerRect.right);
            const leftPinned = header.querySelector?.('.ag-grid-pinned-left-cells, .ag-pinned-left-header');
            const rightPinned = header.querySelector?.('.ag-grid-pinned-right-cells, .ag-pinned-right-header');
            const lpRect = leftPinned?.getBoundingClientRect?.();
            const rpRect = rightPinned?.getBoundingClientRect?.();
            if (lpRect && lpRect.width > 0) clipLeft = Math.max(clipLeft, lpRect.right);
            if (rpRect && rpRect.width > 0) clipRight = Math.min(clipRight, rpRect.left);
        }
    }
    if (rect.right <= clipLeft + 8 || rect.left >= clipRight - 8) {
        return false;
    }

    const panelRect = panel.getBoundingClientRect?.() || { width: 312, height: 340 };
    const panelWidth = panelRect.width || 312;
    const panelHeight = panelRect.height || 340;

    const maxTop = Math.max(gap, vh - panelHeight - gap);
    const maxLeft = Math.max(gap, vw - panelWidth - gap);
    const preferredTop = (rect.bottom + panelHeight + gap > vh && rect.top > panelHeight)
        ? rect.top - panelHeight - gap
        : rect.bottom + gap;

    panel.style.top = `${Math.round(Math.max(gap, Math.min(preferredTop, maxTop)))}px`;
    panel.style.left = `${Math.round(Math.max(gap, Math.min(rect.left, maxLeft)))}px`;
    return true;
}
