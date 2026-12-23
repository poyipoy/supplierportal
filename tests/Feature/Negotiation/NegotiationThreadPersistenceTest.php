<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Enums\NegotiationTurn;
use App\Exceptions\BusinessRuleException;
use App\Models\NegotiationThread;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\Negotiation\NegotiationStateEngine;
use App\Services\PrItemAwardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationThreadPersistenceTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    public function test_a_submitted_thread_can_be_countered_and_reloaded(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $thread = $this->submitThread($quotation);

        $updated = DB::transaction(function () use ($quotation, $thread) {
            PurchaseRequisition::whereKey($quotation->pr_id)->lockForUpdate()->firstOrFail();
            Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();

            return app(NegotiationStateEngine::class)->transition($thread, NegotiationStatus::COUNTERED, [
                'response_due_date' => '2099-01-01',
            ]);
        });

        $stored = $updated->fresh();
        $this->assertSame(NegotiationStatus::COUNTERED, $stored->status);
        $this->assertSame(NegotiationTurn::SUPPLIER, $stored->turn);
        $this->assertSame('2099-01-01', $stored->response_due_date->toDateString());
        $this->assertSame($quotation->id, $stored->quotation->id);
        $this->assertSame($stored->id, (new NegotiationThread)->resolveRouteBinding($stored->getRouteKey())->id);
    }

    public function test_a_referenced_quotation_blocks_user_transitions_without_changing_the_thread(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $thread = $this->submitThread($quotation);
        $prItem = $pr->items->sole();
        app(PrItemAwardService::class)->awardItem($prItem, $quotation->items->sole(), $this->purchasing);

        $this->assertSame('AWARDED', $thread->fresh()->lockReason());
        try {
            DB::transaction(function () use ($quotation, $thread) {
                PurchaseRequisition::whereKey($quotation->pr_id)->lockForUpdate()->firstOrFail();
                Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();

                app(NegotiationStateEngine::class)->transition($thread, NegotiationStatus::COUNTERED);
            });
            $this->fail('An awarded quotation must remain locked.');
        } catch (BusinessRuleException) {
            $this->assertSame(NegotiationStatus::SUBMITTED, $thread->fresh()->status);
            $this->assertSame(NegotiationTurn::BUYER, $thread->fresh()->turn);
        }
    }

    private function submitThread(Quotation $quotation): NegotiationThread
    {
        return DB::transaction(function () use ($quotation): NegotiationThread {
            PurchaseRequisition::whereKey($quotation->pr_id)->lockForUpdate()->firstOrFail();
            Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();

            return app(NegotiationStateEngine::class)->transition(new NegotiationThread([
                'quotation_id' => $quotation->id,
                'pr_id' => $quotation->pr_id,
                'supplier_id' => $quotation->supplier_id,
            ]), NegotiationStatus::SUBMITTED);
        });
    }
}
