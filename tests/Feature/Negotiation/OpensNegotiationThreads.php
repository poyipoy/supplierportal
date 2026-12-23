<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\Conversation;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\Negotiation\OfferVersionRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Opens a SUBMITTED thread with a baseline v1 over a real quotation and a
 * conversation owned by $this->purchasing. Requires ProcurementFixtures.
 */
trait OpensNegotiationThreads
{
    protected function openThread(array $offers = [], ?callable $beforeBaseline = null): array
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition([[], []]);
        $quotation = $this->createQuotation($pr, $offers);
        $conversation = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        if ($beforeBaseline !== null) {
            $beforeBaseline($quotation);
        }

        $thread = DB::transaction(function () use ($pr, $quotation): NegotiationThread {
            PurchaseRequisition::whereKey($pr->id)->lockForUpdate()->firstOrFail();
            PrItem::where('pr_id', $pr->id)->orderBy('id')->lockForUpdate()->get();
            $locked = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();

            return app(OfferVersionRecorder::class)->baselineForLockedQuotation($locked);
        });
        $this->assertSame(NegotiationStatus::SUBMITTED, $thread->status);
        $this->assertSame($conversation->id, $thread->conversation_id);

        return ['thread' => $thread->fresh(), 'quotation' => $quotation, 'conversation' => $conversation];
    }
}
