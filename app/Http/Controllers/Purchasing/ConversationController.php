<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\NegotiationThread;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\Negotiation\ConversationAccessService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\ConversationPresenter;
use App\Support\Grid\ConversationGridBuilder;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\Negotiation\NegotiationPresenter;
use App\Support\PurchasingNavigation;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    /**
     * List all conversations owned by the logged-in purchasing user.
     */
    public function index(Request $request, UserPreferenceService $preferences)
    {
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        return view('purchasing.conversations.index', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'purchasing.conversations', $request),
            'gridColumns' => ConversationGridBuilder::columns(isSupplier: false),
            'initialSearch' => trim((string) $request->query('search', '')),
            'initialFilters' => [],
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Conversations.
     * STRICT ISOLATION: scoped to `conversations.purchasing_user_id = auth()->id()`.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        return ConversationGridBuilder::response(
            request: $request,
            actor: $request->user(),
            isSupplier: false,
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

    /**
     * Start a new conversation or redirect to the existing one.
     * Konteks: PR (Purchase Requisition).
     */
    public function startFromPr($pr_id, $supplier_id)
    {
        $pr = PurchaseRequisition::findOrFail($pr_id);

        $quotation = Quotation::where('pr_id', $pr_id)->where('supplier_id', $supplier_id)
            ->whereIn('status', Quotation::CHAT_STATUSES)->latest('updated_at')->first();

        if (! $quotation) {
            return back()->with('error', __('purchasing.copy.this_supplier_does_not_have_a_quotation_for_this_requisition_yet'));
        }

        $conversation = app(ConversationAccessService::class)->start($quotation, request());

        if (request()->expectsJson()) {
            return response()->json([
                'success' => true,
                'conversation_id' => $conversation->getRouteKey(),
            ]);
        }

        $showParameters = [$conversation];
        if (PurchasingNavigation::isSafeUrl(request()->input('return_url'))) {
            $showParameters['return_url'] = request()->input('return_url');
        }

        return redirect()->route('purchasing.conversations.show', $showParameters);
    }

    /**
     * Start a new conversation or redirect to the existing one.
     * Konteks: PO (Purchase Order).
     */
    public function startFromPo($po_id)
    {
        $po = PurchaseOrder::findOrFail($po_id);
        $supplier_id = $po->supplier_id;

        // Find an existing conversation.
        $conversation = Conversation::where('conversable_type', PurchaseOrder::class)
            ->where('conversable_id', $po_id)
            ->where('purchasing_user_id', auth()->id())
            ->where('supplier_user_id', $supplier_id)
            ->first();

        if (! $conversation) {
            $conversation = Conversation::create([
                'conversable_type' => PurchaseOrder::class,
                'conversable_id' => $po_id,
                'purchasing_user_id' => auth()->id(),
                'supplier_user_id' => $supplier_id,
            ]);
        }

        if (request()->expectsJson()) {
            return response()->json([
                'success' => true,
                'conversation_id' => $conversation->getRouteKey(),
            ]);
        }

        $showParameters = [$conversation];
        if (PurchasingNavigation::isSafeUrl(request()->input('return_url'))) {
            $showParameters['return_url'] = request()->input('return_url');
        }

        return redirect()->route('purchasing.conversations.show', $showParameters);
    }
}
