<?php

namespace App\Support\Export;

use App\Exports\Advanced\ExportDefinition;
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
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentVoucher;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use App\Services\LocalInvoice\InvoiceQuery;
use App\Services\RegionalDisplayFormatter;
use App\Support\Grid\GridFilterCriterion;
use App\Support\StatusHelper;
use App\Support\Ui\LookupRegistry;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Infor LN zoom behind the Search filter of Advanced Export: lists the documents an export can
 * match and returns the picked document number.
 *
 * The caller authorizes the export definition first. Rows go through the same filter classes as
 * the export, so the other filters in the dialog narrow the zoom, and a supplier export is always
 * limited to the signed-in supplier.
 */
final class ExportDocumentLookup
{
    /** Export class => translation key under exports.advanced.documents. */
    private const TITLES = [
        RequisitionsExport::class => 'requisitions',
        QuotationsExport::class => 'requisitions',
        PurchaseOrdersExport::class => 'purchase_orders',
        ShipmentsExport::class => 'shipments',
        LocalInvoicesExport::class => 'invoices',
        PaymentVouchersExport::class => 'payment_vouchers',
        AdvanceMonitoringExport::class => 'advances',
    ];

    private const SEARCH_FIELDS = ['search', 'q'];

    public function __construct(
        private readonly LookupRegistry $lookups,
        private readonly RegionalDisplayFormatter $formatter,
    ) {}

    public static function supports(ExportDefinition $definition): bool
    {
        return isset(self::TITLES[$definition->exportClass()]);
    }

    public static function title(ExportDefinition $definition): string
    {
        return __('exports.advanced.documents.'.self::TITLES[$definition->exportClass()]);
    }

