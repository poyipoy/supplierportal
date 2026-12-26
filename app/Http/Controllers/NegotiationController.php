<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\NegotiationThread;
use App\Models\PurchaseRequisition;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\Negotiation\NegotiationPresenter;
use App\Support\Negotiation\OfferVersionComparator;
use Illuminate\Http\Request;

class NegotiationController extends Controller
{
    public function state(Request $request, NegotiationThread $negotiation)
    {
        $this->check($negotiation);

        $data = ['negotiation' => NegotiationPresenter::state($negotiation, $request->user())];
        if ($request->user()->role === 'purchasing' && $negotiation->conversation) {
            $data['participants'] = NegotiationPresenter::participants($negotiation->conversation);
        }
        $data['related_conversations'] = Conversation::query()
            ->forUser($request->user())->where('conversable_type', PurchaseRequisition::class)
            ->where('conversable_id', $negotiation->pr_id)->where('supplier_user_id', $negotiation->supplier_id)
            ->when($negotiation->conversation_id !== null, fn ($q) => $q->where('id', '!=', $negotiation->conversation_id))
            ->orderBy('id')->get()->map(fn ($chat) => [
                'id' => $chat->getRouteKey(),
                'url' => route($request->user()->isSupplier() ? 'supplier.conversations.show' : 'purchasing.conversations.show', $chat, absolute: false),
            ])->values();

        return response()->json($data);
    }

    public function versions(Request $request, NegotiationThread $negotiation)
    {
        $this->check($negotiation);
        $data = $request->validate(['cursor' => 'nullable|integer|min:0', 'limit' => 'nullable|integer|min:1|max:100']);
        $limit = $data['limit'] ?? 50;
        if ($negotiation->quotation?->isSealedFor($request->user())) {
            return response()->json(['versions' => [], 'has_more' => false, 'next_cursor' => null]);
        }
        $versions = $negotiation->versions()->where('offer_version', '>', $data['cursor'] ?? 0)
            ->with('lines')->orderBy('offer_version')->limit($limit + 1)->get();
        $hasMore = $versions->count() > $limit;
        $versions = $versions->take($limit)->values();

        return response()->json([
            'versions' => $versions->map(fn ($version) => NegotiationPresenter::version($version, $request->user())),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore ? $versions->last()->offer_version : null,
        ]);
    }

    public function compare(Request $request, NegotiationThread $negotiation, OfferVersionComparator $comparator)
    {
        $this->check($negotiation);
        $data = $request->validate(['from' => 'required|integer|min:1', 'to' => 'required|integer|min:1']);
        abort_if($negotiation->quotation?->isSealedFor($request->user()) === true, 403, __('purchasing.sealed.decision_blocked'));
        $from = $negotiation->versions()->with('lines')->where('offer_version', $data['from'])->firstOrFail();
        $to = $negotiation->versions()->with('lines')->where('offer_version', $data['to'])->firstOrFail();

        return response()->json($comparator->compare($from, $to));
    }

    private function check(NegotiationThread $thread): void
    {
        abort_unless(NegotiationFeatures::workspaceEnabled(), 404);
        $this->authorize('view', $thread);
    }
}
