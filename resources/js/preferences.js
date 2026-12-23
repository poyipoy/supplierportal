import { t } from './i18n.js';
import { dropPlacement } from './dashboard-layout-core.js';

const previewInputs = new WeakSet();
const restorationTargets = new WeakSet();
const quickThemeTargets = new WeakSet();
const reorderLists = new WeakSet();
const dragLists = new WeakSet();
const ALLOWED_THEMES = ['light', 'dark', 'system'];

export function syncQuickThemeButtons(documentRef, activeTheme, busy = false) {
    if (!documentRef?.querySelectorAll || !ALLOWED_THEMES.includes(activeTheme)) return;
    documentRef.querySelectorAll('form[data-quick-theme-form]').forEach((form) => {
        if (busy) form.setAttribute('aria-busy', 'true');
        else form.removeAttribute('aria-busy');

        form.querySelectorAll('button[data-theme-option]').forEach((button) => {
            const option = button.dataset?.themeOption || button.value;
            const isActive = option === activeTheme;
            button.classList?.toggle?.('is-active', isActive);
            button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });
    });
}

export function bindQuickThemeSwitchers(documentRef, preferences, windowRef = typeof window !== 'undefined' ? window : null) {
    if (!documentRef || !preferences || !windowRef || quickThemeTargets.has(documentRef)) return;
    quickThemeTargets.add(documentRef);

    let sequence = 0;

    windowRef.addEventListener?.('adasi:theme-committed', (event) => {
        const committed = event?.detail?.theme;
        if (ALLOWED_THEMES.includes(committed)) {
            syncQuickThemeButtons(documentRef, committed, false);
        }
    });

    documentRef.addEventListener?.('submit', async (event) => {
        const form = event.target;
        if (!form || typeof form.matches !== 'function' || !form.matches('form[data-quick-theme-form]')) return;
        if (typeof windowRef.fetch !== 'function') return;

        const submitter = event.submitter
            || form.querySelector?.('button[data-theme-option][aria-pressed="false"]');
        const nextTheme = submitter?.dataset?.themeOption || submitter?.value;
        if (!ALLOWED_THEMES.includes(nextTheme)) return;

        event.preventDefault();

        const previousTheme = ALLOWED_THEMES.includes(preferences.theme) ? preferences.theme : 'system';

        const seq = ++sequence;
        const applyChoice = (choice, busy, revision = null) => {
            const commitOptions = revision !== null && Number.isFinite(Number(revision))
                ? { explicit: true, revision: Number(revision) }
                : { explicit: true };
            if (typeof preferences.commitTheme === 'function') {
                preferences.commitTheme(choice, commitOptions);
            } else {
                preferences.previewTheme?.(choice);
            }
            if (revision !== null && Number.isFinite(Number(revision))) {
                windowRef.AdasiWorkspaceShell?.syncPreferencesToEmbeds?.(choice, { revision: Number(revision) });
            } else {
                windowRef.AdasiWorkspaceShell?.syncPreferencesToEmbeds?.(choice);
            }
            syncQuickThemeButtons(documentRef, choice, busy);
        };

        if (nextTheme === previousTheme) {
            // Already saved, but an unsaved preview (for example the Customization form) may still be
            // on screen. Re-commit so the visible theme matches the choice; nothing to persist.
            applyChoice(nextTheme, false);
            return;
        }

        applyChoice(nextTheme, true);

        const endpoint = form.getAttribute?.('action');
        const csrfToken = form.querySelector?.('input[name="_token"]')?.value
            || documentRef.querySelector?.('meta[name="csrf-token"]')?.content
            || '';

        try {
            const response = await windowRef.fetch(endpoint, {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                },
                body: JSON.stringify({ theme: nextTheme }),
            });

            if (!response || !response.ok) {
                throw new Error(`Theme update failed with HTTP ${response?.status || 'unknown'}`);
            }

            const payload = await response.json().catch(() => ({ theme: nextTheme }));
            if (seq !== sequence) return;
            const resolved = ALLOWED_THEMES.includes(payload?.theme) ? payload.theme : nextTheme;
            applyChoice(resolved, false, payload?.revision ?? null);
        } catch {
            if (seq !== sequence) return;
            applyChoice(previousTheme, false);
            const message = form.dataset?.errorMessage || t('js.async_form.failed');
            windowRef.AdasiToast?.error?.(message);
        }
    });
}

export function resolveEffectiveTheme(choice, prefersDark) {
    return choice === 'system' ? (prefersDark ? 'dark' : 'light') : choice;
}

export function bindCustomizationPreviews(documentRef, preferences) {
    for (const [name, method] of Object.entries({ theme: 'previewTheme', shell_style: 'previewShellStyle', accent: 'previewAccent', density: 'previewDensity' })) {
        documentRef.querySelectorAll(`input[name="${name}"]`).forEach((input) => {
            if (input.closest?.('#customizationForm') || previewInputs.has(input)) return;
            previewInputs.add(input);
            input.addEventListener('change', () => {
                if (input.checked) preferences[method](input.value);
            });
        });
    }
}

export function bindBackForwardRestoration(windowRef, preferences, documentRef = windowRef.document) {
    if (restorationTargets.has(windowRef)) return;
    restorationTargets.add(windowRef);
    windowRef.addEventListener('pageshow', (event) => {
        // Chrome can restore form fields on ordinary history navigation too.
        const historyNavigation = windowRef.performance?.getEntriesByType?.('navigation')?.[0]?.type === 'back_forward';
        if (!event.persisted && !historyNavigation) return;
        preferences.restoreSaved();
        if (documentRef?.querySelector?.('#customizationForm')) {
            windowRef.dispatchEvent(new Event('adasi:preferences-restored'));
            return;
        }
        ['theme', 'shell_style', 'density', 'accent'].forEach((name) => {
            const prop = name === 'shell_style' ? 'shellStyle' : name;
            documentRef?.querySelectorAll('input[name="' + name + '"]')?.forEach((input) => {
                input.checked = input.value === preferences[prop];
            });
        });
    });
}

