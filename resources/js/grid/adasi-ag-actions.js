/**
 * Pure DOM row action cells, Top-Layer Popover API kebab menus, and mutating action runner.
 *
 * Security & Accessibility Contracts:
 * - ZERO `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 * - Top-Layer Popover API (`AdasiDropdown`, `popover="auto"`) prevents AG Grid overflow clipping.
 * - WCAG 2.5.3 Label in Name: accessible name always begins with exact visible label + row context.
 * - Mutating actions read fresh rotated CSRF token, confirm via `AdasiAlert`, disable in-flight
 *   for idempotency, and delegate 401/419 to `window.AdasiSessionSync.handleActionResponse()`.
 */

import { cloneGridIcon, formatTemplate, isSafeGridUrl, isSameOriginGridUrl } from './adasi-ag-dom.js';
import { classifyPortalDocumentAction } from '../document-url-classifier.js';

const MUTATING_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
const ACTION_TONE_CLASSES = Object.freeze({
    primary: 'ui-data-action--primary',
    danger: 'ui-data-action--danger',
    success: 'ui-data-action--success',
    warning: 'ui-data-action--warning',
});

let menuUidCounter = 0;

function readCsrfToken(doc) {
    return doc?.querySelector?.('meta[name="csrf-token"]')?.getAttribute?.('content')?.trim() || '';
}

export function resolveRowContextLabel(rowData) {
    if (!rowData || typeof rowData !== 'object') return '';
    if (typeof rowData.meta?.mmt_ref === 'string' && rowData.meta.mmt_ref.trim()) {
        return rowData.meta.mmt_ref.trim();
    }
    const cells = rowData.cells;
    if (cells && typeof cells === 'object') {
        for (const cell of Object.values(cells)) {
            if (cell && typeof cell === 'object') {
                const candidate = String(cell.formatted ?? cell.label ?? cell.raw ?? '').trim();
                if (candidate && candidate !== '—') {
                    return candidate;
                }
            }
        }
    }
    return String(rowData.id || '').trim();
}

async function confirmGridAction(action, i18n, win) {
    const title = String(action.confirm_title || action.label || i18n?.confirm?.default_title || 'Confirm Action');
    const text = String(action.confirm_message || i18n?.confirm?.default_message || 'Are you sure you want to continue?');
    const isDanger = action.tone === 'danger';

    const confirmOptions = {
        title,
        text,
        confirmText: i18n?.confirm?.confirm_button || 'Continue',
        cancelText: i18n?.confirm?.cancel_button || 'Cancel',
        confirmTone: isDanger ? 'danger' : 'primary',
    };

    if (isDanger && typeof win?.AdasiAlert?.confirmDanger === 'function') {
        const result = await win.AdasiAlert.confirmDanger(confirmOptions);
        return Boolean(result?.isConfirmed);
    }

    if (typeof win?.AdasiAlert?.confirm === 'function') {
        const result = await win.AdasiAlert.confirm(confirmOptions);
        return Boolean(result?.isConfirmed);
    }

    if (typeof win?.confirm === 'function') {
        return win.confirm(`${title}\n\n${text}`) === true;
    }

    return false;
}

/**
 * Build an accessible label obeying WCAG 2.5.3 Label in Name:
 * always starts with the exact visible button/link text, followed by row context.
 */
export function buildContextualActionLabel(visibleLabel, rowContext, template = ':action — :row') {
    const cleanAction = String(visibleLabel || '').trim();
    const cleanRow = String(rowContext || '').trim();
    if (!cleanRow) return cleanAction;
    const formatted = formatTemplate(template, { action: cleanAction, row: cleanRow });
    if (!formatted.toLowerCase().startsWith(cleanAction.toLowerCase())) {
        return `${cleanAction} — ${cleanRow}`;
    }
    return formatted;
}

/**
 * Execute a mutating row action (`POST` / `PUT` / `PATCH` / `DELETE`) with:
 * - Client-side URL validation
 * - Optional `AdasiAlert` confirmation
 * - Fresh rotated CSRF token read from `<meta name="csrf-token">`
 * - In-flight button disabling for idempotency
 * - 401/419 handoff to `window.AdasiSessionSync.handleActionResponse()`
 */
