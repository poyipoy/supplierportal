function resolveSameOriginActionUrl(rawUrl) {
    if (!rawUrl) return null;
    try {
        const parsed = new URL(rawUrl, window.location.origin);
        if (parsed.origin !== window.location.origin || parsed.username || parsed.password) {
            return null;
        }
        return parsed.href;
    } catch {
        return null;
    }
}

export function bootLocalPoGrTable(root = document) {
    const element = root.querySelector('[data-gr-table]');
    if (!element || element.dataset.initialized) return;
    element.dataset.initialized = 'true';

    const readOnly = element.dataset.readOnly === '1';
    const filter = root.querySelector('#poGrStatusFilter');
    const resolveFallbackFocus = () => filter || element.querySelector('[data-adasi-grid-refresh], [data-adasi-grid-find-toggle]');
    const resolveReturnTarget = (triggerEl) => (triggerEl?.isConnected ? triggerEl : resolveFallbackFocus());

    if (root.querySelector('#poGrFilterBar') && typeof window.AdasiFilterBar?.bindLive === 'function') {
        const statusLabel = filter?.getAttribute('aria-label') || 'Status';
        const searchEl = root.querySelector('#poGrSearch');
        const searchLabel = searchEl?.getAttribute('aria-label') || 'Search';
        window.AdasiFilterBar.bindLive('#poGrFilterBar', {
            debounceMs: 250,
            fields: [
                { key: 'search', label: searchLabel, selector: '#poGrSearch', type: 'search' },
                { key: 'status', label: statusLabel, selector: '#poGrStatusFilter', type: 'select' },
            ],
        });
    }

    const recoveryModals = root.querySelectorAll('[data-recovery-modal]');
    for (const modal of recoveryModals) {
        const form = modal.querySelector('form');
        modal.addEventListener('adasi:modal-show', (event) => {
            const trigger = event.relatedTarget || event.detail?.relatedTarget;
            if (trigger) modal.recoveryTrigger = trigger;
        });
        form?.addEventListener('submit', (event) => {
            const reason = form.querySelector('[name="reason"]');
            if (reason) reason.value = reason.value.trim();
            if (!form.reportValidity()) event.preventDefault();
        });
        modal.addEventListener('adasi:modal-shown', () => {
            (modal.querySelector('[aria-invalid="true"]') || form?.querySelector('[name="reason"]'))?.focus();
        });
        modal.addEventListener('keydown', (event) => {
            if (event.key !== 'Tab') return;
            const fields = [...modal.querySelectorAll('button, [href], input:not([type="hidden"]), select, textarea, [tabindex]')]
                .filter((field) => !field.disabled && field.tabIndex >= 0 && field.getClientRects().length);
            const first = fields[0];
            const last = fields.at(-1);
            const active = (modal.ownerDocument || root).activeElement;
            if (first && ((event.shiftKey && active === first) || (!event.shiftKey && active === last))) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            }
        });
        modal.addEventListener('adasi:modal-hidden', () => {
            resolveReturnTarget(modal.recoveryTrigger)?.focus();
        });
        if (modal.dataset.recoveryReopen === '1') window.AdasiModal?.getOrCreateInstance?.(modal)?.show();
    }

    const openDocumentModal = (documentUrl, grNumber, triggerEl) => {
        if (readOnly) return;
        const modal = root.querySelector('#uploadGrDocumentModal');
        const safeHref = resolveSameOriginActionUrl(documentUrl);
        if (!modal || !safeHref) return;
        const form = modal.querySelector('form');
        form?.reset?.();
        form?.querySelectorAll?.('[aria-invalid="true"]')?.forEach((field) => {
            field.removeAttribute('aria-invalid');
            field.classList.remove('is-invalid');
        });
        modal.querySelectorAll?.('.ui-field-error, .invalid-feedback')?.forEach((error) => { error.hidden = true; });
        if (form) form.action = safeHref;
        const numberEl = modal.querySelector('[data-gr-modal-number]');
        if (numberEl) numberEl.textContent = grNumber || '';
        modal.addEventListener('adasi:modal-shown', () => {
            (modal.querySelector('[aria-invalid="true"]') || form?.querySelector('[data-file-upload-trigger]') || form?.querySelector('input[type="file"]'))?.focus();
        }, { once: true });
        modal.addEventListener('adasi:modal-hidden', () => resolveReturnTarget(triggerEl)?.focus(), { once: true });
        window.AdasiModal?.getOrCreateInstance?.(modal)?.show(resolveReturnTarget(triggerEl));
    };

    const openRestoreModal = (restoreUrl, grNumber, grHash, triggerEl) => {
        if (readOnly) return;
        const modal = root.querySelector('#restorePoGrModal');
        const safeHref = resolveSameOriginActionUrl(restoreUrl);
        if (!modal || !safeHref) return;
        const form = modal.querySelector('form');
        form?.reset?.();
        form?.querySelectorAll?.('[aria-invalid="true"]')?.forEach((field) => {
            field.removeAttribute('aria-invalid');
            field.classList.remove('is-invalid');
        });
        modal.querySelectorAll?.('[data-recovery-error]')?.forEach((error) => { error.hidden = true; });
        if (form) form.action = safeHref;
        const numberEl = modal.querySelector('[data-gr-modal-number]');
        if (numberEl) numberEl.textContent = grNumber || '';
        const targetInput = modal.querySelector('[name="_recovery_target"]');
        if (targetInput) targetInput.value = grHash || '';
        modal.recoveryTrigger = triggerEl || null;
        window.AdasiModal?.getOrCreateInstance?.(modal)?.show(triggerEl || null);
    };

    const openEditOrCancelModal = (data, isEdit, triggerEl) => {
        if (readOnly || !data) return;
        const modal = root.querySelector(isEdit ? '#editPoGrModal' : '#cancelPoGrModal');
        const form = modal?.querySelector('form');
        const safeHref = resolveSameOriginActionUrl(isEdit ? data.update_url : data.cancel_url);
        if (!modal || !form || !safeHref) return;
        form.action = safeHref;
        const numberEl = modal.querySelector('[data-gr-modal-number]');
        if (numberEl) numberEl.textContent = data.gr_number || '';
        if (isEdit) {
            for (const name of ['gr_number', 'gr_date', 'qty', 'uom', 'description', 'notes']) {
                const field = form.querySelector(`[name="${name}"]`);
                if (field) field.value = data[name] ?? '';
            }
            window.AdasiCalendar?.reset?.(form.querySelector('[name="gr_date"]'));
        }
        modal.addEventListener('adasi:modal-shown', () => {
            const firstTarget = isEdit
                ? (modal.querySelector('#editPoGrNumber') || form.querySelector('input:not([type="hidden"])'))
                : (modal.querySelector('[data-ui-modal-close]') || form.querySelector('button[type="submit"]'));
            firstTarget?.focus();
        }, { once: true });
        modal.addEventListener('adasi:modal-hidden', () => resolveReturnTarget(triggerEl)?.focus(), { once: true });
        window.AdasiModal?.getOrCreateInstance?.(modal)?.show(resolveReturnTarget(triggerEl));
    };

    // Wire ADASI AG Grid row actions (variant="detail" renders ui-col-data-name on Goods Description).
    element.addEventListener('adasi:ag-grid:action', (event) => {
        if (readOnly) return;
        const key = event.detail?.action?.key;
        const meta = event.detail?.rowData?.meta || {};
        const triggerEl = event.detail?.triggerEl || event.detail?.buttonEl || null;

        if (key === 'edit_gr' && meta.edit_data) {
            event.preventDefault();
            openEditOrCancelModal(meta.edit_data, true, triggerEl);
            return;
        }
        if (key === 'cancel_gr' && meta.edit_data) {
            event.preventDefault();
            openEditOrCancelModal(meta.edit_data, false, triggerEl);
            return;
        }
        if (key === 'upload_document') {
            event.preventDefault();
            openDocumentModal(meta.document_url || event.detail?.action?.url, meta.gr_number, triggerEl);
            return;
        }
        if (key === 'restore_gr') {
            event.preventDefault();
            openRestoreModal(meta.restore_url || event.detail?.action?.url, meta.gr_number, meta.gr_hash, triggerEl);
        }
    });

    // Preserve delegated click support for non-grid trigger surfaces if any exist.
    root.addEventListener('click', (event) => {
        const target = event.target;
        const canClosest = typeof target?.closest === 'function';
        const docBtn = canClosest ? target.closest('[data-gr-document]') : null;
        if (docBtn && !readOnly) {
            event.preventDefault();
            openDocumentModal(docBtn.dataset.grDocumentUrl, docBtn.dataset.grNumber, docBtn);
            return;
        }
        const restoreBtn = canClosest ? target.closest('[data-gr-restore]') : null;
        if (restoreBtn && !readOnly) {
            event.preventDefault();
            openRestoreModal(restoreBtn.dataset.grRestoreUrl, restoreBtn.dataset.grNumber, restoreBtn.dataset.grHash, restoreBtn);
        }
    });
}
