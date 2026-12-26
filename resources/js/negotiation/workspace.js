import { createNegotiationStateStore } from './state.js';
import { createNegotiationSendQueue } from './send-queue.js';
import { createNegotiationSyncController } from './sync.js';
import { createLucideIcon, extractErrorMessage, notifySessionExpired } from './format.js';
import { createOfferCardElement, mountNegotiationComparison } from './compare.js';
import { mountNegotiationDialogs } from './dialogs.js';
import { mountNegotiationComposer } from './composer.js';
import { mountNegotiationParticipants } from './participants.js';
import {
    clearTextHighlights,
    highlightElementText,
    mountNegotiationAttachments,
    mountNegotiationSearch,
} from './search.js';

const mountedControllers = new WeakMap();
let globalSwapBound = false;

function readWorkspaceConfig(rootEl) {
    const script = rootEl.querySelector('script[data-negotiation-workspace-config]');
    if (script?.textContent) {
        try {
            return JSON.parse(script.textContent);
        } catch {
            // Fall through to empty config.
        }
    }
    return {};
}

function resolveMountElements(rootEl) {
    return {
        timeline: rootEl.querySelector('[data-negotiation-timeline]'),
        scrollContainer: rootEl.querySelector('[data-negotiation-log]'),
        scrollAnchor: rootEl.querySelector('[data-negotiation-scroll-anchor]'),
        newIndicator: rootEl.querySelector('[data-negotiation-new-indicator]'),
        newIndicatorCount: rootEl.querySelector('[data-negotiation-new-count]'),
        syncStatus: rootEl.querySelector('[data-negotiation-sync-status]'),
        syncLabel: rootEl.querySelector('[data-negotiation-sync-label]'),
        syncNowButton: rootEl.querySelector('[data-negotiation-sync-now]'),
        syncAnnounce: rootEl.querySelector('[data-negotiation-sync-announce]'),
        comparisonMount: rootEl.querySelector('[data-negotiation-comparison-mount]'),
        composerMount: rootEl.querySelector('[data-negotiation-composer-mount]'),
        searchMount: rootEl.querySelector('[data-negotiation-search-mount]'),
        attachmentsMount: rootEl.querySelector('[data-negotiation-attachments-mount]'),
        participantsMount: rootEl.querySelector('[data-negotiation-participants-mount]'),
        drawerMount: rootEl.querySelector('[data-negotiation-drawer-mount]'),
        actionsMount: rootEl.querySelector('[data-negotiation-actions-mount]'),
    };
}

function isNearBottom(scrollEl, thresholdPx = 72) {
    if (!scrollEl) return true;
    return (scrollEl.scrollHeight - scrollEl.scrollTop - scrollEl.clientHeight) <= thresholdPx;
}

function prefersReducedMotion() {
    try {
        return typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches;
    } catch {
        return false;
    }
}

function resolveVersionForMessage(message, versions) {
    if (!Array.isArray(versions) || versions.length === 0) return null;
    if (message.offer_version !== undefined && message.offer_version !== null) {
        return versions.find((v) => Number(v.offer_version) === Number(message.offer_version)) || null;
    }
    if (message.negotiation_offer_version_id !== undefined && message.negotiation_offer_version_id !== null) {
        const byId = versions.find((v) => Number(v.id) === Number(message.negotiation_offer_version_id));
        if (byId) return byId;
    }
    if (['offer', 'counter', 'counter_accepted', 'offer_held'].includes(message.type) && typeof message.body === 'string') {
        const match = message.body.match(/\bv(\d+)\b/i);
        if (match) {
            return versions.find((v) => Number(v.offer_version) === Number(match[1])) || null;
        }
    }
    return null;
}

