@extends('layouts.app')
@section('title', __('common.chat.title', ['context' => $conversation->context_label]))
@section('page-title', __('common.chat.page_title', ['context' => $conversation->context_label]))

@section('content')
    <div class="chat-fullpage-shell">
    <div class="tw:mb-2">
        @php
            $backRoute = auth()->user()->role === 'purchasing'
                ? \App\Support\PurchasingNavigation::backUrl('purchasing.conversations.index')
                : route('supplier.conversations.index');
        @endphp
        <a href="{{ $backRoute }}" class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:rounded-ui-xs tw:text-ui-sm tw:font-semibold tw:text-on-surface-variant tw:no-underline tw:hover:text-on-surface">
            <x-ui.icon name="arrow-left" /> {{ __('purchasing.copy.back_to_chat_list') }}
        </a>
    </div>

    @isset($chatContext)
        <div class="tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:mb-2">
            <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3 tw:px-4 tw:py-3">
                <div class="tw:min-w-0">
                    <div class="tw:flex tw:items-center tw:gap-2 tw:mb-0.5">
                        <x-ui.status-chip :tone="$chatContext['type'] === 'PO' ? 'success' : 'info'" size="sm">{{ $chatContext['type'] }}</x-ui.status-chip>
                        <span class="tw:text-ui-sm tw:font-semibold tw:truncate">{{ $chatContext['title'] }}</span>
                    </div>
                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ $chatContext['subtitle'] }}</span>
                </div>
                @if($chatContext['url'])
                    <a href="{{ $chatContext['url'] }}" class="ui-focus-ring tw:inline-flex tw:h-8 tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-primary tw:no-underline tw:hover:bg-surface-low">
                        <x-ui.icon name="external-link" /> {{ __('purchasing.copy.open_details') }}
                    </a>
                @endif
            </div>
            @if(!empty($chatContext['fields']))
                <details class="tw:border-t tw:border-outline-variant">
                    <summary class="tw:cursor-pointer tw:px-4 tw:py-2 tw:text-ui-xs tw:font-semibold tw:text-primary tw:hover:bg-surface-low">{{ __('purchasing.copy.context_details') }}</summary>
                    <div class="chat-context-grid tw:px-4 tw:pb-3 tw:pt-1">
                        @foreach($chatContext['fields'] as $field)
                            <div class="chat-context-field">
                                <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $field['label'] }}</div>
                                <div class="tw:font-semibold tw:truncate">{{ $field['value'] }}</div>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif
            @if(!empty($quickActions))
                <div class="chat-action-panel tw:border-t tw:border-outline-variant tw:px-4 tw:py-2 tw:flex tw:flex-nowrap tw:gap-2 tw:overflow-x-auto" id="chatQuickActions">
                    @foreach($quickActions as $action)
                        @if(($action['type'] ?? '') === 'link')
                            <a href="{{ $action['url'] }}" class="ui-focus-ring tw:inline-flex tw:h-7 tw:shrink-0 tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:no-underline tw:hover:bg-surface-low">
                                <x-ui.icon :name="$action['icon'] ?? 'arrow-right'" />{{ $action['label'] }}
                            </a>
                        @else
                            <button type="button"
                                class="ui-focus-ring tw:inline-flex tw:h-7 tw:shrink-0 tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-low"
                                data-chat-action="{{ $action['key'] }}"
                                data-chat-action-label="{{ $action['label'] }}"
                                data-chat-action-note="{{ !empty($action['requires_note']) ? '1' : '0' }}"
                                data-chat-action-type="{{ $action['type'] ?? 'prompt' }}">
                                <x-ui.icon :name="$action['icon'] ?? 'zap'" />{{ $action['label'] }}
                            </button>
                        @endif
                    @endforeach
                </div>
            @endif
        </div>
    @endisset

    @php
        $partner = $conversation->getPartner(auth()->id());
        $partnerName = $partner->role === 'supplier'
            ? ($partner->supplier->company_name ?? $partner->name)
            : $partner->name;
        $isParticipant = $conversation->isMember(auth()->id());
        $isMuted = $isParticipant && auth()->check()
            ? app(\App\Services\NotificationPreferenceService::class)->isMuted(auth()->user(), \App\Models\NotificationMute::TYPE_CONVERSATION, $conversation->id)
            : false;
    @endphp

    <div class="chat-fullpage-card">
        {{-- Chat Header --}}
        <div class="tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:px-4 tw:py-2.5">
            <div class="tw:flex tw:items-center tw:gap-3 tw:min-w-0">
                <x-ui.avatar :name="$partnerName" size="sm" />
                <div class="tw:min-w-0">
                    <div class="tw:text-ui-sm tw:font-semibold tw:truncate">{{ $partnerName }}</div>
                    <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ ucfirst($partner->role) }}</div>
                </div>
            </div>
            <div class="tw:flex tw:items-center tw:gap-2 tw:shrink-0">
                @if($isParticipant)
                    @if($isMuted)
                        <form method="POST" action="{{ route('conversations.unmute', $conversation) }}" class="tw:inline">
                            @csrf
                            @method('DELETE')
                            <button type="submit"
                                class="ui-focus-ring ui-motion tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:text-on-surface tw:hover:bg-surface-container-high"
                                aria-pressed="true"
                                title="{{ __('purchasing.copy.notifications_are_currently_muted_click_to_unmute') }}"
                                aria-label="{{ __('purchasing.copy.unmute_conversation_notifications') }}">
                                <x-ui.icon name="bell-off" />
                                <span class="tw:sr-only">{{ __('purchasing.copy.unmute_conversation_notifications') }}</span>
                            </button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('conversations.mute', $conversation) }}" class="tw:inline">
                            @csrf
                            <button type="submit"
                                class="ui-focus-ring ui-motion tw:inline-flex tw:h-8 tw:w-8 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container tw:hover:text-on-surface"
                                aria-pressed="false"
                                title="{{ __('purchasing.copy.muting_silences_notification_popups_and_unread_badges_for_this_conversation_you_will_still_see_messa') }}"
                                aria-label="{{ __('purchasing.copy.mute_conversation_notifications') }}">
                                <x-ui.icon name="bell" />
                                <span class="tw:sr-only">{{ __('purchasing.copy.mute_conversation_notifications') }}</span>
                            </button>
                        </form>
                    @endif
                @endif

                @if($conversation->conversable_type === 'App\Models\PurchaseRequisition')
                    <x-ui.status-chip tone="info" size="sm">PR</x-ui.status-chip>
                @else
                    <x-ui.status-chip tone="success" size="sm">PO</x-ui.status-chip>
                @endif
                <span class="tw:text-ui-sm tw:font-semibold">{{ $conversation->context_label }}</span>
            </div>
        </div>

        {{-- Chat Body (Scrollable) --}}
        <div id="chat-messages" style="flex: 1; overflow-y: auto; padding: 1rem 1.25rem;">
            @if($hasMoreMessages ?? false)
                <div class="tw:flex tw:justify-center tw:py-2" data-chat-older>
                    <button type="button" id="chat-load-older" class="ui-focus-ring tw:inline-flex tw:h-7 tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-low">
                        {{ __('common.chat.load_older') }}
                    </button>
                </div>
            @endif
            @forelse($conversation->messages as $msg)
                @php $isMe = $msg->sender_id === auth()->id(); @endphp
                <div class="chat-message-row {{ $isMe ? 'is-me tw:justify-end' : 'is-partner tw:justify-start' }}" data-message-id="{{ $msg->id }}">
                    <div class="chat-message-stack {{ $isMe ? 'tw:items-end' : 'tw:items-start' }}">
                        <div class="chat-message-bubble {{ $isMe ? 'is-me' : 'is-partner' }}">
                            @if($msg->body !== '')
                                <div class="chat-message-text">{{ $msg->body }}</div>
                            @endif
                            @if($msg->attachments->isNotEmpty())
                                <div class="chat-attachment-stack tw:mt-1.5">
                                    @foreach($msg->attachments as $attachment)
                                        <a href="{{ route('attachments.show', $attachment) }}" target="_blank" class="chat-attachment-link">
                                            <x-ui.icon name="paperclip" class="tw:mr-1 tw:shrink-0" />
                                            <span class="tw:truncate">{{ $attachment->file_name }}</span>
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        <div class="chat-message-meta {{ $isMe ? 'tw:text-end' : 'tw:text-start' }}">
                            @php($chatTimeFormatter = $regionalFormatter ?? app(\App\Services\RegionalDisplayFormatter::class))
                            @unless($isMe)
                                {{ $msg->sender->name }} &bull;
                            @endunless
                            {{ $chatTimeFormatter->time($msg->created_at) }}
                            @if($isMe)
                                <span class="chat-read-receipt {{ $msg->read_at ? 'is-read' : '' }}"
                                      data-read-receipt-id="{{ $msg->id }}"
                                      title="{{ $msg->read_at ? __('js.chat.read_at', ['time' => $chatTimeFormatter->time($msg->read_at)]) : __('js.chat.sent_unread') }}">
                                    <x-ui.icon name="check-check" />
                                </span>
                            @endif
                        </div>
                    </div>
                </div>
            @empty
                <div class="tw:flex tw:flex-col tw:items-center tw:justify-center tw:py-12 tw:text-center" id="empty-state">
                    <x-ui.icon name="message-circle-more" class="tw:text-on-surface-variant tw:mb-2" />
                    <p class="tw:m-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('common.final_review.start_conversation', ['name' => $partnerName]) }}</p>
                </div>
            @endforelse
        </div>

        {{-- Chat Form --}}
        <div class="tw:border-t tw:border-outline-variant tw:px-4 tw:py-2.5">
            <form id="chat-form" data-managed-submit onsubmit="sendMessage(event)">
                @if(!empty($messageTemplates))
                    <div class="dropdown tw:mb-2">
                        <button class="ui-focus-ring tw:inline-flex tw:h-7 tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-low" type="button" data-ui-dropdown-trigger popovertarget="conversationTemplateMenu" aria-controls="conversationTemplateMenu" aria-expanded="false">
                            <x-ui.icon name="zap" />{{ __('purchasing.copy.template') }}
                        </button>
                        <div id="conversationTemplateMenu" popover="auto" data-ui-dropdown-menu class="dropdown-menu tw:p-2 chat-template-menu">
                            @foreach($messageTemplates as $template)
                                <button type="button" class="dropdown-item tw:rounded-ui-sm tw:text-ui-xs tw:whitespace-normal" data-chat-template="{{ $template }}">
                                    {{ $template }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif
                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mb-1.5 tw:hidden" id="message-attachments-preview"></div>
                <div class="tw:flex tw:gap-2 tw:items-end">
                    <textarea id="message-body" class="tw:flex-1 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-3 tw:py-2 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary tw:resize-none" rows="2" placeholder="{{ __('purchasing.copy.type_a_message_enter_to_send_shift_enter_for_new_line') }}" aria-label="{{ __('purchasing.copy.message') }}"></textarea>
                    <label for="message-attachments" class="ui-focus-ring tw:inline-flex tw:h-10 tw:w-10 tw:shrink-0 tw:cursor-pointer tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container" title="{{ __('purchasing.copy.attach_files') }}" aria-label="{{ __('purchasing.copy.attach_files') }}">
                        <x-ui.icon name="paperclip" />
                    </label>
                    <input type="file" id="message-attachments" class="tw:hidden" multiple accept=".jpg,.jpeg,.png,.pdf,.xlsx,.xls,.doc,.docx">
                    <button type="submit" class="ui-focus-ring tw:inline-flex tw:h-10 tw:w-10 tw:shrink-0 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border-0 tw:bg-primary tw:text-primary-foreground tw:hover:brightness-95" id="btn-send" aria-label="{{ __('purchasing.copy.send_message') }}">
                        <x-ui.icon name="send" />
                    </button>
                </div>
            </form>
        </div>
    </div>
    </div>
@endsection

@push('scripts')
<script>
    const conversationId = @json($conversation->getRouteKey());
    const chatContainer = document.getElementById('chat-messages');
    const emptyState = document.getElementById('empty-state');
    const attachmentInput = document.getElementById('message-attachments');
    const attachmentPreview = document.getElementById('message-attachments-preview');
    const sendButton = document.getElementById('btn-send');
    const sendButtonDefaultHtml = sendButton.innerHTML;
    const sendButtonDefaultDisabled = sendButton.disabled;
    const quickActionUrl = `{{ route('conversations.quick-action', $conversation) }}`;
    let lastMessageId = {{ $conversation->messages->last()->id ?? 0 }};
    let oldestMessageId = {{ $conversation->messages->first()->id ?? 0 }};
    let isSending = false;

    function setSendButtonLoading(loading) {
        sendButton.disabled = loading || sendButtonDefaultDisabled;

        if (loading) {
            sendButton.setAttribute('aria-busy', 'true');
            sendButton.innerHTML = '<span class="ui-spinner" aria-hidden="true"></span><span class="tw:sr-only">' + @json(__('common.chat.sending')) + '</span>';
            return;
        }

        sendButton.removeAttribute('aria-busy');
        sendButton.innerHTML = sendButtonDefaultHtml;
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function renderAttachmentPreview() {
        const files = Array.from(attachmentInput?.files || []);
        if (!attachmentPreview || files.length === 0) {
            if (attachmentPreview) {
                attachmentPreview.classList.add('tw:hidden');
                attachmentPreview.replaceChildren();
            }
            return;
        }

        attachmentPreview.innerHTML = files.map((file) => `
            <span class="tw:inline-flex tw:items-center tw:gap-1 tw:rounded-ui-xs tw:border tw:border-outline-variant tw:bg-surface-low tw:px-2 tw:py-0.5 tw:text-ui-xs tw:mr-1 tw:mb-1">
                <x-ui.icon name="paperclip" />${escapeHtml(file.name)}
            </span>
        `).join('');
        attachmentPreview.classList.remove('tw:hidden');
    }

    function readReceiptHtml(msg) {
        if (!msg.is_me) return '';

        const read = Boolean(msg.is_read || msg.read_at);
        const title = read
            ? window.AdasiI18n.t('js.chat.read_at', { time: msg.read_at_display || '' })
            : window.AdasiI18n.t('js.chat.sent_unread');

        return `<span class="chat-read-receipt ${read ? 'is-read' : ''}" data-read-receipt-id="${msg.id}" title="${escapeHtml(title)}">
            <x-ui.icon name="check-check" />
        </span>`;
    }

    function attachmentHtml(attachments, isMe) {
        if (!attachments || attachments.length === 0) return '';

        return `<div class="chat-attachment-stack tw:mt-1.5">
            ${attachments.map((attachment) => `
                <a href="${escapeHtml(attachment.url)}" target="_blank" class="chat-attachment-link">
                    <x-ui.icon name="paperclip" class="tw:mr-1 tw:shrink-0" /><span class="tw:truncate">${escapeHtml(attachment.name)}</span>
                </a>
            `).join('')}
        </div>`;
    }

    function updateReadReceipts(receipts) {
        (receipts || []).forEach((receipt) => {
            const receiptEl = chatContainer.querySelector(`[data-read-receipt-id="${receipt.id}"]`);
            if (!receiptEl) return;

            receiptEl.classList.add('is-read');
            receiptEl.setAttribute('title', window.AdasiI18n.t('js.chat.read_at', { time: receipt.read_at_display || '' }));
        });
    }

    // Scroll to bottom immediately
    function scrollToBottom() {
        chatContainer.scrollTop = chatContainer.scrollHeight;
    }
    scrollToBottom();

    // Handle form submit
    function sendMessage(e) {
        e.preventDefault();
        if (isSending) return;

        const bodyInput = document.getElementById('message-body');
        const body = bodyInput.value.trim();
        const files = Array.from(attachmentInput?.files || []);
        if (!body && files.length === 0) return;

        isSending = true;
        setSendButtonLoading(true);
        const payload = new FormData();
        payload.append('body', body);
        files.forEach((file) => payload.append('attachments[]', file));

        fetch(`{{ route('conversations.messages.store', $conversation) }}`, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept': 'application/json'
            },
            body: payload
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                bodyInput.value = '';
                if (attachmentInput) attachmentInput.value = '';
                renderAttachmentPreview();
                appendMessage(data.message, true);
                if (emptyState) emptyState.style.display = 'none';
                lastMessageId = Math.max(lastMessageId, data.message.id);
                scrollToBottom();
            }
        })
        .catch(err => window.AdasiDebug?.error(err))
        .finally(() => {
            isSending = false;
            setSendButtonLoading(false);
            bodyInput.focus();
        });
    }

    // Handle Enter key for submit (Shift+Enter for newline)
    document.getElementById('message-body').addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            if (e.isComposing || e.keyCode === 229) {
                return;
            }
            sendMessage(e);
        }
    });

    // Append single message to DOM
    function appendMessage(msg, isMe, insert = (html) => chatContainer.insertAdjacentHTML('beforeend', html)) {
        const timeLocale = window.AdasiI18n.locale === 'id' ? 'id-ID' : 'en-GB';
        const time = new Date(msg.created_at).toLocaleTimeString(timeLocale, { hour: '2-digit', minute: '2-digit' });
        const name = isMe ? '' : (msg.sender_name || msg.sender?.name || window.AdasiI18n.t('js.chat.unknown_sender'));
        const alignClass = isMe ? 'tw:justify-end' : 'tw:justify-start';
        const colAlignClass = isMe ? 'tw:items-end' : 'tw:items-start';
        const bubbleClass = isMe ? 'is-me' : 'is-partner';

        const safeBody = escapeHtml(msg.body || '');

        const html = `
            <div class="chat-message-row ${isMe ? 'is-me' : 'is-partner'} ${alignClass}" data-message-id="${msg.id}">
                <div class="chat-message-stack ${colAlignClass}">
                    <div class="chat-message-bubble ${bubbleClass}">
                        ${safeBody ? `<div class="chat-message-text">${safeBody}</div>` : ''}
                        ${attachmentHtml(msg.attachments, isMe)}
                    </div>
                    <div class="chat-message-meta ${isMe ? 'tw:text-end' : 'tw:text-start'}">
                        ${isMe ? '' : `${escapeHtml(name)} &bull; `}
                        ${time}
                        ${readReceiptHtml(msg)}
                    </div>
                </div>
            </div>
        `;
        insert(html);
    }

    // History loads 50 messages at a time; earlier pages are fetched by id
    // (keyset) and inserted above the current ones, keeping the scroll position.
    const loadOlderButton = document.getElementById('chat-load-older');
    loadOlderButton?.addEventListener('click', () => {
        const control = loadOlderButton.closest('[data-chat-older]');
        loadOlderButton.disabled = true;
        fetch(`{{ route('conversations.messages.older', $conversation) }}?before=${oldestMessageId}`, {
            headers: { 'Accept': 'application/json' }
        })
        .then(res => {
            if (!res.ok) throw new Error();
            return res.json();
        })
        .then(data => {
            const previousHeight = chatContainer.scrollHeight;
            data.messages.toReversed().forEach(msg => {
                if (!chatContainer.querySelector(`[data-message-id="${msg.id}"]`)) {
                    appendMessage(msg, Boolean(msg.is_me), (html) => control.insertAdjacentHTML('afterend', html));
                }
            });
            if (data.messages.length > 0) oldestMessageId = data.messages[0].id;
            chatContainer.scrollTop += chatContainer.scrollHeight - previousHeight;
            if (data.has_more) {
                loadOlderButton.disabled = false;
            } else {
                control.remove();
            }
        })
        .catch(() => {
            loadOlderButton.disabled = false;
            loadOlderButton.title = @js(__('common.chat.load_older_error'));
        });
    });

    document.querySelectorAll('[data-chat-template]').forEach((button) => {
        button.addEventListener('click', () => {
            const bodyInput = document.getElementById('message-body');
            const template = button.dataset.chatTemplate || '';
            bodyInput.value = bodyInput.value
                ? `${bodyInput.value.trim()}\n${template}`
                : template;
            bodyInput.focus();
        });
    });

    attachmentInput?.addEventListener('change', renderAttachmentPreview);

    document.querySelectorAll('[data-chat-action]').forEach((button) => {
        button.addEventListener('click', () => {
            const action = button.dataset.chatAction;
            const label = button.dataset.chatActionLabel || 'Negotiation Action';
            const requiresNote = button.dataset.chatActionNote === '1';
            const actionType = button.dataset.chatActionType || 'prompt';

            const execute = (note = '') => {
                const originalHtml = button.innerHTML;
                button.disabled = true;
                button.innerHTML = `<span class="ui-spinner tw:mr-1.5" aria-hidden="true"></span>${window.AdasiI18n.t('js.processing')}`;

                fetch(quickActionUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ action, note })
                })
                    .then((response) => {
                        if (!response.ok) {
                            return response.json().then((payload) => {
                                const messages = payload.errors
                                    ? Object.values(payload.errors).flat().join('\n')
                                    : (payload.message || window.AdasiI18n.t('js.chat.action_failed_message'));
                                throw new Error(messages);
                            });
                        }
                        return response.json();
                    })
                    .then((data) => {
                        if (data.message && !chatContainer.querySelector(`[data-message-id="${data.message.id}"]`)) {
                            appendMessage(data.message, true);
                            lastMessageId = Math.max(lastMessageId, data.message.id);
                            scrollToBottom();
                        }

                        AdasiToast.show({
                            type: 'success',
                            title: window.AdasiI18n.t('js.toast.success'),
                            message: window.AdasiI18n.t('js.chat.action_completed', { action: label }),
                            autoClose: 1400
                        });
                    })
                    .catch((error) => AdasiToast.show({
                        type: 'error',
                        title: @js(__('js.chat.action_failed_title')),
                        message: error.message || @js(__('js.chat.action_failed_message')),
                        autoClose: 4000
                    }))
                    .finally(() => {
                        button.disabled = false;
                        button.innerHTML = originalHtml;
                    });
            };

            if (requiresNote || actionType === 'prompt') {
                AdasiAlert.prompt({
                    title: label,
                    inputLabel: requiresNote ? @js(__('js.chat.notes_required')) : @js(__('js.chat.additional_notes')),
                    placeholder: @js(__('js.chat.note_placeholder')),
                    maxLength: 1000,
                    required: requiresNote,
                    requiredMessage: @js(__('js.chat.notes_required')),
                    confirmText: @js(__('js.actions.send')),
                    cancelText: @json(__('purchasing.copy.cancel'))
                }).then((result) => {
                    if (result.isConfirmed) {
                        execute(String(result.value || '').trim());
                    }
                });
                return;
            }

            AdasiAlert.confirm({
                title: label,
                text: @js(__('js.chat.confirm_continue')),
                confirmText: @js(__('js.chat.continue')),
                cancelText: @json(__('purchasing.copy.cancel'))
            }).then((result) => {
                if (result.isConfirmed) execute();
            });
        });
    });

    // Polling new messages
    setInterval(() => {
        // A hidden tab skips the poll; the next visible poll catches up by id.
        if (document.visibilityState === 'hidden') return;
        fetch(`{{ route('conversations.messages.latest', $conversation) }}?after=${lastMessageId}`, {
            headers: { 'Accept': 'application/json' }
        })
        .then(res => res.json())
        .then(data => {
            updateReadReceipts(data.read_receipts);
            if (data.messages && data.messages.length > 0) {
                if (emptyState) emptyState.style.display = 'none';

                let hasNewPartnerMessage = false;
                data.messages.forEach(msg => {
                    appendMessage(msg, Boolean(msg.is_me));
                    lastMessageId = Math.max(lastMessageId, msg.id);
                    if (!msg.is_me) hasNewPartnerMessage = true;
                });

                if (hasNewPartnerMessage) {
                    scrollToBottom();
                }
            }
        });
    }, 10000); // 10 seconds polling
</script>
@endpush
