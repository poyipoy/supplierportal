/**
 * Universal Infor LN Record Line Detail page controller (`grid/record-detail.blade.php`).
 * Renders the selected row's fields in an Infor LN 2-column `General` | `Details` layout
 * with First / Previous / Next / Last navigation, Position readout, and Back/Close support.
 *
 * Strictly zero `innerHTML`, `outerHTML`, `insertAdjacentHTML`, `document.write`, or `eval`.
 */

import { formatTemplate, isSameOriginGridUrl } from './adasi-ag-dom.js';
import { stripEmbedParam } from '../workspace-shell-core.js';
import { getRecordDetailJob, updateRecordDetailIndex } from './record-detail-store.js';

function appendFieldList(containerEl, fields, doc) {
    containerEl.replaceChildren();
    for (const field of fields) {
        const rowWrap = doc.createElement('div');
        rowWrap.className = 'ui-record-field';

        const dt = doc.createElement('dt');
        dt.className = 'ui-record-field__label';
        dt.textContent = field.label;

        const dd = doc.createElement('dd');
        dd.className = field.numeric ? 'ui-record-field__value ui-tabular-nums' : 'ui-record-field__value';
        dd.textContent = field.value === '' ? '—' : field.value;

        rowWrap.append(dt, dd);
        containerEl.appendChild(rowWrap);
    }
}

export function computeDetailPosition(index, count, serverWindow = null) {
    if (count <= 0 || index < 0 || index >= count) return null;
    const offset = serverWindow ? Math.max(0, Number(serverWindow.offset) || 0) : 0;
    const total = serverWindow ? Math.max(Number(serverWindow.total) || count, offset + count) : count;
    return { current: offset + index + 1, total };
}

export function splitRecordFields(fields = []) {
    if (!Array.isArray(fields) || fields.length <= 4) {
        return { primary: Array.isArray(fields) ? fields : [], secondary: [] };
    }
    const splitAt = Math.ceil(fields.length / 2);
    return {
        primary: fields.slice(0, splitAt),
        secondary: fields.slice(splitAt),
    };
}

