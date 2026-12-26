<?php

namespace App\Services\Procurement;

use App\Enums\PurchaseOrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Allows Purchasing to explicitly short-close a Purchase Order that was partially delivered
 * (short-shipment) after all scheduled shipments have arrived and been QC-inspected,
 * transitioning it to `completed` with an immutable audit trail so it enters the Quantity KPI.
 */
class PurchaseOrderShortCloseService
{
    public function shortClose(PurchaseOrder $po, User $actor, string $reason): PurchaseOrder
    {
        if (! $actor->isAuthenticationEligible() || (! $actor->isPurchasing() && ! $actor->isAdmin())) {
            throw new BusinessRuleException(__('purchasing.short_close.errors.unauthorized'));
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new BusinessRuleException(__('purchasing.short_close.errors.reason_required'));
        }

        return DB::transaction(function () use ($po, $actor, $trimmedReason): PurchaseOrder {
            /** @var PurchaseOrder $lockedPo */
            $lockedPo = PurchaseOrder::query()->whereKey($po->id)->lockForUpdate()->firstOrFail();

            if (! in_array((string) $lockedPo->status, ['active', 'overdue', 'claim_needed'], true)) {
                throw new BusinessRuleException(__('purchasing.short_close.errors.invalid_status'));
            }

            if (! $lockedPo->qcInspections()->exists()) {
                throw new BusinessRuleException(__('purchasing.short_close.errors.requires_qc'));
            }

            $hasInTransitShipment = $lockedPo->shipmentItems()
                ->whereHas('shipment', static fn ($q) => $q->where('status', Shipment::STATUS_SUBMITTED))
                ->exists();

            if ($hasInTransitShipment) {
                throw new BusinessRuleException(__('purchasing.short_close.errors.has_in_transit_shipment'));
            }

            if ($lockedPo->hasArrivedShipmentsAwaitingQc()) {
                throw new BusinessRuleException(__('purchasing.short_close.errors.has_uninspected_shipment'));
            }

            $hasOpenClaim = $lockedPo->materialClaims()
                ->whereIn('status', ['pending', 'responded', 'escalated'])
                ->exists();

            if ($hasOpenClaim) {
                throw new BusinessRuleException(__('purchasing.short_close.errors.has_open_claim'));
            }

            return app(PurchaseOrderStateEngine::class)->transition(
                model: $lockedPo,
                target: PurchaseOrderStatus::COMPLETED,
                actor: $actor,
                reason: $trimmedReason,
                metadata: [
                    'attributes' => [
                        'short_closed_at' => now(),
                        'short_closed_by' => $actor->id,
                        'short_close_reason' => $trimmedReason,
                    ],
                ],
            );
        }, 3);
    }
}