if (typeof window !== 'undefined' && typeof document !== 'undefined' && window.AdasiPreferences) {
    const preferences = window.AdasiPreferences;
    const setupPreview = () => {
        bindCustomizationPreviews(document, preferences);
        bindQuickThemeSwitchers(document, preferences, window);
        bindDashboardReorder(document);
        bindDashboardDragAndDrop(document);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setupPreview, { once: true });
    } else {
        setupPreview();
    }

    bindBackForwardRestoration(window, preferences);
}

export function bindDashboardReorder(documentRef) {
    documentRef.querySelectorAll('[data-dashboard-controls]').forEach((list) => {
        if (reorderLists.has(list)) return;
        reorderLists.add(list);
        list.addEventListener('click', (event) => {
            const button = event.target.closest('[data-dashboard-move]');
            if (!button) return;
            const row = button.closest('[data-dashboard-choice]');
            if (!row || !list.contains(row)) return;

            const rows = Array.from(list.querySelectorAll('[data-dashboard-choice]'));
            const index = rows.indexOf(row);
            const direction = button.dataset.dashboardMove;
            if (direction === 'up' && index > 0) {
                list.insertBefore(row, rows[index - 1]);
            } else if (direction === 'down' && index < rows.length - 1) {
                list.insertBefore(rows[index + 1], row);
            }

            const updated = Array.from(list.querySelectorAll('[data-dashboard-choice]'));
            const status = list.closest('[data-dashboard-section]')?.querySelector('[data-dashboard-status]');
            if (status) status.textContent = t('js.dashboard.position', { label: row.dataset.widgetLabel, position: updated.indexOf(row) + 1, total: updated.length });
            button.focus();
            if (updated.indexOf(row) !== index) list.dispatchEvent(new Event('adasi:dashboard-order-change', { bubbles: true }));
        });
    });
}

export function bindDashboardDragAndDrop(documentRef) {
    documentRef.querySelectorAll('[data-dashboard-controls]').forEach((list) => {
        if (dragLists.has(list)) return;
        dragLists.add(list);
        let draggedRow = null;

        const clearDragStyles = () => {
            list.querySelectorAll('[data-dashboard-choice]').forEach((item) => {
                item.classList.remove('tw:opacity-40', 'tw:border-primary', 'tw:bg-surface-container');
            });
        };

        list.addEventListener('dragstart', (event) => {
            const row = event.target.closest('[data-dashboard-choice]');
            if (!row || !list.contains(row)) return;

            draggedRow = row;
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', row.dataset.widgetKey || '');
            }
            row.classList.add('tw:opacity-40');
        });

        list.addEventListener('dragover', (event) => {
            if (!draggedRow) return;
            event.preventDefault();
            if (event.dataTransfer) {
                event.dataTransfer.dropEffect = 'move';
            }

            const targetRow = event.target.closest('[data-dashboard-choice]');
            if (targetRow && targetRow !== draggedRow && list.contains(targetRow)) {
                list.querySelectorAll('[data-dashboard-choice]').forEach((item) => {
                    if (item !== targetRow && item !== draggedRow) {
                        item.classList.remove('tw:border-primary', 'tw:bg-surface-container');
                    }
                });
                targetRow.classList.add('tw:border-primary', 'tw:bg-surface-container');
            }
        });

        list.addEventListener('dragleave', (event) => {
            const targetRow = event.target.closest('[data-dashboard-choice]');
            if (targetRow && event.relatedTarget && !targetRow.contains(event.relatedTarget)) {
                targetRow.classList.remove('tw:border-primary', 'tw:bg-surface-container');
            }
        });

        list.addEventListener('drop', (event) => {
            if (!draggedRow) return;
            event.preventDefault();

            const targetRow = event.target.closest('[data-dashboard-choice]');
            if (targetRow && targetRow !== draggedRow && list.contains(targetRow)) {
                const beforeIndex = Array.from(list.querySelectorAll('[data-dashboard-choice]')).indexOf(draggedRow);
                const rect = typeof targetRow.getBoundingClientRect === 'function' ? targetRow.getBoundingClientRect() : null;
                // Tiles can sit side by side in the wireframe, so the pointer is compared on both axes.
                const listWidth = typeof list.getBoundingClientRect === 'function' ? list.getBoundingClientRect().width : 0;
                const isAfter = rect && rect.height > 0 && typeof event.clientY === 'number'
                    ? dropPlacement(rect, { x: event.clientX, y: event.clientY }, listWidth).position === 'after'
                    : false;

                if (isAfter) {
                    targetRow.after(draggedRow);
                } else {
                    targetRow.before(draggedRow);
                }

                const updated = Array.from(list.querySelectorAll('[data-dashboard-choice]'));
                const status = list.closest('[data-dashboard-section]')?.querySelector('[data-dashboard-status]');
                if (status) {
                    status.textContent = t('js.dashboard.position', { label: draggedRow.dataset.widgetLabel, position: updated.indexOf(draggedRow) + 1, total: updated.length });
                }
                if (updated.indexOf(draggedRow) !== beforeIndex) list.dispatchEvent(new Event('adasi:dashboard-order-change', { bubbles: true }));
            }

            clearDragStyles();
            draggedRow = null;
        });

        list.addEventListener('dragend', () => {
            clearDragStyles();
            draggedRow = null;
        });
    });
}