export async function executeMutatingGridAction({
    action,
    buttonEl,
    rowData,
    i18n = {},
    onActionComplete = null,
    doc = typeof document !== 'undefined' ? document : null,
    win = typeof window !== 'undefined' ? window : null,
    fetchImpl = null,
} = {}) {
    if (!action || !isSafeGridUrl(action.url)) {
        return { ok: false, reason: 'unsafe_url' };
    }

    const method = String(action.method || 'POST').toUpperCase();
    if (!MUTATING_METHODS.has(method)) {
        return { ok: false, reason: 'unsupported_method' };
    }

    if (buttonEl?.disabled || buttonEl?.getAttribute?.('data-in-flight') === 'true') {
        return { ok: false, reason: 'in_flight' };
    }

    if (action.confirm === true) {
        const confirmed = await confirmGridAction(action, i18n, win);
        if (!confirmed) {
            return { ok: false, reason: 'cancelled' };
        }
    }

    if (buttonEl) {
        buttonEl.disabled = true;
        buttonEl.setAttribute('aria-busy', 'true');
        buttonEl.setAttribute('data-in-flight', 'true');
    }

    const doFetch = fetchImpl || win?.fetch || (typeof fetch === 'function' ? fetch : null);
    if (typeof doFetch !== 'function') {
        if (buttonEl) {
            buttonEl.disabled = Boolean(action.disabled);
            buttonEl.removeAttribute('aria-busy');
            buttonEl.removeAttribute('data-in-flight');
        }
        return { ok: false, reason: 'no_fetch' };
    }

    try {
        const csrfToken = readCsrfToken(doc);
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'Content-Type': 'application/json',
        };
        if (csrfToken) {
            headers['X-CSRF-TOKEN'] = csrfToken;
        }

        const response = await doFetch(action.url, {
            method,
            credentials: 'same-origin',
            headers,
            body: JSON.stringify({ _method: method }),
        });

        if (response.status === 401 || response.status === 419) {
            win?.AdasiSessionSync?.handleActionResponse?.(response);
            return { ok: false, status: response.status, reason: 'session_expired' };
        }

        let payload = null;
        try {
            const contentType = response.headers?.get?.('content-type') || '';
            if (contentType.includes('application/json')) {
                payload = await response.json();
            }
        } catch {
            // Non-JSON responses still succeed on 2xx.
        }

        if (!response.ok) {
            const errMessage = typeof payload?.message === 'string' && payload.message.trim()
                ? payload.message.trim()
                : (i18n?.states?.error_message || 'Action failed. Please try again.');
            win?.AdasiToast?.error?.(errMessage);
            return { ok: false, status: response.status, reason: 'http_error', message: errMessage };
        }

        if (typeof payload?.message === 'string' && payload.message.trim()) {
            win?.AdasiToast?.success?.(payload.message.trim());
        }

        if (typeof onActionComplete === 'function') {
            onActionComplete({ action, rowData, payload });
        }

        return { ok: true, status: response.status, payload };
    } catch {
        const fallbackErr = i18n?.states?.error_message || 'Action failed. Please try again.';
        win?.AdasiToast?.error?.(fallbackErr);
        return { ok: false, reason: 'network_error', message: fallbackErr };
    } finally {
        if (buttonEl && buttonEl.isConnected !== false) {
            buttonEl.disabled = Boolean(action.disabled);
            buttonEl.removeAttribute('aria-busy');
            buttonEl.removeAttribute('data-in-flight');
        }
    }
}

