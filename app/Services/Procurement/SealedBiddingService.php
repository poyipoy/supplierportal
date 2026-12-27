<?php

namespace App\Services\Procurement;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Purchasing\PurchasingController;
use App\Models\NegotiationThread;
use App\Models\PrBiddingEvent;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Opens sealed offers: once, after the deadline, by a Purchasing user. */
class SealedBiddingService
{
    /** @throws BusinessRuleException */
    public function open(PurchaseRequisition $requisition, User $actor): void
    {
        abort_unless($actor->role === 'purchasing' && $actor->isAuthenticationEligible(), 403);

        DB::transaction(function () use ($requisition, $actor): void {
            $pr = PurchaseRequisition::query()->whereKey($requisition->id)->lockForUpdate()->firstOrFail();

            if (! $pr->is_sealed) {
                throw new BusinessRuleException(__('purchasing.sealed.not_sealed'));
            }
            // A second click, or a colleague opening at the same moment, changes nothing.
            if ($pr->offers_opened_at !== null) {
                return;
            }
            if (! in_array($pr->status, QuotationDeadlineService::EXTENDABLE_STATUSES, true)) {
                throw new BusinessRuleException(__('purchasing.sealed.not_open'));
            }
            if (! $pr->isQuotationClosed()) {
                throw new BusinessRuleException(__('purchasing.sealed.before_deadline', [
                    'deadline' => BusinessTime::format($pr->quotation_deadline_at, 'd/m/Y H:i'),
                ]));
            }

            $pr->forceFill(['offers_opened_at' => now(), 'offers_opened_by' => $actor->id])->save();
            PrBiddingEvent::create([
                'pr_id' => $pr->id,
                'event' => PrBiddingEvent::OFFERS_OPENED,
                'payload' => ['quotations' => Quotation::query()->where('pr_id', $pr->id)->whereNotNull('submitted_at')->count()],
                'actor_id' => $actor->id,
            ]);
            // The buyer could not act before now, so their negotiation turn starts here.
            NegotiationThread::query()->where('pr_id', $pr->id)->where('turn', 'BUYER')
                ->update(['turn_started_at' => BusinessTime::toStorage(BusinessTime::now())]);

            DB::afterCommit(static function (): void {
                PurchaseOrder::bumpTotalsCacheVersion();
                Cache::forget(PurchasingController::DASHBOARD_WIDGETS_CACHE_KEY);
                AnalyticsCacheVersion::bump('purchasing');
            });
        });
    }
}
