/**
 * Bottom Operational Status Bar controller (#shellStatusBar).
 * Renders real session signals only:
 * - Active session code (click-to-copy + polite live announcement)
 * - Unsaved changes indicator
 * - Active background jobs trigger
 * - Realtime connection status (Live / Polling / Offline)
 * - Business clock derived from server epoch offset (zero network polling)
 */

export function normalizeConnectionState({ isOnline = true, signalState = null } = {}) {
    if (!isOnline) return 'offline';
    if (signalState && (signalState.connected === true || signalState.state === 'connected')) {
        return 'live';
    }
    return 'polling';
}

export function formatClockParts(epochMs, {
    timeZone = 'Asia/Jakarta',
    locale = 'en-GB',
    hour12 = false,
    tzLabelOverride = null,
} = {}) {
    const date = new Date(epochMs);
    let formattedDate = '';
    let formattedTime = '';
    let tzLabel = tzLabelOverride || '';

    try {
        const dateParts = new Intl.DateTimeFormat(locale, {
            timeZone,
            day: '2-digit',
            month: 'short',
            year: 'numeric',
        }).format(date);

        const timeParts = new Intl.DateTimeFormat(locale, {
            timeZone,
            hour: '2-digit',
            minute: '2-digit',
            hour12: Boolean(hour12),
        }).format(date);

        formattedDate = dateParts;
        formattedTime = timeParts;

        if (!tzLabel) {
            const parts = new Intl.DateTimeFormat(locale, {
                timeZone,
                timeZoneName: 'short',
                hour: '2-digit',
            }).formatToParts(date);
            tzLabel = parts.find((part) => part.type === 'timeZoneName')?.value || timeZone;
        }
    } catch {
        formattedDate = date.toISOString().slice(0, 10);
        formattedTime = date.toISOString().slice(11, 16);
        tzLabel = tzLabelOverride || 'WIB';
    }

    return {
        text: `${formattedDate} · ${formattedTime} ${tzLabel}`.trim(),
        tzLabel,
    };
}

export function formatBusinessClock(epochMs, {
    displayTimezone = 'Asia/Jakarta',
    businessTimezone = 'Asia/Jakarta',
    businessTzLabel = 'WIB',
    timeFormat = '24h',
    lang = 'en',
    copy = null,
} = {}) {
    const locale = String(lang || 'en').toLowerCase() === 'id' ? 'id-ID' : 'en-GB';
    const hour12 = String(timeFormat || '').toLowerCase() === '12h';
    const sameZone = !displayTimezone || displayTimezone === businessTimezone;

    const displayParts = formatClockParts(epochMs, {
        timeZone: sameZone ? businessTimezone : displayTimezone,
        locale,
        hour12,
        tzLabelOverride: sameZone ? businessTzLabel : null,
    });

    if (sameZone) {
        const tpl = copy?.clock_business_tooltip || 'Business time (:tz)';
        return {
            text: displayParts.text,
            tooltip: tpl.replace(':tz', businessTzLabel),
        };
    }

    const businessParts = formatClockParts(epochMs, {
        timeZone: businessTimezone,
        locale,
        hour12,
        tzLabelOverride: businessTzLabel,
    });

    const dualTpl = copy?.clock_dual_tooltip || 'Display time (:display_tz) | Business time: :business_time';
    return {
        text: displayParts.text,
        tooltip: dualTpl
            .replace(':display_tz', displayParts.tzLabel)
            .replace(':business_time', businessParts.text),
    };
}