function buildActionControl(action, { rowData, rowContext, isMenuItem, iconOnly = false, menuTriggerEl = null, hostEl, gridId, i18n, onActionComplete, doc, win, fetchImpl }) {
    if (!action || typeof action !== 'object' || !isSafeGridUrl(action.url)) {
        return null;
    }

    const method = String(action.method || 'GET').toUpperCase();
    const visibleLabel = String(action.label || action.key || '').trim();
    if (!visibleLabel) return null;

    const ariaLabel = buildContextualActionLabel(
        visibleLabel,
        rowContext,
        i18n?.a11y?.action_with_context || ':action — :row'
    );

    const isGet = method === 'GET';
    const isDisabled = action.disabled === true;
    const el = doc.createElement(isGet && !isDisabled ? 'a' : 'button');

    if (isMenuItem) {
        el.className = 'dropdown-item ui-ag-action-menu__item ui-focus-ring'
            + (action.tone === 'danger' ? ' ui-ag-action-menu__item--danger' : '');
        el.setAttribute('role', 'menuitem');
        el.setAttribute('data-ui-dropdown-item', 'true');
    } else {
        const toneClass = ACTION_TONE_CLASSES[action.tone] || (action.primary ? 'ui-data-action--primary' : '');
        el.className = `ui-data-action ${toneClass} ui-motion ui-focus-ring`.trim();
    }

    // A lone overflow action renders as its own icon button instead of a one-item kebab menu. It keeps
    // the action's name as a tooltip (hover and focus) and in the contextual aria-label.
    const iconEl = action.icon ? cloneGridIcon(hostEl, action.icon, doc) : null;
    const renderIconOnly = iconOnly && !isMenuItem && Boolean(iconEl);
    if (renderIconOnly) {
        el.classList.add('ui-ag-row-icon-btn');
        el.setAttribute('data-ag-row-direct-action', 'true');
    }

    if (el.tagName === 'BUTTON') {
        el.type = 'button';
        if (isDisabled) {
            el.disabled = true;
            el.setAttribute('aria-disabled', 'true');
        }
    } else {
        el.setAttribute('href', action.url);
        const sameOrigin = isSameOriginGridUrl(action.url, win);
        const docActionKind = sameOrigin
            ? classifyPortalDocumentAction(action.url, {
                key: action.key,
                icon: action.icon,
                origin: win?.location?.origin,
            })
            : null;

        if (docActionKind === 'download') {
            el.setAttribute('data-download-file', 'true');
            el.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                if (typeof win?.AdasiLoader?.download === 'function') {
                    event.preventDefault();
                    win.AdasiLoader.download(el);
                }
            });
        } else if (docActionKind === 'preview') {
            el.setAttribute('data-pdf-preview', 'true');
            el.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                if (typeof win?.AdasiPdfViewer?.openDocumentPreview === 'function') {
                    event.preventDefault();
                    const title = [visibleLabel, rowContext].filter(Boolean).join(' — ') || visibleLabel || rowContext;
                    void win.AdasiPdfViewer.openDocumentPreview({ url: action.url, title });
                }
            });
        } else if (action.target === '_blank') {
            el.setAttribute('target', '_blank');
            el.setAttribute('rel', 'noopener noreferrer');
        } else if (typeof win?.AdasiNavigateUrl === 'function' && sameOrigin) {
            el.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                event.preventDefault();
                win.AdasiNavigateUrl(action.url, { label: rowContext || visibleLabel });
            });
        }
    }

    el.setAttribute('aria-label', ariaLabel);
    el.setAttribute('data-ag-action-key', String(action.key || ''));

    const explicitTooltip = typeof action.tooltip === 'string' ? action.tooltip.trim() : '';
    const tooltip = explicitTooltip || (renderIconOnly ? visibleLabel : '');
    if (tooltip) {
        el.setAttribute('data-ui-tooltip', tooltip);
        if (isDisabled) {
            el.setAttribute('title', tooltip);
        }
    }

    if (iconEl) {
        iconEl.classList?.add?.('tw:shrink-0');
        el.appendChild(iconEl);
    }

    if (!renderIconOnly) {
        const labelSpan = doc.createElement('span');
        labelSpan.textContent = visibleLabel;
        el.appendChild(labelSpan);
    }

    if (!isGet && !isDisabled) {
        el.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            if (isMenuItem) {
                const openMenu = el.closest?.('[data-ui-dropdown-menu]');
                if (openMenu) {
                    if (typeof win?.AdasiDropdown?.hide === 'function') {
                        win.AdasiDropdown.hide(openMenu, doc);
                    } else {
                        try { openMenu.hidePopover?.(); } catch { /* ignore */ }
                    }
                }
            }
            const CustomEventCtor = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
            if (hostEl && typeof hostEl.dispatchEvent === 'function' && CustomEventCtor) {
                const beforeEvt = new CustomEventCtor('adasi:ag-grid:action', {
                    bubbles: true,
                    cancelable: true,
                    detail: {
                        action,
                        rowData,
                        buttonEl: el,
                        triggerEl: isMenuItem ? (menuTriggerEl || el) : el,
                        gridId,
                    },
                });
                if (!hostEl.dispatchEvent(beforeEvt)) {
                    return;
                }
            }
            void executeMutatingGridAction({
                action,
                buttonEl: el,
                rowData,
                i18n,
                onActionComplete,
                doc,
                win,
                fetchImpl,
            });
        });
    }

    return el;
}

/**
 * Render an Actions cell: primary button/link, then either one direct icon button (exactly one
 * overflow entry) or a Top-Layer Popover API kebab menu (two or more overflow entries).
 */
