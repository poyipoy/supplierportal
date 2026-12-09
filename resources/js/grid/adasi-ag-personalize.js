/**
 * ADASI AG Grid Personalization Modal (`<dialog>`) & Saved Views Popover (`popover="auto"`).
 *
 * Loaded lazily ONLY when `<x-ui.ag-grid>` specifies a `table-key`.
 *
 * Standards enforced:
 * - ZERO `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 * - ZERO raw hex colors (100% semantic design tokens in CSS).
 * - Native `<dialog>` via `showModal()`: NO redundant `role="dialog"`/`aria-modal`,
 *   resets `dialog.returnValue = ''` on close, relies on native browser focus/Esc handling.
 * - Saved Views disclosure popover (`popover="auto"`): NO fake `role="menu"` or `aria-haspopup="menu"`,
 *   viewport-aware fallback when CSS Anchor Positioning (`position-area: block-end`) is unavailable.
 * - Fresh CSRF token per mutation + 401/419 handoff to `AdasiSessionSync.handleActionResponse()`.
 */

import { cloneGridIcon, formatTemplate, isSafeGridUrl, setElHidden } from './adasi-ag-dom.js';
import { createPersonalizeDialog } from './adasi-ag-personalize-dialog.js';
import {
    ALLOWED_PAGE_LENGTHS,
    GRID_VIEW_CACHE_PREFIX,
    MAX_PINNED_LEFT,
    buildAgColumnStateFromViewState,
    buildGridViewCacheKey,
    buildPersonalizeCatalog,
    captureGridViewState,
    clearCachedGridView,
    createPersonalizeDraft,
    draftToAgColumnState,
    gridFiltersToAgFilterModel,
    movePersonalizeColumn,
    readCachedGridView,
    reorderPersonalizeColumn,
    resetPersonalizeDraft,
    resolveGridUserContext,
    resolveInitialViewResolution,
    togglePersonalizePinLeft,
    togglePersonalizeVisibility,
    writeCachedGridView,
} from './adasi-ag-personalize-state.js';

export {
    ALLOWED_PAGE_LENGTHS,
    GRID_VIEW_CACHE_PREFIX,
    MAX_PINNED_LEFT,
    buildAgColumnStateFromViewState,
    buildGridViewCacheKey,
    buildPersonalizeCatalog,
    captureGridViewState,
    clearCachedGridView,
    createPersonalizeDraft,
    draftToAgColumnState,
    gridFiltersToAgFilterModel,
    movePersonalizeColumn,
    readCachedGridView,
    reorderPersonalizeColumn,
    resetPersonalizeDraft,
    resolveGridUserContext,
    resolveInitialViewResolution,
    togglePersonalizePinLeft,
    togglePersonalizeVisibility,
    writeCachedGridView,
};

function readCsrfToken(doc) {
    return doc?.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content') || '';
}

function supportsPopoverAnchor(win) {
    return typeof win?.CSS?.supports === 'function' && win.CSS.supports('position-area: block-end');
}

function clearPopoverFallbackStyles(popoverEl) {
    if (!popoverEl?.style) return;
    popoverEl.style.removeProperty('position');
    popoverEl.style.removeProperty('inset');
    popoverEl.style.removeProperty('margin');
    popoverEl.style.removeProperty('top');
    popoverEl.style.removeProperty('left');
}

