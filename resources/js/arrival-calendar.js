/**
 * Lazy DOM controller for the Arrival Schedule Calendar (Purchasing and Import Supplier).
 *
 * - Renders strictly via DOM node creation + cloning from SSR Lucide icon bank (zero innerHTML).
 * - Filters and inspects days at 0ms client-side from the price-free JSON data island.
 * - Supports 3 responsive layout modes matching CSS container queries: wide (split), medium (drawer), narrow (inline).
 * - Supports spatial arrow-key navigation across calendar dates without blocking boundary page scroll.
 * - Cleans up observers and listeners on `adasi:server-tabs:before-swap`.
 */

import {
    DEFAULT_INSPECTOR_WIDTH,
    INSPECTOR_KEYBOARD_LARGE_STEP,
    INSPECTOR_KEYBOARD_STEP,
    LOCAL_SEARCH_THRESHOLD,
    MAX_VISIBLE_CELL_CHIPS,
    MIN_INSPECTOR_WIDTH,
    addDaysIso,
    clampInspectorWidth,
    computeMonthCounts,
    countEntryCategories,
    effectiveInspectorMaxWidth,
    filterDayEntries,
    findAdjacentActiveDay,
    findNearestActiveDay,
    formatDayTotal,
    formatTemplate,
    groupDayEntries,
    isIsoDate,
    normalizeEntryKind,
    normalizeFilterState,
    safeHref,
} from './arrival-calendar-core.js';

const WORKSPACE_SELECTOR = '[data-arrival-calendar-workspace]';
const WIDE_MIN_REM = 68;
const MEDIUM_MIN_REM = 48;
const INSPECTOR_WIDTH_STORAGE_KEY = 'adasi.arrival_calendar.inspector_width';
const VALID_ICON_KEYS = new Set([
    'po_estimate',
    'po_arrival',
    'shipment_estimate',
    'shipment_arrival',
    'holiday',
    'info',
    'arrow_right',
]);

const controllers = new WeakMap();

function own(obj, key) {
    return obj && typeof obj === 'object' && Object.prototype.hasOwnProperty.call(obj, key)
        ? obj[key]
        : undefined;
}

function readStorage(key) {
    try {
        return window.sessionStorage?.getItem(key) ?? null;
    } catch {
        return null;
    }
}

function writeStorage(key, value) {
    try {
        if (value === null || value === undefined) {
            window.sessionStorage?.removeItem(key);
        } else {
            window.sessionStorage?.setItem(key, String(value));
        }
    } catch {
        // Ignore private browsing or storage quota errors.
    }
}

function filterStorageKey(portal) {
    return `adasi.arrival_calendar.filters.${portal || 'import'}`;
}

function readStoredFilter(portal) {
    const raw = readStorage(filterStorageKey(portal));
    if (!raw) return normalizeFilterState();
    try {
        return normalizeFilterState(JSON.parse(raw));
    } catch {
        return normalizeFilterState();
    }
}

function writeStoredFilter(portal, state) {
    writeStorage(filterStorageKey(portal), JSON.stringify(normalizeFilterState(state)));
}

function rootFontSizePx() {
    if (typeof window === 'undefined' || typeof document === 'undefined') return 16;
    const parsed = parseFloat(window.getComputedStyle?.(document.documentElement)?.fontSize || '16');
    return Number.isFinite(parsed) && parsed > 0 ? parsed : 16;
}

function resolveLayoutMode(widthPx) {
    const widthRem = widthPx / rootFontSizePx();
    if (widthRem >= WIDE_MIN_REM) return 'wide';
    if (widthRem >= MEDIUM_MIN_REM) return 'medium';
    return 'narrow';
}

function cloneIcon(iconBank, key, extraClass = '') {
    if (!VALID_ICON_KEYS.has(key)) return null;
    const source = iconBank?.querySelector?.(`[data-icon-key="${key}"] svg`);
    if (!source) return null;
    const svg = source.cloneNode(true);
    if (extraClass) {
        for (const cls of extraClass.split(/\s+/).filter(Boolean)) {
            svg.classList.add(cls);
        }
    }
    return svg;
}

function buildChipNode(entry, { iconBank, isSupplier, i18n }) {
    const kind = normalizeEntryKind(entry?.kind);
    const number = String(entry?.number ?? '');
    const supplier = entry?.supplier ? String(entry.supplier) : '';
    const superseded = Boolean(entry?.superseded);

    const li = document.createElement('li');
    li.className = `ui-arrival-chip ui-arrival-chip--${kind}${superseded ? ' is-superseded' : ''}`;
    li.dataset.entry = kind;

    const icon = cloneIcon(iconBank, kind, 'ui-arrival-chip__icon');
    if (icon) li.appendChild(icon);

    const kindLabel = own(i18n, kind) || kind;
    const tooltipParts = [kindLabel, number];
    if (!isSupplier && supplier) {
        tooltipParts.push(supplier);
    }
    const supersededLabel = own(i18n, 'superseded');
    if (superseded && supersededLabel) {
        tooltipParts.push(supersededLabel);
    }

    const link = document.createElement('a');
    link.href = safeHref(entry?.url, window.location?.origin);
    link.className = 'ui-arrival-chip__link ui-focus-ring ui-tabular-nums';
    link.dataset.number = number;
    link.dataset.uiTooltip = tooltipParts.join(' · ');

    const srKind = document.createElement('span');
    srKind.className = 'tw:sr-only';
    srKind.textContent = `${kindLabel}: `;
    link.appendChild(srKind);

    const numSpan = document.createElement('span');
    numSpan.textContent = number;
    link.appendChild(numSpan);

    if (superseded && supersededLabel) {
        const srSup = document.createElement('span');
        srSup.className = 'tw:sr-only';
        srSup.textContent = ` (${supersededLabel})`;
        link.appendChild(srSup);
    }

    li.appendChild(link);

    return li;
}

