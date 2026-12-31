<?php

namespace App\Services\DocumentChain;

use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Models\PaymentBatch;
use App\Models\PaymentItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\HashidCodec;
use App\Support\PortalContext;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DocumentChainResolverService
{
    /**
     * Resolve the contextual document chain, previewable PDFs, and SLA summary
     * while enforcing strict role, domain, policy, and supplier ownership boundaries.
     *
     * @return array{
     *     entity_type: string,
     *     title: string,
     *     subtitle: string,
     *     status: string,
     *     status_tone: string,
     *     nodes: list<array{type: string, label: string, reference: string, status: string, tone: string, date: ?string, url: ?string, current: bool}>,
     *     documents: list<array{label: string, filename: string, url: string}>,
     *     sla_summary: list<array{label: string, value: string, tone: string}>
     * }
     */
    public function resolve(User $actor, string $entityType, int|string $idOrHash): array
    {
        if (! $actor->is_active) {
            throw new AccessDeniedHttpException;
        }

        $id = $this->resolveId($idOrHash);

        return match ($entityType) {
            'import-pr' => $this->resolveImportPr($actor, $id),
            'import-po' => $this->resolveImportPo($actor, $id),
            'local-po' => $this->resolveLocalPo($actor, $id),
            'local-invoice' => $this->resolveLocalInvoice($actor, $id),
            'payment-batch' => $this->resolvePaymentBatch($actor, $id),
            default => throw new NotFoundHttpException,
        };
    }

    /** The same lookup and checks as resolve(), for callers that need only the document. */
    public function authorizedDocument(User $actor, string $entityType, int|string $idOrHash): Model
    {
        if (! $actor->is_active) {
            throw new AccessDeniedHttpException;
        }

        $id = $this->resolveId($idOrHash);

        return match ($entityType) {
            'import-pr' => $this->importPr($actor, $id),
            'import-po' => $this->importPo($actor, $id),
            'local-po' => $this->localPo($actor, $id),
            'local-invoice' => $this->localInvoice($actor, $id),
            'payment-batch' => $this->paymentBatch($actor, $id),
            default => throw new NotFoundHttpException,
        };
    }

    private function resolveId(int|string $idOrHash): int
    {
        if (is_int($idOrHash)) {
            return $idOrHash;
        }

        $decoded = HashidCodec::decode($idOrHash);
        if ($decoded === null || HashidCodec::encode($decoded) !== $idOrHash) {
            throw new NotFoundHttpException;
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function importPr(User $actor, int $id): PurchaseRequisition
    {
        $menuAccess = app(MenuAccessService::class);

        if ($actor->isSupplier()) {
            if (! $actor->hasSupplierScope('import')
                || ! $menuAccess->canAccessAnySlug($actor, ['supplier-import.requests', 'supplier-import.quotations'], PortalContext::SCOPE_IMPORT)) {
                throw new AccessDeniedHttpException;
            }

            $pr = PurchaseRequisition::query()
                ->accessibleBySupplier($actor->id)
                ->with(['cancelledInvitedSuppliers' => fn ($q) => $q->where('users.id', $actor->id)])
                ->whereKey($id)
                ->first();

            if (! $pr) {
                throw new AccessDeniedHttpException;
            }

            return $pr;
        }

        if (! in_array($actor->role, ['admin', 'purchasing'], true)) {
            throw new AccessDeniedHttpException;
        }
        if ($actor->role === 'purchasing' && ! $menuAccess->canAccessSlug($actor, 'purchasing.requisitions')) {
            throw new AccessDeniedHttpException;
        }

        return PurchaseRequisition::query()->findOrFail($id);
    }

    private function importPo(User $actor, int $id): PurchaseOrder
    {
        $menuAccess = app(MenuAccessService::class);

        if ($actor->isSupplier()) {
            if (! $actor->hasSupplierScope('import')
                || ! $menuAccess->canAccessAnySlug($actor, ['supplier-import.purchase-orders', 'supplier-import.shipments', 'supplier-import.claims'], PortalContext::SCOPE_IMPORT)) {
                throw new AccessDeniedHttpException;
            }

            $po = PurchaseOrder::query()
                ->where('supplier_id', $actor->id)
                ->whereKey($id)
                ->first();

            if (! $po) {
                throw new AccessDeniedHttpException;
            }
        } else {
            if ($actor->role === 'purchasing' && ! $menuAccess->canAccessSlug($actor, 'purchasing.purchase-orders')) {
                throw new AccessDeniedHttpException;
            }
            if ($actor->role === 'qc' && ! $menuAccess->canAccessSlug($actor, 'qc.inspections')) {
                throw new AccessDeniedHttpException;
            }
            $po = PurchaseOrder::query()->findOrFail($id);
        }

        Gate::forUser($actor)->authorize('view', $po);

        return $po;
    }

    private function resolveImportPr(User $actor, int $id): array
    {
        $pr = $this->importPr($actor, $id);

        if ($actor->isSupplier()) {
            $prReference = ($pr->pr_number !== null && trim((string) $pr->pr_number) !== '')
                ? (string) $pr->pr_number
                : __('purchasing.copy.draft');

            if ($pr->isCancelledForSupplier($actor->id)) {
                $cancelledAt = $pr->supplierCancelledAt($actor->id);

                return [
                    'entity_type' => 'import-pr',
                    'title' => $prReference,
                    'subtitle' => __('smart_panel.node_types.pr'),
                    'status' => StatusHelper::prLabel('cancelled'),
                    'status_tone' => 'error',
                    'nodes' => [
                        [
                            'type' => 'PR',
                            'label' => __('smart_panel.node_types.pr'),
                            'reference' => $prReference,
                            'status' => StatusHelper::prLabel('cancelled'),
                            'tone' => 'error',
                            'date' => $this->businessDay($cancelledAt) ?? $this->businessDay($pr->created_at),
                            'url' => $this->menuAwareRoutePath($actor, 'supplier.requests.show', $pr, PortalContext::SCOPE_IMPORT),
                            'current' => true,
                        ],
                    ],
                    'documents' => [],
                    'sla_summary' => [],
                ];
            }
        }

        $prReference = ($pr->pr_number !== null && trim((string) $pr->pr_number) !== '')
            ? (string) $pr->pr_number
            : __('purchasing.copy.draft');

        $nodes = [
            [
                'type' => 'PR',
                'label' => __('smart_panel.node_types.pr'),
                'reference' => $prReference,
                'status' => StatusHelper::prLabel($pr->statusFor($actor)),
                'tone' => StatusHelper::prTone($pr->statusFor($actor)),
                'date' => $this->businessDay($pr->created_at),
                'url' => $actor->isSupplier()
                    ? $this->menuAwareRoutePath($actor, 'supplier.requests.show', $pr, PortalContext::SCOPE_IMPORT)
                    : $this->menuAwareRoutePath($actor, 'purchasing.requisitions.show', $pr),
                'current' => true,
            ],
        ];

        $quotationsQuery = $pr->quotations()->orderBy('id');
        if ($actor->isSupplier()) {
            $quotationsQuery->where('supplier_id', $actor->id);
        }

        $quotations = $quotationsQuery->get();
        foreach ($quotations as $quotation) {
            $isSealed = ! $actor->isSupplier() && $pr->hasSealedOffers();
            // "All unavailable" or a revision is part of the offer itself.
            $status = $isSealed && $quotation->status !== Quotation::STATUS_DRAFT
                ? Quotation::STATUS_SUBMITTED
                : (string) $quotation->status;
            $nodes[] = [
                'type' => 'QUOTATION',
                'label' => __('smart_panel.node_types.quotation'),
                'reference' => 'QUO-'.$quotation->hashid,
                'status' => StatusHelper::quotationLabel($status),
                'tone' => StatusHelper::quotationTone($status),
                'date' => $this->businessDay($quotation->submitted_at) ?? $this->businessDay($quotation->created_at),
                'url' => match (true) {
                    $isSealed => null,
                    $actor->isSupplier() => $this->menuAwareRoutePath($actor, 'supplier.quotations.show', $quotation, PortalContext::SCOPE_IMPORT),
                    default => $this->menuAwareRoutePath($actor, 'purchasing.quotations.show', $quotation),
                },
                'current' => false,
            ];
        }

        $poIds = $quotations->isEmpty()
            ? []
            : PurchaseOrder::query()
                ->when($actor->isSupplier(), fn ($q) => $q->where('supplier_id', $actor->id))
                ->whereHas('quotations', fn ($q) => $q->whereIn('quotations.id', $quotations->pluck('id')))
                ->pluck('id')
                ->all();

        $pos = empty($poIds)
            ? collect()
            : PurchaseOrder::query()
                ->when($actor->isSupplier(), fn ($q) => $q->where('supplier_id', $actor->id))
                ->whereIn('id', $poIds)
                ->with('shipmentItems.shipment')
                ->orderBy('id')
                ->get();

        foreach ($pos as $po) {
            $nodes[] = [
                'type' => 'PO',
                'label' => __('smart_panel.node_types.po'),
                'reference' => $po->po_number,
                'status' => StatusHelper::poLabel((string) $po->status, $po->is_overdue, $po->hasActiveShipments()),
                'tone' => StatusHelper::poTone((string) $po->status, $po->is_overdue, $po->hasActiveShipments()),
                'date' => $this->businessDay($po->created_at),
                'url' => $actor->isSupplier()
                    ? $this->menuAwareRoutePath($actor, 'supplier.purchase-orders.show', $po, PortalContext::SCOPE_IMPORT)
                    : $this->menuAwareRoutePath($actor, 'purchasing.purchase-orders.show', $po),
                'current' => false,
            ];
        }

        $slaSummary = [
            [
                'label' => __('smart_panel.sla.created_date'),
                'value' => $this->businessDay($pr->created_at) ?? '—',
                'tone' => 'neutral',
            ],
            [
                'label' => __('smart_panel.sla.quotations_count'),
                'value' => (string) $quotations->count(),
                'tone' => $quotations->isNotEmpty() ? 'info' : 'warning',
            ],
        ];

        return [
            'entity_type' => 'import-pr',
            'title' => $prReference,
            'subtitle' => __('smart_panel.node_types.pr'),
            'status' => StatusHelper::prLabel($pr->statusFor($actor)),
            'status_tone' => StatusHelper::prTone($pr->statusFor($actor)),
            'nodes' => $nodes,
            'documents' => [],
            'sla_summary' => $slaSummary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveImportPo(User $actor, int $id): array
    {
        $po = $this->importPo($actor, $id);

        $po->loadMissing([
            'quotations.purchaseRequisition',
            'shipmentItems.shipment',
            'qcInspections',
            'materialClaims',
            'attachments',
        ]);

        $nodes = [];
        $seenPrIds = [];

        foreach ($po->quotations as $quotation) {
            if ($actor->isSupplier() && (int) $quotation->supplier_id !== (int) $actor->id) {
                continue;
            }

            $pr = $quotation->purchaseRequisition;
            if ($pr && ! in_array($pr->id, $seenPrIds, true)) {
                $seenPrIds[] = $pr->id;
                $nodes[] = [
                    'type' => 'PR',
                    'label' => __('smart_panel.node_types.pr'),
                    'reference' => $pr->pr_number,
                    'status' => StatusHelper::prLabel($pr->statusFor($actor)),
                    'tone' => StatusHelper::prTone($pr->statusFor($actor)),
                    'date' => $this->businessDay($pr->created_at),
                    'url' => $actor->isSupplier()
                        ? $this->menuAwareRoutePath($actor, 'supplier.requests.show', $pr, PortalContext::SCOPE_IMPORT)
                        : ($actor->role === 'qc' ? null : $this->menuAwareRoutePath($actor, 'purchasing.requisitions.show', $pr)),
                    'current' => false,
                ];
            }

            $nodes[] = [
                'type' => 'QUOTATION',
                'label' => __('smart_panel.node_types.quotation'),
                'reference' => 'QUO-'.$quotation->hashid,
                'status' => StatusHelper::quotationLabel((string) $quotation->status),
                'tone' => StatusHelper::quotationTone((string) $quotation->status),
                'date' => $this->businessDay($quotation->submitted_at) ?? $this->businessDay($quotation->created_at),
                'url' => $actor->isSupplier()
                    ? $this->menuAwareRoutePath($actor, 'supplier.quotations.show', $quotation, PortalContext::SCOPE_IMPORT)
                    : ($actor->role === 'qc' ? null : $this->menuAwareRoutePath($actor, 'purchasing.quotations.show', $quotation)),
                'current' => false,
            ];
        }

        $nodes[] = [
            'type' => 'PO',
            'label' => __('smart_panel.node_types.po'),
            'reference' => $po->po_number,
            'status' => StatusHelper::poLabel((string) $po->status, $po->is_overdue, $po->hasActiveShipments()),
            'tone' => StatusHelper::poTone((string) $po->status, $po->is_overdue, $po->hasActiveShipments()),
            'date' => $this->businessDay($po->created_at),
            'url' => $actor->isSupplier()
                ? $this->menuAwareRoutePath($actor, 'supplier.purchase-orders.show', $po, PortalContext::SCOPE_IMPORT)
                : ($actor->role === 'qc' ? null : $this->menuAwareRoutePath($actor, 'purchasing.purchase-orders.show', $po)),
            'current' => true,
        ];

        foreach ($po->shipments() as $shipment) {
            if ($actor->isSupplier() && (int) $shipment->supplier_id !== (int) $actor->id) {
                continue;
            }

            $nodes[] = [
                'type' => 'SHIPMENT',
                'label' => __('smart_panel.node_types.shipment'),
                'reference' => $shipment->shipment_number,
                'status' => StatusHelper::shipmentLabel((string) $shipment->status),
                'tone' => StatusHelper::shipmentTone((string) $shipment->status),
                'date' => $this->businessDay($shipment->shipped_at) ?? $this->businessDay($shipment->created_at),
                'url' => $actor->isSupplier()
                    ? $this->menuAwareRoutePath($actor, 'supplier.shipments.show', $shipment, PortalContext::SCOPE_IMPORT)
                    : ($actor->role === 'qc' ? null : $this->menuAwareRoutePath($actor, 'purchasing.shipments.show', $shipment)),
                'current' => false,
            ];
        }

        foreach ($po->qcInspections as $inspection) {
            $nodes[] = [
                'type' => 'QC',
                'label' => __('smart_panel.node_types.qc'),
                'reference' => 'QC-'.$inspection->hashid,
                'status' => StatusHelper::qcLabel((string) $inspection->status),
                'tone' => $inspection->status === 'ok' ? 'success' : 'danger',
                'date' => $this->businessDay($inspection->inspected_at),
                'url' => $actor->role === 'qc' ? $this->menuAwareRoutePath($actor, 'qc.inspections.show', $inspection) : null,
                'current' => false,
            ];
        }

        foreach ($po->materialClaims as $claim) {
            if ($actor->isSupplier() && (int) $claim->supplier_id !== (int) $actor->id) {
                continue;
            }

            $nodes[] = [
                'type' => 'CLAIM',
                'label' => __('smart_panel.node_types.claim'),
                'reference' => 'CLM-'.$claim->hashid,
                'status' => StatusHelper::claimLabel((string) $claim->status),
                'tone' => StatusHelper::claimTone((string) $claim->status),
                'date' => $this->businessDay($claim->created_at),
                'url' => $actor->isSupplier()
                    ? $this->menuAwareRoutePath($actor, 'supplier.claims.show', $claim, PortalContext::SCOPE_IMPORT)
                    : ($actor->role === 'qc' ? null : $this->menuAwareRoutePath($actor, 'purchasing.claims.show', $claim)),
                'current' => false,
            ];
        }

        $documents = [
            [
                'label' => __('smart_panel.documents.po_pdf'),
                'filename' => $po->po_number.'.pdf',
                'url' => PortalPath::routePath('shared.pdf.purchase-order', ['id' => $po, 'inline' => 1]),
                'download_url' => PortalPath::routePath('shared.pdf.purchase-order', $po),
            ],
        ];

        foreach ($po->attachments as $attachment) {
            $documents[] = [
                'label' => __('smart_panel.documents.po_attachment'),
                'filename' => $attachment->file_name,
                'url' => PortalPath::routePath('attachments.show', $attachment),
                'download_url' => PortalPath::routePath('attachments.show', ['attachment' => $attachment, 'download' => 1]),
            ];
        }

        $ackEnum = $po->acknowledgementStatusEnum();
        $slaSummary = [
            [
                'label' => __('purchasing.po_ack.title'),
                'value' => $ackEnum->label(),
                'tone' => $ackEnum->tone(),
            ],
            [
                'label' => __('purchasing.po_ack.target_delivery_date'),
                'value' => $this->calendarDay($po->estimated_arrival) ?? '—',
                'tone' => 'neutral',
            ],
            [
                'label' => __('purchasing.po_ack.promised_date'),
                'value' => $this->calendarDay($po->supplier_promised_date) ?? '—',
                'tone' => 'info',
            ],
        ];

        return [
            'entity_type' => 'import-po',
            'title' => $po->po_number,
            'subtitle' => __('smart_panel.node_types.po'),
            'status' => StatusHelper::poLabel((string) $po->status, $po->is_overdue, $po->hasActiveShipments()),
            'status_tone' => StatusHelper::poTone((string) $po->status, $po->is_overdue, $po->hasActiveShipments()),
            'nodes' => $nodes,
            'documents' => $documents,
            'sla_summary' => $slaSummary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function localPo(User $actor, int $id): LocalPurchaseOrder
    {
        $menuAccess = app(MenuAccessService::class);

        if ($actor->isSupplier()) {
            if (! $actor->hasSupplierScope('local')
                || ! $menuAccess->canAccessSlug($actor, 'supplier-local.purchase-orders', PortalContext::SCOPE_LOCAL)) {
                throw new AccessDeniedHttpException;
            }

            $localPo = LocalPurchaseOrder::query()
                ->where('supplier_id', $actor->id)
                ->whereKey($id)
                ->first();

            if (! $localPo) {
                throw new AccessDeniedHttpException;
            }
        } else {
            if ($actor->role === 'purchasing' && ! $menuAccess->canAccessSlug($actor, 'purchasing.local-procurement')) {
                throw new AccessDeniedHttpException;
            }
            if (in_array($actor->role, ['finance', 'accounting'], true)
                && ! $menuAccess->canAccessSlug($actor, 'finance.local-procurement')) {
                throw new AccessDeniedHttpException;
            }
            $localPo = LocalPurchaseOrder::query()->findOrFail($id);
        }

        Gate::forUser($actor)->authorize('view', $localPo);

        return $localPo;
    }

    private function resolveLocalPo(User $actor, int $id): array
    {
        $localPo = $this->localPo($actor, $id);

        $localPo->loadMissing(['goodsReceipts', 'invoices', 'latestPoAttachment']);

        $nodes = [
            [
                'type' => 'LOCAL_PO',
                'label' => __('smart_panel.node_types.local_po'),
                'reference' => $localPo->po_number,
                'status' => StatusHelper::localFinanceLabel((string) $localPo->status),
                'tone' => StatusHelper::localFinanceTone((string) $localPo->status),
                'date' => $this->calendarDay($localPo->po_date),
                'url' => $actor->isSupplier()
                    ? $this->menuAwareRoutePath($actor, 'local-supplier.purchase-orders.show', $localPo, PortalContext::SCOPE_LOCAL)
                    : ($actor->role === 'purchasing'
                        ? $this->menuAwareRoutePath($actor, 'purchasing.local-procurement.show', $localPo)
                        : (in_array($actor->role, ['finance', 'admin'], true) ? $this->menuAwareRoutePath($actor, 'finance.local-procurement.show', $localPo) : null)),
                'current' => true,
            ],
        ];

        foreach ($localPo->goodsReceipts as $gr) {
            $nodes[] = [
                'type' => 'GR',
                'label' => __('smart_panel.node_types.gr'),
                'reference' => $gr->gr_number,
                'status' => StatusHelper::localFinanceLabel((string) $gr->status),
                'tone' => StatusHelper::localFinanceTone((string) $gr->status),
                'date' => $this->calendarDay($gr->gr_date),
                'url' => null,
                'current' => false,
            ];
        }

        $invoices = $actor->isSupplier()
            ? $localPo->invoices->where('supplier_id', $actor->id)
            : $localPo->invoices;

        foreach ($invoices as $invoice) {
            $nodes[] = [
                'type' => 'INVOICE',
                'label' => __('smart_panel.node_types.local_invoice'),
                'reference' => $invoice->invoice_number,
                'status' => StatusHelper::localInvoiceLabel((string) $invoice->status),
                'tone' => StatusHelper::localInvoiceTone((string) $invoice->status),
                'date' => $this->calendarDay($invoice->invoice_date),
                'url' => $actor->isSupplier()
                    ? $this->menuAwareRoutePath($actor, 'local-supplier.invoices.show', $invoice, PortalContext::SCOPE_LOCAL)
                    : match ($actor->role) {
                        'purchasing' => $this->menuAwareRoutePath($actor, 'purchasing.local-invoices.show', $invoice),
                        'accounting' => $this->menuAwareRoutePath($actor, 'accounting.invoices.show', $invoice),
                        default => $this->menuAwareRoutePath($actor, 'finance.invoices.show', $invoice),
                    },
                'current' => false,
            ];
        }

        $documents = [];
        if ($localPo->latestPoAttachment) {
            $documents[] = [
                'label' => __('smart_panel.documents.local_po_pdf'),
                'filename' => $localPo->latestPoAttachment->file_name,
                'url' => PortalPath::routePath('attachments.show', $localPo->latestPoAttachment),
                'download_url' => PortalPath::routePath('attachments.show', ['attachment' => $localPo->latestPoAttachment, 'download' => 1]),
            ];
        }

        return [
            'entity_type' => 'local-po',
            'title' => $localPo->po_number,
            'subtitle' => __('smart_panel.node_types.local_po'),
            'status' => StatusHelper::localFinanceLabel((string) $localPo->status),
            'status_tone' => StatusHelper::localFinanceTone((string) $localPo->status),
            'nodes' => $nodes,
            'documents' => $documents,
            'sla_summary' => [
                [
                    'label' => __('local_procurement.labels.po_date'),
                    'value' => $this->calendarDay($localPo->po_date) ?? '—',
                    'tone' => 'neutral',
                ],
                [
                    'label' => __('local_procurement.labels.gr_total'),
                    'value' => (string) $localPo->goodsReceipts->count(),
                    'tone' => $localPo->goodsReceipts->isNotEmpty() ? 'info' : 'neutral',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function localInvoice(User $actor, int $id): LocalInvoice
    {
        $menuAccess = app(MenuAccessService::class);

        if ($actor->isSupplier()) {
            if (! $actor->hasSupplierScope('local')
                || ! $menuAccess->canAccessSlug($actor, 'supplier-local.invoices', PortalContext::SCOPE_LOCAL)) {
                throw new AccessDeniedHttpException;
            }

            $invoice = LocalInvoice::query()
                ->where('supplier_id', $actor->id)
                ->whereKey($id)
                ->first();

            if (! $invoice) {
                throw new AccessDeniedHttpException;
            }
        } else {
            if ($actor->role === 'purchasing' && ! $menuAccess->canAccessSlug($actor, 'purchasing.local-vendors')) {
                throw new AccessDeniedHttpException;
            }
            if (in_array($actor->role, ['finance', 'accounting'], true)
                && ! $menuAccess->canAccessAnySlug($actor, ['finance.invoices', 'finance.master-invoices'])) {
                throw new AccessDeniedHttpException;
            }
            $invoice = LocalInvoice::query()->findOrFail($id);
        }

        Gate::forUser($actor)->authorize('view', $invoice);

        return $invoice;
    }

    private function resolveLocalInvoice(User $actor, int $id): array
    {
        $invoice = $this->localInvoice($actor, $id);
        $menuAccess = app(MenuAccessService::class);

        $invoice->loadMissing([
            'localPurchaseOrder',
            'goodsReceiptHistories.goodsReceipt',
            'revisions.documents',
            'paymentItem.group.batch',
            'payment',
        ]);

        $nodes = [];
        if ($invoice->localPurchaseOrder) {
            $po = $invoice->localPurchaseOrder;
            $nodes[] = [
                'type' => 'LOCAL_PO',
                'label' => __('smart_panel.node_types.local_po'),
                'reference' => $po->po_number,
                'status' => StatusHelper::localFinanceLabel((string) $po->status),
                'tone' => StatusHelper::localFinanceTone((string) $po->status),
                'date' => $this->calendarDay($po->po_date),
                'url' => $actor->isSupplier()
                    ? $this->menuAwareRoutePath($actor, 'local-supplier.purchase-orders.show', $po, PortalContext::SCOPE_LOCAL)
                    : ($actor->role === 'purchasing'
                        ? $this->menuAwareRoutePath($actor, 'purchasing.local-procurement.show', $po)
                        : (in_array($actor->role, ['finance', 'admin'], true) ? $this->menuAwareRoutePath($actor, 'finance.local-procurement.show', $po) : null)),
                'current' => false,
            ];
        }

        foreach ($invoice->goodsReceiptHistories->sortBy('id') as $history) {
            $nodes[] = [
                'type' => 'GR',
                'label' => __('smart_panel.node_types.gr'),
                'reference' => $history->gr_number_snapshot,
                'status' => StatusHelper::localFinanceLabel((string) $history->state),
                'tone' => StatusHelper::localFinanceTone((string) $history->state),
                'date' => $this->calendarDay($history->goodsReceipt?->gr_date),
                'url' => null,
                'current' => false,
            ];
        }

        $nodes[] = [
            'type' => 'INVOICE',
            'label' => __('smart_panel.node_types.local_invoice'),
            'reference' => $invoice->invoice_number,
            'status' => StatusHelper::localInvoiceLabel((string) $invoice->status),
            'tone' => StatusHelper::localInvoiceTone((string) $invoice->status),
            'date' => $this->calendarDay($invoice->invoice_date),
            'url' => $actor->isSupplier()
                ? PortalPath::routePath('local-supplier.invoices.show', $invoice)
                : match ($actor->role) {
                    'purchasing' => PortalPath::routePath('purchasing.local-invoices.show', $invoice),
                    'accounting' => PortalPath::routePath('accounting.invoices.show', $invoice),
                    default => PortalPath::routePath('finance.invoices.show', $invoice),
                },
            'current' => true,
        ];

        $batch = $invoice->paymentItem?->group?->batch;
        if (! $actor->isSupplier() && $batch) {
            $nodes[] = [
                'type' => 'DRP',
                'label' => __('smart_panel.node_types.drp'),
                'reference' => $batch->batch_number,
                'status' => StatusHelper::localFinanceLabel((string) $batch->status),
                'tone' => StatusHelper::localFinanceTone((string) $batch->status),
                'date' => $this->businessDay($batch->finalized_at ?? $batch->created_at),
                'url' => in_array($actor->role, ['finance', 'admin'], true)
                    && $menuAccess->canAccessPaymentBatch($actor, $batch, 'finance', allowPaidView: true)
                    ? PortalPath::routePath('finance.drp.show', $batch)
                    : null,
                'current' => false,
            ];
        }

        $payment = $invoice->payment;
        if ($payment) {
            $nodes[] = [
                'type' => 'PAYMENT',
                'label' => __('smart_panel.node_types.payment'),
                'reference' => 'PAY-'.$payment->hashid,
                'status' => StatusHelper::localFinanceLabel((string) $payment->status),
                'tone' => StatusHelper::localFinanceTone((string) $payment->status),
                'date' => $this->businessDay($payment->finalized_at),
                'url' => null,
                'current' => false,
            ];
        }

        $documents = [];
        $latestRevision = $invoice->revisions->last();
        if ($latestRevision) {
            foreach ($latestRevision->documents as $doc) {
                $documents[] = [
                    'label' => __('local_invoice.documents.types.'.$doc->document_type),
                    'filename' => $doc->original_filename,
                    'url' => PortalPath::routePath('local-invoice-documents.show', ['document' => $doc, 'inline' => 1]),
                    'download_url' => PortalPath::routePath('local-invoice-documents.show', $doc),
                ];
            }
        }

        $slaSummary = [
            [
                'label' => __('local_invoice.three_way_match.title'),
                'value' => StatusHelper::threeWayMatchLabel($invoice->three_way_match_status),
                'tone' => StatusHelper::threeWayMatchTone($invoice->three_way_match_status),
            ],
            [
                'label' => __('smart_panel.sla.scheduled_delivery'),
                'value' => $this->calendarDay($invoice->scheduled_physical_delivery_date) ?? '—',
                'tone' => 'neutral',
            ],
            [
                'label' => __('smart_panel.sla.due_date'),
                'value' => $this->calendarDay($invoice->due_date) ?? '—',
                'tone' => 'info',
            ],
        ];

        return [
            'entity_type' => 'local-invoice',
            'title' => $invoice->invoice_number,
            'subtitle' => __('smart_panel.node_types.local_invoice'),
            'status' => StatusHelper::localInvoiceLabel((string) $invoice->status),
            'status_tone' => StatusHelper::localInvoiceTone((string) $invoice->status),
            'nodes' => $nodes,
            'documents' => $documents,
            'sla_summary' => $slaSummary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentBatch(User $actor, int $id): PaymentBatch
    {
        if (! in_array($actor->role, ['admin', 'finance', 'accounting', 'purchasing'], true)) {
            throw new AccessDeniedHttpException;
        }

        $batch = PaymentBatch::query()
            ->with(['groups.items.payable', 'groups.items.localInvoiceVoucher'])
            ->findOrFail($id);

        $menuAccess = app(MenuAccessService::class);
        $area = $actor->role === 'purchasing' ? 'purchasing' : 'finance';
        if (! $menuAccess->canAccessPaymentBatch($actor, $batch, $area, allowPaidView: true)) {
            throw new AccessDeniedHttpException;
        }

        return $batch;
    }

    private function resolvePaymentBatch(User $actor, int $id): array
    {
        $batch = $this->paymentBatch($actor, $id);
        $menuAccess = app(MenuAccessService::class);

        $nodes = [
            [
                'type' => 'DRP',
                'label' => __('smart_panel.node_types.drp'),
                'reference' => $batch->batch_number,
                'status' => StatusHelper::localFinanceLabel((string) $batch->status),
                'tone' => StatusHelper::localFinanceTone((string) $batch->status),
                'date' => $this->businessDay($batch->finalized_at ?? $batch->created_at),
                'url' => in_array($actor->role, ['finance', 'admin'], true)
                    && $menuAccess->canAccessPaymentBatch($actor, $batch, 'finance', allowPaidView: true)
                    ? PortalPath::routePath('finance.drp.show', $batch)
                    : null,
                'current' => true,
            ],
        ];

        foreach ($batch->groups as $group) {
            /** @var PaymentItem $item */
            foreach ($group->items as $item) {
                $voucher = $item->localInvoiceVoucher;
                if ($voucher && Gate::forUser($actor)->allows('view', $voucher)) {
                    $nodes[] = [
                        'type' => 'VOUCHER',
                        'label' => __('smart_panel.node_types.voucher'),
                        'reference' => $voucher->voucher_number,
                        'status' => StatusHelper::localFinanceLabel((string) $voucher->status),
                        'tone' => StatusHelper::localFinanceTone((string) $voucher->status),
                        'date' => $this->calendarDay($voucher->voucher_date),
                        'url' => in_array($actor->role, ['finance', 'admin'], true)
                            && $menuAccess->canAccessPaymentBatch($actor, $batch, 'finance', allowPaidView: true)
                            ? PortalPath::routePath('finance.vouchers.show', $voucher)
                            : null,
                        'current' => false,
                    ];
                }

                $payable = $item->payable;
                if ($payable instanceof LocalInvoice && Gate::forUser($actor)->allows('view', $payable)) {
                    $nodes[] = [
                        'type' => 'INVOICE',
                        'label' => __('smart_panel.node_types.local_invoice'),
                        'reference' => $payable->invoice_number,
                        'status' => StatusHelper::localInvoiceLabel((string) $payable->status),
                        'tone' => StatusHelper::localInvoiceTone((string) $payable->status),
                        'date' => $this->calendarDay($payable->invoice_date),
                        'url' => match (true) {
                            in_array($actor->role, ['finance', 'admin'], true) => $this->menuAwareRoutePath($actor, 'finance.invoices.show', $payable),
                            $actor->role === 'purchasing' => $this->menuAwareRoutePath($actor, 'purchasing.local-invoices.show', $payable),
                            default => null,
                        },
                        'current' => false,
                    ];
                }
            }
        }

        return [
            'entity_type' => 'payment-batch',
            'title' => $batch->batch_number,
            'subtitle' => __('smart_panel.node_types.drp'),
            'status' => StatusHelper::localFinanceLabel((string) $batch->status),
            'status_tone' => StatusHelper::localFinanceTone((string) $batch->status),
            'nodes' => $nodes,
            'documents' => [],
            'sla_summary' => [
                [
                    'label' => __('smart_panel.sla.finalized_date'),
                    'value' => $this->businessDay($batch->finalized_at) ?? '—',
                    'tone' => 'info',
                ],
                [
                    'label' => __('smart_panel.sla.groups_count'),
                    'value' => (string) $batch->groups->count(),
                    'tone' => 'neutral',
                ],
            ],
        ];
    }

    private function menuAwareRoutePath(User $actor, string $routeName, mixed $parameters = [], ?string $scope = null): ?string
    {
        if (! app(MenuAccessService::class)->canAccessRoute($actor, $routeName, $scope)) {
            return null;
        }

        return PortalPath::routePath($routeName, $parameters);
    }

    /** A date column, in the reader's date format. */
    private function calendarDay(DateTimeInterface|string|null $date): ?string
    {
        return app(RegionalDisplayFormatter::class)->date($date);
    }

    /** The business day of a timestamp, in the reader's date format. */
    private function businessDay(DateTimeInterface|string|null $instant): ?string
    {
        return $instant === null ? null : $this->calendarDay(BusinessTime::toBusiness($instant));
    }
}