    /**
     * @param  array<string, mixed>  $params  validated lookup parameters
     * @param  array<string, mixed>  $input  raw values of the other export filters
     * @return array<string, mixed>
     */
    public function query(ExportDefinition $definition, User $user, array $params, array $input): array
    {
        $schema = collect($definition->filterSchema())->keyBy('name');
        $context = collect($input)
            ->only($schema->keys()->diff(self::SEARCH_FIELDS)->all())
            ->filter(static fn (mixed $value): bool => is_scalar($value) && trim((string) $value) !== '')
            ->all();
        $term = mb_substr(trim((string) ($params['search'] ?? '')), 0, 120);
        $supplierId = $user->isSupplier() ? (int) $user->getKey() : null;

        [$query, $applied, $columns, $cells] = match ($definition->exportClass()) {
            RequisitionsExport::class => $this->requisitions($context, $term),
            QuotationsExport::class => $this->quotations($context, $term, $supplierId),
            PurchaseOrdersExport::class => $this->purchaseOrders($context, $term, $supplierId),
            ShipmentsExport::class => $this->shipments($context, $term, $supplierId),
            LocalInvoicesExport::class => $this->localInvoices($context, $term, str_starts_with($definition->key(), 'accounting.')),
            PaymentVouchersExport::class => $this->paymentVouchers($context, $term),
            AdvanceMonitoringExport::class => $this->advances($context, $term),
        };

        foreach ($this->lookups->criteria($params) as $key => $criterion) {
            if (($columns[$key]['match'] ?? []) !== []) {
                $this->applyCriterion($query, $criterion, $columns[$key]['match']);
            }
        }

        $sortCol = (string) ($params['sort_col'] ?? '');
        $sortDir = ($params['sort_dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        if (isset($columns[$sortCol]['sort'])) {
            $query->orderBy($columns[$sortCol]['sort'], $sortDir);
        } else {
            $sortCol = '';
        }
        $query->orderByDesc($query->getModel()->getQualifiedKeyName());

        $page = $query->paginate(
            min(LookupRegistry::MAX_PER_PAGE, max(10, (int) ($params['per_page'] ?? LookupRegistry::DEFAULT_PER_PAGE))),
            ['*'],
            'page',
            max(1, (int) ($params['page'] ?? 1)),
        );
        $numberKey = (string) array_key_first($columns);

        return $this->lookups->payload(
            entity: 'export_documents',
            title: self::title($definition),
            columns: collect($columns)->map(static fn (array $column, string $key): array => [
                'key' => $key,
                'label' => $column['label'],
                'sortable' => isset($column['sort']),
                'filterable' => $column['match'] !== [],
                'width' => $column['width'],
                'grow' => $column['grow'],
            ])->values()->all(),
            rows: collect($page->items())->map(static function (Model $row) use ($cells, $numberKey): array {
                $values = array_map(static fn (mixed $value): string => trim((string) $value), $cells($row));

                return [
                    'value' => $values[$numberKey],
                    'label' => $values[$numberKey],
                    'code' => $values[$numberKey],
                    'cells' => $values,
                    'meta' => [],
                ];
            })->all(),
            total: $page->total(),
            page: $page->currentPage(),
            perPage: $page->perPage(),
            lastPage: $page->lastPage(),
            sortCol: $sortCol,
            sortDir: $sortDir,
            contextBar: $this->contextBar($schema->only(array_keys(array_intersect_key($context, $applied)))->all()),
        );
    }

    /**
     * Names the dialog filters that narrow the list, so a missing document is explainable.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return array{label: string, code: string, name: string}|null
     */
    private function contextBar(array $fields): ?array
    {
        $labels = collect($fields)
            ->reject(static fn (array $field): bool => (bool) ($field['required'] ?? false))
            ->map(static fn (array $field): string => __($field['label'] ?? 'exports.advanced.filters.'.$field['name']))
            ->implode(', ');

        return $labels === '' ? null : ['label' => __('exports.advanced.documents.narrowed_by'), 'code' => $labels, 'name' => ''];
    }

    /**
     * @param  list<array{0: ?string, 1: string}>  $matches  [relation path or null, column]
     */
    private function applyCriterion(Builder $query, GridFilterCriterion $criterion, array $matches): void
    {
        $this->lookups->applySqlOrNegatable($query, $criterion, function (Builder $sub, GridFilterCriterion $positive) use ($matches): void {
            foreach ($matches as [$relation, $column]) {
                $sub->orWhere(function (Builder $one) use ($relation, $column, $positive): void {
                    if ($relation === null) {
                        $this->lookups->applySqlCriterion($one, $one->qualifyColumn($column), $positive);

                        return;
                    }
                    $one->whereHas($relation, fn (Builder $related) => $this->lookups->applySqlCriterion($related, $related->qualifyColumn($column), $positive));
                });
            }
        });
    }

    /**
     * An unusable sibling filter (for example an end date before the start date) is reported by the
     * export itself; here it only stops narrowing the list. Ownership never depends on it. A forged
     * hash still aborts with 404, as it does in the export.
     *
     * @param  Closure(): array<string, mixed>  $validate
     * @return array<string, mixed>
     */
    private function validated(Closure $validate): array
    {
        try {
            return $validate();
        } catch (ValidationException) {
            return [];
        }
    }

    /** @param  array<string, mixed>  $context */
    private function request(array $context): Request
    {
        return Request::create('/', 'GET', $context);
    }

    /** @return array{0: Builder, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: Closure} */
    private function requisitions(array $context, string $term): array
    {
        $filters = $this->validated(fn () => RequisitionExportFilters::validated($this->request($context)));
        $query = $this->numberedRequisitions()->with('creator:id,name');
        RequisitionExportFilters::apply($query, [...$filters, 'search' => $term]);

        return [
            $query,
            $filters,
            [
                ...$this->requisitionColumns(),
                'creator' => $this->column('creator', '160px', match: [['creator', 'name']]),
                'status' => $this->column('status', '135px', sort: 'purchase_requisitions.status'),
                'date' => $this->column('date', '120px', sort: 'purchase_requisitions.created_at'),
            ],
            fn (PurchaseRequisition $pr): array => [
                ...$this->requisitionCells($pr),
                'creator' => $pr->creator?->name,
                'status' => StatusHelper::prLabel((string) $pr->status),
                'date' => $this->date($pr->created_at),
            ],
        ];
    }

    /**
     * A quotation is searched by its PR number, so the zoom lists purchase requisitions.
     *
     * @return array{0: Builder, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: Closure}
     */
    private function quotations(array $context, string $term, ?int $supplierId): array
    {
        $filters = $this->validated(fn () => QuotationExportFilters::validated($this->request($context), supplier: $supplierId !== null));
        $query = $this->numberedRequisitions();

        if ($supplierId === null) {
            $quotations = Quotation::query()->whereIn('status', [
                Quotation::STATUS_SUBMITTED,
                Quotation::STATUS_REVISION_REQUESTED,
                Quotation::STATUS_ACCEPTED,
                Quotation::STATUS_REJECTED,
                Quotation::STATUS_ALL_UNAVAILABLE,
            ]);
            QuotationExportFilters::apply($quotations, [...$filters, 'search' => $term]);
            $query->whereIn('purchase_requisitions.id', $quotations->select('quotations.pr_id'));
        } else {
            $this->limitToSupplierRequests($query, $filters, $term, $supplierId);
        }

        return [$query, $filters, $this->requisitionColumns(), fn (PurchaseRequisition $pr): array => $this->requisitionCells($pr)];
    }

    /**
     * The supplier export also covers requests without a quotation, so it starts from the PRs the
     * supplier can read rather than from quotations.
     *
     * @param  array<string, mixed>  $filters
     */
    private function limitToSupplierRequests(Builder $query, array $filters, string $term, int $supplierId): void
    {
        $query->accessibleBySupplier($supplierId);

        $status = $filters['status'] ?? null;
        if ($status === 'unresponded') {
            $query->whereDoesntHave('quotations', static fn (Builder $quotation) => $quotation->where('supplier_id', $supplierId));
        } elseif ($status === 'cancelled') {
            $query->where('purchase_requisitions.status', PurchaseRequisition::STATUS_CANCELLED);
        } elseif (filled($status)) {
            $query->whereHas('quotations', static fn (Builder $quotation) => $quotation->where('supplier_id', $supplierId)->where('status', $status));
        }

        if (! empty($filters['period_id'])) {
            $query->where('purchase_requisitions.period_id', $filters['period_id']);
        }

        if ($term !== '') {
            $like = '%'.addcslashes($term, '\\%_').'%';
            $query->where(static function (Builder $sub) use ($like): void {
                $sub->where('purchase_requisitions.pr_number', 'like', $like)
                    ->orWhereHas('period', static fn (Builder $period) => $period->where('name', 'like', $like))
                    ->orWhereHas('items', static fn (Builder $item) => $item->where('material_name', 'like', $like));
            });
        }
    }

    /** @return array{0: Builder, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: Closure} */
    private function purchaseOrders(array $context, string $term, ?int $supplierId): array
    {
        $filters = $this->validated(fn () => PurchaseOrderExportFilters::validated($this->request($context), supplier: $supplierId !== null));
        $query = PurchaseOrder::query()
            ->withExists('shipmentItems as has_shipment_items')
            ->with(['supplier:id,name', 'quotations.purchaseRequisition:id,pr_number']);
        PurchaseOrderExportFilters::apply($query, [...$filters, 'search' => $term, ...$this->owner($supplierId)]);

        return [
            $query,
            $filters,
            [
                'po_number' => $this->column('po_number', '165px', sort: 'purchase_orders.po_number', match: [[null, 'po_number']]),
                ...$this->supplierColumn($supplierId, [['supplier', 'name']]),
                'pr_number' => $this->column('pr_number', '180px', match: [['quotations.purchaseRequisition', 'pr_number']], grow: $supplierId !== null),
                'status' => $this->column('status', '135px', sort: 'purchase_orders.status'),
                'date' => $this->column('date', '120px', sort: 'purchase_orders.created_at'),
            ],
            fn (PurchaseOrder $po): array => [
                'po_number' => $po->po_number,
                ...($supplierId === null ? ['supplier_name' => $po->supplier?->name] : []),
                'pr_number' => $po->pr_reference,
                'status' => StatusHelper::poLabel($po->status, $po->is_overdue),
                'date' => $this->date($po->created_at),
            ],
        ];
    }

    /** @return array{0: Builder, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: Closure} */
    private function shipments(array $context, string $term, ?int $supplierId): array
    {
        $filters = $this->validated(fn () => ShipmentExportFilters::validated($this->request($context), supplier: $supplierId !== null));
        $query = Shipment::query()->with(['supplier:id,name', 'items:id,shipment_id,purchase_order_id', 'items.purchaseOrder:id,po_number']);
        ShipmentExportFilters::apply($query, [...$filters, 'search' => $term, ...$this->owner($supplierId)]);

        return [
            $query,
            $filters,
            [
                'shipment_number' => $this->column('shipment_number', '165px', sort: 'shipments.shipment_number', match: [[null, 'shipment_number']]),
                ...$this->supplierColumn($supplierId, [['supplier', 'name']]),
                'po_number' => $this->column('po_number', '180px', match: [['items.purchaseOrder', 'po_number']], grow: $supplierId !== null),
                'status' => $this->column('status', '135px', sort: 'shipments.status'),
                'date' => $this->column('date', '120px', sort: 'shipments.shipment_date'),
            ],
            fn (Shipment $shipment): array => [
                'shipment_number' => $shipment->shipment_number,
                ...($supplierId === null ? ['supplier_name' => $shipment->supplier?->name] : []),
                'po_number' => $shipment->items->map(static fn ($item): ?string => $item->purchaseOrder?->po_number)->filter()->unique()->implode(', '),
                'status' => StatusHelper::shipmentLabel((string) $shipment->status),
                'date' => $this->date($shipment->shipment_date),
            ],
        ];
    }

    /** @return array{0: Builder, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: Closure} */
    private function localInvoices(array $context, string $term, bool $accounting): array
    {
        $input = $accounting ? ['report' => 'register', ...$context] : $context;
        $filters = $this->validated(fn () => LocalInvoiceExportFilters::validated($this->request($input), accounting: $accounting));
        $query = app(InvoiceQuery::class)
            ->filtered([...$filters, 'q' => $term], payments: $accounting && ($filters['report'] ?? 'register') === 'payments')
            ->setEagerLoads([])
            ->with(['supplier:id,name', 'supplier.supplier:id,user_id,company_name']);

        return [
            $query,
            $filters,
            [
                'invoice_number' => $this->column('invoice_number', '180px', sort: 'local_invoices.invoice_number', match: [[null, 'invoice_number'], [null, 'submission_number']]),
                ...$this->supplierColumn(null, [['supplier.supplier', 'company_name'], ['supplier', 'name']]),
                'po_number' => $this->column('po_number', '160px', match: [[null, 'po_number'], [null, 'manual_po_number']]),
                'status' => $this->column('status', '170px', sort: 'local_invoices.status'),
                'date' => $this->column('date', '120px', sort: 'local_invoices.created_at'),
            ],
            fn (LocalInvoice $invoice): array => [
                'invoice_number' => $invoice->invoice_number ?: $invoice->submission_number,
                'supplier_name' => $invoice->supplier?->supplier?->company_name ?: $invoice->supplier?->name,
                'po_number' => $invoice->po_number ?: $invoice->manual_po_number,
                'status' => StatusHelper::localInvoiceLabel((string) $invoice->status),
                'date' => $this->date($invoice->created_at),
            ],
        ];
    }

    /** @return array{0: Builder, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: Closure} */
    private function paymentVouchers(array $context, string $term): array
    {
        $filters = $this->validated(fn () => PaymentVoucherExportFilters::validated($this->request($context)));
        $query = PaymentVoucher::query();
        PaymentVoucherExportFilters::apply($query, [...$filters, 'q' => $term]);

        return [
            $query,
            $filters,
            [
                'voucher_number' => $this->column('voucher_number', '180px', sort: 'payment_vouchers.voucher_number', match: [[null, 'voucher_number']]),
                'payee' => $this->column('payee', '220px', sort: 'payment_vouchers.payee_name_snapshot', match: [[null, 'payee_name_snapshot']], grow: true),
                'reference' => $this->column('reference', '160px', match: [[null, 'reference_number']]),
                'status' => $this->column('status', '150px', sort: 'payment_vouchers.status'),
                'date' => $this->column('date', '120px', sort: 'payment_vouchers.voucher_date'),
            ],
            fn (PaymentVoucher $voucher): array => [
                'voucher_number' => $voucher->voucher_number,
                'payee' => $voucher->payee_name_snapshot,
                'reference' => $voucher->reference_number,
                'status' => StatusHelper::localFinanceLabel((string) $voucher->status),
                'date' => $this->date($voucher->voucher_date),
            ],
        ];
    }

    /** @return array{0: Builder, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: Closure} */
    private function advances(array $context, string $term): array
    {
        $filters = $this->validated(fn () => AdvanceMonitoringFilters::validated($this->request($context)));
        $query = GaClaim::query()->with([
            'paymentVoucher:id,ga_claim_id,voucher_number',
            'employee:id,name',
            'advanceSettlement:id,advance_claim_id,status',
        ]);
        AdvanceMonitoringFilters::apply($query, [...$filters, 'q' => $term]);

        return [
            $query,
            $filters,
            [
                'claim_number' => $this->column('claim_number', '170px', sort: 'ga_claims.claim_number', match: [[null, 'claim_number']]),
                'employee' => $this->column('employee', '200px', match: [['employee', 'name']], grow: true),
                'voucher_number' => $this->column('voucher_number', '180px', match: [['paymentVoucher', 'voucher_number']]),
                'status' => $this->column('status', '190px'),
                'date' => $this->column('date', '120px', sort: 'ga_claims.created_at'),
            ],
            fn (GaClaim $claim): array => [
                'claim_number' => $claim->claim_number,
                'employee' => $claim->employee?->name,
                'voucher_number' => $claim->paymentVoucher?->voucher_number,
                'status' => StatusHelper::gaAdvanceStateLabel($claim->advanceState()),
                'date' => $this->date($claim->created_at),
            ],
        ];
    }

    private function numberedRequisitions(): Builder
    {
        return PurchaseRequisition::query()
            ->whereNotNull('purchase_requisitions.pr_number')
            ->where('purchase_requisitions.pr_number', '!=', '')
            ->with(['period', 'items:id,pr_id,material_name']);
    }

    /** @return array<string, array<string, mixed>> */
    private function requisitionColumns(): array
    {
        return [
            'pr_number' => $this->column('pr_number', '165px', sort: 'purchase_requisitions.pr_number', match: [[null, 'pr_number']]),
            'period' => $this->column('period', '150px', match: [['period', 'name']]),
            'materials' => $this->column('materials', '240px', match: [['items', 'material_name']], grow: true),
        ];
    }

    /** @return array<string, ?string> */
    private function requisitionCells(PurchaseRequisition $pr): array
    {
        return [
            'pr_number' => $pr->pr_number,
            'period' => $pr->period?->display_label,
            'materials' => $pr->items->pluck('material_name')->map(static fn ($name): string => trim((string) $name))->filter()->unique()->implode(', '),
        ];
    }

    /** @return array<string, int> */
    private function owner(?int $supplierId): array
    {
        return $supplierId === null ? [] : ['supplier_id' => $supplierId];
    }

    /**
     * @param  list<array{0: ?string, 1: string}>  $match
     * @return array<string, array<string, mixed>>
     */
    private function supplierColumn(?int $supplierId, array $match): array
    {
        return $supplierId === null
            ? ['supplier_name' => $this->column('supplier_name', '220px', match: $match, grow: true)]
            : [];
    }

    /**
     * @param  list<array{0: ?string, 1: string}>  $match
     * @return array{label: string, width: string, sort: ?string, match: list<array{0: ?string, 1: string}>, grow: bool}
     */
    private function column(string $label, string $width, ?string $sort = null, array $match = [], bool $grow = false): array
    {
        return ['label' => __('exports.advanced.documents.columns.'.$label), 'width' => $width, 'sort' => $sort, 'match' => $match, 'grow' => $grow];
    }

    private function date(mixed $value): string
    {
        return $value ? $this->formatter->date($value) : '';
    }
}