function buildInspectorItemNode(entry, { iconBank, isSupplier, i18n }) {
    const kind = normalizeEntryKind(entry?.kind);
    const number = String(entry?.number ?? '');
    const supplier = entry?.supplier ? String(entry.supplier) : '';
    const superseded = Boolean(entry?.superseded);

    const li = document.createElement('li');
    li.className = `ui-arrival-inspector__item ui-arrival-inspector__item--${kind}${superseded ? ' is-superseded' : ''}`;
    li.dataset.inspectorEntry = kind;

    const top = document.createElement('div');
    top.className = 'ui-arrival-inspector__item-top';

    const kindSpan = document.createElement('span');
    kindSpan.className = `ui-arrival-inspector__kind ui-arrival-inspector__kind--${kind}`;
    const icon = cloneIcon(iconBank, kind);
    if (icon) kindSpan.appendChild(icon);
    const kindText = document.createElement('span');
    kindText.textContent = own(i18n, kind) || kind;
    kindSpan.appendChild(kindText);
    top.appendChild(kindSpan);

    const link = document.createElement('a');
    link.href = safeHref(entry?.url, window.location?.origin);
    link.className = 'ui-arrival-inspector__number ui-focus-ring ui-tabular-nums';
    link.dataset.inspectorNumber = number;
    link.textContent = number;
    top.appendChild(link);
    li.appendChild(top);

    if (!isSupplier && supplier) {
        const supplierP = document.createElement('p');
        supplierP.className = 'ui-arrival-inspector__supplier';
        supplierP.textContent = supplier;
        li.appendChild(supplierP);
    }

    const supersededLabel = own(i18n, 'superseded');
    if (superseded && supersededLabel) {
        const metaP = document.createElement('p');
        metaP.className = 'ui-arrival-inspector__meta';
        const infoIcon = cloneIcon(iconBank, 'info');
        if (infoIcon) metaP.appendChild(infoIcon);
        const metaSpan = document.createElement('span');
        metaSpan.textContent = supersededLabel;
        metaP.appendChild(metaSpan);
        li.appendChild(metaP);
    }

    return li;
}