export function bootGridRecordDetail(root = document, win = window) {
    const doc = root?.ownerDocument || root || document;
    const host = root.querySelector?.('[data-grid-record-detail]');
    if (!host || host.dataset.recordDetailBooted === 'true') return null;
    host.dataset.recordDetailBooted = 'true';

    const jobId = host.dataset.recordJob || '';
    const entry = getRecordDetailJob(win, jobId);

    const loadingEl = host.querySelector('[data-record-detail-loading]');
    const expiredEl = host.querySelector('[data-record-detail-expired]');
    const bodyEl = host.querySelector('[data-record-detail-body]');
    const contextBarEl = host.querySelector('[data-record-detail-context-bar]');
    const titleEl = host.querySelector('[data-record-detail-title]');
    const contextEl = host.querySelector('[data-record-detail-context]');
    const parentEl = host.querySelector('[data-record-detail-parent]');
    const positionBoxEl = host.querySelector('[data-record-detail-position-box]');
    const counterEl = host.querySelector('[data-record-detail-counter]');
    const generalFieldsEl = host.querySelector('[data-record-detail-general-fields]');
    const secondaryGroupEl = host.querySelector('[data-record-detail-secondary-group]');
    const secondaryFieldsEl = host.querySelector('[data-record-detail-secondary-fields]');
    const columnsEl = host.querySelector('[data-record-detail-columns]');
    const openFullBtn = host.querySelector('[data-record-detail-open-full]');
    const backBtn = host.querySelector('[data-record-detail-back]');
    const liveEl = host.querySelector('[data-record-detail-live]');
    const navBtns = Array.from(host.querySelectorAll('[data-record-detail-nav]'));

    const setDisabled = (el, disabled) => {
        if (!el) return;
        el.setAttribute('aria-disabled', disabled ? 'true' : 'false');
    };

    const closeOrGoBack = () => {
        try {
            if (win?.self !== win?.top && typeof win?.parent?.AdasiWorkspaceShell?.closeCurrentFrame === 'function') {
                void win.parent.AdasiWorkspaceShell.closeCurrentFrame(win);
                return;
            }
        } catch {
            // Fall back to browser history when cross-origin or detached.
        }
        if (entry?.sourceUrl && isSameOriginGridUrl(entry.sourceUrl, win)) {
            if (typeof win?.AdasiNavigateUrl === 'function') {
                win.AdasiNavigateUrl(entry.sourceUrl);
                return;
            }
            if (win?.location?.assign) {
                win.location.assign(entry.sourceUrl);
                return;
            }
        }
        win?.history?.back?.();
    };

    backBtn?.addEventListener('click', (event) => {
        event.preventDefault();
        closeOrGoBack();
    });

    if (!entry || !Array.isArray(entry.rows) || entry.rows.length === 0) {
        if (loadingEl) loadingEl.hidden = true;
        if (expiredEl) expiredEl.hidden = false;
        if (bodyEl) bodyEl.hidden = true;
        if (contextBarEl) contextBarEl.hidden = true;
        navBtns.forEach((btn) => setDisabled(btn, true));
        return { isExpired: true };
    }

    let currentIndex = Math.min(entry.rows.length - 1, Math.max(0, Number(entry.currentIndex) || 0));

    const render = (announce = false) => {
        const row = entry.rows[currentIndex] || entry.rows[0];
        const fields = Array.isArray(row?.fields) ? row.fields : [];
        const { primary, secondary } = splitRecordFields(fields);

        if (loadingEl) loadingEl.hidden = true;
        if (expiredEl) expiredEl.hidden = true;
        if (bodyEl) bodyEl.hidden = false;
        if (contextBarEl) contextBarEl.hidden = false;

        const rowLabel = row?.label || entry.title || '';
        const parentLabel = entry.parentTitle || entry.title || '';

        if (titleEl && rowLabel) titleEl.textContent = rowLabel;
        if (contextEl) contextEl.textContent = rowLabel;
        if (parentEl) {
            parentEl.textContent = parentLabel;
            parentEl.closest('[data-record-detail-parent-wrap]')?.toggleAttribute('hidden', parentLabel === '');
        }

        const pos = computeDetailPosition(currentIndex, entry.rows.length, entry.serverWindow);
        const posShort = pos ? `${pos.current}/${pos.total}` : '';
        const posVerbose = pos && counterEl?.dataset?.template
            ? formatTemplate(counterEl.dataset.template, pos)
            : posShort;
        if (positionBoxEl) positionBoxEl.textContent = posShort;
        if (counterEl) {
            counterEl.textContent = posShort;
            counterEl.setAttribute('aria-label', posVerbose);
            counterEl.setAttribute('title', posVerbose);
        }

        if (generalFieldsEl) appendFieldList(generalFieldsEl, primary, doc);
        if (secondaryFieldsEl && secondaryGroupEl && columnsEl) {
            if (secondary.length > 0) {
                appendFieldList(secondaryFieldsEl, secondary, doc);
                secondaryGroupEl.hidden = false;
                columnsEl.classList.add('ui-record-columns--2');
            } else {
                secondaryFieldsEl.replaceChildren();
                secondaryGroupEl.hidden = true;
                columnsEl.classList.remove('ui-record-columns--2');
            }
        }

        const atStart = currentIndex <= 0;
        const atEnd = currentIndex >= entry.rows.length - 1;
        for (const btn of navBtns) {
            const dir = btn.dataset.recordDetailNav;
            setDisabled(btn, (dir === 'first' || dir === 'previous') ? atStart : atEnd);
        }

        if (openFullBtn) {
            if (row?.detailUrl && row.detailUrl.startsWith('/') && !row.detailUrl.startsWith('//')) {
                openFullBtn.setAttribute('href', row.detailUrl);
                openFullBtn.hidden = false;
            } else {
                openFullBtn.removeAttribute('href');
                openFullBtn.hidden = true;
            }
        }

        if (rowLabel && doc) {
            const suffix = doc.title?.includes(' - ') ? doc.title.slice(doc.title.indexOf(' - ')) : '';
            doc.title = `${rowLabel}${suffix}`;
        }

        try {
            if (
                win?.self !== win?.top
                && win?.parent?.location?.origin === win?.location?.origin
                && typeof win?.parent?.AdasiWorkspaceShell?.notifyEmbedNavigated === 'function'
            ) {
                const cleanUrl = win?.location?.href
                    ? stripEmbedParam(win.location.href, win.location?.origin || 'http://localhost')
                    : '';
                if (cleanUrl) {
                    win.parent.AdasiWorkspaceShell.notifyEmbedNavigated(win, cleanUrl, rowLabel || doc?.title || '', 'replace');
                }
            }
        } catch {
            // Cross-origin parent or detached frame.
        }

        if (announce && liveEl) {
            liveEl.textContent = [rowLabel, posVerbose].filter(Boolean).join(', ');
        }
    };

    const goTo = (dir) => {
        const last = entry.rows.length - 1;
        const target = {
            first: 0,
            previous: currentIndex - 1,
            next: currentIndex + 1,
            last,
        }[dir];
        if (typeof target !== 'number' || target < 0 || target > last || target === currentIndex) return false;
        currentIndex = target;
        updateRecordDetailIndex(win, jobId, currentIndex);
        render(true);
        return true;
    };

    for (const btn of navBtns) {
        btn.addEventListener('click', () => {
            if (btn.getAttribute('aria-disabled') === 'true') return;
            const dir = btn.dataset.recordDetailNav;
            goTo(dir);
            if (btn.getAttribute('aria-disabled') === 'true') {
                const fallbackDir = (dir === 'next' || dir === 'last') ? 'previous' : 'next';
                const fallbackBtn = navBtns.find((other) => other.dataset.recordDetailNav === fallbackDir);
                if (fallbackBtn && fallbackBtn.getAttribute('aria-disabled') !== 'true') {
                    fallbackBtn.focus?.();
                }
            }
        });
    }

    openFullBtn?.addEventListener('click', (event) => {
        const href = openFullBtn.getAttribute('href');
        if (!href || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        if (typeof win?.AdasiDrillNavigate === 'function') {
            event.preventDefault();
            win.AdasiDrillNavigate(href, {
                label: entry.rows[currentIndex]?.label || '',
                replaceAtChildDepth: true,
            });
        }
    });

    doc.addEventListener('keydown', (event) => {
        if (event.ctrlKey || event.metaKey || event.altKey || event.defaultPrevented) return;
        const tag = event.target?.tagName?.toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
        const dir = { PageUp: 'previous', PageDown: 'next', Home: 'first', End: 'last' }[event.key];
        if (dir && goTo(dir)) {
            event.preventDefault();
        }
    });

    render(false);
    return {
        render,
        goTo,
        getIndex: () => currentIndex,
    };
}
