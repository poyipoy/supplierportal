@auth
    @if((auth()->user()->isPurchasing() || \App\Support\PortalContext::isImport(auth()->user())) && app(\App\Services\MenuAccess\MenuAccessService::class)->canAccessRoute(auth()->user(), auth()->user()->role . '.conversations.index'))
        <div id="chatDrawerScrim" class="chat-drawer-scrim" data-chat-drawer-close hidden></div>
        <aside class="chat-drawer" tabindex="-1" id="chatDrawer" role="dialog" aria-modal="true" aria-labelledby="chatDrawerTitle" hidden>
            <div class="offcanvas-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:bg-surface tw:px-4 tw:py-3">
                <div class="tw:flex tw:flex-1 tw:min-w-0 tw:items-center tw:gap-2.5">
                    <button type="button" class="ui-focus-ring tw:inline-flex tw:h-8 tw:w-8 tw:shrink-0 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hidden" id="chatDrawerBack" title="{{ __('common.chat.back') }}" aria-label="{{ __('common.chat.back_lower') }}">
                        <x-ui.icon name="arrow-left" />
                    </button>
                    <span id="chatDrawerAvatar" class="tw:hidden tw:shrink-0"></span>
                    <div class="tw:flex-1 tw:min-w-0 tw:overflow-hidden">
                        <h2 class="offcanvas-title tw:m-0 tw:truncate tw:text-ui-base tw:font-semibold tw:text-on-surface" id="chatDrawerTitle">{{ __('common.chat.title') }}</h2>
                        <span class="tw:block tw:truncate tw:text-ui-xs tw:text-on-surface-variant" id="chatDrawerSubtitle">{{ __('common.chat.list') }}</span>
                    </div>
                </div>
                <div class="tw:flex tw:shrink-0 tw:items-center tw:gap-2 tw:ms-auto">
                    <div class="tw:hidden tw:items-center tw:shrink-0" id="chatDrawerMuteContainer">
                        <button type="button"
                            class="ui-focus-ring ui-motion tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hover:text-on-surface"
                            id="chatDrawerMuteToggle"
                            aria-pressed="false"
                            title="{{ __('common.chat.mute_help') }}"
                            aria-label="{{ __('common.chat.mute') }}">
                            <span class="chat-drawer-mute-icon-unmuted tw:inline-flex">
                                <x-ui.icon name="bell" />
                            </span>
                            <span class="chat-drawer-mute-icon-muted tw:hidden">
                                <x-ui.icon name="bell-off" />
                            </span>
                            <span class="tw:sr-only" id="chatDrawerMuteSrLabel">{{ __('common.chat.mute') }}</span>
                        </button>
                    </div>
                    <button type="button"
                        class="ui-focus-ring ui-motion tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hover:text-on-surface"
                        data-chat-drawer-close
                        title="{{ __('common.actions.close') }}"
                        aria-label="{{ __('common.actions.close') }}">
                        <x-ui.icon name="x" />
                    </button>
                </div>
            </div>

            <div class="offcanvas-body">
                <div class="chat-drawer-pane" id="chatDrawerListPane">
                    <div class="tw:border-b tw:border-outline-variant tw:bg-surface tw:p-3">
                        <div class="tw:relative">
                            <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-2.5 tw:pointer-events-none tw:text-on-surface-variant"><x-ui.icon name="search" /></div>
                            <input type="search" class="tw:h-9 tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:pl-8 tw:pr-3 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary" id="chatDrawerSearch" placeholder="{{ __('common.chat.search') }}">
                        </div>
                    </div>
                    <div class="chat-thread-list" id="chatDrawerList">
                        <x-ui.inline-loader :label="__('common.chat.loading')" class="tw:py-8" />
                    </div>
                </div>

                <div class="chat-drawer-pane tw:hidden" id="chatDrawerConversationPane">
                    <div class="chat-context-panel tw:border-b tw:border-outline-variant tw:bg-surface tw:p-3 tw:hidden" id="chatDrawerContext"></div>
                    <div class="chat-action-panel tw:border-b tw:border-outline-variant tw:bg-surface-low tw:p-2 tw:hidden" id="chatDrawerActions"></div>
                    <div class="chat-message-list tw:p-3" id="chatDrawerMessages"></div>
                    <div class="tw:bg-surface">
                        @if(\App\Support\Negotiation\NegotiationFeatures::workspaceEnabled())
                            <div data-negotiation-drawer id="chatDrawerNegotiationComposer"></div>
                        @endif
                        <form id="chatDrawerForm" class="tw:border-t tw:border-outline-variant tw:p-3" data-managed-submit @if(\App\Support\Negotiation\NegotiationFeatures::workspaceEnabled()) hidden @endif>
                            <div class="chat-composer-tools tw:flex tw:items-center tw:justify-between tw:gap-2 tw:mb-2">
                                <div class="dropdown tw:hidden" id="chatDrawerTemplates">
                                    <button class="ui-focus-ring tw:inline-flex tw:h-7 tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-low" type="button" data-ui-dropdown-trigger popovertarget="chatDrawerTemplateMenu" aria-controls="chatDrawerTemplateMenu" aria-expanded="false">
                                        <x-ui.icon name="zap" /> {{ __('common.chat.template') }}
                                    </button>
                                    <div class="dropdown-menu tw:p-2 chat-template-menu" id="chatDrawerTemplateMenu" popover="auto" data-ui-dropdown-menu></div>
                                </div>
                                <div class="tw:flex-1 tw:text-end tw:text-ui-xs tw:text-on-surface-variant tw:hidden" id="chatDrawerAttachmentList"></div>
                            </div>
                            <div class="tw:flex tw:gap-2 tw:items-end">
                                <textarea class="tw:flex-1 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3 tw:py-2 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary tw:resize-none" id="chatDrawerInput" rows="2" maxlength="2000" placeholder="{{ __('common.chat.type') }}" aria-label="{{ __('common.fields.message') }}" aria-describedby="chatDrawerSendStatus"></textarea>
                                <label class="ui-focus-ring tw:inline-flex tw:h-10 tw:w-10 tw:shrink-0 tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:mb-0" for="chatDrawerAttachments" title="{{ __('common.upload.attach') }}" aria-label="{{ __('common.upload.attach') }}">
                                    <x-ui.icon name="paperclip" />
                                </label>
                                <input type="file" class="tw:hidden" id="chatDrawerAttachments" name="attachments[]" multiple accept=".jpg,.jpeg,.png,.pdf,.xlsx,.xls,.doc,.docx">
                                <button type="submit" class="ui-focus-ring tw:inline-flex tw:h-10 tw:w-10 tw:shrink-0 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border-0 tw:bg-primary tw:text-primary-foreground tw:hover:brightness-95" id="chatDrawerSend" aria-label="{{ __('common.chat.send') }}">
                                    <x-ui.icon name="send" />
                                </button>
                            </div>
                            <div class="tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('common.chat.enter_send') }}</div>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <p class="tw:my-0 tw:text-ui-sm tw:text-error" role="status" data-chat-send-status id="chatDrawerSendStatus"></p>
                                <x-ui.button type="button" variant="outline" size="sm" data-chat-send-retry hidden id="chatDrawerSendRetry">{{ __('common.chat.send_again') }}</x-ui.button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </aside>

        @php
            $drawerComposerLabels = collect(__('negotiation_workspace.composer'))
                ->when(auth()->user()->isSupplier(), fn ($labels) => $labels->except(['internal_option', 'internal_banner', 'save_internal', 'placeholder_internal']))
                ->mapWithKeys(fn ($value, $key) => [\Illuminate\Support\Str::camel($key) => $value])->all();
        @endphp
        @push('scripts')
            <script>
                (() => {
                    const drawerEl = document.getElementById('chatDrawer');
                    if (!drawerEl) return;

                    const config = {
                        myId: {{ auth()->id() }},
                        negotiationWorkspace: @json(\App\Support\Negotiation\NegotiationFeatures::workspaceEnabled()),
                        role: @json(auth()->user()->role),
                        composerLabels: @json($drawerComposerLabels),
                        csrf: '{{ csrf_token() }}',
                        indexUrl: '{{ route('conversations.drawer.index') }}',
                        showUrlTemplate: '{{ route('conversations.drawer.show', ['id' => '__ID__']) }}',
                        storeUrlTemplate: '{{ route('conversations.messages.store', ['id' => '__ID__']) }}',
                        quickActionUrlTemplate: '{{ route('conversations.quick-action', ['id' => '__ID__']) }}',
                        latestUrlTemplate: '{{ route('conversations.messages.latest', ['id' => '__ID__']) }}',
                        olderUrlTemplate: '{{ route('conversations.messages.older', ['id' => '__ID__']) }}',
                        muteUrlTemplate: '{{ route('conversations.mute', ['id' => '__ID__']) }}',
                    };

                    const scrimEl = document.getElementById('chatDrawerScrim');
                    const backButton = document.getElementById('chatDrawerBack');
                    const titleEl = document.getElementById('chatDrawerTitle');
                    const subtitleEl = document.getElementById('chatDrawerSubtitle');
                    const muteContainer = document.getElementById('chatDrawerMuteContainer');
                    const muteToggle = document.getElementById('chatDrawerMuteToggle');
                    const muteIconUnmuted = muteToggle ? muteToggle.querySelector('.chat-drawer-mute-icon-unmuted') : null;
                    const muteIconMuted = muteToggle ? muteToggle.querySelector('.chat-drawer-mute-icon-muted') : null;
                    const muteSrLabel = document.getElementById('chatDrawerMuteSrLabel');
                    let activeConversationMuted = false;
                    const listPane = document.getElementById('chatDrawerListPane');
                    const conversationPane = document.getElementById('chatDrawerConversationPane');
                    const listEl = document.getElementById('chatDrawerList');
                    const searchEl = document.getElementById('chatDrawerSearch');
                    const contextEl = document.getElementById('chatDrawerContext');
                    const actionsEl = document.getElementById('chatDrawerActions');
                    const templatesEl = document.getElementById('chatDrawerTemplates');
                    const templateMenuEl = document.getElementById('chatDrawerTemplateMenu');
                    const messagesEl = document.getElementById('chatDrawerMessages');
                    const formEl = document.getElementById('chatDrawerForm');
                    const inputEl = document.getElementById('chatDrawerInput');
                    const attachmentInput = document.getElementById('chatDrawerAttachments');
                    const attachmentListEl = document.getElementById('chatDrawerAttachmentList');
                    const sendButton = document.getElementById('chatDrawerSend');
                    const sendStatus = document.getElementById('chatDrawerSendStatus');
                    const sendRetry = document.getElementById('chatDrawerSendRetry');
                    const drawer = (() => {
                        let opener = null;
                        const isOpen = () => !drawerEl.hidden;
                        const closeTemplatePopover = () => {
                            if (templateMenuEl?.matches?.(':popover-open') && typeof templateMenuEl.hidePopover === 'function') {
                                try { templateMenuEl.hidePopover(); } catch {}
                            }
                        };
                        const show = () => {
                            if (isOpen()) return;
                            opener = document.activeElement instanceof Element ? document.activeElement : null;
                            window.AdasiDismissDropdowns?.();
                            window.AdasiCalendar?.closeActive?.();
                            if (scrimEl) scrimEl.hidden = false;
                            drawerEl.hidden = false;
                            drawerEl.classList.add('show');
                            window.AdasiOverlayModality?.acquire?.(drawerEl, { triggerEl: opener });
                            requestAnimationFrame(() => {
                                const target = (!conversationPane.classList.contains('tw:hidden') ? inputEl : searchEl)
                                    || drawerEl.querySelector('[data-chat-drawer-close]');
                                target?.focus?.({ preventScroll: true });
                            });
                        };
                        const hide = () => {
                            if (!isOpen()) return;
                            closeTemplatePopover();
                            drawerEl.classList.remove('show');
                            drawerEl.hidden = true;
                            if (scrimEl) scrimEl.hidden = true;
                            window.AdasiOverlayModality?.release?.(drawerEl, { restoreFocus: false });
                            if (opener && opener.isConnected) {
                                opener.focus?.({ preventScroll: true });
                            }
                            opener = null;
                            drawerEl.dispatchEvent(new CustomEvent('adasi:drawer-hidden', { bubbles: true }));
                        };

                        drawerEl.addEventListener('click', (event) => {
                            if (event.target.closest?.('[data-chat-drawer-close]')) {
                                hide();
                            }
                        });
                        scrimEl?.addEventListener('click', hide);
                        drawerEl.addEventListener('keydown', (event) => {
                            if (!isOpen()) return;
                            if (event.key === 'Escape') {
                                if (templateMenuEl?.matches?.(':popover-open')) return;
                                event.preventDefault();
                                hide();
                                return;
                            }
                            if (event.key === 'Tab') {
                                const focusables = [...drawerEl.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])')]
                                    .filter((el) => !el.hidden && !el.closest('.tw\\:hidden, [hidden]'));
                                if (!focusables.length) return;
                                const first = focusables[0];
                                const last = focusables[focusables.length - 1];
                                if (event.shiftKey && (document.activeElement === first || document.activeElement === drawerEl)) {
                                    event.preventDefault();
                                    last.focus();
                                } else if (!event.shiftKey && document.activeElement === last) {
                                    event.preventDefault();
                                    first.focus();
                                }
                            }
                        });
                        window.addEventListener('adasi:dismiss-overlays', () => {
                            if (isOpen()) hide();
                        });

                        return { show, hide };
                    })();
                    const sendButtonDefaultHtml = sendButton.innerHTML;
                    const sendButtonDefaultDisabled = sendButton.disabled;

                    let conversations = [];
                    let activeConversationId = null;
                    let lastMessageId = 0;
                    let oldestMessageId = 0;
                    let pollTimer = null;
                    let negotiationDrawer = null;
                    let workspaceUrl = null;
                    let searchTimer = null;
                    let isSending = false;
                    let activeOpenerButton = null;

                    const failedSends = new Map();
                    const drafts = {};
                    const getDraftKey = (conversationId) => `adasi_chat_draft_${config.myId}_${conversationId}`;

                    const getDraft = (conversationId) => {
                        if (!conversationId) return '';
                        try {
                            const stored = sessionStorage.getItem(getDraftKey(conversationId));
                            return stored !== null ? stored : (drafts[conversationId] || '');
                        } catch {
                            return drafts[conversationId] || '';
                        }
                    };

                    const saveDraft = (conversationId, text) => {
                        if (!conversationId) return;
                        const content = text ?? '';
                        if (content.trim() === '') {
                            clearDraft(conversationId);
                            return;
                        }
                        drafts[conversationId] = content;
                        try {
                            sessionStorage.setItem(getDraftKey(conversationId), content);
                        } catch {}
                    };

                    const clearDraft = (conversationId) => {
                        if (!conversationId) return;
                        delete drafts[conversationId];
                        try {
                            sessionStorage.removeItem(getDraftKey(conversationId));
                        } catch {}
                    };

                    async function readChatMutation(response, fallback) {
                        if (!response.ok) {
                            const payload = await response.json().catch(() => null);
                            const errors = Object.values(payload?.errors ?? {}).flat().filter((error) => typeof error === 'string');
                            const reason = errors.join(' ') || (typeof payload?.message === 'string' ? payload.message : '');
                            throw new Error(response.status < 500 && reason ? reason : fallback);
                        }
                        const data = await response.json().catch(() => null);
                        if (data?.success !== true || !data.message?.id) throw new Error(fallback);
                        return data;
                    }

                    const renderSendFailure = () => {
                        const failure = failedSends.get(activeConversationId);
                        sendStatus.textContent = failure ? [@js(__('common.chat.not_sent')), failure.reason].filter(Boolean).join('. ') : '';
                        sendRetry.hidden = !failure;
                        sendRetry.disabled = isSending;
                    };

                    const setSendButtonLoading = (loading) => {
                        sendButton.disabled = loading || sendButtonDefaultDisabled;
                        inputEl.readOnly = loading;
                        attachmentInput.disabled = loading;

                        if (loading) {
                            sendButton.setAttribute('aria-busy', 'true');
                            sendButton.innerHTML = '<span class="ui-spinner" aria-hidden="true"></span><span class="tw:sr-only">{{ __('common.chat.sending') }}</span>';
                            return;
                        }

                        sendButton.removeAttribute('aria-busy');
                        sendButton.innerHTML = sendButtonDefaultHtml;
                    };

                    const buildUrl = (template, id) => template.replace('__ID__', id);
                    const escapeHtml = (value) => String(value ?? '')
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#039;');

                    const chipClass = (source = '') => {
                        const value = String(source).toLowerCase();
                        const base = 'tw:inline-flex tw:items-center tw:rounded-ui-xs tw:border tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-semibold';

                        if (value.includes('danger')) return `${base} tw:border-error/40 tw:bg-error-container tw:text-error-container-foreground`;
                        if (value.includes('warning')) return `${base} tw:border-warning/40 tw:bg-warning-container tw:text-warning-container-foreground`;
                        if (value.includes('success')) return `${base} tw:border-success/40 tw:bg-success-container tw:text-success-container-foreground`;
                        if (value.includes('primary')) return `${base} tw:border-primary/40 tw:bg-primary-container tw:text-primary-container-foreground`;

                        return `${base} tw:border-outline-variant tw:bg-surface-container tw:text-on-surface-variant`;
                    };

                    const actionClass = (variant = '') => {
                        const value = String(variant).toLowerCase();
                        const base = 'ui-focus-ring tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:items-center tw:justify-center tw:whitespace-nowrap tw:rounded-ui-sm tw:border tw:px-2.5 tw:py-1 tw:text-ui-xs tw:font-semibold tw:no-underline';

                        if (value.includes('danger')) return `${base} tw:border-error tw:bg-transparent tw:text-error tw:hover:bg-error-container`;
                        if (value.includes('warning')) return `${base} tw:border-warning tw:bg-warning-container tw:text-warning-container-foreground tw:hover:brightness-95`;
                        if (value.includes('success')) return `${base} tw:border-transparent tw:bg-success tw:text-success-foreground tw:hover:brightness-95`;

                        return `${base} tw:border-outline tw:bg-transparent tw:text-on-surface tw:hover:bg-surface-container`;
                    };

                    const safeAvatarUrl = (raw) => {
                        if (typeof raw !== 'string' || raw.trim() === '') return '';
                        try {
                            const parsed = new URL(raw, window.location.origin);
                            if (
                                parsed.origin === window.location.origin
                                && ['http:', 'https:'].includes(parsed.protocol)
                                && /(?:^|\/)(?:profile\/avatar|users\/[^/]+\/avatar)$/.test(parsed.pathname)
                            ) {
                                return parsed.pathname + parsed.search;
                            }
                        } catch {}
                        return '';
                    };

                    const avatarHtml = (name, rawUrl, sizeClass = 'tw:h-8 tw:w-8 tw:text-ui-xs') => {
                        const url = safeAvatarUrl(rawUrl);
                        const initials = String(name || '').trim().split(/\s+/).filter(Boolean).slice(0, 2)
                            .map((part) => part.charAt(0).toUpperCase()).join('') || '?';
                        const inner = url
                            ? `<img src="${escapeHtml(url)}" alt="" loading="lazy" decoding="async" class="tw:h-full tw:w-full tw:object-cover">`
                            : `<span aria-hidden="true">${escapeHtml(initials)}</span>`;
                        return `<span aria-hidden="true" class="tw:inline-flex tw:shrink-0 tw:items-center tw:justify-center tw:overflow-hidden tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-secondary-container tw:font-semibold tw:text-secondary-container-foreground ${sizeClass}">${inner}</span>`;
                    };

                    const chatBusinessTz = @js(\App\Support\BusinessTime::tz());

                    const resolveChatTimezone = () => {
                        const configured = window.AdasiPreferences?.regional?.timezone;
                        if (typeof configured === 'string' && configured !== '' && configured !== 'system') {
                            try {
                                new Intl.DateTimeFormat('en-GB', { timeZone: configured });
                                return configured;
                            } catch {}
                        }
                        return chatBusinessTz;
                    };

                    const formatChatFallback = (date) => {
                        const localeTag = window.AdasiI18n.locale === 'id' ? 'id-ID' : 'en-GB';
                        const timeZone = resolveChatTimezone();
                        const dateFmt = window.AdasiPreferences?.regional?.date_format;
                        const formatted = new Intl.DateTimeFormat('en-GB', {
                            timeZone,
                            calendar: 'gregory',
                            numberingSystem: 'latn',
                            year: 'numeric',
                            month: '2-digit',
                            day: '2-digit',
                            hour: '2-digit',
                            minute: '2-digit',
                            second: '2-digit',
                            hourCycle: 'h23',
                        }).formatToParts(date);
                        const part = (type) => formatted.find((item) => item.type === type)?.value || '';
                        const yyyy = part('year');
                        const mm = part('month');
                        const dd = part('day');
                        const monthIndex = Number(mm);
                        const hourNum = Number(part('hour')) % 24;
                        const minStr = part('minute').padStart(2, '0');
                        const secNum = Number(part('second'));
                        const dateKey = `${yyyy}-${mm}-${dd}`;
                        const registryMonths = window.AdasiPreferences?.regionalRegistry?.months;
                        const monthShort = window.AdasiI18n.locale !== 'id'
                            ? (Array.isArray(registryMonths) && typeof registryMonths[monthIndex - 1] === 'string'
                                ? registryMonths[monthIndex - 1]
                                : ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][monthIndex - 1])
                            : new Intl.DateTimeFormat(localeTag, { timeZone: 'UTC', month: 'short' })
                                .format(new Date(Date.UTC(2000, monthIndex - 1, 1)));
                        const formattedDate = dateFmt === 'dmy'
                            ? `${dd}/${mm}/${yyyy}`
                            : (dateFmt === 'iso'
                                ? dateKey
                                : `${dd} ${monthShort} ${yyyy}`);
                        const longWeekday = new Intl.DateTimeFormat(localeTag, { timeZone, weekday: 'long' }).format(date);
                        const shortWeekday = new Intl.DateTimeFormat(localeTag, { timeZone, weekday: 'short' }).format(date);
                        const formattedClock = window.AdasiPreferences?.regional?.time_format === '12h'
                            ? `${hourNum % 12 || 12}:${minStr} ${hourNum < 12 ? 'AM' : 'PM'}`
                            : `${String(hourNum).padStart(2, '0')}:${minStr}`;
                        const dateLabel = `${longWeekday}, ${formattedDate}`;
                        let zoneLabel = @js(\App\Support\BusinessTime::label());
                        if (timeZone !== chatBusinessTz) {
                            const wall = Date.UTC(Number(yyyy), monthIndex - 1, Number(dd), hourNum, Number(minStr), secNum);
                            const offset = Math.round((wall - Math.floor(date.getTime() / 1000) * 1000) / 60000);
                            const absolute = Math.abs(offset);
                            zoneLabel = `UTC${offset < 0 ? '-' : '+'}${String(Math.floor(absolute / 60)).padStart(2, '0')}:${String(absolute % 60).padStart(2, '0')}`;
                        }
                        return { dateKey, dateLabel, time: `${shortWeekday}, ${formattedDate}, ${formattedClock} ${zoneLabel}` };
                    };

                    const normalizeMessage = (message) => {
                        const hasBusinessDate = /^\d{4}-\d{2}-\d{2}$/.test(message.business_date || '');
                        const hasDateLabel = Boolean(message.business_date_label);
                        const hasTime = Boolean(message.time);
                        let fallback = null;
                        if (!hasBusinessDate || !hasDateLabel || !hasTime) {
                            const createdAt = message.created_at ? new Date(message.created_at) : new Date();
                            fallback = formatChatFallback(Number.isNaN(createdAt.getTime()) ? new Date() : createdAt);
                        }
                        const senderName = message.sender_name || (message.sender ? message.sender.name : @js(__('common.user')));

                        return {
                            id: Number(message.id),
                            senderName,
                            senderAvatarUrl: message.sender?.avatar_url || message.sender_avatar_url || null,
                            type: message.type || 'text',
                            body: message.body || '',
                            isMe: Boolean(message.is_me),
                            createdAtIso: message.created_at || '',
                            businessDate: hasBusinessDate ? message.business_date : fallback.dateKey,
                            businessDateLabel: hasDateLabel ? message.business_date_label : fallback.dateLabel,
                            time: hasTime ? message.time : fallback.time,
                        };
                    };

                    const ensureDateGroup = (dateKey, dateLabel) => {
                        const existingGroups = Array.from(messagesEl.querySelectorAll('.chat-date-group[data-chat-date]'));
                        const match = existingGroups.find((node) => node.dataset.chatDate === dateKey);
                        if (match) return match;

                        const group = document.createElement('div');
                        group.className = 'chat-date-group';
                        group.dataset.chatDate = dateKey;
                        group.setAttribute('role', 'group');
                        group.setAttribute('aria-label', dateLabel);

                        const divider = document.createElement('div');
                        divider.className = 'chat-date-divider';

                        const labelEl = document.createElement('time');
                        labelEl.setAttribute('datetime', dateKey);
                        labelEl.textContent = dateLabel;
                        divider.append(labelEl);

                        const list = document.createElement('div');
                        list.className = 'chat-date-group__messages';

                        group.append(divider, list);

                        const nextGroup = existingGroups.find((node) => node.dataset.chatDate > dateKey);
                        messagesEl.insertBefore(group, nextGroup || null);
                        return group;
                    };

                    const updateMuteUI = (isMuted) => {
                        activeConversationMuted = isMuted;
                        if (!muteToggle) return;
                        muteToggle.setAttribute('aria-pressed', isMuted ? 'true' : 'false');
                        if (isMuted) {
                            muteToggle.setAttribute('aria-label', @js(__('common.chat.unmute')));
                            muteToggle.setAttribute('title', @js(__('common.chat.currently_muted')));
                            if (muteSrLabel) muteSrLabel.textContent = @js(__('common.chat.unmute'));
                            if (muteIconUnmuted) {
                                muteIconUnmuted.classList.add('tw:hidden');
                                muteIconUnmuted.classList.remove('tw:inline-flex');
                            }
                            if (muteIconMuted) {
                                muteIconMuted.classList.remove('tw:hidden');
                                muteIconMuted.classList.add('tw:inline-flex');
                            }
                            muteToggle.classList.add('tw:bg-surface-container', 'tw:text-on-surface');
                            muteToggle.classList.remove('tw:bg-transparent', 'tw:text-on-surface-variant');
                        } else {
                            muteToggle.setAttribute('aria-label', @js(__('common.chat.mute')));
                            muteToggle.setAttribute('title', @js(__('common.chat.mute_help')));
                            if (muteSrLabel) muteSrLabel.textContent = @js(__('common.chat.mute'));
                            if (muteIconUnmuted) {
                                muteIconUnmuted.classList.remove('tw:hidden');
                                muteIconUnmuted.classList.add('tw:inline-flex');
                            }
                            if (muteIconMuted) {
                                muteIconMuted.classList.add('tw:hidden');
                                muteIconMuted.classList.remove('tw:inline-flex');
                            }
                            muteToggle.classList.remove('tw:bg-surface-container', 'tw:text-on-surface');
                            muteToggle.classList.add('tw:bg-transparent', 'tw:text-on-surface-variant');
                        }
                    };

                    const setListMode = () => {
                        negotiationDrawer?.pause();
                        if (activeConversationId) {
                            saveDraft(activeConversationId, inputEl.value);
                        }
                        activeConversationId = null;
                        lastMessageId = 0;
                        clearInterval(pollTimer);
                        inputEl.value = '';
                        clearAttachments();
                        renderSendFailure();
                        backButton.classList.add('tw:hidden');
                        const drawerAvatarEl = document.getElementById('chatDrawerAvatar');
                        if (drawerAvatarEl) {
                            drawerAvatarEl.classList.add('tw:hidden');
                            drawerAvatarEl.replaceChildren();
                        }
                        titleEl.textContent = @js(__('common.chat.title'));
                        subtitleEl.textContent = @js(__('common.chat.list'));
                        if (muteContainer) {
                            muteContainer.classList.add('tw:hidden');
                            muteContainer.classList.remove('tw:flex');
                        }
                        listPane.classList.remove('tw:hidden');
                        conversationPane.classList.add('tw:hidden');
                        contextEl.classList.add('tw:hidden');
                        actionsEl.classList.add('tw:hidden');
                        templatesEl.classList.add('tw:hidden');
                        templateMenuEl.replaceChildren();
                    };

                    const setConversationMode = (conversation) => {
                        backButton.classList.remove('tw:hidden');
                        const drawerAvatarEl = document.getElementById('chatDrawerAvatar');
                        if (drawerAvatarEl) {
                            drawerAvatarEl.innerHTML = avatarHtml(conversation.partner_name || @js(__('common.chat.short')), conversation.partner_avatar_url, 'tw:h-8 tw:w-8 tw:text-ui-xs');
                            drawerAvatarEl.classList.remove('tw:hidden');
                        }
                        titleEl.textContent = conversation.partner_name || @js(__('common.chat.short'));
                        subtitleEl.textContent = `${conversation.context_label || '-'} · ${conversation.partner_role || ''}`;
                        if (muteContainer) {
                            muteContainer.classList.remove('tw:hidden');
                            muteContainer.classList.add('tw:flex');
                            updateMuteUI(Boolean(conversation.muted));
                        }
                        listPane.classList.add('tw:hidden');
                        conversationPane.classList.remove('tw:hidden');
                    };

                    const renderList = () => {
                        const keyword = searchEl.value.trim().toLowerCase();
                        const filtered = conversations.filter((conversation) => {
                            const haystack = [
                                conversation.partner_name,
                                conversation.context_label,
                                conversation.latest_preview
                            ].join(' ').toLowerCase();
                            return haystack.includes(keyword);
                        });

                        if (filtered.length === 0) {
                            listEl.innerHTML = `
                                <div class="tw:text-center tw:text-on-surface-variant tw:py-12 tw:px-4">
                                    <x-ui.icon name="message-square-text" size="lg" />
                                    <div class="tw:font-semibold tw:mt-2">{{ __('common.chat.empty_chats') }}</div>
                                    <div class="tw:text-ui-xs">{{ __('common.chat.empty') }}</div>
                                </div>
                            `;
                            return;
                        }

                        listEl.innerHTML = filtered.map((conversation) => `
                            <button type="button" class="chat-thread-button" data-chat-conversation-id="${conversation.id}">
                                <div class="tw:flex tw:items-start tw:gap-2.5">
                                    ${avatarHtml(conversation.partner_name, conversation.partner_avatar_url, 'tw:h-8 tw:w-8 tw:text-ui-xs tw:mt-0.5')}
                                    <div class="tw:min-w-0 tw:flex-1">
                                        <div class="tw:flex tw:justify-between tw:gap-2 tw:mb-1">
                                            <div class="tw:font-semibold tw:truncate tw:flex tw:items-center tw:gap-1.5">
                                                <span>${escapeHtml(conversation.partner_name)}</span>
                                                ${conversation.muted ? `<span class="tw:inline-flex tw:items-center tw:text-on-surface-variant" title="${escapeHtml(window.AdasiI18n.t('js.chat.muted_help'))}"><x-ui.icon name="bell-off" size="xs" /></span>` : ''}
                                            </div>
                                            ${conversation.unread_count > 0 ? `<span class="tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:bg-error tw:px-1.5 tw:text-ui-xs tw:font-semibold tw:text-error-foreground">${conversation.unread_count}</span>` : ''}
                                        </div>
                                        <div class="tw:flex tw:items-center tw:gap-2 tw:mb-1">
                                            <span class="${chipClass(conversation.context_type === 'PR' ? 'primary' : 'success')}">${escapeHtml(conversation.context_type)}</span>
                                            <small class="tw:text-on-surface-variant tw:truncate">${escapeHtml(conversation.context_label)}</small>
                                        </div>
                                        <div class="tw:flex tw:flex-wrap tw:gap-1 tw:mb-1">
                                            <span class="${chipClass(conversation.status_badge_class)}">${escapeHtml(conversation.status_label || @js(__('common.chat.active')))}</span>
                                            ${conversation.sla ? `<span class="${chipClass(conversation.sla.class)}">${escapeHtml(conversation.sla.label || '')}</span>` : ''}
                                        </div>
                                        <div class="tw:text-ui-xs tw:text-on-surface-variant tw:truncate">${escapeHtml(conversation.latest_preview)}</div>
                                        ${conversation.latest_time_display
                                            ? `<div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-1.5 tw:text-ui-xs tw:text-on-surface-variant tw:mt-1 ui-tabular-nums">
                                                <time datetime="${escapeHtml(conversation.latest_at || '')}">${escapeHtml(conversation.latest_time_display)}</time>
                                                ${conversation.latest_time_relative ? `<span aria-hidden="true"> &middot; </span><span>${escapeHtml(conversation.latest_time_relative)}</span>` : ''}
                                            </div>`
                                            : (conversation.latest_time ? `<div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1 ui-tabular-nums">${escapeHtml(conversation.latest_time)}</div>` : '')}
                                    </div>
                                </div>
                            </button>
                        `).join('');
                    };

                    const renderInlineLoading = (target, label) => {
                        const inlineLoader = window.AdasiLoader?.createInlineLoader?.(label);
                        if (inlineLoader) {
                            target.replaceChildren(inlineLoader);
                            return;
                        }
                        target.innerHTML = '<div class="ui-inline-loading tw:py-8" role="status" aria-live="polite"><div class="ui-inline-loading__pill"><span class="ui-spinner" aria-hidden="true"></span><span class="ui-inline-loading__text"></span></div></div>';
                        target.querySelector('.ui-inline-loading__text').textContent = label;
                    };

                    const loadConversations = (query = searchEl.value.trim()) => {
                        renderInlineLoading(listEl, @js(__('common.chat.loading')));

                        const url = new URL(config.indexUrl, window.location.origin);
                        if (query) url.searchParams.set('q', query);

                        return fetch(url.toString(), { headers: { 'Accept': 'application/json' } })
                            .then((response) => {
                                if (!response.ok) throw new Error(@js(__('common.chat.load_list_failed')));
                                return response.json();
                            })
                            .then((data) => {
                                conversations = data.conversations || [];
                                renderList();
                            })
                            .catch(() => {
                                listEl.innerHTML = `
                                    <div class="ui-alert tw:m-3 tw:flex tw:items-start tw:gap-2.5 tw:rounded-ui-md tw:border tw:border-error/40 tw:bg-error-container tw:p-3 tw:text-ui-sm tw:text-error-container-foreground tw:text-pretty" role="alert">
                                        ${@json(\App\View\Components\Ui\Icon::html(new \Illuminate\View\ComponentAttributeBag(['name' => 'circle-x', 'size' => 'sm', 'class' => 'tw:mt-0.5 tw:shrink-0 tw:text-error'])))}
                                        <span class="tw:min-w-0 tw:flex-1">{{ __('common.chat.failed_list') }}</span>
                                    </div>
                                `;
                            });
                    };

                    const renderContext = (context) => {
                        if (!context) {
                            contextEl.classList.add('tw:hidden');
                            contextEl.replaceChildren();
                            return;
                        }

                        const fields = (context.fields || []).map((field) => `
                            <div class="chat-context-field">
                                <div class="tw:text-on-surface-variant">${escapeHtml(field.label)}</div>
                                <div class="tw:font-semibold tw:truncate">${escapeHtml(field.value)}</div>
                            </div>
                        `).join('');

                        contextEl.innerHTML = `
                            <div class="chat-context-compact tw:flex tw:justify-between tw:gap-2 tw:items-center">
                                <div class="tw:min-w-0">
                                    <div class="tw:flex tw:items-center tw:gap-2 tw:min-w-0">
                                        <span class="${chipClass(context.type === 'PO' ? 'success' : 'primary')}">${escapeHtml(context.type || 'DOC')}</span>
                                        <div class="tw:font-bold tw:truncate">${escapeHtml(context.title || '-')}</div>
                                    </div>
                                    <div class="tw:text-ui-xs tw:text-on-surface-variant tw:truncate tw:mt-1">${escapeHtml(context.subtitle || '')}</div>
                                </div>
                                <div class="tw:flex tw:gap-1 tw:shrink-0">
                                    <button type="button" class="ui-focus-ring tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:text-on-surface-variant tw:hover:bg-surface-container" data-chat-context-toggle title="{{ __('common.chat.toggle') }}" aria-label="{{ __('common.chat.toggle_context') }}">
                                        <x-ui.icon name="chevron-down" />
                                    </button>
                                    ${context.url ? `<a href="${escapeHtml(context.url)}" class="ui-focus-ring tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container" title="${escapeHtml(@js(__('common.accessibility.open_details')))}" aria-label="${escapeHtml(@js(__('common.accessibility.open_context')))}"><x-ui.icon name="external-link" /></a>` : ''}
                                </div>
                            </div>
                            <div class="chat-context-grid tw:hidden tw:mt-2" id="chatContextDetail">${fields}</div>
                        `;
                        contextEl.classList.remove('tw:hidden');
                    };

                    const renderActions = (actions) => {
                        if (config.negotiationWorkspace) {
                            actions = workspaceUrl ? [{ type: 'link', url: workspaceUrl, label: @js(__('negotiation.open_workspace')), variant: 'primary' }] : [];
                        }
                        if (!actions || actions.length === 0) {
                            actionsEl.classList.add('tw:hidden');
                            actionsEl.replaceChildren();
                            return;
                        }

                        actionsEl.innerHTML = actions.map((action) => {
                            if (action.type === 'link') {
                                return `<a href="${escapeHtml(action.url)}" class="${actionClass(action.variant)}">
                                    ${escapeHtml(action.label)}
                                </a>`;
                            }

                            return `<button type="button" class="${actionClass(action.variant)}" data-chat-action="${escapeHtml(action.key)}" data-chat-action-label="${escapeHtml(action.label)}" data-chat-action-note="${action.requires_note ? '1' : '0'}" data-chat-action-type="${escapeHtml(action.type || 'prompt')}" data-chat-offer-version="${escapeHtml(String(action.offer_version ?? ''))}">
                                ${escapeHtml(action.label)}
                            </button>`;
                        }).join('');
                        actionsEl.classList.remove('tw:hidden');
                    };

                    const renderTemplates = (templates) => {
                        if (!templates || templates.length === 0) {
                            templatesEl.classList.add('tw:hidden');
                            templateMenuEl.replaceChildren();
                            return;
                        }

                        templateMenuEl.innerHTML = templates.map((template) => `
                            <button type="button" class="dropdown-item tw:rounded-ui-sm tw:text-ui-xs tw:whitespace-normal" data-chat-template="${escapeHtml(template)}">
                                ${escapeHtml(template)}
                            </button>
                        `).join('');
                        templatesEl.classList.remove('tw:hidden');
                    };

                    const renderAttachmentList = () => {
                        const files = Array.from(attachmentInput.files || []);
                        if (files.length === 0) {
                            attachmentListEl.classList.add('tw:hidden');
                            attachmentListEl.replaceChildren();
                            return;
                        }

                        attachmentListEl.innerHTML = files.map((file) => `
                            <span class="ui-status-chip ui-status-chip--neutral tw:me-1 tw:mb-1">
                                <x-ui.icon name="paperclip" class="tw:me-1" />${escapeHtml(file.name)}
                            </span>
                        `).join('');
                        attachmentListEl.classList.remove('tw:hidden');
                    };

                    const clearAttachments = () => {
                        attachmentInput.value = '';
                        renderAttachmentList();
                    };

                    const restoreFailedAttachments = () => {
                        const failure = failedSends.get(activeConversationId);
                        if (!failure?.files.length) return;
                        const transfer = new DataTransfer();
                        failure.files.forEach((file) => transfer.items.add(file));
                        attachmentInput.files = transfer.files;
                        renderAttachmentList();
                    };

                    const readReceiptHtml = (message) => {
                        if (!message.is_me) return '';
                        const messageId = Number(message?.id);
                        if (!Number.isSafeInteger(messageId)) return '';

                        const read = Boolean(message.is_read);
                        const title = read
                            ? window.AdasiI18n.t(message.read_at_display ? 'js.chat.read_at' : 'js.chat.read', { time: message.read_at_display || '' })
                            : window.AdasiI18n.t('js.chat.sent_unread');

                        return `<span class="chat-read-receipt ${read ? 'is-read' : ''}" data-read-receipt-id="${messageId}" title="${escapeHtml(title)}">
                            <x-ui.icon name="check-check" />
                        </span>`;
                    };

                    const renderMessageAttachments = (attachments) => {
                        if (!attachments || attachments.length === 0) return '';

                        return `<div class="chat-attachment-stack tw:mt-2">
                            ${attachments.map((attachment) => `
                                <a href="${escapeHtml(attachment.url)}" data-pdf-preview class="chat-attachment-link">
                                    <x-ui.icon name="paperclip" class="tw:me-1" />
                                    <span class="tw:truncate">${escapeHtml(attachment.name)}</span>
                                </a>
                            `).join('')}
                        </div>`;
                    };

                    const updateReadReceipts = (receipts) => {
                        (receipts || []).forEach((receipt) => {
                            const receiptId = Number(receipt?.id);
                            if (!Number.isSafeInteger(receiptId)) return;
                            const receiptEl = messagesEl.querySelector(`[data-read-receipt-id="${receiptId}"]`);
                            if (!receiptEl) return;

                            receiptEl.classList.add('is-read');
                            receiptEl.setAttribute('title', window.AdasiI18n.t(
                                receipt.read_at_display ? 'js.chat.read_at' : 'js.chat.read',
                                { time: receipt.read_at_display || '' }
                            ));
                        });
                    };

                    const renderMessage = (message) => {
                        const normalized = normalizeMessage(message);
                        if (!Number.isSafeInteger(normalized.id) || messagesEl.querySelector(`[data-message-id="${normalized.id}"]`)) return;
                        const wrapperClass = normalized.isMe ? 'tw:justify-end' : 'tw:justify-start';
                        const alignClass = normalized.isMe ? 'tw:items-end' : 'tw:items-start';
                        const bubbleClass = normalized.isMe ? 'is-me' : 'is-partner';
                        const metaSideClass = normalized.isMe ? 'is-me tw:text-end' : 'is-partner tw:text-start';
                        const senderLabel = normalized.senderName;

                        const partnerAvatar = (!normalized.isMe && normalized.type !== 'system')
                            ? avatarHtml(senderLabel, normalized.senderAvatarUrl, 'tw:h-6 tw:w-6 tw:text-ui-xs tw:mt-0.5')
                            : '';

                        const html = `
                            <div class="chat-message-row ${normalized.isMe ? 'is-me' : 'is-partner'} ${wrapperClass} tw:gap-2 tw:items-start" data-message-id="${normalized.id}">
                                ${partnerAvatar}
                                <div class="chat-message-stack ${alignClass}">
                                    <div class="chat-message-bubble ${bubbleClass}">
                                        ${message.visibility === 'internal' ? `<div class="tw:text-ui-xs tw:font-semibold">${escapeHtml(@js(__('negotiation.internal_note')))}</div>` : ''}
                                        ${normalized.body ? `<div class="chat-message-text">${escapeHtml(normalized.body)}</div>` : ''}
                                        ${renderMessageAttachments(message.attachments)}
                                    </div>
                                    <div class="chat-message-meta ${metaSideClass}">
                                        ${normalized.isMe ? '' : `<span class="chat-message-meta__sender">${escapeHtml(senderLabel)}</span><span aria-hidden="true"> &middot; </span>`}
                                        <time class="chat-message-meta__time ui-tabular-nums" datetime="${escapeHtml(normalized.createdAtIso)}">${escapeHtml(normalized.time)}</time>
                                        ${readReceiptHtml(message)}
                                    </div>
                                </div>
                            </div>
                        `;

                        const group = ensureDateGroup(normalized.businessDate, normalized.businessDateLabel);
                        const list = group.querySelector('.chat-date-group__messages');
                        let nextMessage = null;
                        for (let row = list.lastElementChild; Number(row?.dataset.messageId) > normalized.id; row = row.previousElementSibling) {
                            nextMessage = row;
                        }
                        if (nextMessage) nextMessage.insertAdjacentHTML('beforebegin', html);
                        else list.insertAdjacentHTML('beforeend', html);
                    };

                    const scrollMessagesToBottom = () => {
                        messagesEl.scrollTop = messagesEl.scrollHeight;
                    };

                    // History loads 50 messages at a time; earlier pages are fetched
                    // by id (keyset) and inserted above, keeping the scroll position.
                    const olderControlHtml = () => `
                        <div class="tw:flex tw:justify-center tw:py-2" data-chat-older>
                            <button type="button" class="ui-focus-ring tw:inline-flex tw:h-7 tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-low" data-chat-load-older>
                                {{ __('common.chat.load_older') }}
                            </button>
                        </div>
                    `;

                    const loadOlderMessages = (button) => {
                        const conversationId = activeConversationId;
                        const control = button.closest('[data-chat-older]');
                        button.disabled = true;
                        fetch(`${buildUrl(config.olderUrlTemplate, conversationId)}?before=${oldestMessageId}`, {
                            headers: { 'Accept': 'application/json' }
                        })
                            .then((response) => {
                                if (!response.ok) throw new Error();
                                return response.json();
                            })
                            .then((data) => {
                                if (activeConversationId !== conversationId) return;
                                const previousHeight = messagesEl.scrollHeight;
                                data.messages.forEach((message) => renderMessage(message));
                                if (data.messages.length > 0) oldestMessageId = data.messages[0].id;
                                messagesEl.scrollTop += messagesEl.scrollHeight - previousHeight;
                                if (data.has_more) {
                                    button.disabled = false;
                                } else {
                                    control.remove();
                                }
                            })
                            .catch(() => {
                                button.disabled = false;
                                button.title = @js(__('common.chat.load_older_error'));
                            });
                    };

                    messagesEl.addEventListener('click', (event) => {
                        const button = event.target.closest('[data-chat-load-older]');
                        if (button && !button.disabled) loadOlderMessages(button);
                    });

                    const loadConversation = async (conversationId) => {
                        const nextConversationId = String(conversationId);
                        if (negotiationDrawer && negotiationDrawer.conversationId !== nextConversationId) {
                            if (negotiationDrawer.hasUnsavedDraft()) {
                                const result = await window.AdasiAlert.confirmDanger({ title: @js(__('negotiation.discard_drawer_draft')) });
                                if (!result.isConfirmed) return;
                                negotiationDrawer.discardDraft();
                            }
                            negotiationDrawer.destroy();
                            negotiationDrawer = null;
                        }
                        negotiationDrawer?.pause();
                        if (config.negotiationWorkspace) document.getElementById('chatDrawerNegotiationComposer').hidden = true;
                        const isSwitching = activeConversationId !== nextConversationId;

                        if (isSwitching) {
                            if (activeConversationId) {
                                saveDraft(activeConversationId, inputEl.value);
                            }
                            activeConversationId = nextConversationId;
                            inputEl.value = getDraft(activeConversationId);
                            clearAttachments();
                            restoreFailedAttachments();
                            renderSendFailure();
                        }
                        renderInlineLoading(messagesEl, @js(__('common.chat.messages_loading')));

                        return fetch(buildUrl(config.showUrlTemplate, conversationId), {
                            headers: { 'Accept': 'application/json' }
                        })
                            .then((response) => {
                                if (!response.ok) throw new Error(@js(__('common.chat.open_error')));
                                return response.json();
                            })
                            .then((data) => {
                                if (activeConversationId !== nextConversationId) {
                                    return;
                                }
                                setConversationMode(data.conversation);
                                formEl.hidden = config.negotiationWorkspace || data.can_message === false;
                                workspaceUrl = data.workspace_url;
                                renderContext(data.context);
                                renderActions(data.quick_actions);
                                renderTemplates(data.templates);
                                messagesEl.replaceChildren();
                                lastMessageId = 0;

                                if (!data.messages || data.messages.length === 0) {
                                    messagesEl.innerHTML = `
                                        <div class="tw:text-center tw:text-on-surface-variant tw:py-12" id="chatDrawerEmpty">
                                            <x-ui.icon name="message-circle-more" size="lg" />
                                            <div class="tw:font-semibold tw:mt-2">{{ __('common.chat.empty_messages') }}</div>
                                            <div class="tw:text-ui-xs">{{ __('common.chat.start') }}</div>
                                        </div>
                                    `;
                                } else {
                                    data.messages.forEach((message) => renderMessage(message));
                                    lastMessageId = data.messages.at(-1).id;
                                    oldestMessageId = data.messages[0].id;
                                    if (data.has_more_messages) {
                                        messagesEl.insertAdjacentHTML('afterbegin', olderControlHtml());
                                    }
                                    scrollMessagesToBottom();
                                }

                                if (config.negotiationWorkspace) {
                                    const mount = document.getElementById('chatDrawerNegotiationComposer');
                                    mount.hidden = false;
                                    const options = {
                                        conversationId: nextConversationId,
                                        latestUrl: buildUrl(config.latestUrlTemplate, nextConversationId),
                                        sendUrl: buildUrl(config.storeUrlTemplate, nextConversationId),
                                        userId: config.myId, role: config.role,
                                        partnerName: data.conversation.partner_name,
                                        canMessage: data.can_message !== false,
                                        canNoteInternal: data.can_note_internal === true,
                                        labels: config.composerLabels,
                                        latestMessageId: lastMessageId,
                                        onReadReceipts(receipts) {
                                            if (activeConversationId === nextConversationId) updateReadReceipts(receipts);
                                        },
                                        onMessage(message) {
                                            if (activeConversationId !== nextConversationId) return;
                                            document.getElementById('chatDrawerEmpty')?.remove();
                                            const nearBottom = messagesEl.scrollHeight - messagesEl.scrollTop - messagesEl.clientHeight < 72;
                                            renderMessage(message);
                                            lastMessageId = Math.max(lastMessageId, message.id);
                                            if (nearBottom) scrollMessagesToBottom();
                                            if (typeof updateBadges === 'function') updateBadges();
                                        },
                                    };
                                    if (negotiationDrawer && negotiationDrawer.canMessage === options.canMessage && negotiationDrawer.canNoteInternal === options.canNoteInternal) {
                                        negotiationDrawer.resume(lastMessageId);
                                        requestAnimationFrame(() => scrollMessagesToBottom());
                                        mount.querySelector('[data-neg-composer-input]')?.focus();
                                    } else {
                                        negotiationDrawer?.destroy();
                                        negotiationDrawer = null;
                                        const ready = window.AdasiNegotiationDrawerReady ?? new Promise(resolve => {
                                            document.addEventListener('adasi:negotiation-drawer-ready', () => resolve(window.AdasiNegotiationDrawerReady), { once: true });
                                        });
                                        ready.then(module => {
                                            if (!module || activeConversationId !== nextConversationId) return;
                                            negotiationDrawer = module.mountDrawer(mount, options);
                                            requestAnimationFrame(() => scrollMessagesToBottom());
                                            mount.querySelector('[data-neg-composer-input]')?.focus();
                                        }).catch(() => {
                                            if (activeConversationId === nextConversationId) mount.textContent = @js(__('common.chat.failed_details'));
                                        });
                                    }
                                } else {
                                    inputEl.focus();
                                    startPolling();
                                }
                                if (typeof updateBadges === 'function') updateBadges();
                            })
                            .catch(() => {
                                if (activeConversationId !== nextConversationId) {
                                    return;
                                }
                                messagesEl.innerHTML = `
                                    <div class="ui-alert tw:m-3 tw:flex tw:items-start tw:gap-2.5 tw:rounded-ui-md tw:border tw:border-error/40 tw:bg-error-container tw:p-3 tw:text-ui-sm tw:text-error-container-foreground tw:text-pretty" role="alert">
                                        ${@json(\App\View\Components\Ui\Icon::html(new \Illuminate\View\ComponentAttributeBag(['name' => 'circle-x', 'size' => 'sm', 'class' => 'tw:mt-0.5 tw:shrink-0 tw:text-error'])))}
                                        <span class="tw:min-w-0 tw:flex-1">{{ __('common.chat.failed_details') }}</span>
                                    </div>
                                `;
                            });
                    };

                    const appendLatestMessages = () => {
                        if (!activeConversationId || !drawerEl || drawerEl.hidden || document.hidden || window.AdasiSessionSync?.isSessionExpired?.()) return;
                        const currentPollingId = activeConversationId;

                        fetch(`${buildUrl(config.latestUrlTemplate, activeConversationId)}?after=${lastMessageId}`, {
                            headers: { 'Accept': 'application/json' }
                        })
                            .then((response) => {
                                if (response.status === 401 || response.status === 419) {
                                    window.AdasiSessionSync?.handlePollResponse?.(response);
                                    return null;
                                }
                                return response.ok ? response.json() : null;
                            })
                            .then((data) => {
                                if (!data || activeConversationId !== currentPollingId) return;
                                updateReadReceipts(data.read_receipts);
                                if (!data.messages || data.messages.length === 0) return;

                                const emptyState = document.getElementById('chatDrawerEmpty');
                                if (emptyState) emptyState.remove();

                                data.messages.forEach((message) => {
                                    renderMessage(message);
                                    lastMessageId = Math.max(lastMessageId, message.id);
                                });
                                scrollMessagesToBottom();
                                if (typeof updateBadges === 'function') updateBadges();
                            })
                            .catch(() => { /* The next poll retries from the same cursor. */ });
                    };

                    const startPolling = () => {
                        clearInterval(pollTimer);
                        pollTimer = setInterval(appendLatestMessages, 8000);
                    };

                    const openList = () => {
                        setListMode();
                        drawer.show();
                        loadConversations();
                    };

                    const openConversation = (conversationId) => {
                        drawer.show();
                        loadConversation(conversationId);
                    };

                    window.openChatDrawer = openList;
                    window.openChatConversation = openConversation;

                    const runQuickAction = (button) => {
                        if (config.negotiationWorkspace) return;
                        if (!activeConversationId || button.disabled) return;

                        const conversationId = activeConversationId;
                        const action = button.dataset.chatAction;
                        const label = button.dataset.chatActionLabel || @js(__('common.chat.action'));
                        const requiresNote = button.dataset.chatActionNote === '1';
                        const actionType = button.dataset.chatActionType || 'prompt';
                        const expected_offer_version = button.dataset.chatOfferVersion;

                        const execute = (note = '') => {
                            if (activeConversationId !== conversationId || button.disabled) return;
                            button.disabled = true;
                            const originalHtml = button.innerHTML;
                            button.innerHTML = `<span class="ui-spinner tw:mr-1.5" aria-hidden="true"></span>${escapeHtml(@js(__('datatables.processing')))}`;

                            return fetch(buildUrl(config.quickActionUrlTemplate, conversationId), {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                                },
                                body: JSON.stringify({ action, note, expected_offer_version })
                            })
                                .then((response) => readChatMutation(response, @js(__('common.chat.action_unavailable'))))
                                .then((data) => {
                                    if (activeConversationId !== conversationId) return;
                                    const emptyState = document.getElementById('chatDrawerEmpty');
                                    if (emptyState) emptyState.remove();

                                    if (data.message && !messagesEl.querySelector(`[data-message-id="${data.message.id}"]`)) {
                                        renderMessage(data.message);
                                        scrollMessagesToBottom();
                                    }

                                    renderContext(data.context);
                                    renderActions(data.quick_actions);
                                    loadConversations();
                                    if (typeof updateBadges === 'function') updateBadges();

                                    AdasiToast.show({
                                        type: 'success',
                                        title: @js(__('common.chat.success')),
                                        message: @js(__('common.chat.action_processed')).replace(':label', label),
                                        autoClose: 1400
                                    });
                                })
                                .catch((error) => {
                                    AdasiToast.show({
                                        type: 'error',
                                        title: @js(__('common.chat.action_failed')),
                                        message: error.message || @js(__('common.chat.action_unavailable')),
                                        autoClose: 4000
                                    });
                                })
                                .finally(() => {
                                    button.disabled = false;
                                    button.innerHTML = originalHtml;
                                });
                        };

                        if (requiresNote || actionType === 'prompt') {
                            AdasiAlert.prompt({
                                title: label,
                                inputLabel: requiresNote ? @js(__('common.chat.notes_required')) : @js(__('common.chat.additional_notes')),
                                placeholder: @js(__('common.chat.note_placeholder')),
                                maxLength: 1000,
                                required: requiresNote,
                                requiredMessage: @js(__('common.chat.notes_required_message')),
                                confirmText: window.AdasiI18n.t('js.actions.send'),
                                cancelText: window.AdasiI18n.t('js.actions.cancel')
                            }).then((result) => {
                                if (result.isConfirmed) {
                                    execute(String(result.value || '').trim());
                                }
                            });
                            return;
                        }

                        AdasiAlert.confirm({
                            title: label,
                            text: @js(__('common.chat.continue')),
                            confirmText: window.AdasiI18n.t('js.actions.continue'),
                            cancelText: window.AdasiI18n.t('js.actions.cancel')
                        }).then((result) => {
                            if (result.isConfirmed) {
                                execute();
                            }
                        });
                    };

                    document.addEventListener('click', (event) => {
                        const openListButton = event.target.closest('[data-chat-drawer]');
                        if (openListButton) {
                            event.preventDefault();
                            openList();
                            return;
                        }

                        const openConversationButton = event.target.closest('[data-open-chat-conversation]');
                        if (openConversationButton) {
                            event.preventDefault();
                            openConversation(openConversationButton.dataset.openChatConversation);
                            return;
                        }

                        const threadButton = event.target.closest('[data-chat-conversation-id]');
                        if (threadButton) {
                            openConversation(threadButton.dataset.chatConversationId);
                            return;
                        }

                        const contextToggle = event.target.closest('[data-chat-context-toggle]');
                        if (contextToggle) {
                            const detail = document.getElementById('chatContextDetail');
                            if (!detail) return;

                            detail.classList.toggle('tw:hidden');
                            const icon = contextToggle.querySelector('i');
                            if (icon) {
                                icon.classList.toggle('chevron-down', detail.classList.contains('tw:hidden'));
                                icon.classList.toggle('chevron-up', !detail.classList.contains('tw:hidden'));
                            }
                            return;
                        }

                        const templateButton = event.target.closest('[data-chat-template]');
                        if (templateButton) {
                            if (!templateMenuEl.contains(templateButton) || isSending) return;
                            const template = templateButton.dataset.chatTemplate || '';
                            inputEl.value = inputEl.value
                                ? `${inputEl.value.trim()}\n${template}`
                                : template;
                            if (activeConversationId) {
                                saveDraft(activeConversationId, inputEl.value);
                            }
                            inputEl.focus();
                            return;
                        }

                        const actionButton = event.target.closest('[data-chat-action]');
                        if (actionButton && actionsEl.contains(actionButton)) {
                            runQuickAction(actionButton);
                        }
                    });

                    document.addEventListener('submit', (event) => {
                        const form = event.target.closest('[data-chat-start-form]');
                        if (!form) return;

                        event.preventDefault();
                        const submitButton = form.querySelector('button[type="submit"]');

                        activeOpenerButton = submitButton;
                        if (submitButton) {
                            if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
                                window.AdasiButton.startLoading(submitButton, { text: @js(__('common.chat.opening')) });
                            } else {
                                submitButton.disabled = true;
                            }
                        }

                        fetch(form.action, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': config.csrf,
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            body: new FormData(form)
                        })
                            .then((response) => {
                                if (!response.ok) throw new Error(@js(__('common.chat.create_error')));
                                return response.json();
                            })
                            .then((data) => {
                                if (data.success && data.conversation_id) {
                                    openConversation(data.conversation_id);
                                    if (typeof updateBadges === 'function') updateBadges();
                                }
                            })
                            .catch(() => {
                                AdasiToast.show({
                                    type: 'error',
                                    title: @js(__('common.chat.open_failed')),
                                    message: @js(__('common.chat.open_help')),
                                    autoClose: 4000
                                });
                            })
                            .finally(() => {
                                if (submitButton) {
                                    if (window.AdasiButton && typeof window.AdasiButton.stopLoading === 'function') {
                                        window.AdasiButton.stopLoading(submitButton);
                                    } else {
                                        submitButton.disabled = false;
                                    }
                                }
                            });
                    });

                    formEl.addEventListener('submit', (event) => {
                        event.preventDefault();
                        if (config.negotiationWorkspace || !activeConversationId || isSending) return;

                        const conversationId = activeConversationId;
                        const draft = inputEl.value;
                        const body = draft.trim();
                        const files = Array.from(attachmentInput.files || []);
                        if (!body && files.length === 0) return;

                        saveDraft(conversationId, draft);
                        failedSends.delete(conversationId);
                        isSending = true;
                        setSendButtonLoading(true);
                        renderSendFailure();
                        const payload = new FormData();
                        payload.append('body', body);
                        files.forEach((file) => payload.append('attachments[]', file));

                        fetch(buildUrl(config.storeUrlTemplate, conversationId), {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                            },
                            body: payload
                        })
                            .then((response) => readChatMutation(response, ''))
                            .then((data) => {
                                if (getDraft(conversationId) === draft) clearDraft(conversationId);
                                if (activeConversationId !== conversationId) return;
                                const emptyState = document.getElementById('chatDrawerEmpty');
                                if (emptyState) emptyState.remove();

                                inputEl.value = '';
                                clearAttachments();
                                renderMessage(data.message);
                                scrollMessagesToBottom();
                                loadConversations();
                            })
                            .catch((error) => {
                                failedSends.set(conversationId, {
                                    reason: error instanceof TypeError ? '' : error.message,
                                    files,
                                });
                                if (activeConversationId === conversationId && attachmentInput.files.length === 0) {
                                    restoreFailedAttachments();
                                }
                            })
                            .finally(() => {
                                isSending = false;
                                setSendButtonLoading(false);
                                renderSendFailure();
                                if (activeConversationId === conversationId
                                    && !window.AdasiSessionSync?.isSessionExpired?.()
                                    && document.activeElement === document.body) {
                                    inputEl.focus();
                                }
                            });
                    });
                    sendRetry.addEventListener('click', () => formEl.requestSubmit());

                    inputEl.addEventListener('input', () => {
                        if (activeConversationId) {
                            saveDraft(activeConversationId, inputEl.value);
                        }
                    });

                    inputEl.addEventListener('keydown', (event) => {
                        if (event.key === 'Enter' && !event.shiftKey) {
                            if (event.isComposing || event.keyCode === 229) {
                                return;
                            }
                            event.preventDefault();
                            formEl.requestSubmit();
                        }
                    });

                    searchEl.addEventListener('input', () => {
                        clearTimeout(searchTimer);
                        searchTimer = setTimeout(() => loadConversations(searchEl.value.trim()), 300);
                    });
                    if (muteToggle) {
                        muteToggle.addEventListener('click', async () => {
                            if (!activeConversationId) return;
                            const nextMuted = !activeConversationMuted;
                            muteToggle.disabled = true;
                            try {
                                const url = config.muteUrlTemplate.replace('__ID__', activeConversationId);
                                const method = nextMuted ? 'POST' : 'DELETE';
                                const response = await fetch(url, {
                                    method: method,
                                    headers: {
                                        'X-CSRF-TOKEN': config.csrf,
                                        'Accept': 'application/json',
                                        'Content-Type': 'application/json',
                                    },
                                });
                                if (response.ok) {
                                    const data = await response.json();
                                    const isMutedResult = Boolean(data.muted);
                                    updateMuteUI(isMutedResult);
                                    const conv = conversations.find(c => String(c.id) === String(activeConversationId));
                                    if (conv) conv.muted = isMutedResult;
                                }
                            } catch (e) {
                                window.AdasiDebug?.error('Failed to toggle mute state', e);
                            } finally {
                                muteToggle.disabled = false;
                            }
                        });
                    }
                    attachmentInput.addEventListener('change', () => {
                        const failure = failedSends.get(activeConversationId);
                        if (failure) failure.files = Array.from(attachmentInput.files || []);
                        renderAttachmentList();
                    });
                    backButton.addEventListener('click', () => {
                        setListMode();
                        loadConversations();
                    });
                    drawerEl.addEventListener('adasi:drawer-hidden', () => {
                        negotiationDrawer?.pause();
                        clearInterval(pollTimer);
                        if (activeConversationId) {
                            saveDraft(activeConversationId, inputEl.value);
                        }
                        activeConversationId = null;
                        inputEl.value = '';
                        clearAttachments();
                        renderSendFailure();

                        if (activeOpenerButton) {
                            if (window.AdasiButton && typeof window.AdasiButton.stopLoading === 'function') {
                                window.AdasiButton.stopLoading(activeOpenerButton);
                            } else {
                                activeOpenerButton.disabled = false;
                            }
                            activeOpenerButton = null;
                        }
                    });
                })();
            </script>
        @endpush
    @endif
@endauth