function positionPopoverFallback(triggerEl, popoverEl, win) {
    if (!triggerEl || !popoverEl || !win) return;
    if (supportsPopoverAnchor(win)) {
        clearPopoverFallbackStyles(popoverEl);
        return;
    }

    const triggerRect = triggerEl.getBoundingClientRect?.();
    const popRect = popoverEl.getBoundingClientRect?.();
    if (!triggerRect || !popRect) return;

    const margin = 8;
    const vw = win.innerWidth || 1280;
    const vh = win.innerHeight || 720;

    let top = triggerRect.bottom + 6;
    if (top + popRect.height > vh - margin && triggerRect.top - popRect.height - 6 >= margin) {
        top = triggerRect.top - popRect.height - 6;
    }
    top = Math.max(margin, Math.min(vh - popRect.height - margin, top));

    let left = triggerRect.right - popRect.width;
    if (left < margin) left = triggerRect.left;
    left = Math.max(margin, Math.min(vw - popRect.width - margin, left));

    popoverEl.style.position = 'fixed';
    popoverEl.style.inset = 'auto';
    popoverEl.style.margin = '0';
    popoverEl.style.top = `${Math.round(top)}px`;
    popoverEl.style.left = `${Math.round(left)}px`;
}

async function confirmViewDeletion(win, title, message, confirmLabel, cancelLabel) {
    if (typeof win?.AdasiAlert?.confirmDanger === 'function') {
        const result = await win.AdasiAlert.confirmDanger({
            title,
            text: message,
            confirmText: confirmLabel,
            cancelText: cancelLabel,
        });
        return Boolean(result?.isConfirmed);
    }
    if (typeof win?.confirm === 'function') {
        return Boolean(win.confirm(message));
    }
    return true;
}

/**
 * Attach Personalize Columns `<dialog>`, Saved Views `popover="auto"`, and per-user
 * `localStorage` cache to a live ADASI AG Grid instance.
 */
