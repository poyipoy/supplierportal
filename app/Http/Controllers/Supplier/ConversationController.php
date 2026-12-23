<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\NegotiationThread;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\ConversationPresenter;
use App\Support\Grid\ConversationGridBuilder;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\Negotiation\NegotiationPresenter;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    /**
     * List all conversations owned by the logged-in supplier.
     * Required: filter supplier_user_id = auth()->id().
     */
    public function index(Request $request, UserPreferenceService $preferences)
    {
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        return view('supplier.conversations.index', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'supplier.conversations', $request),
            'gridColumns' => ConversationGridBuilder::columns(isSupplier: true),
            'initialSearch' => trim((string) $request->query('search', '')),
            'initialFilters' => [],
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Supplier Conversations.
     * STRICT ISOLATION: scoped to `conversations.supplier_user_id = auth()->id()`.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        return ConversationGridBuilder::response(
            request: $request,
            actor: $request->user(),
            isSupplier: true,
            regionalFormatter: $regionalFormatter,
        );
    }

    /**
     * Display the conversation page.
     */
    public function show($id)
    {
        $conversation = Conversation::with(['conversable', 'supplierUser', 'purchasingUser', 'latestMessage.sender'])
            ->findOrFail($id);

        $this->authorize('view', $conversation);

        // Mark all unread messages as read
        $conversation->markVisibleRead(auth()->user());

        $hasMoreMessages = $conversation->loadRecentMessages();

        $chatContext = ConversationPresenter::context($conversation, auth()->user());
        $quickActions = ConversationPresenter::quickActions($conversation, auth()->user());
        $messageTemplates = ConversationPresenter::templates($conversation, auth()->user());

        if (NegotiationFeatures::workspaceEnabled()) {
            $negotiationThread = NegotiationThread::where('conversation_id', $conversation->id)->first();
            $negotiationState = $negotiationThread ? NegotiationPresenter::state($negotiationThread, auth()->user()) : null;

            return view('conversations.workspace', compact('conversation', 'chatContext', 'quickActions', 'messageTemplates', 'hasMoreMessages', 'negotiationThread', 'negotiationState'));
        }

        return view('conversations.show', compact('conversation', 'chatContext', 'quickActions', 'messageTemplates', 'hasMoreMessages'));
    }
}