export function createActionsCellElement({
    rowData,
    hostEl,
    gridId,
    i18n,
    onActionComplete,
    onOpenSmartPanel,
    doc,
    win,
    fetchImpl,
    skipKeys = [],
}) {
    const wrap = doc.createElement('div');
    wrap.className = 'ui-ag-cell ui-ag-cell--actions';
    wrap.setAttribute('data-mmt-ignore', 'true');

    const rawActions = Array.isArray(rowData?.actions) ? rowData.actions : [];
    // Keys rendered elsewhere (the drill-down arrow column) are left out so a row never shows one command twice.
    const skipped = Array.isArray(skipKeys) && skipKeys.length > 0 ? new Set(skipKeys.map(String)) : null;
    const safeActions = rawActions.filter((a) => a && typeof a === 'object' && isSafeGridUrl(a.url)
        && !(skipped && skipped.has(String(a.key || ''))));
    const smartPanelUrl = typeof rowData?.meta?.smart_panel_url === 'string' && isSameOriginGridUrl(rowData.meta.smart_panel_url, win)
        ? rowData.meta.smart_panel_url
        : null;
    const previewUrl = typeof rowData?.meta?.items_preview_url === 'string' && isSameOriginGridUrl(rowData.meta.items_preview_url, win)
        ? rowData.meta.items_preview_url
        : null;

    if (safeActions.length === 0 && !smartPanelUrl && !previewUrl) {
        if (skipped && rawActions.length > 0) {
            // Every action moved to the drill column: an empty cell, not a "no action" dash.
            return { el: wrap, cleanup: () => {} };
        }
        const dash = doc.createElement('span');
        dash.className = 'ui-ag-cell--unavailable';
        dash.textContent = '—';
        wrap.appendChild(dash);
        return { el: wrap, cleanup: () => {} };
    }

    const rowContext = resolveRowContextLabel(rowData);
    const primaryIndex = safeActions.findIndex((a) => a.primary === true);
    const resolvedPrimaryIdx = primaryIndex !== -1 ? primaryIndex : (safeActions.length > 0 ? 0 : -1);
    const primaryAction = resolvedPrimaryIdx !== -1 ? safeActions[resolvedPrimaryIdx] : null;
    const secondaryActions = safeActions.filter((_, idx) => idx !== resolvedPrimaryIdx);

    if (previewUrl) {
        const previewLabel = String(i18n?.pr_preview?.trigger_label || 'Preview Items');
        const previewBtn = doc.createElement('button');
        previewBtn.type = 'button';
        previewBtn.className = 'ui-data-action ui-ag-preview-btn ui-motion ui-focus-ring';
        previewBtn.setAttribute('data-ag-preview-trigger', 'true');
        previewBtn.setAttribute('data-ag-preview-url', previewUrl);
        previewBtn.setAttribute('aria-haspopup', 'dialog');
        previewBtn.setAttribute('data-ui-tooltip', previewLabel);
        previewBtn.setAttribute(
            'aria-label',
            buildContextualActionLabel(previewLabel, rowContext, i18n?.a11y?.action_with_context || ':action — :row')
        );
        const previewIcon = cloneGridIcon(hostEl, 'list', doc);
        if (previewIcon) {
            previewBtn.appendChild(previewIcon);
        } else {
            const fallbackSpan = doc.createElement('span');
            fallbackSpan.textContent = previewLabel;
            previewBtn.appendChild(fallbackSpan);
        }
        previewBtn.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            const CustomEventCtor = win?.CustomEvent || (typeof CustomEvent === 'function' ? CustomEvent : null);
            if (hostEl && typeof hostEl.dispatchEvent === 'function' && CustomEventCtor) {
                hostEl.dispatchEvent(new CustomEventCtor('adasi:ag-grid:preview', {
                    bubbles: true,
                    detail: { url: previewUrl, rowData, triggerEl: previewBtn, gridId },
                }));
            }
        });
        wrap.appendChild(previewBtn);
    }

    if (primaryAction) {
        const primaryEl = buildActionControl(primaryAction, {
            rowData,
            rowContext,
            isMenuItem: false,
            hostEl,
            gridId,
            i18n,
            onActionComplete,
            doc,
            win,
            fetchImpl,
        });
        if (primaryEl) {
            wrap.appendChild(primaryEl);
        }
    }

    let menuEl = null;
    const contextTemplate = i18n?.a11y?.action_with_context || ':action — :row';

    const buildSmartPanelControl = (asMenuItem, focusReturnEl = null) => {
        const spLabel = i18n?.toolbar?.open_smart_panel || 'Inspect Document Chain';
        const spBtn = doc.createElement('button');
        spBtn.type = 'button';
        if (asMenuItem) {
            spBtn.className = 'dropdown-item ui-ag-action-menu__item ui-focus-ring';
            spBtn.setAttribute('role', 'menuitem');
            spBtn.setAttribute('data-ui-dropdown-item', 'true');
        } else {
            spBtn.className = 'ui-data-action ui-ag-row-icon-btn ui-motion ui-focus-ring';
            spBtn.setAttribute('data-ag-row-direct-action', 'true');
            spBtn.setAttribute('aria-haspopup', 'dialog');
            spBtn.setAttribute('data-ui-tooltip', spLabel);
        }
        spBtn.setAttribute('data-smart-panel-trigger', 'true');
        spBtn.setAttribute('data-smart-panel-url', smartPanelUrl);
        spBtn.setAttribute('aria-label', buildContextualActionLabel(spLabel, rowContext, contextTemplate));
        const spIcon = cloneGridIcon(hostEl, 'panel-right', doc);
        if (spIcon) {
            spIcon.classList?.add?.('tw:shrink-0');
            spBtn.appendChild(spIcon);
        }
        if (asMenuItem || !spIcon) {
            const spText = doc.createElement('span');
            spText.textContent = spLabel;
            spBtn.appendChild(spText);
        }
        if (typeof onOpenSmartPanel === 'function') {
            spBtn.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                if (asMenuItem) {
                    win?.AdasiDropdown?.hide?.(menuEl, doc);
                }
                onOpenSmartPanel(smartPanelUrl, focusReturnEl || spBtn, rowData);
            });
        }
        return spBtn;
    };

    const overflowCount = secondaryActions.length + (smartPanelUrl ? 1 : 0);

    if (overflowCount === 1) {
        // One overflow entry: show the real control (e.g. Print) instead of a single-item kebab menu.
        const directEl = secondaryActions.length === 1
            ? buildActionControl(secondaryActions[0], {
                rowData,
                rowContext,
                isMenuItem: false,
                iconOnly: true,
                hostEl,
                gridId,
                i18n,
                onActionComplete,
                doc,
                win,
                fetchImpl,
            })
            : buildSmartPanelControl(false);
        if (directEl) {
            wrap.appendChild(directEl);
        }
    } else if (overflowCount > 1) {
        menuUidCounter += 1;
        const menuId = `${gridId}-row-menu-${menuUidCounter}`;

        const triggerBtn = doc.createElement('button');
        triggerBtn.type = 'button';
        triggerBtn.className = 'ui-data-action ui-ag-kebab-btn ui-motion ui-focus-ring';
        triggerBtn.setAttribute('data-ui-dropdown-trigger', 'true');
        triggerBtn.setAttribute('popovertarget', menuId);
        triggerBtn.setAttribute('aria-controls', menuId);
        triggerBtn.setAttribute('aria-haspopup', 'menu');
        triggerBtn.setAttribute('aria-expanded', 'false');

        const kebabLabel = rowContext
            ? formatTemplate(i18n?.a11y?.kebab_label || 'More actions for :row', { row: rowContext })
            : (i18n?.toolbar?.more_actions || 'More actions');
        triggerBtn.setAttribute('aria-label', kebabLabel);
        triggerBtn.setAttribute('data-ui-tooltip', i18n?.toolbar?.more_actions || 'More actions');

        const kebabIcon = cloneGridIcon(hostEl, 'more-vertical', doc);
        if (kebabIcon) {
            triggerBtn.appendChild(kebabIcon);
        } else {
            const dots = doc.createElement('span');
            dots.setAttribute('aria-hidden', 'true');
            dots.textContent = '⋮';
            triggerBtn.appendChild(dots);
        }

        menuEl = doc.createElement('div');
        menuEl.id = menuId;
        menuEl.className = 'dropdown-menu dropdown-menu-end ui-ag-action-menu';
        menuEl.setAttribute('data-ui-dropdown-menu', 'true');
        menuEl.setAttribute('data-ui-align', 'end');
        menuEl.setAttribute('popover', 'auto');
        menuEl.setAttribute('role', 'menu');
        menuEl.setAttribute('aria-label', kebabLabel);

        for (const action of secondaryActions) {
            const itemEl = buildActionControl(action, {
                rowData,
                rowContext,
                isMenuItem: true,
                menuTriggerEl: triggerBtn,
                hostEl,
                gridId,
                i18n,
                onActionComplete,
                doc,
                win,
                fetchImpl,
            });
            if (itemEl) {
                menuEl.appendChild(itemEl);
            }
        }

        if (smartPanelUrl) {
            menuEl.appendChild(buildSmartPanelControl(true, triggerBtn));
        }

        wrap.appendChild(triggerBtn);
        wrap.appendChild(menuEl);
    }

    return {
        el: wrap,
        cleanup: () => {
            if (menuEl) {
                win?.AdasiDropdown?.hide?.(menuEl, doc);
            }
        },
    };
}
