<?php

namespace App\Support\Grid;

use App\Models\SupplierOverpaymentRefund;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Throwable;

/**
 * Server-side AG Grid builder for Finance -> Supplier Overpayments (`finance.overpayments`).
 *
 * Security & correctness invariants:
 * - Hashid-only `supplier_id` filter (raw integer or non-local-eligible supplier -> 404).
 * - BusinessTime-aligned UTC timestamp boundaries on `date_from`/`date_to` and `recorded_at` (`TYPE_DATETIME`).
 * - BCMath pinned bottom totals on `overpayment_amount` across the entire filtered dataset.
 * - Zero raw HTML; structured `settle_payload` row metadata hydrates the single reusable refund dialog across all pages.
 */
final class FinanceOverpaymentGridBuilder
{
    public const TABLE_KEY = 'finance.overpayments';

    /** @var list<string> */
    public const ALLOWED_STATUSES = [
        SupplierOverpaymentRefund::STATUS_OPEN,
        SupplierOverpaymentRefund::STATUS_SETTLED,
    ];

    private const INVOICE_NUMBER_SQL = "COALESCE((SELECT li.invoice_number FROM local_invoices AS li WHERE li.id = supplier_overpayment_refunds.local_invoice_id LIMIT 1), '')";

    private const SUPPLIER_NAME_SQL = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = supplier_overpayment_refunds.supplier_id LIMIT 1), ''), (SELECT u.name FROM users AS u WHERE u.id = supplier_overpayment_refunds.supplier_id LIMIT 1), '')";

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
    {
        $statusOptions = [
            ['value' => SupplierOverpaymentRefund::STATUS_OPEN, 'label' => StatusHelper::localFinanceLabel(SupplierOverpaymentRefund::STATUS_OPEN)],
            ['value' => SupplierOverpaymentRefund::STATUS_SETTLED, 'label' => StatusHelper::localFinanceLabel(SupplierOverpaymentRefund::STATUS_SETTLED)],
        ];

        return [
            ['field' => 'invoice_number', 'headerName' => __('local_invoice.labels.invoice'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 195, 'minWidth' => 155],
            ['field' => 'supplier_name', 'headerName' => __('local_invoice.labels.supplier'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 235, 'minWidth' => 180],
            ['field' => 'transfer_reference', 'headerName' => __('finance.refund_ui.reference'), 'type' => 'text', 'filter' => 'text', 'sortable' => false, 'width' => 190, 'minWidth' => 150],
            ['field' => 'expected_actual', 'headerName' => __('finance.payment.expected_actual'), 'type' => 'text', 'filter' => false, 'sortable' => false, 'align' => 'right', 'width' => 230, 'minWidth' => 185],
            ['field' => 'overpayment_amount', 'headerName' => __('finance.refund_ui.overpayment'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 180, 'minWidth' => 145],
            ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 150, 'minWidth' => 125],
            ['field' => 'recorded_at', 'headerName' => __('local_invoice.labels.date'), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 185, 'minWidth' => 150],
            ['field' => 'actions', 'headerName' => __('local_invoice.labels.actions'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 160, 'minWidth' => 135, 'align' => 'right'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function gridResponse(Request $request, array $filters): GridResponse
    {
        $resolved = $this->execute($request, $filters);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request, array $filters): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $filters, $pageSize);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $paginator = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: ['path' => $request->url(), 'query' => $request->query()],
        );

        return [
            'overpayments' => $paginator,
            'selectedSupplier' => $resolved['selectedSupplier'],
            'gridColumns' => $this->columnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, selectedSupplier: ?User}
     */
    private function execute(Request $request, array $filters, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $query = SupplierOverpaymentRefund::query()
            ->with(['supplier.supplier', 'invoice', 'payment.transfers', 'attachments']);

        $topQ = trim((string) ($filters['q'] ?? ''));
        if ($topQ !== '' && $gridRequest->search === '') {
            $this->applyOverpaymentSearch($query, $topQ);
        }

        if (filled($filters['status'] ?? null) && in_array($filters['status'], self::ALLOWED_STATUSES, true)) {
            $query->where('supplier_overpayment_refunds.status', (string) $filters['status']);
        }

        if (($dateFrom = self::safeCalendarDate($filters['date_from'] ?? null)) !== null) {
            $startUtc = BusinessTime::toStorage(BusinessTime::parseDate($dateFrom)->startOfDay())->format('Y-m-d H:i:s');
            $query->where('supplier_overpayment_refunds.created_at', '>=', $startUtc);
        }

        if (($dateTo = self::safeCalendarDate($filters['date_to'] ?? null)) !== null) {
            $nextStartUtc = BusinessTime::toStorage(BusinessTime::parseDate($dateTo)->addDay()->startOfDay())->format('Y-m-d H:i:s');
            $query->where('supplier_overpayment_refunds.created_at', '<', $nextStartUtc);
        }

        $selectedSupplier = null;
        if (filled($filters['supplier_id'] ?? null)) {
            $value = $filters['supplier_id'];
            abort_unless(is_string($value) && ! ctype_digit(trim($value)), 404);
            $supplier = (new User)->resolveRouteBinding(trim($value));
            abort_unless($supplier instanceof User && $supplier->isLocalEligible(), 404);
            $supplier->loadMissing('supplier');
            $selectedSupplier = $supplier;
            $query->where('supplier_overpayment_refunds.supplier_id', $supplier->id);
        }

        $columns = new GridColumnMap([
            GridColumn::text(
                key: 'invoice_number',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::INVOICE_NUMBER_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::INVOICE_NUMBER_SQL, $c),
                searchable: true,
                searchUsing: fn (Builder $q, string $term) => $this->applyOverpaymentSearch($q, $term),
            ),
            GridColumn::text(
                key: 'supplier_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::SUPPLIER_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::SUPPLIER_NAME_SQL, $c),
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('supplier', static function (Builder $s) use ($term): void {
                        $s->where(static function (Builder $sub) use ($term): void {
                            GridQueryApplier::applyLike($sub, 'users.name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            $sub->orWhereHas('supplier', static fn (Builder $p) => GridQueryApplier::applyLike($p, 'suppliers.company_name', $term, GridFilterCriterion::OP_CONTAINS));
                        });
                    });
                },
            ),
            GridColumn::text(
                key: 'transfer_reference',
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applyRelatedText($q, 'payment.transfers', 'local_invoice_payment_transfers.transfer_reference', $c),
                searchable: true,
                searchUsing: static fn (Builder $q, string $term) => $q->whereHas(
                    'payment.transfers',
                    static fn (Builder $t) => GridQueryApplier::applyLike($t, 'local_invoice_payment_transfers.transfer_reference', $term, GridFilterCriterion::OP_CONTAINS)
                ),
            ),
            GridColumn::number('overpayment_amount', dbColumn: 'supplier_overpayment_refunds.overpayment_amount', sortable: true, filterable: true),
            GridColumn::enum('status', dbColumn: 'supplier_overpayment_refunds.status', allowedValues: self::ALLOWED_STATUSES, sortable: true, filterable: true),
            GridColumn::datetime('recorded_at', dbColumn: 'supplier_overpayment_refunds.created_at', sortable: true, filterable: true),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('supplier_overpayment_refunds.created_at')->orderByDesc('supplier_overpayment_refunds.id'),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('supplier_overpayment_refunds.id'),
        );

        $filtered = GridQueryApplier::applySearchAndFilters($query, $gridRequest, $columns)['query'];
        $sumOverpayment = Money::zero(2);
        $hasRows = false;
        $filtered->setEagerLoads([])
            ->select(['supplier_overpayment_refunds.id', 'supplier_overpayment_refunds.overpayment_amount'])
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumOverpayment, &$hasRows): void {
                foreach ($chunk as $refund) {
                    $hasRows = true;
                    $sumOverpayment = Money::add($sumOverpayment, Money::normalize($refund->overpayment_amount ?? '0', 2), 2);
                }
            }, 'supplier_overpayment_refunds.id', 'id');

        $totals = $hasRows
            ? [
                'invoice_number' => GridCells::text(__('table.totals.label'), __('table.totals.label')),
                'overpayment_amount' => GridCells::money($sumOverpayment, 'Rp '.$this->formatter->money($sumOverpayment, 2), 'IDR', 2),
            ]
            : [];

        $rows = [];
        /** @var SupplierOverpaymentRefund $refund */
        foreach ($page->rows as $refund) {
            $invoiceNumber = (string) ($refund->invoice?->invoice_number ?? '—');
            $supplierName = (string) ($refund->supplier?->supplier?->company_name ?: $refund->supplier?->name ?: '—');
            $refs = [];
            foreach ($refund->payment?->transfers ?? [] as $transfer) {
                $refText = trim((string) ($transfer->transfer_reference ?? ''));
                $refs[] = $refText !== '' ? $refText : '-';
            }
            $refDisplay = $refs !== [] ? implode(', ', $refs) : '—';

            $expectedFormatted = 'Rp '.$this->formatter->money((string) ($refund->payment?->expected_amount ?? '0'), 2);
            $actualFormatted = 'Rp '.$this->formatter->money((string) ($refund->payment?->actual_paid_total ?? '0'), 2);
            $overExact = Money::normalize($refund->overpayment_amount ?? '0', 2);
            $overFormatted = 'Rp '.$this->formatter->money($overExact, 2);

            $recordedSubtitle = $refund->status === SupplierOverpaymentRefund::STATUS_SETTLED && $refund->refund_date
                ? __('finance.refund.date').': '.($this->formatter->date($refund->refund_date, 'human') ?? $refund->refund_date->toDateString())
                : null;

            $actions = [];
            $extraMeta = [];
            if ($refund->status === SupplierOverpaymentRefund::STATUS_OPEN) {
                $refundUrl = PortalPath::routePath('finance.overpayments.refund', $refund, $request);
                $actions[] = GridAction::make(
                    key: 'settle',
                    label: __('finance.refund_ui.process'),
                    url: $refundUrl,
                    method: 'POST',
                    primary: true,
                    tone: 'primary',
                    icon: 'hand-coins',
                );
                $extraMeta['settle_payload'] = [
                    'supplier_name' => $supplierName,
                    'invoice_number' => $invoiceNumber,
                    'transfer_references' => $refDisplay,
                    'overpayment_amount' => $overExact,
                    'overpayment_formatted' => $overFormatted,
                    'refund_url' => $refundUrl,
                ];
            } else {
                $attachment = $refund->attachments->first();
                if ($attachment !== null) {
                    $actions[] = GridAction::make(
                        key: 'transfer_proof',
                        label: __('local_invoice.labels.transfer_proof'),
                        url: PortalPath::routePath('attachments.show', $attachment, $request),
                        target: '_blank',
                        primary: true,
                        icon: 'file-text',
                    );
                }
            }

            $rows[] = GridResponse::row(
                id: (string) $refund->getRouteKey(),
                cells: [
                    'invoice_number' => GridCells::text($invoiceNumber, $invoiceNumber),
                    'supplier_name' => GridCells::text($supplierName, $supplierName),
                    'transfer_reference' => GridCells::text($refs !== [] ? $refDisplay : null, $refDisplay),
                    'expected_actual' => GridCells::text("{$expectedFormatted} / {$actualFormatted}", "{$expectedFormatted} / {$actualFormatted}"),
                    'overpayment_amount' => GridCells::money($overExact, $overFormatted, 'IDR', 2),
                    'status' => GridCells::status(
                        raw: (string) $refund->status,
                        label: StatusHelper::localFinanceLabel((string) $refund->status),
                        tone: StatusHelper::localFinanceTone((string) $refund->status),
                    ),
                    'recorded_at' => GridCells::datetime(
                        raw: $refund->created_at,
                        formatted: $refund->created_at ? $this->formatter->timestamp($refund->created_at, 'short_datetime') : '—',
                        tz: '',
                        subtitle: $recordedSubtitle,
                    ),
                ],
                actions: $actions,
                extraMeta: $extraMeta,
            );
        }

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals, 'selectedSupplier' => $selectedSupplier];
    }

    private function applyOverpaymentSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            $sub->whereHas('invoice', static fn (Builder $inv) => GridQueryApplier::applyLike($inv, 'local_invoices.invoice_number', $term, GridFilterCriterion::OP_CONTAINS))
                ->orWhereHas('payment.transfers', static fn (Builder $t) => GridQueryApplier::applyLike($t, 'local_invoice_payment_transfers.transfer_reference', $term, GridFilterCriterion::OP_CONTAINS))
                ->orWhereHas('supplier', static function (Builder $sup) use ($term): void {
                    $sup->where(static function (Builder $sSub) use ($term): void {
                        GridQueryApplier::applyLike($sSub, 'users.name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        $sSub->orWhereHas('supplier', static fn (Builder $p) => GridQueryApplier::applyLike($p, 'suppliers.company_name', $term, GridFilterCriterion::OP_CONTAINS));
                    });
                });
        });
    }

    private function resolvedPageSize(Request $request): int
    {
        $user = $request->user();
        $prefs = $user ? $this->preferences->for($user) : [];
        $pageSize = (int) ($prefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        return in_array($pageSize, GridRequest::ALLOWED_PAGE_SIZES, true)
            ? $pageSize
            : GridRequest::DEFAULT_PAGE_SIZE;
    }

    private static function safeCalendarDate(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $trimmed) !== 1) {
            return null;
        }
        try {
            BusinessTime::parseDate($trimmed);

            return $trimmed;
        } catch (Throwable) {
            return null;
        }
    }
}
