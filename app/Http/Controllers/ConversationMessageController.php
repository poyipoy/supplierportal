<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreConversationMessageRequest;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\NotificationMute;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\ConversationMessageService;
use App\Services\NotificationPreferenceService;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\ConversationPresenter;
use App\Support\Grid\GridQueryApplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ConversationMessageController extends Controller
{
    public function __construct(
        private readonly NotificationPreferenceService $preferenceService,
    ) {}

    /**
     * Conversation list for the chat drawer.
     */
    public function drawerIndex()
    {
        $mutedConversations = array_fill_keys(
            $this->preferenceService->mutedSubjectIds(auth()->user(), NotificationMute::TYPE_CONVERSATION),
            true,
        );

        $conversations = Conversation::with([
            'conversable',
            'purchasingUser.supplier',
            'supplierUser.supplier',
            'latestMessage.sender',
            'negotiationThread',
        ])
            ->withMax(['messages' => fn ($q) => $q->visibleTo(auth()->user())], 'created_at')
            ->withCount([
                'messages as unread_messages_count' => fn ($query) => $query
                    ->unreadFor(auth()->user()),
            ])
            ->forUser(auth()->id())
            ->when(request()->filled('q'), function ($query) {
                $keyword = trim((string) request('q'));

                $query->where(function ($q) use ($keyword) {
                    $q->whereHas('purchasingUser', fn ($user) => $user->where('name', 'like', "%{$keyword}%"))
                        ->orWhereHas('supplierUser', fn ($user) => $user
                            ->where('name', 'like', "%{$keyword}%")
                            ->orWhereHas('supplier', fn ($supplier) => $supplier->where('company_name', 'like', "%{$keyword}%")))
                        ->orWhereHasMorph('conversable', [PurchaseRequisition::class], fn ($pr) => $pr->where('pr_number', 'like', "%{$keyword}%"))
                        ->orWhereHasMorph('conversable', [PurchaseOrder::class], fn ($po) => $po->where('po_number', 'like', "%{$keyword}%"));
                });
            })
            ->orderByDesc(DB::raw('COALESCE(messages_max_created_at, conversations.created_at)'))
            ->limit(50)
            ->get()
            ->values()
            ->map(fn (Conversation $conversation) => $this->formatConversation($conversation, isset($mutedConversations[$conversation->id])));

        return response()->json([
            'conversations' => $conversations,
        ]);
    }

    /**
     * Conversation details and messages for the chat drawer.
     */
    public function drawerShow($id)
    {
        $conversation = Conversation::with([
            'conversable',
            'purchasingUser.supplier',
            'supplierUser.supplier',
            'latestMessage.sender',
            'negotiationThread',
            'participants',
        ])
            ->findOrFail($id);

        $this->authorize('view', $conversation);

        $conversation->markVisibleRead(auth()->user());

        $hasMore = $conversation->loadRecentMessages();
        $relatedQuotation = ConversationPresenter::relatedQuotation($conversation);

        return response()->json([
            'conversation' => $this->formatConversation($conversation),
            'can_message' => auth()->user()->can('message', $conversation),
            ...(auth()->user()->isPurchasing() ? ['can_note_internal' => auth()->user()->can('noteInternal', $conversation)] : []),
            'workspace_url' => route(auth()->user()->role.'.conversations.show', $conversation, absolute: false),
            'context' => ConversationPresenter::context($conversation, auth()->user(), $relatedQuotation),
            'quick_actions' => ConversationPresenter::quickActions($conversation, auth()->user(), $relatedQuotation),
            'templates' => ConversationPresenter::templates($conversation, auth()->user()),
            'messages' => $conversation->messages->map(fn (Message $message) => $this->formatMessage($message)),
            'has_more_messages' => $hasMore,
        ]);
    }

    /**
     * Send a new message to the conversation.
     */
    public function store(Request $request, $id, ConversationMessageService $messageService)
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('message', $conversation);
        if ($request->input('visibility') === 'internal') {
            $this->authorize('noteInternal', $conversation);
        }
        $body = StoreConversationMessageRequest::validateMessage($request);

        $message = $messageService->sendMessage($conversation, $request, $body);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $this->formatMessage($message),
                'conversation' => $this->formatConversation($conversation->fresh(['latestMessage.sender'])),
            ]);
        }

        return back();
    }

    /**
     * Mark all messages in the conversation as read.
     */
    public function markRead(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('view', $conversation);

        $validated = $request->validate([
            'through' => ['nullable', 'integer', 'min:1'],
        ]);
        $through = isset($validated['through']) ? (int) $validated['through'] : null;

        $conversation->markVisibleRead(auth()->user(), $through);

        return response()->json(['success' => true]);
    }

    public function mute(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('view', $conversation);

        $this->preferenceService->mute(
            auth()->user(),
            NotificationMute::TYPE_CONVERSATION,
            $conversation->id
        );

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'muted' => true,
                'conversation_id' => $conversation->getRouteKey(),
            ]);
        }

        return back()->with('success', __('notifications.conversation.muted'));
    }

    public function unmute(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('view', $conversation);

        $this->preferenceService->unmute(
            auth()->user(),
            NotificationMute::TYPE_CONVERSATION,
            $conversation->id
        );

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'muted' => false,
                'conversation_id' => $conversation->getRouteKey(),
            ]);
        }

        return back()->with('success', __('notifications.conversation.unmuted'));
    }

    public function quickAction(Request $request, $id, ConversationMessageService $messageService): JsonResponse
    {
        $conversation = Conversation::with(['supplierUser.supplier', 'purchasingUser'])->findOrFail($id);
        $this->authorize('decide', $conversation);

        if (auth()->user()->role !== 'purchasing') {
            abort(403, __('notifications.conversation.purchasing_only'));
        }

        $validated = StoreConversationMessageRequest::validateQuickAction($request);
        $message = $messageService->executeQuickAction($conversation, $validated, $request);

        $freshConversation = $conversation->fresh(['conversable', 'supplierUser.supplier', 'purchasingUser', 'latestMessage.sender']);
        $relatedQuotation = ConversationPresenter::relatedQuotation($freshConversation);

        return response()->json([
            'success' => true,
            'message' => $this->formatMessage($message->load(['sender', 'attachments'])),
            'conversation' => $this->formatConversation($freshConversation),
            'context' => ConversationPresenter::context($freshConversation, auth()->user(), $relatedQuotation),
            'quick_actions' => ConversationPresenter::quickActions($freshConversation, auth()->user(), $relatedQuotation),
        ]);
    }

    /**
     * AJAX endpoint for polling new messages.
     */
    public function latest(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('view', $conversation);

        // Existing clients send "after"; keep it as an alias for "after_id".
        $afterId = max(0, $request->integer('after_id', $request->integer('after')));
        $limit = max(1, min(100, $request->integer('limit', Conversation::MESSAGE_PAGE_SIZE)));
        $userId = auth()->id();
        $regionalFormatter = app(RegionalDisplayFormatter::class);

        $messages = $conversation->messages()->visibleTo($request->user())
            ->reorder('id')
            ->where('id', '>', $afterId)
            ->with(['sender', 'attachments'])
            ->limit($limit + 1)
            ->get();
        $hasMore = $messages->count() > $limit;
        $messages = $messages->take($limit);

        $markRead = $request->has('mark_read') ? $request->boolean('mark_read') : true;
        if ($markRead && $messages->isNotEmpty()) {
            $conversation->markVisibleRead($request->user(), (int) $messages->last()->id);
        }

        $includeReadReceipts = $request->has('include_read_receipts')
            ? $request->boolean('include_read_receipts')
            : true;

        $readReceipts = collect();
        $readReceiptsCursor = null;

        if ($includeReadReceipts) {
            $readAfter = null;
            $rawReadAfter = $request->query('read_after');
            if (is_string($rawReadAfter) && trim($rawReadAfter) !== '') {
                try {
                    $readAfter = Carbon::parse($rawReadAfter)->utc();
                } catch (Throwable) {
                    $readAfter = null;
                }
            }
            $readAfterId = max(0, $request->integer('read_after_id', 0));

            $receiptQuery = $conversation->messages()->visibleTo($request->user())
                ->where('sender_id', $userId)
                ->whereNotNull('read_at')
                ->reorder('read_at', 'desc')
                ->orderByDesc('id');

            if ($readAfter !== null) {
                $boundary = $readAfter->format('Y-m-d H:i:s');
                $receiptQuery->where(function ($query) use ($boundary, $readAfterId): void {
                    $query->where('read_at', '>', $boundary)
                        ->orWhere(function ($tieQuery) use ($boundary, $readAfterId): void {
                            $tieQuery->where('read_at', '=', $boundary)
                                ->where('id', '>', $readAfterId);
                        });
                });
            }

            $receiptRows = $receiptQuery->limit(100)->get(['id', 'read_at']);
            $latestReceipt = $receiptRows->first();
            if ($latestReceipt?->read_at !== null) {
                $readReceiptsCursor = [
                    'read_at' => $latestReceipt->read_at->toIso8601String(),
                    'id' => (int) $latestReceipt->id,
                ];
            }

            $readReceipts = $receiptRows->map(fn (Message $message) => [
                'id' => $message->id,
                'read_at' => $message->read_at?->toIso8601String(),
                'read_at_display' => $message->read_at ? $regionalFormatter->chatTimestamp($message->read_at) : null,
            ]);
        }

        return response()->json([
            'messages' => $messages->map(fn (Message $message) => $this->formatMessage($message)),
            'has_more' => $hasMore,
            'read_receipts' => $readReceipts,
            'read_receipts_cursor' => $readReceiptsCursor,
        ]);
    }

    /**
     * The page of messages before ?before=<id>, oldest first, for "load earlier".
     */
    public function older(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('view', $conversation);
        $request->merge(['before' => $request->input('before_id', $request->input('before'))]);
        $before = (int) $request->validate(['before' => ['required', 'integer', 'min:1']])['before'];

        [$messages, $hasMore] = $conversation->messagesBefore($before);

        return response()->json([
            'messages' => $messages->map(fn (Message $message) => $this->formatMessage($message))->values(),
            'has_more' => $hasMore,
        ]);
    }

    /**
     * Get global unread chat count for the logged in user.
     */
    public function unreadCount()
    {
        $count = Message::query()->unreadFor(auth()->user())->count();

        return response()->json(['count' => $count]);
    }

    public function search(Request $request, $id): JsonResponse
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('view', $conversation);
        $data = $request->validate(['q' => 'required|string|min:2|max:200', 'cursor' => 'nullable|integer|min:1', 'limit' => 'nullable|integer|min:1|max:100']);
        $limit = $data['limit'] ?? 50;
        $query = $conversation->messages()->visibleTo($request->user())->reorder()
            ->whereRaw("messages.body LIKE ? ESCAPE '!'", ['%'.GridQueryApplier::escapeLike($data['q'], '!').'%']);
        $total = (clone $query)->count();
        $page = $query->when(isset($data['cursor']), fn ($q) => $q->where('messages.id', '<', $data['cursor']))
            ->orderByDesc('messages.id')->limit($limit + 1)->with(['sender', 'attachments'])->get();
        $hasMore = $page->count() > $limit;
        $page = $page->take($limit)->values();

        return response()->json([
            'messages' => $page->map(fn ($message) => $this->formatMessage($message)),
            'total' => $total,
            'has_more' => $hasMore,
            'next_cursor' => $hasMore ? $page->last()->id : null,
        ]);
    }

    public function attachmentIndex(Request $request, $id): JsonResponse
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('view', $conversation);
        $data = $request->validate(['type' => 'nullable|string|max:100', 'sender' => 'nullable|string|max:40', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'cursor' => 'nullable|string|max:40', 'limit' => 'nullable|integer|min:1|max:100']);
        $messages = $conversation->messages()->visibleTo($request->user())->reorder()->select('messages.id');
        if (isset($data['sender'])) {
            $sender = (new User)->resolveRouteBinding($data['sender']);
            abort_unless($sender, 404);
            $messages->where('sender_id', $sender->id);
        }
        $query = Attachment::query()->where('attachable_type', Message::class)->whereIn('attachable_id', $messages)
            ->when(isset($data['type']), fn ($q) => $q->where('file_type', $data['type']))
            ->when(isset($data['from']), fn ($q) => $q->where('created_at', '>=', BusinessTime::toStorage(BusinessTime::parseDate($data['from']))))
            ->when(isset($data['to']), fn ($q) => $q->where('created_at', '<', BusinessTime::toStorage(BusinessTime::parseDate($data['to'])->addDay())));
        if (isset($data['cursor'])) {
            $cursor = (new Attachment)->resolveRouteBinding($data['cursor']);
            abort_unless($cursor && (clone $query)->whereKey($cursor->id)->exists(), 404);
            $query->where('id', '<', $cursor->id);
        }
        $limit = $data['limit'] ?? 50;
        $page = $query->with(['uploader', 'fileInspection'])->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $page->count() > $limit;
        $page = $page->take($limit)->values();

        $formatter = app(RegionalDisplayFormatter::class);

        return response()->json([
            'attachments' => $page->map(fn (Attachment $attachment) => [
                'id' => $attachment->getRouteKey(),
                'name' => $attachment->file_name,
                'type' => $attachment->file_type,
                'size' => $attachment->fileInspection?->file_size,
                'sender' => $attachment->uploader?->name,
                'created_at' => $attachment->created_at?->toIso8601String(),
                'created_at_display' => $attachment->created_at ? $formatter->chatTimestamp($attachment->created_at) : null,
                'message_id' => $attachment->attachable_id,
                'url' => route('attachments.show', $attachment, absolute: false),
                'format_checked' => $attachment->fileInspection?->status === 'VALIDATED',
            ]),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore ? $page->last()->getRouteKey() : null,
        ]);
    }

    private function formatConversation(Conversation $conversation, ?bool $muted = null): array
    {
        $partner = $conversation->getPartner(auth()->id());
        $latestMessage = $conversation->latestMessage;
        $formatter = app(RegionalDisplayFormatter::class);
        $latestAt = $latestMessage?->created_at;
        $latestDisplay = $latestAt ? $formatter->chatTimestamp($latestAt) : null;
        $latestRelative = $latestAt ? $latestAt->copy()->locale(app()->getLocale())->diffForHumans() : null;

        return [
            'id' => $conversation->getRouteKey(),
            'context_label' => $conversation->context_label,
            'context_type' => $conversation->conversable_type === PurchaseRequisition::class ? 'PR' : 'PO',
            'partner_name' => $this->displayName($partner),
            'partner_role' => $partner?->role,
            'partner_avatar_url' => $partner?->avatarUrlForPeer(auth()->user()),
            'latest_preview' => $latestMessage ? Str::limit($latestMessage->body, 70) : __('notifications.conversation.no_messages'),
            'latest_time' => $latestDisplay && $latestRelative ? $latestDisplay.' · '.$latestRelative : $latestDisplay,
            'latest_time_display' => $latestDisplay,
            'latest_time_relative' => $latestRelative,
            'latest_at' => $latestAt?->toIso8601String(),
            'unread_count' => array_key_exists('unread_messages_count', $conversation->getAttributes())
                ? (int) $conversation->unread_messages_count
                : $conversation->unreadCountFor(auth()->id()),
            'status' => $conversation->status ?? Conversation::STATUS_OPEN,
            'status_label' => $conversation->statusLabelFor(auth()->user()),
            'status_badge_class' => $conversation->statusBadgeClassFor(auth()->user()),
            'sla' => ConversationPresenter::slaMeta($conversation, auth()->user()),
            'muted' => $muted ?? (auth()->check()
                && $this->preferenceService->isMuted(auth()->user(), NotificationMute::TYPE_CONVERSATION, $conversation->id)),
        ];
    }

    private function formatMessage(Message $message): array
    {
        $formatter = app(RegionalDisplayFormatter::class);
        $name = $message->type === 'system' ? __('negotiation.system') : ($message->sender?->name ?? __('notifications.conversation.user'));
        $avatarUrl = ($message->type === 'system' || ! $message->sender)
            ? null
            : $message->sender->avatarUrlForPeer(auth()->user());

        $senderKey = $message->type === 'system'
            ? 'system'
            : ($message->sender_id ? substr(hash('sha256', 'msg-sender:'.$message->sender_id), 0, 12) : 'unknown');

        return [
            'id' => $message->id,
            'sender_key' => $senderKey,
            'sender_name' => $name,
            'sender_avatar_url' => $avatarUrl,
            'sender' => [
                'name' => $name,
                'avatar_url' => $avatarUrl,
            ],
            'body' => $message->body,
            'visibility' => $message->visibility,
            'type' => $message->type,
            'client_message_id' => $message->client_message_id,
            'negotiation_offer_version_id' => $message->negotiation_offer_version_id,
            'created_at' => $message->created_at?->toIso8601String(),
            'business_date' => $message->created_at ? $formatter->chatDateKey($message->created_at) : null,
            'business_date_label' => $message->created_at ? $formatter->chatDateLabel($message->created_at) : null,
            'time' => $message->created_at ? $formatter->chatTimestamp($message->created_at) : null,
            'time_short' => $message->created_at ? $formatter->chatTimeShort($message->created_at) : null,
            'is_me' => $message->type !== 'system' && $message->sender_id === auth()->id(),
            'is_read' => $message->type !== 'system' && $message->sender_id === auth()->id() && $message->read_at !== null,
            'read_at' => $message->read_at?->toIso8601String(),
            'read_at_display' => $message->read_at ? $formatter->chatTimestamp($message->read_at) : null,
            'attachments' => $message->attachments->map(fn ($attachment) => [
                'id' => $attachment->getRouteKey(),
                'name' => $attachment->file_name,
                'type' => $attachment->file_type,
                'url' => route('attachments.show', $attachment, absolute: false),
            ])->values(),
        ];
    }

    private function displayName(?User $user): string
    {
        if (! $user) {
            return __('notifications.conversation.user');
        }

        if ($user->role === 'supplier') {
            return $user->supplier->company_name ?? $user->name;
        }

        return $user->name;
    }
}