export function attachGridPersonalization({
    container,
    gridId,
    tableKey,
    viewsEndpoint = null,
    initialView = null,
    savedViews = [],
    canShareTeamViews = false,
    columns = [],
    i18n = {},
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchFn = null,
    getColumnState = () => [],
    applyViewState = () => {},
    applyColumnState = () => {},
    resetToDefault = () => {},
    captureCurrentState = () => ({}),
    announce = () => {},
} = {}) {
    if (!container || !doc || !tableKey) {
        return {
            persistWorkingCache: () => {},
            openPersonalize: () => {},
            destroy: () => {},
        };
    }

    const storage = win?.localStorage || (typeof localStorage !== 'undefined' ? localStorage : null);
    const { userId, portalScope } = resolveGridUserContext(doc, win);
    const cacheKey = buildGridViewCacheKey({ userId, portalScope, tableKey });
    const viewsTriggerBtn = container.querySelector('[data-adasi-grid-views-trigger]');
    const columnsTriggerBtn = container.querySelector('[data-adasi-grid-columns-trigger]');
    const viewsT = i18n?.views || {};
    const confirmT = i18n?.confirm || {};

    let views = Array.isArray(savedViews) ? [...savedViews] : [];
    let activeViewId = typeof initialView?.id === 'string' ? initialView.id : null;
    let isDirty = false;
    let busy = false;

    const persistWorkingCache = ({ dirty = isDirty } = {}) => {
        isDirty = Boolean(dirty);
        if (!cacheKey) return;
        writeCachedGridView(cacheKey, {
            activeViewId,
            dirty: isDirty,
            state: captureCurrentState(),
        }, storage);
        renderViewsPopover();
    };

    const personalizeDialog = createPersonalizeDialog({
        container,
        gridId,
        columns,
        i18n,
        doc,
        win,
        getCurrentColumnState: getColumnState,
        onApply: (agState) => {
            const savedWidths = captureCurrentState()?.columns_widths || {};
            const preservedAgState = Array.isArray(agState)
                ? agState.map((entry) => {
                    if (!entry || String(entry.colId || '').startsWith('ag-Grid-')) return entry;
                    if (Object.prototype.hasOwnProperty.call(savedWidths, entry.colId)) return entry;
                    const { width: _ignoredWidth, ...rest } = entry;
                    return rest;
                })
                : agState;
            applyColumnState({ state: preservedAgState, applyOrder: true });
            persistWorkingCache({ dirty: true });
        },
        announce,
    });

    // Build Saved Views disclosure popover (popover="auto", ZERO fake role="menu")
    const popoverId = `${gridId}-views-popover`;
    const popover = doc.createElement('div');
    popover.id = popoverId;
    popover.className = 'ui-ag-views-popover';
    popover.setAttribute('popover', 'auto');
    popover.setAttribute('role', 'region');
    popover.setAttribute('aria-label', viewsT.panel_label || 'Saved table views');
    popover.setAttribute('data-adasi-grid-views-popover', '');

    if (viewsTriggerBtn) {
        const anchorToken = `--adasi-views-anchor-${gridId.replace(/[^a-zA-Z0-9_-]/g, '')}`;
        viewsTriggerBtn.style.setProperty('anchor-name', anchorToken);
        popover.style.setProperty('position-anchor', anchorToken);
        viewsTriggerBtn.setAttribute('popovertarget', popoverId);
        viewsTriggerBtn.setAttribute('aria-controls', popoverId);
        viewsTriggerBtn.setAttribute('aria-expanded', 'false');
    }

    const popoverHeader = doc.createElement('div');
    popoverHeader.className = 'ui-ag-views-popover__header';
    const popoverTitle = doc.createElement('span');
    popoverTitle.className = 'tw:text-ui-xs tw:font-bold tw:text-on-surface';
    popoverTitle.textContent = viewsT.panel_label || 'Saved table views';
    const resetDefaultBtn = doc.createElement('button');
    resetDefaultBtn.type = 'button';
    resetDefaultBtn.className = 'ui-ag-views-link-btn ui-focus-ring';
    resetDefaultBtn.textContent = viewsT.reset_default || 'Reset to Default';
    resetDefaultBtn.setAttribute('data-views-reset-default', '');
    popoverHeader.append(popoverTitle, resetDefaultBtn);

    const listHost = doc.createElement('div');
    listHost.className = 'ui-ag-views-popover__lists';
    listHost.setAttribute('data-views-list-host', '');

    const updateActiveWrap = doc.createElement('div');
    updateActiveWrap.className = 'ui-ag-views-popover__update tw:hidden';
    updateActiveWrap.hidden = true;
    const updateActiveBtn = doc.createElement('button');
    updateActiveBtn.type = 'button';
    updateActiveBtn.className = 'ui-button ui-motion ui-focus-ring ui-ag-personalize-btn--outline tw:w-full';
    updateActiveBtn.setAttribute('data-views-update-active', '');
    updateActiveBtn.textContent = viewsT.update_active || 'Update Active View';
    updateActiveWrap.appendChild(updateActiveBtn);

    const saveForm = doc.createElement('form');
    saveForm.className = 'ui-ag-views-popover__form';
    saveForm.setAttribute('data-views-save-form', '');
    saveForm.noValidate = true;

    const saveHeading = doc.createElement('p');
    saveHeading.className = 'tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-on-surface';
    saveHeading.textContent = viewsT.save_section_title || 'Save Current Layout';

    const nameInputId = `${gridId}-view-name-input`;
    const nameLabel = doc.createElement('label');
    nameLabel.setAttribute('for', nameInputId);
    nameLabel.className = 'tw:sr-only';
    nameLabel.textContent = viewsT.name_label || 'View name';

    const nameInput = doc.createElement('input');
    nameInput.id = nameInputId;
    nameInput.type = 'text';
    nameInput.maxLength = 80;
    nameInput.required = true;
    nameInput.autocomplete = 'off';
    nameInput.className = 'ui-input ui-input--sm tw:w-full';
    nameInput.placeholder = viewsT.name_placeholder || 'e.g. Overdue Focus';
    nameInput.setAttribute('data-views-name-input', '');

    const defaultCheckLabel = doc.createElement('label');
    defaultCheckLabel.className = 'ui-ag-views-check';
    const defaultCheckInput = doc.createElement('input');
    defaultCheckInput.type = 'checkbox';
    defaultCheckInput.setAttribute('data-views-default-checkbox', '');
    const defaultCheckSpan = doc.createElement('span');
    defaultCheckSpan.textContent = viewsT.set_default_label || 'Set as my default view';
    defaultCheckLabel.append(defaultCheckInput, defaultCheckSpan);

    let teamCheckInput = null;
    const teamCheckLabel = doc.createElement('label');
    teamCheckLabel.className = 'ui-ag-views-check';
    if (canShareTeamViews) {
        teamCheckInput = doc.createElement('input');
        teamCheckInput.type = 'checkbox';
        teamCheckInput.setAttribute('data-views-team-checkbox', '');
        const teamCheckSpan = doc.createElement('span');
        teamCheckSpan.textContent = viewsT.share_team_label || 'Share with my team';
        teamCheckLabel.append(teamCheckInput, teamCheckSpan);
    }

    const formErrorEl = doc.createElement('p');
    formErrorEl.className = 'ui-ag-views-popover__error tw:hidden';
    formErrorEl.setAttribute('role', 'alert');
    formErrorEl.hidden = true;

    const saveSubmitBtn = doc.createElement('button');
    saveSubmitBtn.type = 'submit';
    saveSubmitBtn.className = 'ui-button ui-motion ui-focus-ring ui-ag-personalize-btn--primary tw:w-full';
    saveSubmitBtn.setAttribute('data-views-save-submit', '');
    saveSubmitBtn.textContent = viewsT.save_new || 'Save View';

    saveForm.append(saveHeading, nameLabel, nameInput, defaultCheckLabel);
    if (canShareTeamViews) saveForm.appendChild(teamCheckLabel);
    saveForm.append(formErrorEl, saveSubmitBtn);

    popover.append(popoverHeader, listHost, updateActiveWrap, saveForm);
    container.appendChild(popover);

    const setFormError = (msg) => {
        if (!msg) {
            formErrorEl.textContent = '';
            setElHidden(formErrorEl, true);
            return;
        }
        formErrorEl.textContent = String(msg);
        setElHidden(formErrorEl, false);
    };

    const closePopover = () => {
        try {
            if (typeof popover.hidePopover === 'function' && popover.matches?.(':popover-open')) {
                popover.hidePopover();
                return;
            }
        } catch { /* fallback */ }
        popover.classList.remove('is-open');
        viewsTriggerBtn?.setAttribute?.('aria-expanded', 'false');
    };

    const syncTriggerBadge = () => {
        if (!viewsTriggerBtn) return;
        const badgeEl = viewsTriggerBtn.querySelector('[data-adasi-grid-views-label]');
        const activeView = views.find((v) => v.id === activeViewId) || null;
        if (badgeEl) {
            badgeEl.textContent = activeView ? activeView.name : (viewsT.button || 'Views');
        }
    };

    const mutateJson = async (url, method, body = null) => {
        if (!isSafeGridUrl(url) || typeof fetchFn !== 'function') {
            return { ok: false, error: viewsT.save_error || 'Unable to save view.' };
        }
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': readCsrfToken(doc),
        };
        if (body !== null) {
            headers['Content-Type'] = 'application/json';
        }
        const response = await fetchFn(url, {
            method,
            credentials: 'same-origin',
            headers,
            body: body !== null ? JSON.stringify(body) : undefined,
        });

        if (response.status === 401 || response.status === 419) {
            win?.AdasiSessionSync?.handleActionResponse?.(response);
            return { ok: false, sessionExpired: true };
        }

        if (response.status === 204) {
            return { ok: true, data: null };
        }

        let payload = null;
        try {
            payload = await response.json();
        } catch {
            payload = null;
        }

        if (!response.ok) {
            const firstError = payload?.errors
                ? Object.values(payload.errors).flat()[0]
                : (payload?.message || viewsT.save_error || 'Unable to save view.');
            return { ok: false, error: String(firstError) };
        }

        return { ok: true, data: payload?.data ?? payload };
    };

    const applySavedView = (view) => {
        if (!view) return;
        activeViewId = view.id;
        isDirty = false;
        applyViewState(view.state || {});
        if (cacheKey) {
            writeCachedGridView(cacheKey, {
                activeViewId: view.id,
                dirty: false,
                updatedAt: view.updated_at || new Date().toISOString(),
                state: view.state || {},
            }, storage);
        }
        renderViewsPopover();
        closePopover();
        announce(formatTemplate(viewsT.applied_announcement || 'View ":name" applied.', { name: view.name }));
    };

    const handleSetDefault = async (view) => {
        if (busy || !view?.can_edit || !view.update_url) return;
        busy = true;
        setFormError('');
        try {
            const res = await mutateJson(view.update_url, 'PATCH', { is_default: true });
            if (!res.ok) {
                if (!res.sessionExpired) setFormError(res.error);
                return;
            }
            const updated = res.data;
            views = views.map((item) => {
                if (item.id === updated.id) return updated;
                return item.is_owner ? { ...item, is_default: false } : item;
            });
            renderViewsPopover();
            announce(formatTemplate(viewsT.updated_announcement || 'View ":name" updated.', { name: updated.name }));
        } finally {
            busy = false;
        }
    };

    const handleDeleteView = async (view) => {
        if (busy || !view?.can_delete || !view.delete_url) return;
        // Close Top-Layer popover BEFORE opening SweetAlert2 (regular stacking context) so it never occludes the confirm modal.
        closePopover();
        const confirmed = await confirmViewDeletion(
            win,
            viewsT.delete_confirm_title || 'Delete Saved View',
            formatTemplate(viewsT.delete_confirm_message || 'Delete saved view ":name"?', { name: view.name }),
            viewsT.delete_view || 'Delete View',
            confirmT.cancel_button || 'Cancel',
        );
        if (!confirmed) return;

        busy = true;
        setFormError('');
        try {
            const res = await mutateJson(view.delete_url, 'DELETE');
            if (!res.ok) {
                if (!res.sessionExpired) setFormError(res.error);
                return;
            }
            views = views.filter((item) => item.id !== view.id);
            if (activeViewId === view.id) {
                activeViewId = null;
                persistWorkingCache({ dirty: false });
            }
            renderViewsPopover();
            announce(formatTemplate(viewsT.deleted_announcement || 'View ":name" deleted.', { name: view.name }));
        } finally {
            busy = false;
        }
    };

    function renderGroup(groupTitle, groupViews) {
        if (groupViews.length === 0) return null;
        const section = doc.createElement('div');
        section.className = 'ui-ag-views-group';

        const heading = doc.createElement('p');
        heading.className = 'ui-ag-views-group__title';
        heading.textContent = groupTitle;
        section.appendChild(heading);

        const ul = doc.createElement('ul');
        ul.className = 'ui-ag-views-list';

        for (const view of groupViews) {
            const li = doc.createElement('li');
            li.className = 'ui-ag-views-item';
            const isActive = view.id === activeViewId;

            const selectBtn = doc.createElement('button');
            selectBtn.type = 'button';
            selectBtn.className = 'ui-ag-views-item__select ui-focus-ring';
            selectBtn.setAttribute('data-view-select', view.id);
            if (isActive) selectBtn.setAttribute('aria-current', 'true');

            const nameSpan = doc.createElement('span');
            nameSpan.className = 'ui-ag-cell__ellipsis';
            nameSpan.textContent = view.name;
            selectBtn.appendChild(nameSpan);

            if (view.is_default) {
                const badge = doc.createElement('span');
                badge.className = 'ui-ag-personalize-badge ui-ag-personalize-badge--primary';
                badge.textContent = viewsT.default_badge || 'Default';
                selectBtn.appendChild(badge);
            } else if (view.scope === 'team') {
                const badge = doc.createElement('span');
                badge.className = 'ui-ag-personalize-badge';
                badge.textContent = viewsT.team_badge || 'Team';
                selectBtn.appendChild(badge);
            }

            selectBtn.addEventListener('click', () => applySavedView(view));
            li.appendChild(selectBtn);

            if (view.can_edit || view.can_delete) {
                const itemActions = doc.createElement('div');
                itemActions.className = 'ui-ag-views-item__actions';

                if (view.can_edit && !view.is_default) {
                    const starBtn = doc.createElement('button');
                    starBtn.type = 'button';
                    starBtn.className = 'ui-ag-personalize-icon-btn ui-focus-ring';
                    starBtn.setAttribute('data-view-set-default', view.id);
                    const label = `${viewsT.set_as_default || 'Set as Default'} — ${view.name}`;
                    starBtn.setAttribute('aria-label', label);
                    starBtn.title = viewsT.set_as_default || 'Set as Default';
                    const starIcon = cloneGridIcon(container, 'star', doc);
                    if (starIcon) starBtn.appendChild(starIcon);
                    else starBtn.textContent = '★';
                    starBtn.addEventListener('click', () => void handleSetDefault(view));
                    itemActions.appendChild(starBtn);
                }

                if (view.can_delete) {
                    const delBtn = doc.createElement('button');
                    delBtn.type = 'button';
                    delBtn.className = 'ui-ag-personalize-icon-btn ui-ag-personalize-icon-btn--danger ui-focus-ring';
                    delBtn.setAttribute('data-view-delete', view.id);
                    const label = `${viewsT.delete_view || 'Delete View'} — ${view.name}`;
                    delBtn.setAttribute('aria-label', label);
                    delBtn.title = viewsT.delete_view || 'Delete View';
                    const delIcon = cloneGridIcon(container, 'trash-2', doc);
                    if (delIcon) delBtn.appendChild(delIcon);
                    else delBtn.textContent = '×';
                    delBtn.addEventListener('click', () => void handleDeleteView(view));
                    itemActions.appendChild(delBtn);
                }

                li.appendChild(itemActions);
            }

            ul.appendChild(li);
        }

        section.appendChild(ul);
        return section;
    }

    function renderViewsPopover() {
        syncTriggerBadge();
        listHost.replaceChildren();

        const personalViews = views.filter((v) => v.scope !== 'team');
        const teamViews = views.filter((v) => v.scope === 'team');

        if (personalViews.length === 0 && teamViews.length === 0) {
            const empty = doc.createElement('p');
            empty.className = 'ui-ag-views-popover__empty';
            empty.textContent = viewsT.empty || 'No saved views yet.';
            listHost.appendChild(empty);
        } else {
            const personalEl = renderGroup(viewsT.personal_group || 'My Views', personalViews);
            const teamEl = renderGroup(viewsT.team_group || 'Team Views', teamViews);
            if (personalEl) listHost.appendChild(personalEl);
            if (teamEl) listHost.appendChild(teamEl);
        }

        const activeOwned = views.find((v) => v.id === activeViewId && v.can_edit && v.update_url) || null;
        setElHidden(updateActiveWrap, !activeOwned);
    }

    let fallbackRepositionCleanup = null;
    const stopFallbackReposition = () => {
        fallbackRepositionCleanup?.();
        fallbackRepositionCleanup = null;
    };
    const startFallbackReposition = () => {
        stopFallbackReposition();
        if (!win || supportsPopoverAnchor(win)) return;
        const onViewportMove = () => positionPopoverFallback(viewsTriggerBtn, popover, win);
        win.addEventListener?.('resize', onViewportMove, { passive: true });
        win.addEventListener?.('scroll', onViewportMove, { capture: true, passive: true });
        fallbackRepositionCleanup = () => {
            win.removeEventListener?.('resize', onViewportMove);
            win.removeEventListener?.('scroll', onViewportMove, { capture: true });
        };
    };

    const onColumnsClick = () => personalizeDialog.open();

    const onPopoverToggle = (event) => {
        const isOpen = event?.newState === 'open';
        viewsTriggerBtn?.setAttribute?.('aria-expanded', isOpen ? 'true' : 'false');
        if (isOpen) {
            setFormError('');
            renderViewsPopover();
            positionPopoverFallback(viewsTriggerBtn, popover, win);
            startFallbackReposition();
        } else {
            stopFallbackReposition();
            clearPopoverFallbackStyles(popover);
        }
    };

    const onResetDefaultClick = () => {
        activeViewId = null;
        isDirty = false;
        clearCachedGridView(cacheKey, storage);
        resetToDefault();
        renderViewsPopover();
        closePopover();
        announce(viewsT.reset_announcement || 'Table layout reset to default.');
    };

    const onUpdateActiveClick = async () => {
        const activeOwned = views.find((v) => v.id === activeViewId && v.can_edit && v.update_url);
        if (busy || !activeOwned) return;
        busy = true;
        setFormError('');
        try {
            const snapshot = captureCurrentState();
            const res = await mutateJson(activeOwned.update_url, 'PATCH', { state: snapshot });
            if (!res.ok) {
                if (!res.sessionExpired) setFormError(res.error);
                return;
            }
            const updated = res.data;
            views = views.map((v) => (v.id === updated.id ? updated : v));
            isDirty = false;
            persistWorkingCache({ dirty: false });
            announce(formatTemplate(viewsT.updated_announcement || 'View ":name" updated.', { name: updated.name }));
        } finally {
            busy = false;
        }
    };

    const onSaveSubmit = async (event) => {
        event.preventDefault();
        if (busy || !viewsEndpoint) return;

        const name = nameInput.value.trim();
        if (!name) {
            setFormError(viewsT.name_required || 'Enter a name for this view.');
            nameInput.focus();
            return;
        }

        busy = true;
        saveSubmitBtn.disabled = true;
        setFormError('');

        try {
            const snapshot = captureCurrentState();
            const payload = {
                name,
                scope: teamCheckInput?.checked ? 'team' : 'personal',
                is_default: Boolean(defaultCheckInput.checked),
                state: snapshot,
            };
            const res = await mutateJson(viewsEndpoint, 'POST', payload);
            if (!res.ok) {
                if (!res.sessionExpired) setFormError(res.error);
                return;
            }
            const created = res.data;
            if (created.is_default) {
                views = views.map((v) => (v.is_owner ? { ...v, is_default: false } : v));
            }
            views = [...views, created];
            activeViewId = created.id;
            isDirty = false;
            nameInput.value = '';
            defaultCheckInput.checked = false;
            if (teamCheckInput) teamCheckInput.checked = false;
            persistWorkingCache({ dirty: false });
            closePopover();
            announce(formatTemplate(viewsT.saved_announcement || 'View ":name" saved.', { name: created.name }));
        } finally {
            busy = false;
            saveSubmitBtn.disabled = false;
        }
    };

    columnsTriggerBtn?.addEventListener?.('click', onColumnsClick);
    popover.addEventListener('toggle', onPopoverToggle);
    resetDefaultBtn.addEventListener('click', onResetDefaultClick);
    updateActiveBtn.addEventListener('click', () => void onUpdateActiveClick());
    saveForm.addEventListener('submit', (e) => void onSaveSubmit(e));

    renderViewsPopover();

    return {
        persistWorkingCache,
        openPersonalize: () => personalizeDialog.open(),
        getViews: () => [...views],
        getActiveViewId: () => activeViewId,
        setActiveViewId: (id) => {
            activeViewId = id;
            renderViewsPopover();
        },
        destroy: () => {
            stopFallbackReposition();
            columnsTriggerBtn?.removeEventListener?.('click', onColumnsClick);
            popover.removeEventListener('toggle', onPopoverToggle);
            personalizeDialog.destroy();
            popover.remove();
        },
    };
}