export function createTimelineRenderer(timeline, { role, labels = {}, getVersions = null, onCompareVersions = null, getSearchQuery = null } = {}) {
    if (!timeline?.ownerDocument) return () => {};
    const doc = timeline.ownerDocument;
    const ids = new Set(Array.from(timeline.querySelectorAll('[data-message-id]'), (node) => Number(node.dataset.messageId)));
    const groups = new Map(Array.from(timeline.querySelectorAll('[data-business-date]'), (node) => [node.dataset.businessDate, node]));
    const element = (tag, className, value = null) => {
        const node = doc.createElement(tag);
        node.className = className;
        if (value !== null) node.textContent = String(value);
        return node;
    };
    const createSenderAvatar = (name, rawUrl) => {
        const wrap = element(
            'span',
            'tw:inline-flex tw:h-6 tw:w-6 tw:shrink-0 tw:items-center tw:justify-center tw:overflow-hidden tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-secondary-container tw:text-ui-xs tw:font-semibold tw:text-secondary-container-foreground',
        );
        wrap.setAttribute?.('aria-hidden', 'true');
        let safeHref = '';
        if (typeof rawUrl === 'string' && rawUrl.trim() !== '') {
            try {
                const parsed = new URL(rawUrl, doc.baseURI);
                const base = new URL(doc.baseURI);
                if (
                    parsed.origin === base.origin
                    && ['http:', 'https:'].includes(parsed.protocol)
                    && /(?:^|\/)(?:profile\/avatar|users\/[^/]+\/avatar)$/.test(parsed.pathname)
                ) {
                    safeHref = parsed.pathname + parsed.search;
                }
            } catch {}
        }
        if (safeHref !== '') {
            const img = doc.createElement('img');
            img.src = safeHref;
            img.alt = '';
            img.loading = 'lazy';
            img.decoding = 'async';
            img.className = 'tw:h-full tw:w-full tw:object-cover';
            wrap.append(img);
        } else {
            const initials = String(name || '').trim().split(/\s+/).filter(Boolean).slice(0, 2)
                .map((part) => part.charAt(0).toUpperCase()).join('') || '?';
            wrap.append(element('span', '', initials));
        }
        return wrap;
    };

    return (messages) => {
        const versions = typeof getVersions === 'function' ? getVersions() : [];
        const activeQuery = typeof getSearchQuery === 'function' ? getSearchQuery() : '';

        for (const message of messages) {
            const id = Number(message.id);
            const date = message.business_date;
            if (!Number.isSafeInteger(id) || ids.has(id) || !/^\d{4}-\d{2}-\d{2}$/.test(date ?? '')) continue;
            if (role === 'supplier' && message.visibility === 'internal') continue;
            let group = groups.get(date);
            if (!group) {
                group = element('li', 'neg-timeline-group');
                group.dataset.businessDate = date;
                const divider = element('div', 'neg-date-divider');
                const dividerLabel = element('time', '', message.business_date_label || date);
                dividerLabel.setAttribute?.('datetime', date);
                divider.append(dividerLabel);
                group.append(divider, element('ol', 'neg-timeline-day-messages'));
                const next = [...groups.keys()].sort().find((key) => key > date);
                timeline.insertBefore(group, next ? groups.get(next) : null);
                groups.set(date, group);
            }
            const day = group.querySelector('.neg-timeline-day-messages');
            const internal = message.visibility === 'internal';
            const card = element('li', `neg-msg-card${internal ? ' neg-msg-card--internal' : (message.is_me ? ' neg-msg-card--own' : '')}`);
            card.dataset.messageId = String(id);
            const meta = element('div', 'neg-msg-card__meta');
            const senderGroup = element('div', 'neg-msg-card__sender-group');
            const senderDisplayName = message.type === 'system' ? labels.systemSender : message.sender_name;
            if (message.type !== 'system') {
                senderGroup.append(createSenderAvatar(senderDisplayName, message.sender?.avatar_url || message.sender_avatar_url || null));
            }
            senderGroup.append(element('span', 'neg-msg-card__sender', senderDisplayName));
            if (internal) {
                const intBadge = element('span', 'neg-msg-card__internal-label');
                const lockIcon = createLucideIcon(doc, 'lock', 12);
                if (lockIcon) intBadge.append(lockIcon);
                intBadge.append(element('span', '', labels.internalNote));
                senderGroup.append(intBadge);
            }
            const timeEl = element('time', 'neg-msg-card__time ui-tabular-nums', message.time ?? '');
            if (message.created_at) {
                timeEl.setAttribute?.('datetime', String(message.created_at));
            }
            meta.append(senderGroup, timeEl);
            const bodyEl = element('p', 'neg-msg-card__body', message.body ?? '');
            card.append(meta, bodyEl);

            if (activeQuery && activeQuery.length >= 2) {
                highlightElementText(bodyEl, activeQuery, doc);
            }

            if (message.negotiation_offer_version_id || ['offer', 'counter', 'counter_accepted', 'offer_held'].includes(message.type)) {
                const version = resolveVersionForMessage(message, versions);
                if (version) {
                    const basisVersion = version.basis_offer_version
                        ? versions.find((v) => Number(v.offer_version) === Number(version.basis_offer_version)) || null
                        : null;
                    card.append(createOfferCardElement(doc, {
                        version,
                        basisVersion,
                        labels: labels.compare,
                        onCompare: onCompareVersions,
                    }));
                }
            }

            const msgAttachments = message.attachments ?? [];
            if (msgAttachments.length > 0) {
                const attWrap = element('div', 'neg-msg-attachments');
                for (const attachment of msgAttachments) {
                    try {
                        const url = new URL(attachment.url, doc.baseURI);
                        if (url.origin !== new URL(doc.baseURI).origin || !['http:', 'https:'].includes(url.protocol)) continue;
                        const link = element('a', 'neg-msg-att-link ui-focus-ring');
                        const clipIcon = createLucideIcon(doc, 'paperclip', 14);
                        if (clipIcon) link.append(clipIcon);
                        link.append(element('span', '', attachment.name));
                        link.href = url.href;
                        attWrap.append(link);
                    } catch {
                        // Ignore malformed attachment URLs.
                    }
                }
                if (attWrap.children.length > 0) {
                    card.append(attWrap);
                }
            }
            const next = Array.from(day.children).find((node) => Number(node.dataset.messageId) > id);
            day.insertBefore(card, next ?? null);
            ids.add(id);
        }
    };
}