function mountWorkspace(workspaceEl) {
    if (!workspaceEl || controllers.has(workspaceEl)) return controllers.get(workspaceEl);

    const dataScript = workspaceEl.querySelector('script[data-arrival-calendar-data]');
    if (!dataScript) return null;

    let payload;
    try {
        payload = JSON.parse(dataScript.textContent || '{}');
    } catch {
        return null;
    }

    const portal = payload.portal || workspaceEl.dataset.portal || 'purchasing';
    const isSupplier = Boolean(payload.isSupplier);
    const daysMap = payload.days && typeof payload.days === 'object' ? payload.days : {};
    const holidaysMap = payload.holidays && typeof payload.holidays === 'object' ? payload.holidays : {};
    const dayLabels = payload.dayLabels && typeof payload.dayLabels === 'object' ? payload.dayLabels : {};
    const i18n = payload.i18n && typeof payload.i18n === 'object' ? payload.i18n : {};
    const todayIso = String(payload.today || '');
    const monthIso = String(payload.month || workspaceEl.dataset.month || '');

    const iconBank = workspaceEl.querySelector('[data-arrival-icon-bank]');
    const splitHost = workspaceEl.querySelector('[data-arrival-cal-workspace]');
    const gridEl = workspaceEl.querySelector('table[data-arrival-calendar]');
    const dockedInspector = workspaceEl.querySelector('[data-arrival-inspector]');
    const drawerDialog = workspaceEl.querySelector('[data-arrival-inspector-drawer]');
    const splitterEl = workspaceEl.querySelector('[data-arrival-cal-splitter]');
    const liveEl = workspaceEl.querySelector('[data-arrival-live]');
    const undatedDialog = workspaceEl.querySelector('#arrivalUndatedDialog');

    const initialWidth = Number(readStorage(INSPECTOR_WIDTH_STORAGE_KEY)) || DEFAULT_INSPECTOR_WIDTH;
    const state = {
        filter: readStoredFilter(portal),
        selectedDay: String(payload.initialSelectedDay || ''),
        dayQuery: '',
        layoutMode: resolveLayoutMode(workspaceEl.getBoundingClientRect?.().width || window.innerWidth || 1280),
        preferredInspectorWidth: initialWidth,
        inspectorWidth: initialWidth,
    };

    const cleanupFns = [];
    const on = (target, type, listener, options) => {
        if (!target?.addEventListener) return;
        target.addEventListener(type, listener, options);
        cleanupFns.push(() => target.removeEventListener(type, listener, options));
    };

    let announceTimer = null;
    const announce = (text) => {
        if (!liveEl || !text) return;
        window.clearTimeout(announceTimer);
        announceTimer = window.setTimeout(() => {
            liveEl.textContent = '';
            window.requestAnimationFrame(() => {
                liveEl.textContent = String(text);
            });
        }, 40);
    };

    const isDialogOpen = (dialogEl) => Boolean(dialogEl && (dialogEl.open || dialogEl.hasAttribute('open')));
    const isDrawerOpen = () => isDialogOpen(drawerDialog);

    const openDrawer = (invoker = null) => {
        if (!drawerDialog) return;
        renderInspectorInto(drawerDialog);
        if (window.AdasiModal?.getOrCreateInstance) {
            window.AdasiModal.getOrCreateInstance(drawerDialog)?.show(invoker);
        } else if (typeof drawerDialog.showModal === 'function' && !drawerDialog.open) {
            drawerDialog.showModal();
        }
    };

    const closeDialogSafely = (dialogEl, reason = 'programmatic') => {
        if (!dialogEl || !isDialogOpen(dialogEl)) return;
        const inst = window.AdasiModal?.getInstance?.(dialogEl);
        if (inst && typeof inst.hide === 'function') {
            inst.hide(reason);
        } else if (typeof dialogEl.close === 'function') {
            dialogEl.close();
        }
    };

    const closeDrawer = (reason = 'resize') => {
        closeDialogSafely(drawerDialog, reason);
    };

    const focusActiveInspectorTitle = (host = null) => {
        const targetHost = host || (isDrawerOpen() ? drawerDialog : dockedInspector);
        const titleEl = targetHost?.querySelector?.('[data-inspector-title]');
        if (titleEl) {
            titleEl.setAttribute('tabindex', '-1');
            titleEl.focus?.({ preventScroll: true });
        }
    };

    const applyInspectorWidth = (rawWidth, { persist = false, updatePreferred = persist } = {}) => {
        if (!splitHost) return DEFAULT_INSPECTOR_WIDTH;
        const containerW = splitHost.getBoundingClientRect?.().width || workspaceEl.getBoundingClientRect?.().width || 1280;
        const effectiveMax = effectiveInspectorMaxWidth(containerW);
        const clamped = clampInspectorWidth(rawWidth, containerW);
        state.inspectorWidth = clamped;
        if (updatePreferred) {
            state.preferredInspectorWidth = clamped;
        }
        splitHost.style.setProperty('--arrival-inspector-width', `${clamped}px`);
        if (splitterEl) {
            splitterEl.setAttribute('aria-valuemax', String(effectiveMax));
            splitterEl.setAttribute('aria-valuenow', String(clamped));
            splitterEl.setAttribute('aria-valuetext', `${clamped}px`);
        }
        if (persist) {
            writeStorage(INSPECTOR_WIDTH_STORAGE_KEY, clamped === DEFAULT_INSPECTOR_WIDTH ? null : clamped);
        }
        return clamped;
    };

    const renderToolbarCounts = () => {
        const counts = computeMonthCounts(daysMap, state.filter);

        const summaryEl = workspaceEl.querySelector('[data-arrival-month-summary]');
        if (summaryEl) {
            summaryEl.textContent = counts.visibleTotal > 0
                ? formatTemplate(i18n.month_summary || ':shipments, :pos', {
                    shipments: counts.visibleShipments,
                    pos: counts.visiblePos,
                })
                : (i18n.month_summary_empty || '');
        }

        workspaceEl.querySelectorAll('[data-cal-filter]').forEach((btn) => {
            const key = btn.dataset.calFilter;
            btn.setAttribute('aria-pressed', key === state.filter.kind ? 'true' : 'false');
            const badge = btn.querySelector('[data-cal-filter-count]');
            if (badge && Object.prototype.hasOwnProperty.call(counts, key)) {
                badge.textContent = String(counts[key]);
            }
        });

        const hideCb = workspaceEl.querySelector('[data-cal-hide-superseded]');
        if (hideCb) {
            hideCb.checked = state.filter.hideSuperseded;
        }

        return counts;
    };

    const renderGridCells = () => {
        if (!gridEl) return;
        const cells = gridEl.querySelectorAll('td[data-day]');
        cells.forEach((cell) => {
            const dayIso = cell.dataset.day;
            if (!isIsoDate(dayIso)) return;
            const rawEntries = own(daysMap, dayIso) || [];
            const filtered = filterDayEntries(rawEntries, state.filter);
            const count = filtered.length;
            const hasHolidays = (own(holidaysMap, dayIso) || []).length > 0;
            const isSelected = dayIso === state.selectedDay;
            const fullDateText = own(dayLabels, dayIso)?.long || dayIso;

            cell.classList.toggle('is-selected', isSelected);
            cell.classList.toggle('ui-arrival-day--blank', count === 0 && !hasHolidays);
            cell.classList.toggle('ui-arrival-day--has-entries', count > 0);

            const trigger = cell.querySelector('[data-arrival-day-trigger]');
            if (trigger) {
                trigger.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                trigger.setAttribute('tabindex', isSelected ? '0' : '-1');
                trigger.setAttribute('aria-label', count > 0
                    ? formatTemplate(i18n.select_day_aria || ':date, :count', { date: fullDateText, count })
                    : formatTemplate(i18n.select_day_empty_aria || ':date', { date: fullDateText }));
            }

            const countBadge = cell.querySelector('[data-arrival-day-count]');
            if (countBadge) {
                countBadge.textContent = String(count);
                countBadge.hidden = count === 0;
            }

            const chipsList = cell.querySelector('[data-arrival-day-chips]');
            if (chipsList) {
                chipsList.replaceChildren();
                const visible = filtered.slice(0, MAX_VISIBLE_CELL_CHIPS);
                for (const entry of visible) {
                    chipsList.appendChild(buildChipNode(entry, { iconBank, isSupplier, i18n }));
                }
                chipsList.hidden = visible.length === 0;
            }

            const existingMore = cell.querySelector('[data-arrival-day-more]');
            const extra = count - MAX_VISIBLE_CELL_CHIPS;
            if (extra > 0) {
                const moreBtn = existingMore || document.createElement('button');
                if (!existingMore) {
                    moreBtn.type = 'button';
                    moreBtn.className = 'ui-arrival-day__more ui-focus-ring ui-tabular-nums';
                    moreBtn.dataset.arrivalDayMore = dayIso;
                    cell.appendChild(moreBtn);
                }
                moreBtn.textContent = formatTemplate(i18n.more_chip || '+:count', { count: extra });
                moreBtn.setAttribute('aria-label', formatTemplate(i18n.more_aria || '+:count :date', {
                    count: extra,
                    date: fullDateText,
                }));
                moreBtn.hidden = false;
            } else if (existingMore) {
                existingMore.remove();
            }
        });
    };

    const renderInspectorInto = (hostEl) => {
        if (!hostEl) return;
        const dayIso = state.selectedDay;
        const rawEntries = own(daysMap, dayIso) || [];
        const calendarFiltered = filterDayEntries(rawEntries, state.filter);
        const searchFiltered = filterDayEntries(calendarFiltered, { ...state.filter, query: state.dayQuery });
        const hiddenByCalendarFilter = rawEntries.length - calendarFiltered.length;
        const counts = countEntryCategories(searchFiltered);
        const dayHolidays = own(holidaysMap, dayIso) || [];
        const fullDateText = own(dayLabels, dayIso)?.long || dayIso;

        const titleEl = hostEl.querySelector('[data-inspector-title]');
        if (titleEl) titleEl.textContent = fullDateText;

        const todayBadge = hostEl.querySelector('[data-inspector-today-badge]');
        if (todayBadge) todayBadge.hidden = dayIso !== todayIso;

        const summaryEl = hostEl.querySelector('[data-inspector-summary]');
        if (summaryEl) {
            summaryEl.textContent = counts.total > 0
                ? formatTemplate(i18n.day_breakdown || ':shipments, :pos', {
                    shipments: counts.shipments,
                    pos: counts.pos,
                })
                : formatDayTotal(0, i18n);
        }

        const prevDay = findAdjacentActiveDay(daysMap, dayIso, -1, state.filter);
        const nextDay = findAdjacentActiveDay(daysMap, dayIso, 1, state.filter);
        const prevBtn = hostEl.querySelector('[data-inspector-step="prev"]');
        const nextBtn = hostEl.querySelector('[data-inspector-step="next"]');
        if (prevBtn) {
            prevBtn.setAttribute('aria-disabled', prevDay ? 'false' : 'true');
            prevBtn.dataset.targetDay = prevDay || '';
        }
        if (nextBtn) {
            nextBtn.setAttribute('aria-disabled', nextDay ? 'false' : 'true');
            nextBtn.dataset.targetDay = nextDay || '';
        }

        const noticeWrap = hostEl.querySelector('[data-inspector-filter-notice]');
        const noticeText = hostEl.querySelector('[data-inspector-filter-notice-text]');
        if (noticeWrap && noticeText) {
            if (hiddenByCalendarFilter > 0 && calendarFiltered.length > 0) {
                noticeText.textContent = formatTemplate(i18n.filtered_hidden || ':count', { count: hiddenByCalendarFilter });
                noticeWrap.hidden = false;
            } else {
                noticeWrap.hidden = true;
            }
        }

        const holidaysWrap = hostEl.querySelector('[data-inspector-holidays]');
        if (holidaysWrap) {
            holidaysWrap.replaceChildren();
            for (const holiday of dayHolidays) {
                const p = document.createElement('p');
                p.className = 'ui-arrival-inspector__holiday';
                const icon = cloneIcon(iconBank, 'holiday');
                if (icon) p.appendChild(icon);
                const span = document.createElement('span');
                span.textContent = holiday.label || holiday.name;
                p.appendChild(span);
                holidaysWrap.appendChild(p);
            }
            holidaysWrap.hidden = dayHolidays.length === 0;
        }

        const searchWrap = hostEl.querySelector('[data-inspector-search-wrap]');
        const searchInput = hostEl.querySelector('[data-inspector-search]');
        const searchClear = hostEl.querySelector('[data-inspector-search-clear]');
        const showSearch = calendarFiltered.length >= LOCAL_SEARCH_THRESHOLD || state.dayQuery.trim() !== '';
        if (searchWrap) searchWrap.hidden = !showSearch;
        if (searchInput && searchInput.value !== state.dayQuery) {
            searchInput.value = state.dayQuery;
        }
        if (searchClear) searchClear.hidden = state.dayQuery.trim() === '';

        const bodyEl = hostEl.querySelector('[data-inspector-body]');
        if (!bodyEl) return;
        bodyEl.replaceChildren();

        if (searchFiltered.length === 0) {
            const emptyBox = document.createElement('div');
            emptyBox.className = 'ui-arrival-inspector__empty';

            const msg = document.createElement('p');
            msg.className = 'ui-arrival-inspector__empty-text';

            if (state.dayQuery.trim() !== '' && calendarFiltered.length > 0) {
                msg.textContent = formatTemplate(i18n.empty_day_search || ':query', { query: state.dayQuery.trim() });
                emptyBox.appendChild(msg);

                const clearBtn = document.createElement('button');
                clearBtn.type = 'button';
                clearBtn.className = 'ui-arrival-cal__action-btn ui-focus-ring';
                clearBtn.dataset.inspectorSearchClear = '';
                clearBtn.textContent = i18n.clear_search || 'Clear search';
                emptyBox.appendChild(clearBtn);
            } else if (hiddenByCalendarFilter > 0) {
                msg.textContent = formatTemplate(i18n.empty_day_filtered || ':count', { count: hiddenByCalendarFilter });
                emptyBox.appendChild(msg);

                const showAllBtn = document.createElement('button');
                showAllBtn.type = 'button';
                showAllBtn.className = 'ui-arrival-cal__action-btn ui-focus-ring';
                showAllBtn.dataset.inspectorShowAll = '';
                showAllBtn.textContent = i18n.show_all_day || 'Show all';
                emptyBox.appendChild(showAllBtn);
            } else {
                msg.textContent = i18n.empty_day || '';
                emptyBox.appendChild(msg);

                const nearest = findNearestActiveDay(daysMap, dayIso, state.filter);
                if (nearest && nearest !== dayIso) {
                    const jumpBtn = document.createElement('button');
                    jumpBtn.type = 'button';
                    jumpBtn.className = 'ui-arrival-cal__action-btn ui-focus-ring';
                    jumpBtn.dataset.arrivalJumpDay = nearest;
                    const labelSpan = document.createElement('span');
                    labelSpan.textContent = formatTemplate(i18n.jump_to_nearest || ':date', {
                        date: own(dayLabels, nearest)?.short || nearest,
                    });
                    jumpBtn.appendChild(labelSpan);
                    const arrow = cloneIcon(iconBank, 'arrow_right');
                    if (arrow) jumpBtn.appendChild(arrow);
                    emptyBox.appendChild(jumpBtn);
                }
            }

            bodyEl.appendChild(emptyBox);
            return;
        }

        const groups = groupDayEntries(searchFiltered);
        const groupMeta = [
            ['arrived', i18n.group_arrived || 'Arrived'],
            ['shipment_estimate', i18n.group_shipment_estimates || 'Expected shipments'],
            ['po_estimate', i18n.group_po_estimates || 'Expected purchase orders'],
        ];

        for (const [key, label] of groupMeta) {
            const items = groups[key];
            if (!items || items.length === 0) continue;

            const section = document.createElement('section');
            section.className = 'ui-arrival-inspector__group';
            section.dataset.inspectorGroup = key;

            const header = document.createElement('header');
            header.className = 'ui-arrival-inspector__group-head';

            const heading = document.createElement('h4');
            heading.className = 'ui-arrival-inspector__group-title';
            heading.textContent = label;
            header.appendChild(heading);

            const countSpan = document.createElement('span');
            countSpan.className = 'ui-arrival-inspector__group-count ui-tabular-nums';
            countSpan.textContent = String(items.length);
            header.appendChild(countSpan);

            section.appendChild(header);

            const list = document.createElement('ul');
            list.className = 'ui-arrival-inspector__list';
            for (const item of items) {
                list.appendChild(buildInspectorItemNode(item, { iconBank, isSupplier, i18n }));
            }
            section.appendChild(list);
            bodyEl.appendChild(section);
        }
    };

    const renderInspectors = () => {
        renderInspectorInto(dockedInspector);
        if (isDrawerOpen()) {
            renderInspectorInto(drawerDialog);
        }
    };

    const selectDay = (dayIso, { openMediumDrawer = false, focusInspector = false, scrollToInspector = false, invoker = null, shouldAnnounce = true } = {}) => {
        if (!isIsoDate(dayIso) || !own(dayLabels, dayIso)) return;
        const changed = state.selectedDay !== dayIso;
        state.selectedDay = dayIso;
        if (changed) {
            state.dayQuery = '';
        }

        renderGridCells();
        renderInspectors();

        const visibleCount = filterDayEntries(own(daysMap, dayIso) || [], state.filter).length;
        if (shouldAnnounce) {
            announce(formatTemplate(i18n.day_selected_announced || ':date, :count', {
                date: own(dayLabels, dayIso)?.long || dayIso,
                count: visibleCount,
            }));
        }

        if (state.layoutMode === 'medium' && openMediumDrawer) {
            openDrawer(invoker);
            return;
        }

        if (state.layoutMode === 'narrow' && scrollToInspector && dockedInspector) {
            const reduced = window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
            dockedInspector.scrollIntoView?.({ behavior: reduced ? 'auto' : 'smooth', block: 'nearest' });
        }

        if (focusInspector && dockedInspector) {
            const titleEl = dockedInspector.querySelector('[data-inspector-title]');
            if (titleEl) {
                titleEl.setAttribute('tabindex', '-1');
                titleEl.focus?.({ preventScroll: true });
            }
        }
    };

    const applyFilterChange = (nextFilter, { shouldAnnounce = true } = {}) => {
        state.filter = normalizeFilterState(nextFilter);
        writeStoredFilter(portal, state.filter);
        const counts = renderToolbarCounts();
        renderGridCells();
        renderInspectors();

        if (shouldAnnounce) {
            announce(formatTemplate(i18n.filter_announced || ':count', {
                count: counts.visibleTotal,
                month: payload.monthName || monthIso,
            }));
        }
    };

    // --- Event Delegation on Workspace ---
    on(workspaceEl, 'click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        const filterBtn = target.closest('[data-cal-filter]');
        if (filterBtn && workspaceEl.contains(filterBtn)) {
            applyFilterChange({ ...state.filter, kind: filterBtn.dataset.calFilter });
            return;
        }

        const showAllBtn = target.closest('[data-inspector-show-all]');
        if (showAllBtn && workspaceEl.contains(showAllBtn)) {
            const host = showAllBtn.closest('[data-arrival-inspector], [data-arrival-inspector-drawer]');
            state.dayQuery = '';
            applyFilterChange({ kind: 'all', hideSuperseded: false });
            focusActiveInspectorTitle(host);
            return;
        }

        const clearSearchBtn = target.closest('[data-inspector-search-clear]');
        if (clearSearchBtn && workspaceEl.contains(clearSearchBtn)) {
            const host = clearSearchBtn.closest('[data-arrival-inspector], [data-arrival-inspector-drawer]');
            state.dayQuery = '';
            renderInspectors();
            const searchWrap = host?.querySelector('[data-inspector-search-wrap]');
            const searchInput = host?.querySelector('[data-inspector-search]');
            if (searchWrap && !searchWrap.hidden && searchInput) {
                searchInput.focus?.();
            } else {
                focusActiveInspectorTitle(host);
            }
            return;
        }

        const stepBtn = target.closest('[data-inspector-step]');
        if (stepBtn && workspaceEl.contains(stepBtn)) {
            if (stepBtn.getAttribute('aria-disabled') === 'true') return;
            const dir = stepBtn.dataset.inspectorStep === 'prev' ? -1 : 1;
            const nextDay = findAdjacentActiveDay(daysMap, state.selectedDay, dir, state.filter);
            if (nextDay) {
                selectDay(nextDay, { openMediumDrawer: false, shouldAnnounce: true });
            }
            return;
        }

        const jumpBtn = target.closest('[data-arrival-jump-day]');
        if (jumpBtn && workspaceEl.contains(jumpBtn)) {
            const host = jumpBtn.closest('[data-arrival-inspector], [data-arrival-inspector-drawer]');
            const targetDay = jumpBtn.dataset.arrivalJumpDay;
            if (targetDay) {
                selectDay(targetDay, { openMediumDrawer: false, shouldAnnounce: true });
                focusActiveInspectorTitle(host);
            }
            return;
        }

        const moreBtn = target.closest('[data-arrival-day-more]');
        if (moreBtn && workspaceEl.contains(moreBtn)) {
            selectDay(moreBtn.dataset.arrivalDayMore, {
                openMediumDrawer: true,
                focusInspector: state.layoutMode === 'wide',
                scrollToInspector: state.layoutMode === 'narrow',
                invoker: moreBtn,
            });
            return;
        }

        const dayTrigger = target.closest('[data-arrival-day-trigger]');
        if (dayTrigger && workspaceEl.contains(dayTrigger)) {
            selectDay(dayTrigger.dataset.arrivalDayTrigger, {
                openMediumDrawer: true,
                scrollToInspector: false,
                invoker: dayTrigger,
            });
            return;
        }

        // Clicking empty cell background selects that day without interfering with links or buttons.
        const dayCell = target.closest('td[data-day]');
        if (dayCell && gridEl?.contains(dayCell) && !target.closest('a, button, input, select, label')) {
            const trigger = dayCell.querySelector('[data-arrival-day-trigger]');
            selectDay(dayCell.dataset.day, {
                openMediumDrawer: true,
                invoker: trigger || dayCell,
            });
        }
    });

    on(workspaceEl, 'change', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.matches?.('[data-cal-hide-superseded]')) {
            applyFilterChange({ ...state.filter, hideSuperseded: Boolean(target.checked) });
        }
    });

    on(workspaceEl, 'input', (event) => {
        const target = event.target instanceof HTMLInputElement ? event.target : null;
        if (!target) return;

        if (target.matches('[data-inspector-search]')) {
            state.dayQuery = target.value;
            renderInspectors();
            return;
        }

        if (target.matches('[data-undated-search]') && undatedDialog) {
            filterUndatedDialog(undatedDialog, target.value, i18n);
        }
    });

    on(workspaceEl, 'keydown', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        // Escape inside a non-empty docked day search clears the query (drawer Escape is owned by adasi:modal-hide).
        if (
            event.key === 'Escape'
            && target.matches('[data-inspector-search]')
            && state.dayQuery.trim() !== ''
            && !drawerDialog?.contains?.(target)
        ) {
            event.preventDefault();
            event.stopPropagation();
            state.dayQuery = '';
            renderInspectors();
            return;
        }

        // Spatial arrow navigation across calendar date trigger buttons (preserves native scroll at boundaries).
        if (!target.matches('[data-arrival-day-trigger]')) return;
        if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey) return;

        const currentDay = target.dataset.arrivalDayTrigger;
        let nextIso = '';

        if (event.key === 'ArrowLeft') {
            nextIso = addDaysIso(currentDay, -1);
        } else if (event.key === 'ArrowRight') {
            nextIso = addDaysIso(currentDay, 1);
        } else if (event.key === 'ArrowUp') {
            nextIso = addDaysIso(currentDay, -7);
        } else if (event.key === 'ArrowDown') {
            nextIso = addDaysIso(currentDay, 7);
        } else if (event.key === 'Home') {
            const row = target.closest('tr');
            const firstTrigger = row?.querySelector('[data-arrival-day-trigger]');
            nextIso = firstTrigger?.dataset?.arrivalDayTrigger || '';
        } else if (event.key === 'End') {
            const row = target.closest('tr');
            const triggers = row ? Array.from(row.querySelectorAll('[data-arrival-day-trigger]')) : [];
            nextIso = triggers[triggers.length - 1]?.dataset?.arrivalDayTrigger || '';
        } else {
            return;
        }

        if (!isIsoDate(nextIso) || nextIso === currentDay) return;
        const nextBtn = gridEl?.querySelector(`[data-arrival-day-trigger="${nextIso}"]`);
        if (!nextBtn) return; // Boundary reached: let native browser scroll proceed.

        event.preventDefault();
        gridEl.querySelectorAll('[data-arrival-day-trigger]').forEach((btn) => {
            btn.setAttribute('tabindex', btn === nextBtn ? '0' : '-1');
        });
        nextBtn.focus();
        nextBtn.scrollIntoView?.({ block: 'nearest', inline: 'nearest' });
    });

    // --- Resizable Vertical Splitter (Wide mode) ---
    if (splitterEl && splitHost) {
        let dragState = null;

        const syncGripY = (clientY) => {
            const rect = splitterEl.getBoundingClientRect?.();
            if (!rect || !rect.height) return;
            const half = 22;
            const clampedY = rect.height > half * 2
                ? Math.min(rect.height - half, Math.max(half, clientY - rect.top))
                : rect.height / 2;
            splitterEl.style.setProperty('--splitter-grip-y', `${Math.round(clampedY)}px`);
        };

        const endDrag = (event = null) => {
            if (!dragState) return;
            const finalWidth = dragState.latestWidth;
            const pointerId = event?.pointerId ?? dragState.pointerId;
            dragState = null;
            splitterEl.classList.remove('is-dragging');
            delete splitHost.dataset.calResizing;
            window.removeEventListener('pointerup', onPointerUp);
            window.removeEventListener('pointercancel', onPointerCancel);
            window.removeEventListener('blur', onWindowBlur);
            try {
                if (pointerId !== null && pointerId !== undefined && splitterEl.hasPointerCapture?.(pointerId)) {
                    splitterEl.releasePointerCapture(pointerId);
                }
            } catch {}
            applyInspectorWidth(finalWidth, { persist: true });
        };

        const onPointerUp = (e) => endDrag(e);
        const onPointerCancel = (e) => endDrag(e);
        const onWindowBlur = () => endDrag(null);

        on(splitterEl, 'pointerenter', (e) => syncGripY(e.clientY));
        on(splitterEl, 'pointerdown', (e) => {
            if (e.button !== 0 || state.layoutMode !== 'wide') return;
            e.preventDefault();
            syncGripY(e.clientY);
            const currentW = dockedInspector?.getBoundingClientRect?.().width || state.inspectorWidth;
            dragState = {
                pointerId: e.pointerId,
                startX: e.clientX,
                startWidth: currentW,
                latestWidth: currentW,
            };
            splitterEl.classList.add('is-dragging');
            splitHost.dataset.calResizing = 'true';
            window.addEventListener('pointerup', onPointerUp);
            window.addEventListener('pointercancel', onPointerCancel);
            window.addEventListener('blur', onWindowBlur);
            try {
                splitterEl.setPointerCapture?.(e.pointerId);
            } catch {}
        });

        on(splitterEl, 'pointermove', (e) => {
            syncGripY(e.clientY);
            if (!dragState) return;
            // Moving divider left expands the right inspector; moving right shrinks it.
            const delta = dragState.startX - e.clientX;
            dragState.latestWidth = applyInspectorWidth(dragState.startWidth + delta, { persist: false });
        });

        on(splitterEl, 'lostpointercapture', () => endDrag(null));

        on(splitterEl, 'dblclick', () => {
            if (state.layoutMode !== 'wide') return;
            applyInspectorWidth(DEFAULT_INSPECTOR_WIDTH, { persist: true });
            announce(i18n.resize_reset || '');
        });

        on(splitterEl, 'keydown', (e) => {
            if (state.layoutMode !== 'wide') return;
            const step = e.shiftKey ? INSPECTOR_KEYBOARD_LARGE_STEP : INSPECTOR_KEYBOARD_STEP;
            let target = null;
            let isReset = false;

            if (e.key === 'ArrowLeft') target = state.inspectorWidth + step;
            else if (e.key === 'ArrowRight') target = state.inspectorWidth - step;
            else if (e.key === 'Home') target = 9999;
            else if (e.key === 'End') target = MIN_INSPECTOR_WIDTH;
            else if (e.key === 'Enter') {
                target = DEFAULT_INSPECTOR_WIDTH;
                isReset = true;
            }
            if (target === null) return;

            e.preventDefault();
            const applied = applyInspectorWidth(target, { persist: true });
            announce(isReset
                ? (i18n.resize_reset || '')
                : formatTemplate(i18n.resize_announced || ':width px', { width: applied }));
        });

        cleanupFns.push(() => endDrag(null));
    }

    // --- Undated POs Dialog Cleanup on Close ---
    if (undatedDialog) {
        on(undatedDialog, 'close', () => {
            const searchInput = undatedDialog.querySelector('[data-undated-search]');
            if (searchInput && searchInput.value !== '') {
                searchInput.value = '';
                filterUndatedDialog(undatedDialog, '', i18n);
            }
        });
    }

    // Escape while typing in drawer search clears the search query before dismissing the drawer.
    if (drawerDialog) {
        on(drawerDialog, 'adasi:modal-hide', (event) => {
            if (event.detail?.reason !== 'escape' || state.dayQuery.trim() === '') return;
            const searchInput = drawerDialog.querySelector('[data-inspector-search]');
            if (searchInput && document.activeElement === searchInput) {
                event.preventDefault();
                state.dayQuery = '';
                renderInspectors();
            }
        });
    }

    // --- Responsive Mode Observer ---
    const syncLayoutMode = (widthPx) => {
        const nextMode = resolveLayoutMode(widthPx);
        const prevMode = state.layoutMode;
        state.layoutMode = nextMode;
        workspaceEl.dataset.calLayoutMode = nextMode;
        if (nextMode === 'wide') {
            applyInspectorWidth(state.preferredInspectorWidth, { persist: false, updatePreferred: false });
        }
        if (prevMode === 'medium' && nextMode !== 'medium' && isDrawerOpen()) {
            closeDrawer('resize');
        }
    };

    if (typeof ResizeObserver === 'function') {
        const observer = new ResizeObserver((entries) => {
            const width = entries[0]?.contentRect?.width;
            if (Number.isFinite(width) && width > 0) {
                syncLayoutMode(width);
            }
        });
        observer.observe(workspaceEl);
        cleanupFns.push(() => observer.disconnect());
    } else {
        on(window, 'resize', () => {
            syncLayoutMode(workspaceEl.getBoundingClientRect?.().width || window.innerWidth || 1280);
        }, { passive: true });
    }

    // Initial hydration with persisted filter & width.
    syncLayoutMode(workspaceEl.getBoundingClientRect?.().width || window.innerWidth || 1280);
    renderToolbarCounts();
    if (state.filter.kind !== 'all' || state.filter.hideSuperseded) {
        renderGridCells();
        renderInspectors();
    }

    const controller = {
        destroy() {
            window.clearTimeout(announceTimer);
            closeDialogSafely(drawerDialog, 'swap');
            closeDialogSafely(undatedDialog, 'swap');
            for (const fn of cleanupFns.splice(0)) {
                fn();
            }
            controllers.delete(workspaceEl);
        },
    };
    controllers.set(workspaceEl, controller);
    return controller;
}

