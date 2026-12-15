<?php

namespace App\Http\Controllers;

use App\Exports\AdvanceMonitoringExport;
use App\Exports\LocalInvoicesExport;
use App\Exports\PaymentVouchersExport;
use App\Exports\PurchaseOrdersExport;
use App\Exports\QuotationsExport;
use App\Exports\RequisitionsExport;
use App\Exports\ShipmentsExport;
use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters;
use App\Http\Requests\Export\Filters\LocalInvoiceExportFilters;
use App\Http\Requests\Export\Filters\PaymentVoucherExportFilters;
use App\Http\Requests\Export\Filters\PurchaseOrderExportFilters;
use App\Http\Requests\Export\Filters\QuotationExportFilters;
use App\Http\Requests\Export\Filters\RequisitionExportFilters;
use App\Http\Requests\Export\Filters\ShipmentExportFilters;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentVoucher;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Services\LocalInvoice\InvoiceQuery;
use App\Support\Export\ExportDefinitions;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ExportSearchSuggestionController extends Controller
{
    private const MAX_TOTAL = 20;

    private const MAX_DOCUMENTS = 12;

    private const MAX_MATERIALS = 8;

    private const SINGLE_LIST_LIMIT = 18;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'export_key' => ['required', 'string', 'max:64'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $user = $request->user();
        $exportKey = $validated['export_key'];

        try {
            $definition = ExportDefinitions::get($exportKey);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        abort_unless(ExportDefinitions::authorizeForUser($definition, $user), 403);

        $isSupplier = $user->isSupplier() || str_starts_with($exportKey, 'supplier.');
        $forcedSupplierId = $isSupplier ? (int) $user->getKey() : null;
        $term = trim((string) ($validated['q'] ?? ''));
        $like = $term !== '' ? '%'.addcslashes($term, '\\%_').'%' : null;

        $contextData = collect($request->query())
            ->except(['export_key', 'q', 'search', 'po_number', 'pr_number', 'shipment_number', 'options'])
            ->filter(static fn (mixed $value): bool => $value !== null && $value !== '')
            ->all();

        $resolve = function () use ($definition, $exportKey, $contextData, $isSupplier, $forcedSupplierId, $like): array {
            [$items, $hasMore] = match ($definition->exportClass()) {
                PurchaseOrdersExport::class => $this->purchaseOrderSuggestions($contextData, $isSupplier, $forcedSupplierId, $like),
                QuotationsExport::class => $this->quotationSuggestions($contextData, $isSupplier, $forcedSupplierId, $like),
                RequisitionsExport::class => $this->requisitionSuggestions($contextData, $like),
                ShipmentsExport::class => $this->shipmentSuggestions($contextData, $isSupplier, $forcedSupplierId, $like),
                LocalInvoicesExport::class => $this->localInvoiceSuggestions($contextData, str_starts_with($exportKey, 'accounting.'), $like),
                PaymentVouchersExport::class => $this->paymentVoucherSuggestions($contextData, $like),
                AdvanceMonitoringExport::class => $this->advanceMonitoringSuggestions($contextData, $like),
                default => [[], false],
            };

            [$unique, $truncated] = $this->deduplicate($items);

            return [
                'data' => $unique,
                'meta' => [
                    'exhaustive' => ! $hasMore && ! $truncated,
                ],
            ];
        };

        $ttl = max(0, (int) config('exports.suggestions_cache_ttl', 15));
        if ($ttl > 0) {
            $cacheKey = 'exports:search-suggestions:v1:'.hash('sha256', json_encode([
                'u' => (int) $user->getKey(),
                'r' => (string) $user->role,
                'k' => $exportKey,
                'l' => app()->getLocale(),
                'q' => mb_strtolower($term),
                'c' => $this->canonicalize($contextData),
            ], JSON_THROW_ON_ERROR));

            $payload = Cache::remember($cacheKey, $ttl, $resolve);
        } else {
            $payload = $resolve();
        }

        return response()
            ->json($payload)
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * @param  array<string, mixed>  $contextData
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function purchaseOrderSuggestions(array $contextData, bool $isSupplier, ?int $forcedSupplierId, ?string $like): array
    {
        $filters = $this->safeValidate(fn () => PurchaseOrderExportFilters::validated(
            Request::create('/', 'GET', [...$contextData, 'options' => []]),
            supplier: $isSupplier,
        ));
        if ($forcedSupplierId !== null) {
            $filters['supplier_id'] = $forcedSupplierId;
        }

        $query = PurchaseOrder::query()
            ->select([
                'purchase_orders.id',
                'purchase_orders.po_number',
                'purchase_orders.supplier_id',
                'purchase_orders.status',
                'purchase_orders.estimated_arrival',
                'purchase_orders.actual_arrival',
                'purchase_orders.notes',
            ])
            ->withExists('shipmentItems as has_shipment_items')
            ->with([
                'supplier:id,name',
                'quotations.purchaseRequisition:id,pr_number',
            ]);
        PurchaseOrderExportFilters::apply($query, $filters);

        if ($like !== null) {
            $query->where(function (Builder $q) use ($like, $isSupplier): void {
                $q->where('po_number', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('quotations.purchaseRequisition', fn (Builder $pr) => $pr->where('pr_number', 'like', $like)
                        ->orWhereHas('period', fn (Builder $period) => $period->where('name', 'like', $like)));

                if (! $isSupplier) {
                    $q->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'like', $like));
                }
            });
        }

        $rows = $query->orderByDesc('id')
            ->limit(self::SINGLE_LIST_LIMIT + 1)
            ->get();
        $hasMore = $rows->count() > self::SINGLE_LIST_LIMIT;

        $items = $rows->take(self::SINGLE_LIST_LIMIT)
            ->map(function (PurchaseOrder $po) use ($isSupplier): array {
                $prRef = $po->pr_reference;
                $subParts = array_filter([
                    ! $isSupplier ? $po->supplier?->name : null,
                    $prRef !== '-' ? $prRef : null,
                    $po->estimated_arrival?->format('Y-m-d'),
                ]);

                return [
                    'value' => (string) $po->po_number,
                    'label' => (string) $po->po_number,
                    'sublabel' => $subParts !== [] ? implode(' · ', $subParts) : null,
                    'badge' => StatusHelper::poLabel($po->status, $po->is_overdue),
                    'badgeTone' => $this->normalizeTone(StatusHelper::poTone($po->status, $po->is_overdue)),
                    'searchKeywords' => implode(' ', array_filter([
                        $po->po_number,
                        ! $isSupplier ? $po->supplier?->name : null,
                        $prRef !== '-' ? $prRef : null,
                        $po->notes,
                    ])),
                ];
            })
            ->all();

        return [$items, $hasMore];
    }

    /**
     * @param  array<string, mixed>  $contextData
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function quotationSuggestions(array $contextData, bool $isSupplier, ?int $forcedSupplierId, ?string $like): array
    {
        $filters = $this->safeValidate(fn () => QuotationExportFilters::validated(
            Request::create('/', 'GET', $contextData),
            supplier: $isSupplier,
        ));

        $statuses = [
            Quotation::STATUS_SUBMITTED,
            Quotation::STATUS_REVISION_REQUESTED,
            Quotation::STATUS_ACCEPTED,
            Quotation::STATUS_REJECTED,
            Quotation::STATUS_ALL_UNAVAILABLE,
        ];
        if ($isSupplier) {
            array_unshift($statuses, Quotation::STATUS_DRAFT);
        }

        $baseQuotations = Quotation::query()->whereIn('status', $statuses);
        QuotationExportFilters::apply($baseQuotations, $filters, $forcedSupplierId);

        $prQuery = (clone $baseQuotations)
            ->select(['quotations.id', 'quotations.pr_id', 'quotations.supplier_id'])
            ->with([
                'purchaseRequisition:id,pr_number,period_id',
                'purchaseRequisition.period:id,name,month,year',
                'supplier:id,name',
                'supplier.supplier:id,user_id,company_name',
            ]);

        if ($like !== null) {
            $prQuery->where(function (Builder $q) use ($like, $isSupplier): void {
                $q->whereHas('purchaseRequisition', fn (Builder $pr) => $pr->where('pr_number', 'like', $like)
                    ->orWhereHas('period', fn (Builder $period) => $period->where('name', 'like', $like)));

                if (! $isSupplier) {
                    $q->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'like', $like)
                        ->orWhereHas('supplier', fn (Builder $profile) => $profile->where('company_name', 'like', $like)));
                }
            });
        }

        $rows = $prQuery->orderByDesc('id')->limit(31)->get();
        $hasMoreDocs = $rows->count() > 30;
        $items = [];
        $seenPr = [];
        foreach ($rows->take(30) as $quotation) {
            $pr = $quotation->purchaseRequisition;
            $prNumber = trim((string) ($pr?->pr_number ?? ''));
            if ($prNumber === '' || isset($seenPr[mb_strtolower($prNumber)])) {
                continue;
            }
            if (count($items) >= self::MAX_DOCUMENTS) {
                $hasMoreDocs = true;
                break;
            }
            $seenPr[mb_strtolower($prNumber)] = true;

            $supplierName = ! $isSupplier
                ? ($quotation->supplier?->supplier?->company_name ?: $quotation->supplier?->name)
                : null;
            $subParts = array_filter([
                $pr?->period?->display_label ?? $pr?->period?->name,
                $supplierName,
            ]);

            $items[] = [
                'value' => $prNumber,
                'label' => $prNumber,
                'sublabel' => $subParts !== [] ? implode(' · ', $subParts) : null,
                'badge' => 'PR',
                'badgeTone' => 'neutral',
                'searchKeywords' => implode(' ', array_filter([$prNumber, ...$subParts])),
            ];
        }

        $materialQuery = PrItem::query()
            ->join('quotation_items', 'quotation_items.pr_item_id', '=', 'pr_items.id')
            ->whereIn('quotation_items.quotation_id', (clone $baseQuotations)->select('quotations.id'))
            ->whereNotNull('pr_items.material_name')
            ->where('pr_items.material_name', '!=', '');

        if ($like !== null) {
            $materialQuery->where('pr_items.material_name', 'like', $like);
        }

        [$materials, $hasMoreMaterials] = $this->distinctMaterials($materialQuery);
        foreach ($materials as $material) {
            $items[] = $this->materialOption($material);
        }

        return [$items, $hasMoreDocs || $hasMoreMaterials];
    }

    /**
     * @param  array<string, mixed>  $contextData
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function requisitionSuggestions(array $contextData, ?string $like): array
    {
        $filters = $this->safeValidate(fn () => RequisitionExportFilters::validated(
            Request::create('/', 'GET', $contextData),
        ));

        $baseRequisitions = PurchaseRequisition::query()->whereNotNull('pr_number')->where('pr_number', '!=', '');
        RequisitionExportFilters::apply($baseRequisitions, $filters);

        $prQuery = (clone $baseRequisitions)
            ->select(['purchase_requisitions.id', 'purchase_requisitions.pr_number', 'purchase_requisitions.period_id', 'purchase_requisitions.created_by', 'purchase_requisitions.status'])
            ->with([
                'period:id,name,month,year',
                'creator:id,name',
            ]);

        if ($like !== null) {
            $prQuery->where(fn (Builder $q) => $q->where('pr_number', 'like', $like)
                ->orWhereHas('period', fn (Builder $period) => $period->where('name', 'like', $like))
                ->orWhereHas('creator', fn (Builder $creator) => $creator->where('name', 'like', $like)));
        }

        $rows = $prQuery->orderByDesc('id')
            ->limit(self::MAX_DOCUMENTS + 1)
            ->get();
        $hasMoreDocs = $rows->count() > self::MAX_DOCUMENTS;

        $items = $rows->take(self::MAX_DOCUMENTS)
            ->map(function (PurchaseRequisition $pr): array {
                $subParts = array_filter([
                    $pr->period?->display_label ?? $pr->period?->name,
                    $pr->creator?->name,
                ]);
                $status = (string) $pr->status;

                return [
                    'value' => (string) $pr->pr_number,
                    'label' => (string) $pr->pr_number,
                    'sublabel' => $subParts !== [] ? implode(' · ', $subParts) : null,
                    'badge' => StatusHelper::prLabel($status),
                    'badgeTone' => $this->normalizeTone(StatusHelper::prTone($status)),
                    'searchKeywords' => implode(' ', array_filter([$pr->pr_number, ...$subParts])),
                ];
            })
            ->all();

        $materialQuery = PrItem::query()
            ->whereNotNull('pr_items.material_name')
            ->where('pr_items.material_name', '!=', '')
            ->whereIn('pr_items.pr_id', (clone $baseRequisitions)->select('purchase_requisitions.id'));

        if ($like !== null) {
            $materialQuery->where('pr_items.material_name', 'like', $like);
        }

        [$materials, $hasMoreMaterials] = $this->distinctMaterials($materialQuery);
        foreach ($materials as $material) {
            $items[] = $this->materialOption($material);
        }

        return [$items, $hasMoreDocs || $hasMoreMaterials];
    }

    /**
     * @param  array<string, mixed>  $contextData
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function shipmentSuggestions(array $contextData, bool $isSupplier, ?int $forcedSupplierId, ?string $like): array
    {
        $filters = $this->safeValidate(fn () => ShipmentExportFilters::validated(
            Request::create('/', 'GET', $contextData),
            supplier: $isSupplier,
        ));
        if ($forcedSupplierId !== null) {
            $filters['supplier_id'] = $forcedSupplierId;
        }

        $baseShipments = Shipment::query();
        ShipmentExportFilters::apply($baseShipments, $filters);

        $shipmentQuery = (clone $baseShipments)
            ->select([
                'shipments.id',
                'shipments.shipment_number',
                'shipments.supplier_id',
                'shipments.supplier_reference',
                'shipments.invoice_number',
                'shipments.status',
                'shipments.shipment_date',
            ])
            ->with([
                'supplier:id,name',
                'items:id,shipment_id,purchase_order_id',
                'items.purchaseOrder:id,po_number',
            ]);

        if ($like !== null) {
            $shipmentQuery->where(function (Builder $q) use ($like, $isSupplier): void {
                $q->where('shipment_number', 'like', $like)
                    ->orWhere('supplier_reference', 'like', $like)
                    ->orWhere('invoice_number', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('items.purchaseOrder', fn (Builder $po) => $po->where('po_number', 'like', $like));

                if (! $isSupplier) {
                    $q->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'like', $like));
                }
            });
        }

        $rows = $shipmentQuery->orderByDesc('shipment_date')
            ->orderByDesc('id')
            ->limit(self::MAX_DOCUMENTS + 1)
            ->get();
        $hasMoreDocs = $rows->count() > self::MAX_DOCUMENTS;

        $items = $rows->take(self::MAX_DOCUMENTS)
            ->map(function (Shipment $shipment) use ($isSupplier): array {
                $pos = $shipment->items
                    ->map(fn (ShipmentItem $item) => $item->purchaseOrder?->po_number)
                    ->filter()
                    ->unique()
                    ->implode(', ');
                $subParts = array_filter([
                    ! $isSupplier ? $shipment->supplier?->name : null,
                    $pos !== '' ? $pos : null,
                ]);
                $status = (string) $shipment->status;

                return [
                    'value' => (string) $shipment->shipment_number,
                    'label' => (string) $shipment->shipment_number,
                    'sublabel' => $subParts !== [] ? implode(' · ', $subParts) : null,
                    'badge' => StatusHelper::shipmentLabel($status),
                    'badgeTone' => $this->normalizeTone(StatusHelper::shipmentTone($status)),
                    'searchKeywords' => implode(' ', array_filter([
                        $shipment->shipment_number,
                        ! $isSupplier ? $shipment->supplier?->name : null,
                        $pos,
                        $shipment->supplier_reference,
                        $shipment->invoice_number,
                    ])),
                ];
            })
            ->all();

        $materialQuery = PrItem::query()
            ->join('quotation_items', 'quotation_items.pr_item_id', '=', 'pr_items.id')
            ->join('shipment_items', 'shipment_items.quotation_item_id', '=', 'quotation_items.id')
            ->whereIn('shipment_items.shipment_id', (clone $baseShipments)->select('shipments.id'))
            ->whereNotNull('pr_items.material_name')
            ->where('pr_items.material_name', '!=', '');

        if ($like !== null) {
            $materialQuery->where('pr_items.material_name', 'like', $like);
        }

        [$materials, $hasMoreMaterials] = $this->distinctMaterials($materialQuery);
        foreach ($materials as $material) {
            $items[] = $this->materialOption($material);
        }

        return [$items, $hasMoreDocs || $hasMoreMaterials];
    }

    /**
     * @param  array<string, mixed>  $contextData
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function localInvoiceSuggestions(array $contextData, bool $accounting, ?string $like): array
    {
        $filters = $this->safeValidate(fn () => LocalInvoiceExportFilters::validated(
            Request::create('/', 'GET', $accounting ? ['report' => $contextData['report'] ?? 'register', ...$contextData] : $contextData),
            accounting: $accounting,
        ));
        unset($filters['q']);

        $payments = $accounting && ($filters['report'] ?? 'register') === 'payments';
        $query = app(InvoiceQuery::class)
            ->filtered($filters, payments: $payments)
            ->setEagerLoads([])
            ->select([
                'local_invoices.id',
                'local_invoices.invoice_number',
                'local_invoices.submission_number',
                'local_invoices.po_number',
                'local_invoices.manual_po_number',
                'local_invoices.supplier_id',
                'local_invoices.status',
            ])
            ->with([
                'receipt:id,local_invoice_id,receipt_number',
                'supplier:id,name',
                'supplier.supplier:id,user_id,company_name',
            ]);

        if ($like !== null) {
            $query->where(fn (Builder $q) => $q->where('invoice_number', 'like', $like)
                ->orWhere('submission_number', 'like', $like)
                ->orWhere('po_number', 'like', $like)
                ->orWhere('manual_po_number', 'like', $like)
                ->orWhereHas('receipt', fn (Builder $receipt) => $receipt->where('receipt_number', 'like', $like))
                ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'like', $like)
                    ->orWhereHas('supplier', fn (Builder $profile) => $profile->where('company_name', 'like', $like))));
        }

        $rows = $query->orderByDesc('id')
            ->limit(self::SINGLE_LIST_LIMIT + 1)
            ->get();
        $hasMore = $rows->count() > self::SINGLE_LIST_LIMIT;

        $items = $rows->take(self::SINGLE_LIST_LIMIT)
            ->map(function (LocalInvoice $invoice): array {
                $primary = trim((string) ($invoice->invoice_number ?: $invoice->submission_number));
                $poRef = $invoice->po_number ?: $invoice->manual_po_number;
                $supplierName = $invoice->supplier?->supplier?->company_name ?: $invoice->supplier?->name;
                $subParts = array_filter([
                    $invoice->invoice_number ? $invoice->submission_number : null,
                    $poRef ? 'PO '.$poRef : null,
                    $supplierName,
                ]);
                $status = (string) $invoice->status;

                return [
                    'value' => $primary,
                    'label' => $primary,
                    'sublabel' => $subParts !== [] ? implode(' · ', $subParts) : null,
                    'badge' => StatusHelper::localInvoiceLabel($status),
                    'badgeTone' => $this->normalizeTone(StatusHelper::localInvoiceTone($status)),
                    'searchKeywords' => implode(' ', array_filter([
                        $invoice->invoice_number,
                        $invoice->submission_number,
                        $poRef,
                        $invoice->receipt?->receipt_number,
                        $supplierName,
                    ])),
                ];
            })
            ->all();

        return [$items, $hasMore];
    }

    /**
     * @param  array<string, mixed>  $contextData
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function paymentVoucherSuggestions(array $contextData, ?string $like): array
    {
        $filters = $this->safeValidate(fn () => PaymentVoucherExportFilters::validated(
            Request::create('/', 'GET', $contextData),
        ));
        unset($filters['q']);

        $query = PaymentVoucher::query()->select([
            'payment_vouchers.id',
            'payment_vouchers.voucher_number',
            'payment_vouchers.payee_name_snapshot',
            'payment_vouchers.reference_number',
            'payment_vouchers.status',
        ]);
        PaymentVoucherExportFilters::apply($query, $filters);

        if ($like !== null) {
            $query->where(fn (Builder $q) => $q->where('voucher_number', 'like', $like)
                ->orWhere('payee_name_snapshot', 'like', $like)
                ->orWhere('reference_number', 'like', $like));
        }

        $rows = $query->orderByDesc('id')
            ->limit(self::SINGLE_LIST_LIMIT + 1)
            ->get();
        $hasMore = $rows->count() > self::SINGLE_LIST_LIMIT;

        $items = $rows->take(self::SINGLE_LIST_LIMIT)
            ->map(function (PaymentVoucher $voucher): array {
                $subParts = array_filter([
                    $voucher->payee_name_snapshot,
                    $voucher->reference_number,
                ]);
                $status = (string) $voucher->status;

                return [
                    'value' => (string) $voucher->voucher_number,
                    'label' => (string) $voucher->voucher_number,
                    'sublabel' => $subParts !== [] ? implode(' · ', $subParts) : null,
                    'badge' => StatusHelper::localFinanceLabel($status),
                    'badgeTone' => $this->normalizeTone(StatusHelper::localFinanceTone($status)),
                    'searchKeywords' => implode(' ', array_filter([
                        $voucher->voucher_number,
                        $voucher->payee_name_snapshot,
                        $voucher->reference_number,
                    ])),
                ];
            })
            ->all();

        return [$items, $hasMore];
    }

    /**
     * @param  array<string, mixed>  $contextData
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function advanceMonitoringSuggestions(array $contextData, ?string $like): array
    {
        try {
            $filters = AdvanceMonitoringFilters::validated(
                Request::create('/', 'GET', $contextData),
            );
        } catch (ValidationException|HttpExceptionInterface) {
            // Fail closed on invalid/forged context filters (e.g. bad department hash).
            return [[], false];
        }
        unset($filters['q']);

        $baseAdvances = GaClaim::query();
        AdvanceMonitoringFilters::apply($baseAdvances, $filters);

        $claimQuery = (clone $baseAdvances)
            ->select([
                'ga_claims.id',
                'ga_claims.claim_number',
                'ga_claims.advance_category',
                'ga_claims.status',
                'ga_claims.employee_id',
                'ga_claims.paid_at',
            ])
            ->with([
                'paymentVoucher:id,ga_claim_id,voucher_number',
                'employee:id,name',
                'advanceSettlement:id,advance_claim_id,status',
            ]);

        if ($like !== null) {
            $claimQuery->where(function (Builder $sub) use ($like): void {
                $sub->where('ga_claims.claim_number', 'like', $like)
                    ->orWhereHas('paymentVoucher', fn (Builder $voucher) => $voucher->where('voucher_number', 'like', $like))
                    ->orWhereHas('employee', fn (Builder $employee) => $employee->where('name', 'like', $like));
            });
        }

        $rows = $claimQuery->orderByDesc('ga_claims.id')
            ->limit(self::MAX_DOCUMENTS + 1)
            ->get();
        $hasMoreDocs = $rows->count() > self::MAX_DOCUMENTS;

        $items = $rows->take(self::MAX_DOCUMENTS)
            ->map(function (GaClaim $claim): array {
                $state = $claim->advanceState();
                $voucherNumber = $claim->paymentVoucher?->voucher_number;
                $employeeName = $claim->employee?->name;
                $categoryLabel = GaClaim::advanceCategoryLabel($claim->advance_category);
                $subParts = array_filter([
                    $voucherNumber,
                    $employeeName,
                    $categoryLabel !== '' ? $categoryLabel : null,
                ]);

                return [
                    'value' => (string) $claim->claim_number,
                    'label' => (string) $claim->claim_number,
                    'sublabel' => $subParts !== [] ? implode(' · ', $subParts) : null,
                    'badge' => StatusHelper::gaAdvanceStateLabel($state),
                    'badgeTone' => $this->normalizeTone(StatusHelper::gaAdvanceStateTone($state)),
                    'searchKeywords' => implode(' ', array_filter([
                        $claim->claim_number,
                        $voucherNumber,
                        $employeeName,
                        $categoryLabel,
                    ])),
                ];
            })
            ->all();

        $employeeQuery = Employee::query()
            ->select('employees.name')
            ->whereIn('employees.id', (clone $baseAdvances)->select('ga_claims.employee_id'))
            ->whereNotNull('employees.name')
            ->where('employees.name', '!=', '');

        if ($like !== null) {
            $employeeQuery->where('employees.name', 'like', $like);
        }

        $employeeCandidates = $employeeQuery->distinct()
            ->orderBy('employees.name')
            ->limit(self::MAX_MATERIALS * 3)
            ->pluck('name');

        $employeeLabel = __('ga.labels.employee');
        $seenEmployees = [];
        $addedEmployees = 0;
        $hasMoreEmployees = false;
        foreach ($employeeCandidates as $rawName) {
            $name = trim((string) $rawName);
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name);
            if (isset($seenEmployees[$key])) {
                continue;
            }
            if ($addedEmployees >= self::MAX_MATERIALS) {
                $hasMoreEmployees = true;
                break;
            }
            $seenEmployees[$key] = true;
            $addedEmployees++;
            $items[] = [
                'value' => $name,
                'label' => $name,
                'sublabel' => $employeeLabel,
                'badge' => mb_strtoupper($employeeLabel),
                'badgeTone' => 'neutral',
                'searchKeywords' => $name.' '.$employeeLabel,
            ];
        }

        return [$items, $hasMoreDocs || $hasMoreEmployees];
    }

    /**
     * @return array{0: list<string>, 1: bool}
     */
    private function distinctMaterials(Builder $query): array
    {
        $candidates = $query->select('pr_items.material_name')
            ->distinct()
            ->orderBy('pr_items.material_name')
            ->limit(self::MAX_MATERIALS * 3)
            ->pluck('material_name');

        $unique = [];
        $seen = [];
        $hasMore = false;
        foreach ($candidates as $rawName) {
            $name = trim((string) $rawName);
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                continue;
            }
            if (count($unique) >= self::MAX_MATERIALS) {
                $hasMore = true;
                break;
            }
            $seen[$key] = true;
            $unique[] = $name;
        }

        return [$unique, $hasMore];
    }

    /**
     * @return array<string, mixed>
     */
    private function materialOption(string $material): array
    {
        $materialLabel = __('exports.headings.material');

        return [
            'value' => $material,
            'label' => $material,
            'sublabel' => $materialLabel,
            'badge' => mb_strtoupper($materialLabel),
            'badgeTone' => 'neutral',
            'searchKeywords' => $material.' '.$materialLabel,
        ];
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    private function safeValidate(callable $callback): array
    {
        try {
            return $callback();
        } catch (ValidationException|HttpExceptionInterface) {
            return [];
        }
    }

    private function normalizeTone(string $tone): string
    {
        return in_array($tone, ['success', 'warning', 'error'], true) ? $tone : 'neutral';
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function deduplicate(array $items): array
    {
        $unique = [];
        $seen = [];
        $truncated = false;

        foreach ($items as $item) {
            $value = trim((string) ($item['value'] ?? ''));
            if ($value === '') {
                continue;
            }
            $key = mb_strtolower($value);
            if (isset($seen[$key])) {
                continue;
            }
            if (count($unique) >= self::MAX_TOTAL) {
                $truncated = true;
                break;
            }
            $seen[$key] = true;
            $unique[] = $item;
        }

        return [$unique, $truncated];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function canonicalize(array $values): array
    {
        ksort($values);
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = array_is_list($value) ? $value : $this->canonicalize($value);
            }
        }

        return $values;
    }
}