export function createStatusBar({
    rootEl,
    config,
    copy,
    onOpenJobs = null,
    windowRef = globalThis.window,
    documentRef = globalThis.document,
} = {}) {
    if (!rootEl) {
        return {
            setSessionCode: () => {},
            setDirty: () => {},
            setActiveJobsCount: () => {},
            refreshLocale: () => {},
            copySessionCode: () => Promise.resolve(false),
            destroy: () => {},
        };
    }

    const sessionCodeBtn = rootEl.querySelector('[data-statusbar-session-code]');
    const sessionCodeTextEl = rootEl.querySelector('[data-statusbar-session-code-text]');
    const dirtyEl = rootEl.querySelector('[data-statusbar-dirty]');
    const jobsBtn = rootEl.querySelector('[data-statusbar-jobs]');
    const jobsTextEl = rootEl.querySelector('[data-statusbar-jobs-text]');
    const connectionEl = rootEl.querySelector('[data-statusbar-connection]');
    const connectionTextEl = rootEl.querySelector('[data-statusbar-connection-text]');
    const clockEl = rootEl.querySelector('[data-statusbar-clock]');
    const clockTextEl = rootEl.querySelector('[data-statusbar-clock-text]');
    const liveEl = rootEl.querySelector('[data-statusbar-live]');

    const serverEpochMs = Number(config?.clock?.serverEpochMs);
    const clockOffsetMs = Number.isFinite(serverEpochMs) && serverEpochMs > 0
        ? serverEpochMs - Date.now()
        : 0;

    let currentSessionCode = sessionCodeTextEl?.textContent?.trim() || config?.session?.code || 'adasi000m000';
    let activeJobsCount = 0;
    let latestSignalState = windowRef.__adasiNegotiationSignalState || null;
    let clockTimer = null;

    function announce(message) {
        if (!liveEl || !message) return;
        liveEl.textContent = '';
        windowRef.setTimeout?.(() => {
            if (liveEl) liveEl.textContent = message;
        }, 25);
    }

    function setSessionCode(code) {
        const clean = String(code || '').trim();
        if (!clean) return;
        currentSessionCode = clean;
        if (sessionCodeTextEl) sessionCodeTextEl.textContent = clean;
        if (sessionCodeBtn) {
            const ariaTpl = copy?.statusbar?.session_code_aria || 'Copy active session code :code';
            sessionCodeBtn.setAttribute('aria-label', ariaTpl.replace(':code', clean));
            sessionCodeBtn.setAttribute('data-ui-tooltip', copy?.statusbar?.session_code_tooltip || 'Active session code. Click to copy.');
        }
    }

    async function copySessionCode(explicitCode = null) {
        const targetCode = String(explicitCode || currentSessionCode || '').trim();
        if (!targetCode) return false;

        let copied = false;
        try {
            if (windowRef.navigator?.clipboard?.writeText) {
                await windowRef.navigator.clipboard.writeText(targetCode);
                copied = true;
            }
        } catch {
            copied = false;
        }

        if (!copied) {
            try {
                const ta = documentRef.createElement('textarea');
                ta.value = targetCode;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                documentRef.body?.appendChild(ta);
                ta.select();
                copied = Boolean(documentRef.execCommand?.('copy'));
                ta.remove();
            } catch {
                copied = false;
            }
        }

        const msg = copied
            ? (copy?.statusbar?.session_code_copied || 'Session code :code copied.').replace(':code', targetCode)
            : (copy?.statusbar?.session_code_copy_failed || 'Unable to copy session code.');

        announce(msg);
        if (copied) {
            windowRef.AdasiToast?.success?.(msg, { autoClose: 2200 });
        } else {
            windowRef.AdasiToast?.warning?.(msg, { autoClose: 2600 });
        }
        return copied;
    }

    function setDirty(isDirty) {
        if (!dirtyEl) return;
        dirtyEl.hidden = !isDirty;
    }

    function setActiveJobsCount(count) {
        activeJobsCount = Math.max(0, Number(count) || 0);
        if (!jobsBtn) return;
        jobsBtn.hidden = activeJobsCount === 0;
        if (jobsTextEl) {
            if (activeJobsCount === 1) {
                jobsTextEl.textContent = copy?.statusbar?.active_jobs_one || '1 active job';
            } else {
                const tpl = copy?.statusbar?.active_jobs_many || ':count active jobs';
                jobsTextEl.textContent = tpl.replace(':count', String(activeJobsCount));
            }
        }
    }

    function renderConnection() {
        if (!connectionEl) return;
        const state = normalizeConnectionState({
            isOnline: windowRef.navigator?.onLine !== false,
            signalState: latestSignalState,
        });
        connectionEl.dataset.statusbarConnection = state;

        connectionEl.querySelectorAll('[data-connection-icon]').forEach((iconWrap) => {
            iconWrap.hidden = iconWrap.dataset.connectionIcon !== state;
        });

        const sbCopy = copy?.statusbar || {};
        const label = state === 'live'
            ? (sbCopy.connection_live || 'Live')
            : state === 'offline'
                ? (sbCopy.connection_offline || 'Offline')
                : (sbCopy.connection_polling || 'Polling');
        const tooltip = state === 'live'
            ? (sbCopy.connection_live_tooltip || 'Realtime updates connected.')
            : state === 'offline'
                ? (sbCopy.connection_offline_tooltip || 'Browser is offline.')
                : (sbCopy.connection_polling_tooltip || 'Using periodic 30-second sync.');

        if (connectionTextEl) connectionTextEl.textContent = label;
        connectionEl.setAttribute('data-ui-tooltip', tooltip);
    }

    function renderClock() {
        if (!clockEl || !clockTextEl) return;
        const nowEpoch = Date.now() + clockOffsetMs;
        const formatted = formatBusinessClock(nowEpoch, {
            displayTimezone: config?.clock?.displayTimezone || 'Asia/Jakarta',
            businessTimezone: config?.clock?.businessTimezone || 'Asia/Jakarta',
            businessTzLabel: config?.clock?.businessTzLabel || 'WIB',
            timeFormat: config?.clock?.timeFormat || '24h',
            lang: documentRef.documentElement?.lang || 'en',
            copy: copy?.statusbar,
        });
        clockTextEl.textContent = formatted.text;
        clockEl.setAttribute('data-ui-tooltip', formatted.tooltip);
    }

    function scheduleNextClockTick() {
        if (clockTimer) {
            windowRef.clearTimeout?.(clockTimer);
            clockTimer = null;
        }
        if (documentRef.visibilityState === 'hidden') return;
        const nowEpoch = Date.now() + clockOffsetMs;
        const delayMs = Math.max(1000, 60000 - (nowEpoch % 60000) + 150);
        clockTimer = windowRef.setTimeout?.(() => {
            renderClock();
            scheduleNextClockTick();
        }, delayMs);
    }

    function refreshLocale() {
        setSessionCode(currentSessionCode);
        setActiveJobsCount(activeJobsCount);
        renderConnection();
        renderClock();
        windowRef.AdasiTooltip?.refresh?.(rootEl);
    }

    const onSignalState = (event) => {
        latestSignalState = event?.detail || windowRef.__adasiNegotiationSignalState || null;
        renderConnection();
    };
    const onOnlineChange = () => renderConnection();
    const onVisibilityChange = () => {
        if (documentRef.visibilityState !== 'hidden') {
            renderClock();
            scheduleNextClockTick();
        } else if (clockTimer) {
            windowRef.clearTimeout?.(clockTimer);
            clockTimer = null;
        }
    };

    sessionCodeBtn?.addEventListener('click', () => {
        void copySessionCode();
    });

    jobsBtn?.addEventListener('click', (event) => {
        onOpenJobs?.(event.currentTarget);
    });

    windowRef.addEventListener?.('adasi:negotiation-signal-state', onSignalState);
    windowRef.addEventListener?.('online', onOnlineChange);
    windowRef.addEventListener?.('offline', onOnlineChange);
    documentRef.addEventListener?.('visibilitychange', onVisibilityChange);

    renderConnection();
    renderClock();
    scheduleNextClockTick();

    return {
        setSessionCode,
        setDirty,
        setActiveJobsCount,
        refreshLocale,
        copySessionCode,
        destroy() {
            if (clockTimer) windowRef.clearTimeout?.(clockTimer);
            windowRef.removeEventListener?.('adasi:negotiation-signal-state', onSignalState);
            windowRef.removeEventListener?.('online', onOnlineChange);
            windowRef.removeEventListener?.('offline', onOnlineChange);
            documentRef.removeEventListener?.('visibilitychange', onVisibilityChange);
        },
    };
}

