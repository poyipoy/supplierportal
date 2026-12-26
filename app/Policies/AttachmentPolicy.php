<?php

namespace App\Policies;

use App\Models\Attachment;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Models\MaterialClaim;
use App\Models\Message;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Models\SupplierAudit;
use App\Models\SupplierImportLegalDocument;
use App\Models\SupplierOverpaymentRefund;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class AttachmentPolicy
{
    /**
     * Admin & Purchasing boleh melihat semua attachment.
     * QC boleh melihat attachment inspeksi dan PO.
     * Supplier hanya boleh melihat attachment milik datanya sendiri.
     */
    public function view(User $user, Attachment $attachment): bool
    {
        if (! $user->isAuthenticationEligible()) {
            return false;
        }

        $attachable = $attachment->attachable;

        if (! $attachable) {
            return false;
        }

        if ($attachable instanceof Message) {
            return $attachable->exists && Message::query()->visibleTo($user)->whereKey($attachable->id)->exists();
        }

        if ($attachable instanceof SupplierAudit) {
            if (! Gate::forUser($user)->allows('view', $attachable)) {
                return false;
            }

            return $user->role !== 'supplier'
                || ($attachable->status === SupplierAudit::STATUS_RESULT_PUBLISHED
                    && (int) $attachable->resultAttachments()->value('id') === (int) $attachment->id);
        }

        // A sealed offer's files are part of the offer: only its own supplier reads them.
        $offer = match (true) {
            $attachable instanceof Quotation => $attachable,
            $attachable instanceof QuotationItem => $attachable->quotation,
            default => null,
        };
        if ($offer?->isSealedFor($user) === true) {
            return false;
        }

        // Admin & Purchasing: akses penuh
        if ($user->role === 'admin') {
            return true;
        }
        if ($user->role === 'purchasing' && $attachment->attachable_type !== SupplierOverpaymentRefund::class) {
            return true;
        }

        $type = $attachment->attachable_type;

        if (in_array($user->role, ['finance', 'accounting'], true)) {
            return in_array($type, [
                SupplierOverpaymentRefund::class,
                LocalPurchaseOrder::class,
                LocalGoodsReceipt::class,
            ], true);
        }

        // ── QC ──
        if ($user->role === 'qc') {
            return in_array($type, [
                QcInspection::class,
                MaterialClaim::class,
            ], true);
        }

        // ── Supplier ── hanya data milik sendiri
        if ($user->role === 'supplier') {
            return match ($type) {
                Quotation::class => $user->hasSupplierScope('import')
                    && (int) $attachable->supplier_id === (int) $user->id,

                QuotationItem::class => $user->hasSupplierScope('import')
                    && $attachable->quotation
                    && (int) $attachable->quotation->supplier_id === (int) $user->id,

                PurchaseOrder::class => $user->hasSupplierScope('import')
                    && (int) $attachable->supplier_id === (int) $user->id,

                QcInspection::class => $user->hasSupplierScope('import')
                    && $attachable->purchaseOrder
                    && (int) $attachable->purchaseOrder->supplier_id === (int) $user->id,

                MaterialClaim::class => $user->hasSupplierScope('import')
                    && (int) $attachable->supplier_id === (int) $user->id,

                ShipmentDocument::class => $user->hasSupplierScope('import')
                    && $attachable->shipment
                    && (int) $attachable->shipment->supplier_id === (int) $user->id,

                // Q6B: shipment MTC, owner only.
                Shipment::class => $user->hasSupplierScope('import')
                    && (int) $attachable->supplier_id === (int) $user->id,

                SupplierImportLegalDocument::class => $user->hasSupplierScope('import')
                    && (int) $attachable->supplier_id === (int) $user->id,

                SupplierOverpaymentRefund::class, LocalPurchaseOrder::class => $user->hasSupplierScope('local')
                    && (int) $attachable->supplier_id === (int) $user->id,

                // GR evidence is visible to the owning local supplier until the GR is cancelled.
                LocalGoodsReceipt::class => $user->hasSupplierScope('local')
                    && ! $attachable->isCancelled()
                    && (int) $attachable->purchaseOrder?->supplier_id === (int) $user->id,

                default => false,
            };
        }

        return false;
    }
}