function filterUndatedDialog(dialogEl, rawQuery, i18n) {
    const q = String(rawQuery ?? '').trim().toLowerCase();
    const items = dialogEl.querySelectorAll('[data-undated-item]');
    let visible = 0;
    items.forEach((item) => {
        const haystack = String(item.dataset.undatedHaystack || '').toLowerCase();
        const matches = q === '' || haystack.includes(q);
        item.hidden = !matches;
        if (matches) visible += 1;
    });

    const emptyMsg = dialogEl.querySelector('[data-undated-empty-search]');
    if (emptyMsg) emptyMsg.hidden = visible > 0 || items.length === 0;

    const statusEl = dialogEl.querySelector('[data-undated-status]');
    if (statusEl) {
        const total = Number(statusEl.dataset.undatedTotal || items.length);
        statusEl.textContent = formatTemplate(i18n.without_estimate_status || ':shown / :total', {
            shown: visible,
            total,
        });
    }
}

export function bootArrivalCalendars(root = document) {
    if (!root) return;
    const nodes = root.matches?.(WORKSPACE_SELECTOR)
        ? [root]
        : Array.from(root.querySelectorAll?.(WORKSPACE_SELECTOR) || []);
    for (const node of nodes) {
        mountWorkspace(node);
    }
}

export function destroyArrivalCalendars(root = document) {
    if (!root) return;
    let nodes;
    if (Array.isArray(root)) {
        nodes = root;
    } else if (typeof root !== 'string' && typeof root.matches === 'function' && root.matches(WORKSPACE_SELECTOR)) {
        nodes = [root];
    } else if (typeof root.querySelectorAll === 'function') {
        nodes = Array.from(root.querySelectorAll(WORKSPACE_SELECTOR));
    } else if (typeof root !== 'string' && typeof root[Symbol.iterator] === 'function') {
        nodes = Array.from(root);
    } else {
        return;
    }
    for (const node of nodes) {
        controllers.get(node)?.destroy();
    }
}