/**
 * Mount a single negotiation workspace controller onto a root element and wire
 * Wave 1 (state/sync/send-queue/timeline) + Wave 2 (compare/dialogs/composer/participants/search/attachments).
 */
export function mountNegotiationWorkspace(rootEl, overrides = {}) {
    if (!rootEl) return null;
    if (mountedControllers.has(rootEl)) {
        return mountedControllers.get(rootEl);
    }

    const doc = rootEl.ownerDocument || (typeof document !== 'undefined' ? document : null);
    const parsed = readWorkspaceConfig(rootEl);
    const config = { ...parsed, ...overrides };
    const mounts = resolveMountElements(rootEl);
    const messageListeners = new Set();
    const stateListeners = new Set();
    let unreadBelowCount = 0;
    let activeSearchQuery = '';
    let versionsCache = Array.isArray(config.versions) ? [...config.versions] : [];

    if (typeof overrides.onMessagesUpdated === 'function') {
        messageListeners.add(overrides.onMessagesUpdated);
    }
    if (typeof overrides.onStateUpdated === 'function') {
        stateListeners.add(overrides.onStateUpdated);
    }

    const store = createNegotiationStateStore({
        conversationId: config.conversationId,
        negotiationId: config.negotiationId,
        offerVersion: config.offerVersion,
        status: config.status,
        statusLabel: config.statusLabel,
        current: config.current,
        turn: config.turn,
        lockReason: config.lockReason,
        permissions: config.permissions,
        latestMessageId: config.latestMessageId,
        messages: Array.isArray(config.messages) ? config.messages : [],
    });

    const activateBottomTab = (paneId) => {
        const trigger = rootEl.querySelector?.(`[role="tab"][aria-controls="${paneId}"]`);
        if (!trigger) return;
        if (typeof window !== 'undefined' && typeof window.AdasiTabs?.show === 'function') {
            window.AdasiTabs.show(trigger);
        } else {
            trigger.click?.();
        }
    };

    const sendQueue = config.sendUrl && config.userId
        ? createNegotiationSendQueue({
            userId: config.userId,
            conversationId: config.conversationId,
            sendUrl: config.sendUrl,
            onSent: (payload) => {
                if (payload?.message) {
                    store.mergeMessages([payload.message]);
                }
                composerController?.showStatus?.('', { showRetry: false });
                void syncController?.syncNow();
            },
            onAuthExpired: (result) => {
                notifySessionExpired(result, typeof window !== 'undefined' ? window : null);
                composerController?.showStatus?.(
                    config.labels?.dialogs?.sessionExpired || 'Your session expired. Sign in again.',
                    { showRetry: true },
                );
            },
            onPermanentFailure: (result) => {
                const reason = extractErrorMessage(result?.payload, config.labels?.composer?.notSent || 'Not sent');
                composerController?.showStatus?.(reason, { showRetry: false });
            },
        })
        : null;

    const syncController = config.latestUrl
        ? createNegotiationSyncController({
            store,
            conversationId: config.conversationId ?? null,
            latestUrl: config.latestUrl,
            stateUrl: config.stateUrl || null,
            readUrl: config.readUrl || null,
            shouldMarkRead: () => !(doc?.hidden === true || doc?.visibilityState === 'hidden') && isNearBottom(mounts.scrollContainer),
            autoStart: config.autoStart !== false,
        })
        : null;

    let comparisonController = null;
    let dialogsController = null;
    let composerController = null;
    let participantsController = null;
    let searchController = null;
    let attachmentsController = null;

    const openCompareTab = (fromVer, toVer) => {
        activateBottomTab('neg-comparison');
        void comparisonController?.refreshVersions?.().then((loaded) => {
            if (Array.isArray(loaded) && loaded.length > 0) {
                versionsCache = loaded;
                dialogsController?.setVersions?.(loaded);
            }
            return comparisonController?.openComparison?.(fromVer, toVer);
        });
    };

    if (mounts.comparisonMount && config.compareUrl) {
        comparisonController = mountNegotiationComparison(mounts.comparisonMount, {
            versionsUrl: config.versionsUrl || null,
            compareUrl: config.compareUrl,
            initialVersions: versionsCache,
            labels: config.labels?.compare,
            documentObj: doc,
        });
    }

    const endpoints = Object.freeze({
        latestUrl: config.latestUrl ?? null,
        olderUrl: config.olderUrl ?? null,
        messagesUrl: config.sendUrl ?? null,
        stateUrl: config.stateUrl ?? null,
        versionsUrl: config.versionsUrl ?? null,
        compareUrl: config.compareUrl ?? null,
        searchUrl: config.searchUrl ?? null,
        attachmentsUrl: config.attachmentsUrl ?? null,
        decisionsUrl: config.decisionsUrl ?? null,
        revisionRequestsUrl: config.revisionRequestsUrl ?? null,
        counterOffersUrl: config.counterOffersUrl ?? null,
        counterResponsesUrl: config.counterResponsesUrl ?? null,
        approvalsUrl: config.approvalsUrl ?? null,
        participantsUrl: config.participantsUrl ?? null,
        participantDestroyUrlTemplate: config.participantDestroyUrlTemplate ?? null,
    });

    if (mounts.actionsMount && config.negotiationId) {
        dialogsController = mountNegotiationDialogs(rootEl, {
            role: config.role || 'supplier',
            store,
            endpoints,
            versions: versionsCache,
            labels: config.labels?.dialogs,
            syncNow: (opts) => syncController?.syncNow(opts) ?? Promise.resolve({ ok: false }),
            onCompareVersions: openCompareTab,
            supplierQuotationUrl: config.supplierQuotationUrl || null,
            defaultResponseDays: config.defaultResponseDays ?? 3,
            documentObj: doc,
        });
    }

    if (mounts.composerMount && config.sendUrl) {
        composerController = mountNegotiationComposer(mounts.composerMount, {
            role: config.role || 'supplier',
            userId: config.userId ?? null,
            conversationId: config.conversationId || '',
            partnerName: config.partnerName || '',
            sendUrl: config.sendUrl,
            canMessage: config.canMessage !== false,
            canNoteInternal: config.role === 'purchasing' && Boolean(config.canNoteInternal),
            sendQueue,
            labels: config.labels?.composer,
            documentObj: doc,
            onMessageSent: (payload) => {
                if (payload?.message) {
                    store.mergeMessages([payload.message]);
                }
                void syncController?.syncNow();
            },
        });
    }

    const updateParticipantsTabCount = (count) => {
        if (!Number.isInteger(count) || count < 0) return;
        const tabBtn = rootEl.querySelector?.('[role="tab"][aria-controls="neg-participants"]');
        if (!tabBtn) return;
        const spans = tabBtn.querySelectorAll?.('span');
        const badge = tabBtn.querySelector?.('.ui-tab-strip__count')
            || (spans && spans.length > 1 ? spans[spans.length - 1] : null);
        if (badge) badge.textContent = String(count);
    };

    if (mounts.participantsMount && config.role === 'purchasing') {
        participantsController = mountNegotiationParticipants(mounts.participantsMount, {
            role: config.role,
            participantsUrl: config.participantsUrl || null,
            participantDestroyUrlTemplate: config.participantDestroyUrlTemplate || null,
            canManageParticipants: Boolean(config.canManageParticipants),
            canJoin: Boolean(config.canJoin),
            participants: Array.isArray(config.participants) ? config.participants : [],
            eligibleBuyerUsers: Array.isArray(config.eligibleBuyerUsers) ? config.eligibleBuyerUsers : [],
            labels: config.labels?.participants,
            documentObj: doc,
            onParticipantsUpdated: (next) => updateParticipantsTabCount(next.length),
            onChanged: () => syncController?.syncNow({ includeState: true }),
        });
    }

    let lastSeenMsgId = store.getState().latestMessageId;
    let lastKnownVersion = store.getOfferVersion();
    const renderTimeline = createTimelineRenderer(mounts.timeline, {
        role: config.role,
        labels: config.labels,
        getVersions: () => versionsCache,
        onCompareVersions: openCompareTab,
        getSearchQuery: () => activeSearchQuery,
    });
    const emptyState = rootEl.querySelector('[data-negotiation-empty-state]');
    const errorState = rootEl.querySelector('[data-negotiation-error-state]');
    const retryButton = rootEl.querySelector('[data-negotiation-retry]');
    const olderButton = rootEl.querySelector('[data-negotiation-load-older]');
    const statusBadge = rootEl.querySelector('[data-negotiation-status-badge]');
    const versionBadge = rootEl.querySelector('[data-negotiation-version-badge]');
    const versionValue = rootEl.querySelector('[data-negotiation-version-value]');
    const turnField = rootEl.querySelector('[data-negotiation-turn]');
    const toneClasses = {
        neutral: ['tw:bg-surface-container', 'tw:text-on-surface'],
        info: ['tw:bg-primary-container', 'tw:text-primary-container-foreground'],
        warning: ['tw:bg-warning-container', 'tw:text-warning-container-foreground'],
        success: ['tw:bg-success-container', 'tw:text-success-container-foreground'],
        error: ['tw:bg-error-container', 'tw:text-error-container-foreground'],
    };
    const summaryFields = rootEl.querySelectorAll?.('[data-negotiation-current-field]') ?? [];
    const olderAbort = new AbortController();

    const loadOlderOnce = async () => {
        const first = mounts.timeline?.querySelector('[data-message-id]');
        if (!first || !config.olderUrl || olderButton?.disabled) return { loaded: false, hasMore: false };
        const scroll = mounts.scrollContainer;
        const previousHeight = scroll?.scrollHeight ?? 0;
        if (olderButton) olderButton.disabled = true;
        scroll?.setAttribute?.('aria-busy', 'true');
        try {
            const url = new URL(config.olderUrl, rootEl.ownerDocument.baseURI);
            url.searchParams.set('before_id', first.dataset.messageId);
            const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: olderAbort.signal });
            if (!response.ok) throw new Error('Unable to load earlier messages');
            const data = await response.json();
            const batch = data.messages ?? [];
            store.mergeMessages(batch);
            if (scroll) scroll.scrollTop += scroll.scrollHeight - previousHeight;
            if (olderButton) olderButton.hidden = !data.has_more;
            return { loaded: batch.length > 0, hasMore: Boolean(data.has_more) };
        } catch (error) {
            if (error.name !== 'AbortError' && errorState) errorState.hidden = false;
            return { loaded: false, hasMore: false };
        } finally {
            scroll?.removeAttribute?.('aria-busy');
            if (olderButton) olderButton.disabled = false;
        }
    };

    const highlightTimelineBodies = (query) => {
        activeSearchQuery = String(query ?? '').trim();
        const bodies = mounts.timeline?.querySelectorAll?.('.neg-msg-card__body') ?? [];
        for (const bodyEl of bodies) {
            if (activeSearchQuery.length >= 2) {
                highlightElementText(bodyEl, activeSearchQuery, doc);
            } else {
                clearTextHighlights(bodyEl);
            }
        }
    };

    const jumpToMessage = async (messageId, fallbackMessage = null) => {
        if (!messageId || !mounts.timeline) return false;
        activateBottomTab('neg-conversation');

        let card = mounts.timeline.querySelector(`[data-message-id="${messageId}"]`);
        let guard = 0;
        while (!card && config.olderUrl && guard < 25) {
            const first = mounts.timeline.querySelector('[data-message-id]');
            if (first && Number(first.dataset.messageId) <= Number(messageId)) break;
            const res = await loadOlderOnce();
            card = mounts.timeline.querySelector(`[data-message-id="${messageId}"]`);
            if (!res.loaded || !res.hasMore) break;
            guard += 1;
        }

        if (!card && fallbackMessage) {
            store.mergeMessages([fallbackMessage]);
            card = mounts.timeline.querySelector(`[data-message-id="${messageId}"]`);
        }
        if (!card) return false;

        mounts.timeline.querySelectorAll('.neg-msg-card--located').forEach((node) => {
            node.classList.remove('neg-msg-card--located');
        });
        card.classList.add('neg-msg-card--located');
        card.setAttribute('tabindex', '-1');
        card.scrollIntoView?.({
            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
            block: 'center',
        });
        card.focus?.({ preventScroll: true });
        return true;
    };

    if (mounts.searchMount && config.searchUrl) {
        searchController = mountNegotiationSearch(mounts.searchMount, {
            searchUrl: config.searchUrl,
            labels: config.labels?.search,
            documentObj: doc,
            onQueryApplied: highlightTimelineBodies,
            onJumpToMessage: (id, msg) => jumpToMessage(id, msg),
        });
    }

    if (mounts.attachmentsMount && config.attachmentsUrl) {
        attachmentsController = mountNegotiationAttachments(mounts.attachmentsMount, {
            attachmentsUrl: config.attachmentsUrl,
            senders: Array.isArray(config.attachmentSenders) ? config.attachmentSenders : [],
            labels: config.labels?.attachments,
            documentObj: doc,
            onJumpToMessage: (id) => void jumpToMessage(id),
        });
    }

    // Bind SSR offer-card compare jump buttons and lazy tab loads.
    const onRootClick = (event) => {
        const jumpBtn = event.target?.closest?.('[data-negotiation-compare-jump]');
        if (!jumpBtn) return;
        const fromVer = Number(jumpBtn.dataset.compareFrom || 0);
        const toVer = Number(jumpBtn.dataset.compareTo || 0);
        if (fromVer > 0 && toVer > 0) {
            openCompareTab(fromVer, toVer);
        }
    };
    rootEl.addEventListener?.('click', onRootClick);

    let attachmentsLoadedOnce = false;
    let comparisonLoadedOnce = false;
    const onTabShown = (event) => {
        const paneId = event?.detail?.pane?.id || '';
        if (paneId === 'neg-attachments' && !attachmentsLoadedOnce) {
            attachmentsLoadedOnce = true;
            void attachmentsController?.load();
        }
        if (paneId === 'neg-comparison' && !comparisonLoadedOnce) {
            comparisonLoadedOnce = true;
            void comparisonController?.refreshVersions?.().then((loaded) => {
                if (Array.isArray(loaded) && loaded.length > 0) {
                    versionsCache = loaded;
                    dialogsController?.setVersions?.(loaded);
                    const latest = Number(loaded[loaded.length - 1].offer_version);
                    const prev = loaded.length > 1 ? Number(loaded[loaded.length - 2].offer_version) : latest;
                    return comparisonController?.openComparison?.(prev, latest);
                }
                return null;
            });
        }
    };
    rootEl.addEventListener?.('adasi:tab-shown', onTabShown);

    let lastRenderedMsgRev = store.getState().messagesRevision;
    let lastRenderedStateRev = -1;
    let lastAnnouncedState = null;
    const ANNOUNCE_DEGRADED = new Set(['offline', 'backoff', 'paused', 'stopped']);
    const ANNOUNCE_HEALTHY = new Set(['signal', 'poll']);

    const resolveSyncLabel = (mode) => {
        const labels = config.labels || {};
        switch (mode) {
            case 'signal': return labels.signal ?? '';
            case 'connecting': return labels.syncConnecting || labels.poll || '';
            case 'syncing': return labels.syncSyncing || labels.poll || '';
            case 'backoff': return labels.syncBackoff || labels.poll || '';
            case 'offline': return labels.syncOffline || labels.poll || '';
            case 'paused': return labels.syncPaused || labels.poll || '';
            case 'stopped': return labels.syncStopped || labels.poll || '';
            case 'poll':
            default: return labels.poll ?? '';
        }
    };

    const formatLastSynced = (ts) => {
        if (typeof ts !== 'number' || !Number.isFinite(ts)) return '';
        const labels = config.labels || {};
        const deltaSec = Math.max(0, Math.floor((Date.now() - ts) / 1000));
        if (deltaSec < 5) return labels.syncLastJustNow || '';
        if (deltaSec < 60) {
            return (labels.syncLastSeconds || '').replace(':seconds', String(deltaSec));
        }
        const deltaMin = Math.floor(deltaSec / 60);
        return (labels.syncLastMinutes || '').replace(':minutes', String(deltaMin));
    };

    const unsubscribeStore = store.subscribe((snapshot) => {
        const nearBottom = isNearBottom(mounts.scrollContainer);
        if (snapshot.messagesRevision !== lastRenderedMsgRev) {
            lastRenderedMsgRev = snapshot.messagesRevision;
            renderTimeline(snapshot.messages);
        }
        if (snapshot.messages.length && emptyState) emptyState.hidden = true;
        if (errorState) errorState.hidden = !snapshot.error;
        if (snapshot.stateRevision !== lastRenderedStateRev) {
            lastRenderedStateRev = snapshot.stateRevision;
            if (statusBadge && snapshot.statusLabel) (statusBadge.querySelector('span') ?? statusBadge).textContent = snapshot.statusLabel;
            if (statusBadge && toneClasses[snapshot.statusTone]) {
                for (const [tone, classes] of Object.entries(toneClasses)) statusBadge.classList.remove(`ui-status-chip--${tone}`, ...classes);
                statusBadge.classList.add(`ui-status-chip--${snapshot.statusTone}`, ...toneClasses[snapshot.statusTone]);
            }
            if (versionBadge && snapshot.offerVersion !== null) versionBadge.textContent = `v${snapshot.offerVersion}`;
            if (versionValue && snapshot.offerVersion !== null) versionValue.textContent = `v${snapshot.offerVersion}`;
            if (turnField && config.labels?.turns?.[snapshot.turn]) turnField.textContent = config.labels.turns[snapshot.turn];
            for (const field of summaryFields) {
                field.textContent = snapshot.current?.[field.dataset.negotiationCurrentField] ?? '—';
            }
        }
        if (mounts.syncStatus) {
            const rawMode = snapshot.syncMode;
            const effectiveMode = rawMode && rawMode !== 'idle'
                ? rawMode
                : (snapshot.signalConnected ? 'signal' : 'poll');
            const syncText = resolveSyncLabel(effectiveMode);
            if (mounts.syncStatus.dataset) {
                mounts.syncStatus.dataset.syncState = effectiveMode;
            }
            const labelEl = mounts.syncLabel ?? mounts.syncStatus.querySelector?.('span:last-child');
            if (labelEl) labelEl.textContent = syncText;
            else mounts.syncStatus.textContent = syncText;
            const lastText = formatLastSynced(snapshot.lastSyncedAt);
            mounts.syncStatus.title = lastText ? `${syncText} — ${lastText}` : syncText;
            if (mounts.syncNowButton) {
                if (effectiveMode === 'syncing') {
                    mounts.syncNowButton.setAttribute?.('aria-busy', 'true');
                } else {
                    mounts.syncNowButton.removeAttribute?.('aria-busy');
                }
            }
            if (mounts.syncAnnounce && effectiveMode !== lastAnnouncedState) {
                const enteredDegraded = ANNOUNCE_DEGRADED.has(effectiveMode);
                const recovered = ANNOUNCE_DEGRADED.has(lastAnnouncedState) && ANNOUNCE_HEALTHY.has(effectiveMode);
                if (enteredDegraded || recovered) {
                    mounts.syncAnnounce.textContent = syncText;
                }
                lastAnnouncedState = effectiveMode;
            }
        }
        if (Array.isArray(snapshot.participants)) {
            participantsController?.setParticipants?.(snapshot.participants);
            updateParticipantsTabCount(snapshot.participants.length);
        }
        if (snapshot.offerVersion !== null && snapshot.offerVersion !== lastKnownVersion) {
            lastKnownVersion = snapshot.offerVersion;
            void comparisonController?.refreshVersions?.().then((loaded) => {
                if (Array.isArray(loaded) && loaded.length > 0) {
                    versionsCache = loaded;
                    dialogsController?.setVersions?.(loaded);
                }
            });
        }
        if (snapshot.latestMessageId > lastSeenMsgId) {
            const delta = snapshot.messages.filter((m) => Number(m.id) > lastSeenMsgId).length;
            lastSeenMsgId = snapshot.latestMessageId;
            if (nearBottom) {
                mounts.scrollAnchor?.scrollIntoView?.({ behavior: 'auto', block: 'end' });
            } else if (mounts.newIndicator) {
                unreadBelowCount += Math.max(1, delta);
                mounts.newIndicator.hidden = false;
                if (mounts.newIndicatorCount) {
                    mounts.newIndicatorCount.textContent = String(unreadBelowCount);
                }
            }
            for (const cb of [...messageListeners]) {
                try { cb(snapshot.messages, snapshot); } catch {}
            }
        }
        for (const cb of [...stateListeners]) {
            try { cb(snapshot); } catch {}
        }
    });

    const retry = () => void syncController?.syncNow({ force: true, includeState: true });
    retryButton?.addEventListener('click', retry);
    mounts.syncNowButton?.addEventListener?.('click', retry);
    const loadOlder = () => void loadOlderOnce();
    olderButton?.addEventListener('click', loadOlder);

    const handleIndicatorClick = () => {
        unreadBelowCount = 0;
        if (mounts.newIndicator) mounts.newIndicator.hidden = true;
        mounts.scrollAnchor?.scrollIntoView?.({
            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
            block: 'end',
        });
        void syncController?.acknowledgeRead?.();
    };
    mounts.newIndicator?.addEventListener?.('click', handleIndicatorClick);

    const handleScroll = () => {
        if (isNearBottom(mounts.scrollContainer)) {
            if (unreadBelowCount > 0) {
                unreadBelowCount = 0;
                if (mounts.newIndicator) mounts.newIndicator.hidden = true;
            }
            void syncController?.acknowledgeRead?.();
        }
    };
    mounts.scrollContainer?.addEventListener?.('scroll', handleScroll, { passive: true });

    const handleVisibilityAck = () => {
        if (!(doc?.hidden === true || doc?.visibilityState === 'hidden') && isNearBottom(mounts.scrollContainer)) {
            void syncController?.acknowledgeRead?.();
        }
    };
    doc?.addEventListener?.('visibilitychange', handleVisibilityAck);

    const teardown = () => {
        olderAbort.abort();
        rootEl.removeEventListener?.('click', onRootClick);
        rootEl.removeEventListener?.('adasi:tab-shown', onTabShown);
        retryButton?.removeEventListener('click', retry);
        mounts.syncNowButton?.removeEventListener?.('click', retry);
        olderButton?.removeEventListener('click', loadOlder);
        doc?.removeEventListener?.('visibilitychange', handleVisibilityAck);
        unsubscribeStore();
        comparisonController?.destroy();
        dialogsController?.destroy();
        composerController?.destroy();
        participantsController?.destroy();
        searchController?.destroy();
        attachmentsController?.destroy();
        syncController?.destroy();
        sendQueue?.destroy();
        mounts.newIndicator?.removeEventListener?.('click', handleIndicatorClick);
        mounts.scrollContainer?.removeEventListener?.('scroll', handleScroll);
        messageListeners.clear();
        stateListeners.clear();
        mountedControllers.delete(rootEl);
    };

    const controller = Object.freeze({
        root: rootEl,
        role: config.role ?? null,
        conversationId: config.conversationId ?? null,
        negotiationId: config.negotiationId ?? null,
        endpoints,
        mounts: Object.freeze(mounts),
        store,
        sendQueue,
        sync: syncController,
        comparison: comparisonController,
        dialogs: dialogsController,
        composer: composerController,
        participants: participantsController,
        search: searchController,
        attachments: attachmentsController,
        getOfferVersion: () => store.getOfferVersion(),
        getState: () => store.getState(),
        syncNow: (opts) => syncController?.syncNow(opts) ?? Promise.resolve({ ok: false }),
        openComparison: openCompareTab,
        jumpToMessage,
        queueExternalMessage: (body, clientMessageId) => {
            if (!sendQueue) return Promise.reject(new Error('Send queue is unavailable in read-only mode.'));
            return sendQueue.enqueueExternalText({ body, clientMessageId });
        },
        onMessagesUpdated(callback) {
            if (typeof callback !== 'function') return () => {};
            messageListeners.add(callback);
            return () => messageListeners.delete(callback);
        },
        onStateUpdated(callback) {
            if (typeof callback !== 'function') return () => {};
            stateListeners.add(callback);
            return () => stateListeners.delete(callback);
        },
        destroy: teardown,
    });

    mountedControllers.set(rootEl, controller);
    return controller;
}

