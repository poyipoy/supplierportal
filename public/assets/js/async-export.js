(function (window, document) {
    'use strict';
    const t = (key, replacements = {}) => window.AdasiI18n.t(key, replacements);

    const selector = '[data-async-export]';
    const activeExports = new Map();
    const trackedExportJobs = new Map();
    const pollIntervalMs = 1000;
    const pollTimeoutMs = 660000;
    const maxConsecutivePollFailures = 5;
    const completedExportRetentionMs = 30000;
    // Logout cleanup in resources/js/session-sync.js shares this key (parity tested).
    const pendingExportStorageKey = 'adasi:pending-export-jobs:v1';
    const downloadClaimStoragePrefix = 'adasi:export-download-claim:';
    const progressStageLabels = Object.freeze({
        queued: t('js.export.waiting'),
        preparing: t('js.export.preparing_data'),
        generating: t('js.export.generating'),
        finalizing: t('js.export.finalizing'),
        completed: t('js.export.completed_stage'),
        failed: t('js.export.failed_stage'),
        cancelled: t('js.export.cancelled_stage'),
    });
    let confirmationOpen = false;

    document.documentElement.dataset.asyncExportReady = 'true';

    const portalPath = (path) => {
        const basePath = String(window.AdasiPortal?.basePath || '').replace(/\/+$/, '');
        let normalized = path;
        if (basePath && normalized.startsWith(`${basePath}/`)) {
            normalized = normalized.slice(basePath.length);
        } else if (basePath && normalized === basePath) {
            normalized = '/';
        }

        const prefix = String(window.AdasiPortal?.pathPrefix || '').replace(/^\/+|\/+$/g, '');
        return prefix && normalized.startsWith(`/${prefix}/`)
            ? normalized.slice(prefix.length + 1)
            : normalized;
    };

    const isAsyncExportUrl = (url) => {
        try {
            const target = new URL(url, window.location.origin);
            const path = portalPath(target.pathname).replace(/\/+$/, '');

            return target.origin === window.location.origin && (
                /^\/(purchasing|supplier|qc)\/export\//.test(path)
                || path === '/supplier/price-history/export'
                || /^\/negotiations\/[^/]+\/evidence$/.test(path)
            );
        } catch (error) {
            return false;
        }
    };

    // A projected export link (favoriteContext) points at the GET-only portal page; POST to its internal URL.
    const internalHref = (href) => window.AdasiPortalLinks?.toInternal?.(href) || href;

    const isAsyncExportControl = (control) => control.matches(selector)
        || isAsyncExportUrl(control instanceof HTMLFormElement ? control.action : internalHref(control.href));

    const notify = (type, title, text) => {
        if (window.AdasiToast) {
            window.AdasiToast.show({ type, title, message: text });
            return;
        }

        window.__adasiToastQueue = window.__adasiToastQueue || [];
        window.__adasiToastQueue.push({ type, title, message: text });
    };

    const exportActions = (exportsUrl, cancelAction = null, cancelDisabled = false) => {
        const actions = [];

        if (exportsUrl) {
            actions.push({
                label: t('js.export.view_jobs'),
                variant: 'primary',
                url: exportsUrl,
                dismiss: false,
            });
        }

        if (cancelAction || cancelDisabled) {
            actions.push({
                label: t('js.actions.cancel'),
                variant: 'danger',
                onClick: cancelAction,
                disabled: cancelDisabled,
                dismiss: false,
            });
        }

        actions.push({
            label: t('js.export.dismiss'),
            variant: 'secondary',
        });

        return actions;
    };

    const createExportToastId = () => {
        const randomPart = window.crypto?.randomUUID?.()
            || `${Date.now()}-${Math.random().toString(36).slice(2)}`;

        return `adasi-export-toast-${randomPart}`;
    };

    const showOrQueueToast = (options) => {
        if (window.AdasiToast) {
            return options.type === 'progress'
                ? window.AdasiToast.progress(options)
                : window.AdasiToast.show(options);
        }

        window.__adasiToastQueue = window.__adasiToastQueue || [];
        window.__adasiToastQueue.push({
            ...options,
            type: options.type || 'progress',
            autoClose: options.autoClose ?? (options.type === 'progress' ? 0 : undefined),
        });

        return options.id;
    };

    const showOrQueueProgressToast = (options) => showOrQueueToast({
        ...options,
        type: 'progress',
        autoClose: 0,
    });

    const createStartingToast = (toastId) => showOrQueueProgressToast({
        id: toastId,
        title: t('js.export.starting'),
        message: t('js.export.submitting'),
        progressLabel: t('js.export.starting_stage'),
        actions: exportActions(null),
    });

    const cleanPresentationText = (value, fallback) => {
        const text = typeof value === 'string' ? value.trim() : '';

        return text || fallback;
    };

    const exportPresentationFor = (control) => ({
        sourceSingular: cleanPresentationText(control?.dataset?.exportSourceSingular, t('js.export.record')),
        sourcePlural: cleanPresentationText(control?.dataset?.exportSourcePlural, t('js.export.records')),
        rowLabel: cleanPresentationText(control?.dataset?.exportRowLabel, t('js.export.rows')),
        rowExplanation: cleanPresentationText(control?.dataset?.exportRowExplanation, ''),
        filtered: control?.dataset?.exportFiltered !== 'false',
    });

    const explicitSourceCount = (control) => {
        const value = control?.dataset?.exportSourceCount;
        if (value === undefined || value === '') return null;

        const count = Number(value);

        return Number.isInteger(count) && count >= 0 ? count : null;
    };

    const gridSourceCount = (control) => {
        const tableSelector = control?.dataset?.exportCountTable;
        if (!tableSelector || typeof window.AdasiAgGrid?.get !== 'function') {
            return null;
        }

        let target = null;
        try {
            target = document.querySelector(tableSelector);
        } catch (error) {
            return null;
        }

        const instance = (target ? window.AdasiAgGrid.get(target) : null)
            || window.AdasiAgGrid.get(tableSelector);
        const total = instance?.getQueryState?.()?.total;
        const count = total === null || total === undefined ? NaN : Number(total);

        return Number.isInteger(count) && count >= 0 ? count : null;
    };

    const sourceCountFor = (control) => explicitSourceCount(control) ?? gridSourceCount(control);

    const rowUnitFor = (rowLabel, totalRows) => totalRows === 1
        ? rowLabel.replace(/\brows$/i, 'row')
        : rowLabel;

    const countLocale = window.AdasiI18n?.locale === 'id' ? 'id-ID' : 'en-GB';
    const legacyCountText = (count) => count.toLocaleString(countLocale);
    const regionalCountText = (count) => {
        const preferences = window.AdasiPreferences;
        const numberFormat = preferences?.regional?.number_format;

        if (
            !Number.isSafeInteger(count)
            || !['international', 'indonesian'].includes(numberFormat)
            || typeof preferences?.displayNumber !== 'function'
        ) {
            return legacyCountText(count);
        }

        return preferences.displayNumber(String(count), 'plain');
    };

    const rowProgressLabel = (processedRows, totalRows, rowLabel, countText = legacyCountText) => (
        t('js.export.row_progress', { processed: countText(processedRows), total: countText(totalRows), label: rowUnitFor(rowLabel, totalRows) })
    );

    const progressMessageFor = (payload, stage, processedRows, totalRows, rowLabel, countText = legacyCountText) => {
        if (totalRows > 0 && stage === 'generating') {
            if (countText === legacyCountText) {
                return t('js.export.processed', { progress: rowProgressLabel(processedRows, totalRows, rowLabel) });
            }

            return t('js.export.processed', { progress: rowProgressLabel(processedRows, totalRows, rowLabel, countText) });
        }

        if (totalRows > 0 && stage === 'finalizing') {
            const rowUnit = rowUnitFor(rowLabel, totalRows);
            const verb = totalRows === 1 ? 'is' : 'are';

            return window.AdasiI18n.choice('js.export.all_processed', totalRows, { count: countText(totalRows), label: rowUnit });
        }

        return payload.message || t('js.export.background');
    };

    const normalizeExportJobId = (value) => value === null || value === undefined
        ? ''
        : String(value);

    const isSameOriginUrl = (value) => {
        if (typeof value !== 'string' || value === '') return false;

        try {
            return new URL(value, window.location.origin).origin === window.location.origin;
        } catch (error) {
            return false;
        }
    };

    const readPendingExports = () => {
        try {
            const records = JSON.parse(window.localStorage.getItem(pendingExportStorageKey) || '[]');

            return Array.isArray(records)
                ? records.filter((record) => record
                    && normalizeExportJobId(record.exportJobId)
                    && typeof record.statusUrl === 'string'
                    && isSameOriginUrl(record.statusUrl)
                    && (!record.cancelUrl || isSameOriginUrl(record.cancelUrl)))
                : [];
        } catch (error) {
            return [];
        }
    };

    const writePendingExports = (records) => {
        const sliced = Array.isArray(records) ? records.slice(-25) : [];
        try {
            window.localStorage.setItem(pendingExportStorageKey, JSON.stringify(sliced));
        } catch (error) {
            // The current-page polling path remains available when storage is disabled.
        }

        const activeCount = sliced.filter((record) => {
            const status = String(record?.status || 'queued').toLowerCase();
            return status !== 'completed' && status !== 'failed' && status !== 'cancelled';
        }).length;

        const detail = { activeCount, total: sliced.length };
        try {
            window.dispatchEvent(new CustomEvent('adasi:export-jobs-changed', { detail }));
            if (window.parent && window.parent !== window && window.parent.location?.origin === window.location.origin) {
                window.parent.dispatchEvent(new window.parent.CustomEvent('adasi:export-jobs-changed', { detail }));
            }
        } catch (error) {
            // Ignore cross-origin parent access errors.
        }
    };

    const persistPendingExport = (state) => {
        if (!state.exportJobId || !state.statusUrl) return;

        const existingRecords = readPendingExports();
        const previousRecord = existingRecords.find((record) => (
            normalizeExportJobId(record.exportJobId) === normalizeExportJobId(state.exportJobId)
        ));
        const records = existingRecords.filter((record) => (
            normalizeExportJobId(record.exportJobId) !== normalizeExportJobId(state.exportJobId)
        ));

        records.push({
            exportJobId: normalizeExportJobId(state.exportJobId),
            statusUrl: state.statusUrl,
            startedAt: state.startedAt,
            ...(state.csvProgressClock ? { csvProgressClock: true, lastProgressAt: state.lastProgressAt } : {}),
            toastId: state.toastId,
            exportsUrl: state.exportsUrl || previousRecord?.exportsUrl || null,
            cancelUrl: state.cancelUrl || previousRecord?.cancelUrl || null,
            status: state.lastStatus,
            stage: state.lastStage,
            progress: state.lastProgress,
            processedRows: state.lastProcessedRows,
            totalRows: state.lastTotalRows,
            message: state.lastMessage,
            rowLabel: state.rowLabel,
            progressDismissed: state.progressDismissed === true || previousRecord?.progressDismissed === true,
            terminalDismissed: state.terminalDismissed === true || previousRecord?.terminalDismissed === true,
            terminalToastId: state.terminalToastId || previousRecord?.terminalToastId || null,
        });
        writePendingExports(records);
    };

    const createTerminalToastId = (exportJobId) => {
        const normalizedId = normalizeExportJobId(exportJobId);

        return normalizedId
            ? `adasi-export-result-${normalizedId}`
            : createExportToastId();
    };

    const isManualDismissReason = (reason) => ['manual', 'action', 'clear'].includes(reason);

    const handleToastDismissed = (event) => {
        const toastId = normalizeExportJobId(event?.detail?.id);
        if (!toastId || !isManualDismissReason(event?.detail?.reason)) return;

        const state = Array.from(activeExports.values()).find((candidate) => (
            candidate.toastId === toastId
            || candidate.persistedToastId === toastId
            || candidate.terminalToastId === toastId
        ));
        if (!state) return;

        const terminalToast = state.terminalToastId === toastId
            || state.terminalToastShown === true
            || ['completed', 'failed', 'cancelled'].includes(state.lastStatus);

        if (terminalToast) {
            state.terminalDismissed = true;
        } else {
            state.progressDismissed = true;
        }

        state.toastId = null;
        state.rehydrateToast = false;
        persistPendingExport(state);
    };

    window.addEventListener('adasi:toast-dismissed', handleToastDismissed);

    const removePersistedExport = (exportJobId) => {
        const normalizedId = normalizeExportJobId(exportJobId);
        if (!normalizedId) return;

        writePendingExports(readPendingExports().filter((record) => (
            normalizeExportJobId(record.exportJobId) !== normalizedId
        )));
    };

    const downloadClaimKey = (exportJobId) => (
        `${downloadClaimStoragePrefix}${normalizeExportJobId(exportJobId)}`
    );

    const claimDownload = (exportJobId) => {
        const key = downloadClaimKey(exportJobId);
        if (key.endsWith(':')) return false;

        try {
            const current = JSON.parse(window.localStorage.getItem(key) || 'null');
            if (current && Number(current.claimedAt) > Date.now() - 10 * 60 * 1000) {
                return false;
            }

            window.localStorage.setItem(key, JSON.stringify({ claimedAt: Date.now() }));
            return true;
        } catch (error) {
            return true;
        }
    };

    const releaseDownloadClaim = (exportJobId) => {
        try {
            window.localStorage.removeItem(downloadClaimKey(exportJobId));
        } catch (error) {
            // Ignore storage cleanup failures.
        }
    };

    const removeExpiredTrackedJobs = () => {
        const now = Date.now();

        trackedExportJobs.forEach((expiresAt, exportJobId) => {
            if (expiresAt !== Infinity && expiresAt <= now) {
                trackedExportJobs.delete(exportJobId);
            }
        });
    };

    const trackExportJob = (exportJobId) => {
        const normalizedId = normalizeExportJobId(exportJobId);
        if (normalizedId) trackedExportJobs.set(normalizedId, Infinity);
    };

    const releaseTrackedExportJob = (exportJobId, retainBriefly = false) => {
        const normalizedId = normalizeExportJobId(exportJobId);
        if (!normalizedId) return;

        if (retainBriefly) {
            trackedExportJobs.set(normalizedId, Date.now() + completedExportRetentionMs);
            return;
        }

        trackedExportJobs.delete(normalizedId);
    };

    const isTrackingNotification = (notification = {}) => {
        if (!['export.completed', 'export.failed'].includes(notification.event)) {
            return false;
        }

        removeExpiredTrackedJobs();

        const exportJobId = normalizeExportJobId(notification.export_job_id);
        return exportJobId !== '' && trackedExportJobs.has(exportJobId);
    };

    const progressActionsForState = (state) => exportActions(
        state.exportsUrl,
        state.cancelUrl && !state.cancelInFlight ? () => cancelExport(state) : null,
        state.cancelInFlight === true,
    );

    const cancelExport = async (state) => {
        if (!state?.cancelUrl || state.cancelInFlight || !state.isPending) return;

        state.cancelInFlight = true;
        updateExportToast(state, {
            title: t('js.export.cancelling'),
            message: t('js.export.cancel_request'),
            progressLabel: t('js.export.cancelling_stage'),
            actions: exportActions(state.exportsUrl, () => cancelExport(state), true),
            maxActions: 3,
            autoClose: 0,
            terminal: false,
        });

        try {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
            const response = await window.fetch(state.cancelUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                },
                credentials: 'same-origin',
                cache: 'no-store',
            });

            if (!response.ok) {
                const error = new Error(await responseError(response));
                error.status = response.status;
                throw error;
            }

            const payload = await response.json();
            state.cancelInFlight = false;
            state.isPending = false;
            state.cancelled = true;
            applyProgressUpdate(state, payload);
            state.stopMonitoring?.();
        } catch (error) {
            state.cancelInFlight = false;

            notify(
                Number(error?.status) === 409 ? 'warning' : 'error',
                Number(error?.status) === 409 ? t('js.export.already_finished') : t('js.export.cancel_failed'),
                error instanceof Error
                    ? error.message
                    : t('js.export.continues'),
            );

            if (state.isPending && !state.progressDismissed) {
                updateExportToast(state, {
                    title: state.lastStatus === 'queued' ? t('js.export.queued') : t('js.export.in_progress'),
                    message: progressMessageFor(
                        { message: state.lastMessage },
                        state.lastStage,
                        state.lastProcessedRows,
                        state.lastTotalRows,
                        state.rowLabel,
                        regionalCountText,
                    ),
                    progressLabel: state.lastTotalRows > 0
                        ? rowProgressLabel(state.lastProcessedRows, state.lastTotalRows, state.rowLabel, regionalCountText)
                        : progressStageLabels[state.lastStage] || t('js.processing'),
                    actions: progressActionsForState(state),
                    maxActions: 3,
                    autoClose: 0,
                    terminal: false,
                });
            }
        }
    };

    const updateExportToast = (state, changes) => {
        const terminal = changes.terminal === true;

        if (terminal && state.terminalDismissed) return;
        if (!terminal && state.progressDismissed) return;

        if (terminal && !state.terminalToastId) {
            state.terminalToastId = state.toastId || createTerminalToastId(state.exportJobId);
            state.terminalToastShown = true;
        }

        if (!state.toastId && terminal) {
            state.toastId = showOrQueueToast({
                ...changes,
                id: state.terminalToastId,
                actions: changes.actions || exportActions(state.exportsUrl),
                maxActions: changes.maxActions ?? 2,
                type: changes.type || 'info',
            });
            state.rehydrateToast = false;
            return;
        }

        if (!state.toastId && state.rehydrateToast && window.AdasiToast && !state.progressDismissed) {
            state.toastId = window.AdasiToast.progress({
                id: state.persistedToastId || createExportToastId(),
                title: changes.title || t('js.export.in_progress'),
                message: changes.message || t('js.export.background'),
                progress: changes.progress,
                indeterminate: changes.indeterminate === true,
                progressLabel: changes.progressLabel || t('js.processing'),
                actions: changes.actions || progressActionsForState(state),
                maxActions: changes.maxActions ?? 3,
            });
            state.rehydrateToast = false;
        }

        if (state.toastId && window.AdasiToast?.update(state.toastId, changes)) return;
        if (terminal) {
            state.toastId = showOrQueueToast({
                ...changes,
                id: state.terminalToastId || createTerminalToastId(state.exportJobId),
                actions: changes.actions || exportActions(state.exportsUrl),
                maxActions: changes.maxActions ?? 2,
                type: changes.type || 'info',
            });
            return;
        }
        if (state.silent && !changes.forceNotify) return;
        notify(changes.type || 'info', changes.title || t('js.export.update'), changes.message || '');
    };

    const findActiveExport = (exportJobId) => {
        const normalizedId = normalizeExportJobId(exportJobId);
        if (!normalizedId) return null;

        return Array.from(activeExports.values())
            .find((state) => normalizeExportJobId(state.exportJobId) === normalizedId) || null;
    };

    const applyProgressUpdate = (state, payload = {}) => {
        if (!state || !['queued', 'processing', 'completed', 'failed', 'cancelled'].includes(payload.status)) {
            return;
        }

        if (state.cancelled && payload.status !== 'cancelled') {
            return;
        }

        const stage = typeof payload.stage === 'string' && progressStageLabels[payload.stage]
            ? payload.stage
            : payload.status;
        const numericProgress = payload.progress === null || payload.progress === undefined
            ? null
            : Number(payload.progress);
        const progress = Number.isFinite(numericProgress)
            ? Math.min(100, Math.max(0, Math.round(numericProgress)))
            : null;
        const processedRows = Math.max(0, Number(payload.processed_rows) || 0);
        const totalRows = Math.max(0, Number(payload.total_rows) || 0);
        const rowLabel = cleanPresentationText(state.rowLabel, t('js.export.rows'));
        const terminal = ['completed', 'failed', 'cancelled'].includes(payload.status);
        const message = progressMessageFor(payload, stage, processedRows, totalRows, rowLabel);
        const visibleMessage = progressMessageFor(payload, stage, processedRows, totalRows, rowLabel, regionalCountText);
        const signature = [
            payload.status,
            stage,
            progress,
            processedRows,
            totalRows,
            rowLabel,
            message,
        ].join(':');

        if (state.lastProgressSignature === signature
            && !(state.rehydrateToast && window.AdasiToast)) {
            return;
        }

        if (state.csvProgressClock && (processedRows > state.lastProcessedRows || stage !== state.lastStage || payload.status !== state.lastStatus)) {
            state.lastProgressAt = Date.now();
        }
        state.lastStatus = payload.status;
        state.lastStage = stage;
        state.lastProgress = progress;
        state.lastProcessedRows = processedRows;
        state.lastTotalRows = totalRows;
        state.lastMessage = message;
        state.cancelUrl = typeof payload.cancel_url === 'string' && payload.cancel_url
            ? payload.cancel_url
            : state.cancelUrl;
        state.isPending = ['queued', 'processing'].includes(payload.status);
        if (payload.status === 'cancelled') state.cancelled = true;
        state.lastProgressSignature = signature;
        if (terminal && !state.terminalToastId) {
            state.terminalToastId = state.toastId || createTerminalToastId(state.exportJobId);
            state.terminalToastShown = true;
        }

        persistPendingExport(state);

        const changes = {
            title: payload.status === 'completed'
                ? t('js.export.completed')
                : payload.status === 'failed'
                    ? t('js.export.failed')
                    : payload.status === 'cancelled'
                        ? t('js.export.cancelled')
                    : payload.status === 'queued' ? t('js.export.queued') : t('js.export.in_progress'),
            message: visibleMessage,
            progressLabel: totalRows > 0 && ['generating', 'finalizing'].includes(stage)
                ? rowProgressLabel(processedRows, totalRows, rowLabel, regionalCountText)
                : progressStageLabels[stage] || t('js.processing'),
            actions: terminal ? exportActions(state.exportsUrl) : progressActionsForState(state),
            maxActions: terminal ? 2 : 3,
            autoClose: 0,
            terminal,
        };

        if (progress === null && !terminal) {
            changes.indeterminate = true;
        } else {
            if (progress !== null) changes.progress = progress;
        }

        if (payload.status === 'completed') changes.type = 'success';
        if (payload.status === 'failed') changes.type = 'error';
        if (payload.status === 'cancelled') changes.type = 'warning';

        updateExportToast(state, changes);
    };

    const handleProgress = (payload = {}) => {
        const state = findActiveExport(payload.export_job_id);
        if (!state) return;

        applyProgressUpdate(state, payload);
        if (payload.status === 'cancelled') {
            state.cancelled = true;
            state.stopMonitoring?.();
        }
    };

    const confirmExport = (control) => {
        const presentation = exportPresentationFor(control);
        const sourceCount = sourceCountFor(control);
        const sourceLabel = sourceCount === 1
            ? presentation.sourceSingular
            : presentation.sourcePlural;
        const scope = sourceCount === null
            ? t(presentation.filtered ? 'js.export.confirm_all_filtered' : 'js.export.confirm_all', { label: presentation.sourcePlural })
            : t(presentation.filtered ? 'js.export.confirm_filtered' : 'js.export.confirm_scope', { count: regionalCountText(sourceCount), label: sourceLabel });
        const explanation = presentation.rowExplanation
            || t('js.export.track', { label: presentation.rowLabel });
        const options = {
            title: t('js.export.confirm'),
            text: `${scope} ${explanation}`,
            type: 'info',
            confirmTone: 'success',
            confirmText: t('js.export.action'),
            cancelText: t('js.actions.cancel'),
        };

        if (window.AdasiAlert) {
            return window.AdasiAlert.confirm(options).then((result) => Boolean(result && result.isConfirmed));
        }

        return Promise.resolve(window.confirm(`${options.title}\n\n${options.text}`));
    };

    const requestUrlFor = (control) => {
        if (control instanceof HTMLFormElement) {
            const url = new URL(control.action, window.location.origin);
            const formData = new FormData(control);

            for (const [key, value] of formData.entries()) {
                if (key === '_token' || key === '_method') continue;
                if (typeof value === 'string') {
                    if (key.endsWith('[]')) {
                        url.searchParams.append(key, value);
                    } else {
                        url.searchParams.set(key, value);
                    }
                }
            }

            return url.toString();
        }

        return new URL(internalHref(control.href), window.location.origin).toString();
    };

    const busyElementFor = (control) => control instanceof HTMLFormElement
        ? control.querySelector('button[type="submit"], input[type="submit"]')
        : control;

    const busyOriginalNodes = typeof WeakMap === 'function' ? new WeakMap() : null;

    const setBusy = (control, busy) => {
        const element = busyElementFor(control);
        if (!element) {
            return;
        }

        if (busy) {
            if (element instanceof HTMLButtonElement && busyOriginalNodes && !busyOriginalNodes.has(element)) {
                busyOriginalNodes.set(element, [...(element.childNodes || [])].map((node) => node.cloneNode(true)));
            }
            if (element.dataset.asyncExportOriginalText === undefined && element instanceof HTMLInputElement) {
                element.dataset.asyncExportOriginalText = element.value;
            }

            element.setAttribute('aria-disabled', 'true');
            element.classList.add('disabled');
            if ('disabled' in element) {
                element.disabled = true;
            }

            if (element instanceof HTMLButtonElement && typeof document.createElement === 'function') {
                const spinner = document.createElement('span');
                spinner.className = 'ui-spinner tw:mr-1.5';
                spinner.setAttribute('aria-hidden', 'true');
                const labelNode = document.createTextNode(t('js.export.preparing'));
                if (typeof element.replaceChildren === 'function') {
                    element.replaceChildren(spinner, labelNode);
                } else {
                    element.textContent = '';
                    element.appendChild(spinner);
                    element.appendChild(labelNode);
                }
            } else if (element instanceof HTMLInputElement) {
                element.value = t('js.export.preparing');
            }

            return;
        }

        element.removeAttribute('aria-disabled');
        element.classList.remove('disabled');
        if ('disabled' in element) {
            element.disabled = false;
        }

        if (element instanceof HTMLButtonElement && busyOriginalNodes?.has(element)) {
            const saved = busyOriginalNodes.get(element);
            busyOriginalNodes.delete(element);
            if (typeof element.replaceChildren === 'function') {
                element.replaceChildren(...saved);
            } else {
                element.textContent = '';
                saved.forEach((node) => element.appendChild(node));
            }
        } else if (element instanceof HTMLInputElement && element.dataset.asyncExportOriginalText !== undefined) {
            element.value = element.dataset.asyncExportOriginalText;
            delete element.dataset.asyncExportOriginalText;
        }
    };

    const responseError = async (response) => {
        let payload = null;

        try {
            payload = await response.json();
        } catch (error) {
            payload = null;
        }

        if (payload && payload.errors && typeof payload.errors === 'object') {
            const validationMessage = Object.values(payload.errors)
                .flat()
                .filter((message) => typeof message === 'string')
                .join('\n');

            if (validationMessage) {
                return validationMessage;
            }
        }

        if (payload && typeof payload.message === 'string' && payload.message.trim() !== '') {
            return payload.message;
        }

        return response.status === 401
            ? t('js.export.session_help')
            : t('js.export.request_failed');
    };

    const triggerDownload = async (downloadUrl, fileName, exportJobId) => {
        const response = await window.fetch(downloadUrl, {
            headers: {
                Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            cache: 'no-store',
        });

        if (!response.ok) {
            throw new Error(await responseError(response));
        }

        const contentType = (response.headers.get('Content-Type') || '').toLowerCase();
        if (contentType.includes('text/html')) {
            throw new Error(t('js.export.invalid_session'));
        }

        const blob = await response.blob();
        if (!blob.size) {
            throw new Error(t('js.export.empty_file'));
        }

        const objectUrl = window.URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.hidden = true;
        link.href = objectUrl;
        link.download = fileName || `export-${exportJobId}.xlsx`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(() => window.URL.revokeObjectURL(objectUrl), 60000);
    };

    const pollStatus = (state) => {
        let consecutiveFailures = 0;

        const finish = (retainNotificationSuppression = false) => {
            state.monitoringStopped = true;
            activeExports.delete(state.requestUrl);
            removePersistedExport(state.exportJobId);
            releaseTrackedExportJob(state.exportJobId, retainNotificationSuppression);
            setBusy(state.control, false);
        };
        state.stopMonitoring = finish;

        const poll = async () => {
            if (state.monitoringStopped) return;

            const timeoutOrigin = state.csvProgressClock ? (state.lastProgressAt ?? state.startedAt) : state.startedAt;
            if (Date.now() - timeoutOrigin >= pollTimeoutMs) {
                finish();
                updateExportToast(state, {
                    forceNotify: true,
                    type: 'warning',
                    title: t('js.export.still_processing'),
                    message: t('js.export.monitor_stopped'),
                    autoClose: 0,
                });
                return;
            }

            try {
                const response = await window.fetch(state.statusUrl, {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    cache: 'no-store',
                });

                if (!response.ok) {
                    const error = new Error(await responseError(response));
                    error.status = response.status;
                    throw error;
                }

                const payload = await response.json();
                consecutiveFailures = 0;
                if (state.monitoringStopped) return;
                applyProgressUpdate(state, payload);

                if (payload.status === 'cancelled') {
                    state.cancelled = true;
                    finish();
                    return;
                }

                if (payload.status === 'completed') {
                    if (payload.download_url) {
                        const downloadJobId = payload.id || state.exportJobId;
                        if (!claimDownload(downloadJobId)) {
                            finish(true);
                            return;
                        }

                        try {
                            await triggerDownload(
                                payload.download_url,
                                payload.file_name,
                                downloadJobId
                            );
                            finish(true);
                            updateExportToast(state, {
                                forceNotify: true,
                                type: 'success',
                                title: t('js.export.completed'),
                                message: t('js.export.downloaded'),
                                progress: 100,
                                progressLabel: t('js.export.completed_stage'),
                                autoClose: 4000,
                                terminal: true,
                            });
                        } catch (error) {
                            releaseDownloadClaim(downloadJobId);
                            finish(true);
                            updateExportToast(state, {
                                forceNotify: true,
                                type: 'error',
                                title: t('js.export.download_failed'),
                                message: error instanceof Error ? error.message : t('js.export.download_history'),
                                autoClose: 0,
                                terminal: true,
                            });
                        }
                    } else {
                        finish(true);
                        updateExportToast(state, {
                            forceNotify: true,
                            type: 'error',
                            title: t('js.export.file_unavailable'),
                            message: payload.message || t('js.export.cannot_download'),
                            autoClose: 0,
                            terminal: true,
                        });
                    }
                    return;
                }

                if (payload.status === 'failed') {
                    finish(true);
                    updateExportToast(state, {
                        forceNotify: true,
                        type: 'error',
                        title: t('js.export.failed'),
                        message: payload.message || t('js.export.retry'),
                        autoClose: 0,
                        terminal: true,
                    });
                    return;
                }

                if (payload.status !== 'queued' && payload.status !== 'processing') {
                    finish();
                    updateExportToast(state, {
                        forceNotify: true,
                        type: 'error',
                        title: t('js.export.status_unavailable'),
                        message: t('js.export.review_history'),
                        autoClose: 0,
                        terminal: true,
                    });
                    return;
                }

            } catch (error) {
                if ([401, 403, 404, 410].includes(Number(error?.status))) {
                    finish();
                    updateExportToast(state, {
                        forceNotify: true,
                        type: 'warning',
                        title: error.status === 401 ? t('js.export.session_expired') : t('js.export.unavailable'),
                        message: error instanceof Error
                            ? error.message
                            : t('js.export.review_history'),
                        autoClose: 0,
                        terminal: true,
                    });
                    return;
                }

                consecutiveFailures += 1;

                if (consecutiveFailures >= maxConsecutivePollFailures) {
                    finish();
                    updateExportToast(state, {
                        forceNotify: true,
                        type: 'warning',
                        title: t('js.export.refresh_failed'),
                        message: t('js.export.available_after'),
                        autoClose: 0,
                        terminal: true,
                    });
                    return;
                }
            }

            window.setTimeout(poll, pollIntervalMs);
        };

        window.setTimeout(poll, pollIntervalMs);
    };

    const startExport = async (control, options = {}) => {
        const endpointUrl = options.url ? new URL(options.url, window.location.origin).toString() : requestUrlFor(control);
        if (new URL(endpointUrl).origin !== window.location.origin) return false;
        const requestUrl = options.body ? `${endpointUrl}::${JSON.stringify(options.body)}` : endpointUrl;
        if (activeExports.has(requestUrl)) {
            options.onError?.(t('js.export.in_progress'));
            return false;
        }

        const toastId = createExportToastId();
        const presentation = exportPresentationFor(control);
        const state = {
            control: options.body ? null : control,
            requestUrl,
            exportJobId: null,
            statusUrl: null,
            cancelUrl: null,
            toastId: createStartingToast(toastId),
            exportsUrl: null,
            silent: false,
            progressDismissed: false,
            terminalDismissed: false,
            terminalToastId: null,
            terminalToastShown: false,
            cancelInFlight: false,
            cancelled: false,
            monitoringStopped: false,
            isPending: false,
            lastStatus: 'starting',
            lastStage: 'starting',
            lastProgress: null,
            lastProcessedRows: 0,
            lastTotalRows: 0,
            lastMessage: t('js.export.submitting'),
            rowLabel: presentation.rowLabel,
            lastProgressSignature: null,
            startedAt: Date.now(),
            csvProgressClock: options.body?.options?.format === 'csv'
                && /^\/(?:(?:purchasing|supplier)\/export\/(?:requisitions|purchase-orders|quotations|shipments)|qc\/export\/inspections|finance\/master-invoices\/export|accounting\/reports\/export|supplier\/price-history\/export)\/?$/.test(portalPath(new URL(endpointUrl).pathname)),
            lastProgressAt: Date.now(),
        };

        activeExports.set(requestUrl, state);
        setBusy(state.control, true);

        try {
            const response = await window.fetch(endpointUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    ...(options.body ? { 'Content-Type': 'application/json' } : {}),
                },
                ...(options.body ? { body: JSON.stringify(options.body) } : {}),
                credentials: 'same-origin',
                cache: 'no-store',
            });

            if (!response.ok) {
                throw new Error(await responseError(response));
            }

            const payload = await response.json();
            if (!payload.export_job_id || !payload.status_url) {
                throw new Error(t('js.export.incomplete'));
            }

            state.exportJobId = payload.export_job_id;
            if (state.csvProgressClock) state.lastProgressAt = Date.now();
            state.statusUrl = payload.status_url;
            state.cancelUrl = payload.cancel_url || null;
            state.exportsUrl = payload.exports_url || null;
            state.lastStatus = 'queued';
            state.isPending = true;
            trackExportJob(state.exportJobId);
            persistPendingExport(state);

            applyProgressUpdate(state, {
                status: 'queued',
                stage: 'queued',
                progress: 0,
                processed_rows: 0,
                total_rows: 0,
                message: payload.message || t('js.export.continue_background'),
            });
            updateExportToast(state, {
                actions: progressActionsForState(state),
                maxActions: 3,
            });

            pollStatus(state);
            return true;
        } catch (error) {
            activeExports.delete(requestUrl);
            releaseTrackedExportJob(state.exportJobId);
            setBusy(state.control, false);
            updateExportToast(state, {
                type: 'error',
                title: t('js.export.start_failed'),
                message: error instanceof Error ? error.message : t('js.export.request_failed'),
                autoClose: 0,
                terminal: true,
            });
            options.onError?.(error instanceof Error ? error.message : t('js.export.request_failed'));
            return false;
        }
    };

    const resumePersistedExports = () => {
        readPendingExports().forEach((record) => {
            const exportJobId = normalizeExportJobId(record.exportJobId);
            const requestUrl = `__persisted_export__:${exportJobId}`;
            const toastId = typeof record.toastId === 'string' && record.toastId
                ? record.toastId
                : `adasi-export-toast-${exportJobId}`;

            if (!exportJobId || findActiveExport(exportJobId) || activeExports.has(requestUrl)) {
                return;
            }

            const restoredStatus = record.status || 'queued';
            const restoredStage = record.stage || 'queued';
            const restoredProgress = record.progress === null || record.progress === undefined
                ? null
                : Math.min(100, Math.max(0, Number(record.progress) || 0));
            const restoredProcessedRows = Math.max(0, Number(record.processedRows) || 0);
            const restoredTotalRows = Math.max(0, Number(record.totalRows) || 0);
            const restoredRowLabel = cleanPresentationText(record.rowLabel, t('js.export.rows'));
            const restoredExportsUrl = typeof record.exportsUrl === 'string' && record.exportsUrl
                ? record.exportsUrl
                : null;
            const restoredCancelUrl = isSameOriginUrl(record.cancelUrl)
                ? record.cancelUrl
                : null;
            const restoredProgressDismissed = record.progressDismissed === true;
            const restoredTerminalDismissed = record.terminalDismissed === true;
            const restoredTerminalStatus = ['completed', 'failed', 'cancelled'].includes(restoredStatus);
            const restoredMessage = progressMessageFor(
                { message: record.message },
                restoredStage,
                restoredProcessedRows,
                restoredTotalRows,
                restoredRowLabel,
            );
            const restoredVisibleMessage = progressMessageFor(
                { message: record.message },
                restoredStage,
                restoredProcessedRows,
                restoredTotalRows,
                restoredRowLabel,
                regionalCountText,
            );
            const restoredProgressLabel = restoredTotalRows > 0 && ['generating', 'finalizing'].includes(restoredStage)
                ? rowProgressLabel(restoredProcessedRows, restoredTotalRows, restoredRowLabel, regionalCountText)
                : progressStageLabels[restoredStage] || t('js.processing');

            const state = {
                control: null,
                requestUrl,
                exportJobId,
                statusUrl: record.statusUrl,
                cancelUrl: restoredCancelUrl,
                toastId: null,
                exportsUrl: restoredExportsUrl,
                silent: true,
                progressDismissed: restoredProgressDismissed,
                terminalDismissed: restoredTerminalDismissed,
                terminalToastId: typeof record.terminalToastId === 'string' && record.terminalToastId
                    ? record.terminalToastId
                    : restoredTerminalStatus ? createTerminalToastId(exportJobId) : null,
                terminalToastShown: false,
                cancelInFlight: false,
                cancelled: restoredStatus === 'cancelled',
                monitoringStopped: false,
                isPending: ['queued', 'processing'].includes(restoredStatus),
                rehydrateToast: !restoredProgressDismissed && !restoredTerminalStatus,
                persistedToastId: toastId,
                lastStatus: restoredStatus,
                lastStage: restoredStage,
                lastProgress: restoredProgress,
                lastProcessedRows: restoredProcessedRows,
                lastTotalRows: restoredTotalRows,
                lastMessage: restoredMessage,
                rowLabel: restoredRowLabel,
                lastProgressSignature: null,
                startedAt: Number(record.startedAt) || Date.now(),
                csvProgressClock: record.csvProgressClock === true,
                lastProgressAt: Number(record.lastProgressAt) || Number(record.startedAt) || Date.now(),
            };

            if (state.rehydrateToast) {
                state.toastId = showOrQueueProgressToast({
                    id: toastId,
                    title: restoredStatus === 'queued' ? t('js.export.queued') : t('js.export.in_progress'),
                    message: restoredVisibleMessage,
                    progress: restoredProgress,
                    progressLabel: restoredProgressLabel,
                    actions: progressActionsForState(state),
                    maxActions: 3,
                    restored: true,
                });
            }

            activeExports.set(requestUrl, state);
            trackExportJob(exportJobId);
            applyProgressUpdate(state, {
                status: restoredStatus,
                stage: restoredStage,
                progress: restoredProgress,
                processed_rows: restoredProcessedRows,
                total_rows: restoredTotalRows,
                cancel_url: restoredCancelUrl,
                message: restoredMessage,
            });
            pollStatus(state);
        });
    };

    window.AdasiAsyncExport = Object.freeze({
        startExport,
        handleProgress,
        isTrackingNotification,
    });

    resumePersistedExports();

    const confirmAndStart = async (control) => {
        if (confirmationOpen) {
            return;
        }

        confirmationOpen = true;

        try {
            const bypassConfirm = control?.dataset?.quickFlow === 'true'
                || Boolean(window.AdasiQuickFlow?.isEnabled?.(control, 'export'));
            if (bypassConfirm || await confirmExport(control)) {
                await startExport(control);
            }
        } finally {
            confirmationOpen = false;
        }
    };

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const link = target?.closest('a[href]');
        if (!link || !isAsyncExportControl(link) || event.button !== 0) {
            return;
        }

        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        event.preventDefault();
        confirmAndStart(link);
    }, true);

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.hasAttribute?.('data-advanced-export-form') || !isAsyncExportControl(form)) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        confirmAndStart(form);
    }, true);
})(window, document);
