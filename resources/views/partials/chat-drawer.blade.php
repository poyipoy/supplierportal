@auth
    @if((auth()->user()->isPurchasing() || \App\Support\PortalContext::isImport(auth()->user())) && app(\App\Services\MenuAccess\MenuAccessService::class)->canAccessRoute(auth()->user(), auth()->user()->role . '.conversations.index'))
        @php
            $chatCopy = [
                'action' => __('common.chat.action'),
                'action_failed' => __('common.chat.action_failed'),
                'action_processed' => __('common.chat.action_processed'),
                'action_unavailable' => __('common.chat.action_unavailable'),
                'active' => __('common.chat.active'),
                'additional_notes' => __('common.chat.additional_notes'),
                'continue' => __('common.chat.continue'),
                'currently_muted' => __('common.chat.currently_muted'),
                'discard_drawer_draft' => __('negotiation.discard_drawer_draft'),
                'empty' => __('common.chat.empty'),
                'empty_chats' => __('common.chat.empty_chats'),
                'empty_messages' => __('common.chat.empty_messages'),
                'failed_details' => __('common.chat.failed_details'),
                'failed_list' => __('common.chat.failed_list'),
                'internal_note' => __('negotiation.internal_note'),
                'list' => __('common.chat.list'),
                'load_older' => __('common.chat.load_older'),
                'load_older_error' => __('common.chat.load_older_error'),
                'loading' => __('common.chat.loading'),
                'messages_loading' => __('common.chat.messages_loading'),
                'mute' => __('common.chat.mute'),
                'mute_help' => __('common.chat.mute_help'),
                'not_sent' => __('common.chat.not_sent'),
                'note_placeholder' => __('common.chat.note_placeholder'),
                'notes_required' => __('common.chat.notes_required'),
                'notes_required_message' => __('common.chat.notes_required_message'),
                'open_context' => __('common.accessibility.open_context'),
                'open_details' => __('common.accessibility.open_details'),
                'open_failed' => __('common.chat.open_failed'),
                'open_help' => __('common.chat.open_help'),
                'open_workspace' => __('negotiation.open_workspace'),
                'opening' => __('common.chat.opening'),
                'processing' => __('datatables.processing'),
                'sending' => __('common.chat.sending'),
                'short' => __('common.chat.short'),
                'start' => __('common.chat.start'),
                'success' => __('common.chat.success'),
                'title' => __('common.chat.title'),
                'toggle' => __('common.chat.toggle'),
                'toggle_context' => __('common.chat.toggle_context'),
                'unmute' => __('common.chat.unmute'),
                'user' => __('common.user'),
                'you' => __('negotiation_workspace.timeline.you_badge'),
            ];
            $chatComposerLabels = collect(__('negotiation_workspace.composer'))
                ->when(auth()->user()->isSupplier(), fn ($labels) => $labels->except(['internal_option', 'internal_short', 'internal_banner', 'internal_toggle_hint', 'internal_toggle_active_hint', 'save_internal', 'placeholder_internal']))
                ->mapWithKeys(fn ($value, $key) => [\Illuminate\Support\Str::camel($key) => $value]);
        @endphp
        <div id="chatDrawerScrim" class="chat-drawer-scrim" data-chat-drawer-close hidden></div>
        <aside class="chat-drawer" tabindex="-1" id="chatDrawer" role="dialog" aria-modal="true" aria-labelledby="chatDrawerTitle"
            data-chat-copy="{{ json_encode($chatCopy) }}" data-chat-composer-labels="{{ json_encode($chatComposerLabels) }}" hidden>
            <div class="offcanvas-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:bg-surface tw:px-4 tw:py-3">
                <div class="tw:flex tw:flex-1 tw:min-w-0 tw:items-center tw:gap-2.5">
                    <button type="button" class="ui-focus-ring tw:inline-flex tw:h-8 tw:w-8 tw:shrink-0 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hidden" id="chatDrawerBack" title="{{ __('common.chat.back') }}" aria-label="{{ __('common.chat.back_lower') }}">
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
                            class="ui-focus-ring ui-motion tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hover:text-on-surface"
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
                    <x-ui.icon-button
                        icon="x"
                        variant="ghost"
                        size="sm"
                        :label="__('common.actions.close')"
                        data-chat-drawer-close
                    />
                </div>
            </div>

            <div class="offcanvas-body">
                <div class="chat-drawer-pane" id="chatDrawerListPane">
                    <div class="tw:border-b tw:border-outline-variant tw:bg-surface tw:p-3">
                        <label for="chatDrawerSearch" class="tw:sr-only">{{ __('common.chat.search') }}</label>
                        <div class="tw:relative">
                            <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-2.5 tw:pointer-events-none tw:text-on-surface-variant"><x-ui.icon name="search" size="xs" /></div>
                            <input type="search" class="ui-input ui-input--sm chat-drawer-search__input tw:w-full tw:pl-8 tw:pr-3" id="chatDrawerSearch" placeholder="{{ __('common.chat.search') }}">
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
                                    <button class="ui-focus-ring tw:inline-flex tw:h-7 tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-transparent tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-low" type="button" data-ui-dropdown-trigger popovertarget="chatDrawerTemplateMenu" aria-controls="chatDrawerTemplateMenu" aria-expanded="false">
                                        <x-ui.icon name="zap" /> {{ __('common.chat.template') }}
                                    </button>
                                    <div class="dropdown-menu tw:p-2 chat-template-menu" id="chatDrawerTemplateMenu" popover="auto" data-ui-dropdown-menu></div>
                                </div>
                                <div class="tw:flex-1 tw:text-end tw:text-ui-xs tw:text-on-surface-variant tw:hidden" id="chatDrawerAttachmentList"></div>
                            </div>
                            <div class="tw:flex tw:gap-2 tw:items-end">
                                <textarea class="tw:flex-1 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3 tw:py-2 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary tw:resize-none" id="chatDrawerInput" rows="2" maxlength="2000" placeholder="{{ __('common.chat.type') }}" aria-label="{{ __('common.fields.message') }}" aria-describedby="chatDrawerSendStatus"></textarea>
                                <label data-file-trigger class="ui-focus-ring tw:inline-flex tw:h-10 tw:w-10 tw:shrink-0 tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:mb-0" for="chatDrawerAttachments" title="{{ __('common.upload.attach') }}" aria-label="{{ __('common.upload.attach') }}">
                                    <x-ui.icon name="paperclip" />
                                </label>
                                <input type="file" class="tw:hidden" id="chatDrawerAttachments" name="attachments[]" multiple accept=".jpg,.jpeg,.png,.pdf,.xlsx,.xls,.doc,.docx">
                                <button type="submit" class="ui-button ui-button--primary ui-motion ui-focus-ring tw:inline-flex tw:h-10 tw:w-10 tw:shrink-0 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border-0 tw:bg-button-primary tw:text-button-primary-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-primary-hover tw:disabled:opacity-50 tw:disabled:cursor-not-allowed" id="chatDrawerSend" aria-label="{{ __('common.chat.send') }}">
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
            $chatIcon = fn (string $name, array $attributes = []): string => \App\View\Components\Ui\Icon::html(new \Illuminate\View\ComponentAttributeBag(['name' => $name, ...$attributes]));
            $chatDrawerConfig = [
                'myId' => auth()->id(),
                'role' => auth()->user()->role,
                'negotiationWorkspace' => \App\Support\Negotiation\NegotiationFeatures::workspaceEnabled(),
                'timezone' => \App\Support\BusinessTime::tz(),
                'timezoneLabel' => \App\Support\BusinessTime::label(),
                'urls' => [
                    'index' => route('conversations.drawer.index'),
                    'show' => route('conversations.drawer.show', ['id' => '__ID__']),
                    'store' => route('conversations.messages.store', ['id' => '__ID__']),
                    'quick_action' => route('conversations.quick-action', ['id' => '__ID__']),
                    'latest' => route('conversations.messages.latest', ['id' => '__ID__']),
                    'older' => route('conversations.messages.older', ['id' => '__ID__']),
                    'mute' => route('conversations.mute', ['id' => '__ID__']),
                ],
                'icons' => [
                    'attachment' => $chatIcon('paperclip', ['class' => 'tw:me-1']),
                    'empty_list' => $chatIcon('message-square-text', ['size' => 'lg']),
                    'empty_messages' => $chatIcon('message-circle-more', ['size' => 'lg']),
                    'failed' => $chatIcon('circle-x', ['size' => 'sm', 'class' => 'tw:mt-0.5 tw:shrink-0 tw:text-error']),
                    'lock' => $chatIcon('lock', ['size' => 'xs']),
                    'muted' => $chatIcon('bell-off', ['size' => 'xs']),
                    'open' => $chatIcon('external-link'),
                    'read' => $chatIcon('check-check'),
                    'toggle' => $chatIcon('chevron-down'),
                ],
            ];
        @endphp
        <script type="application/json" data-chat-drawer-config>@json($chatDrawerConfig)</script>
    @endif
@endauth