export function unmountNegotiationWorkspace(rootEl) {
    const controller = mountedControllers.get(rootEl);
    if (!controller) return false;
    controller.destroy();
    return true;
}

export function bootNegotiationWorkspaces(scope = document) {
    if (!globalSwapBound && typeof document !== 'undefined') {
        globalSwapBound = true;
        document.addEventListener('adasi:server-tabs:before-swap', (event) => {
            const container = event?.detail?.container || event?.target || document;
            container.querySelectorAll?.('[data-negotiation-workspace]')?.forEach((el) => {
                unmountNegotiationWorkspace(el);
            });
        });
    }

    const roots = Array.from(scope?.querySelectorAll?.('[data-negotiation-workspace]') ?? []);
    return roots.map((el) => mountNegotiationWorkspace(el)).filter(Boolean);
}

if (typeof window !== 'undefined') {
    window.AdasiNegotiationWorkspace = Object.freeze({
        mount: mountNegotiationWorkspace,
        unmount: unmountNegotiationWorkspace,
        boot: bootNegotiationWorkspaces,
        mountComposer: mountNegotiationComposer,
        getController: (rootEl) => mountedControllers.get(rootEl) ?? null,
        getOfferVersion: (rootEl) => mountedControllers.get(rootEl)?.getOfferVersion?.() ?? null,
    });
}
