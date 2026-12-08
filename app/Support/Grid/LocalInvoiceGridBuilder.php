<?php

namespace App\Support\Grid;

use App\Models\LocalInvoice;
use App\Models\SupplierOverpaymentRefund;
use App\Models\User;
use App\Services\LocalInvoice\InvoiceQuery;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use InvalidArgumentException;

/**
 * Shared server-side AG Grid builder for all 4 operational Local Invoice queues:
 * - Accounting (Register, Physical Verification, Payment Schedule)
 * - Finance AP Invoices
 * - Finance Master Invoices
 * - Local Supplier Invoices (strict supplier_id = auth()->id() isolation)
 *
 * Uses App\Services\LocalInvoice\InvoiceQuery::filtered() as the single query
 * source of truth to guarantee zero drift with LocalInvoicesExport.
 */
final class LocalInvoiceGridBuilder
{
    public const PROFILE_ACCOUNTING = 'accounting';

    public const PROFILE_FINANCE = 'finance';

    public const PROFILE_FINANCE_MASTER = 'finance_master';

    public const PROFILE_LOCAL_SUPPLIER = 'local_supplier';

    private const SUPPLIER_NAME_SQL = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = local_invoices.supplier_id LIMIT 1), ''), (SELECT u.name FROM users AS u WHERE u.id = local_invoices.supplier_id LIMIT 1), '')";

    private const PAYMENT_TERM_SQL = 'COALESCE(local_invoices.payment_term_days_snapshot, (SELECT s.payment_term_days FROM suppliers AS s WHERE s.user_id = local_invoices.supplier_id LIMIT 1))';

    public function __construct(
        private readonly InvoiceQuery $invoiceQuery,
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * Build a structured, zero-raw-HTML GridResponse for an operational invoice grid-data endpoint.
     *
     * @param  array<string, mixed>  $filters
     */
    public function gridResponse(
        Request $request,
        string $profile,
        array $filters,
        ?int $owner = null,
        bool $payments = false,
        bool $includePaymentDate = false,
        ?string $lockedStatus = null,
    ): GridResponse {
        $resolved = $this->execute(
            request: $request,
            profile: $profile,
            filters: $filters,
            owner: $owner,
            payments: $payments,
            includePaymentDate: $includePaymentDate,
            lockedStatus: $lockedStatus,
            enforceSupplierHashid: true,
        );

        return new GridResponse(
            page: $resolved['page'],
            rows: $resolved['rows'],
            totals: $resolved['totals'],
        );
    }

    /**
     * Build SSR view variables + paginator from a single query execution for initial page render.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function ssrData(
        Request $request,
        string $profile,
        array $filters,
        string $dataUrl,
        string $gridId,
        ?int $owner = null,
        bool $payments = false,
        bool $includePaymentDate = false,
        ?string $lockedStatus = null,
    ): array {
        $user = $request->user();
        $userPrefs = $user ? $this->preferences->for($user) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        if (! in_array($pageSize, GridRequest::ALLOWED_PAGE_SIZES, true)) {
            $pageSize = GridRequest::DEFAULT_PAGE_SIZE;
        }

        $tableKey = self::tableKeyForProfile($profile);
        $tableViewPayload = TableViewRegistry::ssrPayload($user, $tableKey, $request);

        $resolved = $this->execute(
            request: $request,
            profile: $profile,
            filters: $filters,
            owner: $owner,
            payments: $payments,
            includePaymentDate: $includePaymentDate,
            lockedStatus: $lockedStatus,
            enforceSupplierHashid: false,
            defaultPerPage: $pageSize,
        );

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $invoices = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );

        return [
            'invoices' => $invoices,
            'gridId' => $gridId,
            'gridTableKey' => $tableKey,
            'gridDataUrl' => $dataUrl,
            'gridColumns' => $this->columnDefinitions($profile, $includePaymentDate, $lockedStatus),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => $tableViewPayload,
        ];
    }

    public static function tableKeyForProfile(string $profile): string
    {
        return match ($profile) {
            self::PROFILE_ACCOUNTING => 'accounting.local_invoices',
            self::PROFILE_FINANCE => 'finance.local_invoices',
            self::PROFILE_FINANCE_MASTER => 'finance.master_invoices',
            self::PROFILE_LOCAL_SUPPLIER => 'local_supplier.invoices',
            default => throw new InvalidArgumentException("Unsupported local invoice grid profile [{$profile}]."),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(
        string $profile,
        bool $includePaymentDate = false,
        ?string $lockedStatus = null,
    ): array {
        $statusOptions = array_map(
            static fn (string $st): array => [
                'value' => $st,
                'label' => StatusHelper::localInvoiceLabel($st),
            ],
            LocalInvoice::STATUSES,
        );

        $statusColumn = ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => $lockedStatus === null ? 'select' : false, 'filterOptions' => $lockedStatus === null ? $statusOptions : [], 'sortable' => true, 'width' => 195, 'minWidth' => 155];
        $supplierColumn = ['field' => 'supplier_name', 'headerName' => __('local_invoice.labels.supplier'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 210, 'minWidth' => 160];
        $submittedColumn = ['field' => 'submitted_at', 'headerName' => __('ga.labels.submission_date'), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 145, 'minWidth' => 125];
        $amountColumn = ['field' => 'invoice_amount', 'headerName' => __('local_invoice.table.amount_ppn'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 175, 'minWidth' => 145];
        $termColumn = ['field' => 'payment_term', 'headerName' => __('local_invoice.labels.term_days'), 'type' => 'text', 'filter' => 'number', 'sortable' => true, 'width' => 176, 'minWidth' => 156];
        $dueDateColumn = ['field' => 'due_date', 'headerName' => __('local_invoice.labels.due_date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 165, 'minWidth' => 140];
        $paymentDateColumn = ['field' => 'scheduled_payment_date', 'headerName' => __('local_invoice.labels.payment_date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 150, 'minWidth' => 130];
        $actionsColumn = ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 135, 'minWidth' => 115, 'align' => 'right'];

        if ($profile === self::PROFILE_FINANCE || $profile === self::PROFILE_FINANCE_MASTER) {
            $columns = [
                ['field' => 'invoice_number', 'headerName' => __('local_invoice.labels.documents'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 235, 'minWidth' => 190],
                $supplierColumn,
                $submittedColumn,
                $amountColumn,
                $termColumn,
                $dueDateColumn,
            ];

            if ($includePaymentDate) {
                $columns[] = $paymentDateColumn;
            }

            $columns[] = $statusColumn;
            $columns[] = $actionsColumn;

            return $columns;
        }

        $submissionColumn = ['field' => 'submission_number', 'headerName' => __('local_invoice.table.submission_receipt'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 195, 'minWidth' => 160];
        $invoicePoColumn = ['field' => 'invoice_number', 'headerName' => __('local_invoice.table.invoice_po'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 200, 'minWidth' => 155];

        if ($profile === self::PROFILE_LOCAL_SUPPLIER) {
            return [$submissionColumn, $invoicePoColumn, $submittedColumn, $amountColumn, $statusColumn, $termColumn, $actionsColumn];
        }

        // PROFILE_ACCOUNTING
        $columns = [$submissionColumn, $invoicePoColumn, $supplierColumn, $submittedColumn, $amountColumn, $statusColumn, $termColumn, $dueDateColumn];

        if ($includePaymentDate) {
            $columns[] = $paymentDateColumn;
        }

        $columns[] = $actionsColumn;

        return $columns;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function execute(
        Request $request,
        string $profile,
        array $filters,
        ?int $owner,
        bool $payments,
        bool $includePaymentDate,
        ?string $lockedStatus,
        bool $enforceSupplierHashid,
        ?int $defaultPerPage = null,
    ): array {
        $isSupplier = $profile === self::PROFILE_LOCAL_SUPPLIER;
        if ($isSupplier) {
            $effectiveOwner = $owner ?? ($request->user() ? (int) $request->user()->id : null);
            abort_unless($effectiveOwner !== null && $effectiveOwner > 0, 403);
            unset($filters['supplier'], $filters['overdue'], $filters['history']);
        } else {
            $effectiveOwner = $owner;
            if ($enforceSupplierHashid) {
                $this->assertValidSupplierHashid($filters['supplier'] ?? null);
            }
        }

        if ($lockedStatus !== null) {
            $filters['status'] = $lockedStatus;
        }

        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        $topQ = trim((string) ($filters['q'] ?? ''));
        $gridSearch = trim($gridRequest->search);
        if ($topQ === '' && $gridSearch !== '') {
            $filters['q'] = $gridSearch;
            $extraSearch = '';
        } elseif ($topQ !== '' && $gridSearch !== '' && $topQ !== $gridSearch) {
            $extraSearch = $gridSearch;
        } else {
            $extraSearch = '';
        }

        $baseQuery = $this->invoiceQuery->filtered($filters, $effectiveOwner, $payments);
        if ($extraSearch !== '') {
            InvoiceQuery::applySearchGroup($baseQuery, $extraSearch);
        }

        $columnMap = $this->columnMap($profile, $includePaymentDate, $lockedStatus);

        $page = GridQueryApplier::apply(
            query: $baseQuery,
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('local_invoices.id');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('local_invoices.id');
            },
        );

        $totals = $page->total > 0
            ? $this->computeFilteredTotals($baseQuery, $gridRequest, $columnMap, $profile)
            : [];

        $rows = $page->rows
            ->map(fn (LocalInvoice $invoice): array => $this->mapRow($invoice, $request, $profile, $includePaymentDate))
            ->values()
            ->all();

        return [
            'page' => $page,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }

    private function assertValidSupplierHashid(mixed $rawSupplier): void
    {
        if ($rawSupplier === null || $rawSupplier === '') {
            return;
        }

        abort_unless(is_string($rawSupplier) && ! ctype_digit(trim($rawSupplier)), 404);
        $user = (new User)->resolveRouteBinding(trim($rawSupplier));
        abort_unless(
            $user instanceof User && ($user->hasSupplierScope('local') || LocalInvoice::where('supplier_id', $user->id)->exists()),
            404
        );
    }

    private function columnMap(string $profile, bool $includePaymentDate, ?string $lockedStatus): GridColumnMap
    {
        $isSupplier = $profile === self::PROFILE_LOCAL_SUPPLIER;

        $cols = [
            GridColumn::text('submission_number', 'local_invoices.submission_number', sortable: true, filterable: true),
            GridColumn::text('invoice_number', 'local_invoices.invoice_number', sortable: true, filterable: true),
            GridColumn::datetime('submitted_at', 'local_invoices.submitted_at', sortable: true, filterable: true),
            GridColumn::number('invoice_amount', 'local_invoices.invoice_amount', sortable: true, filterable: true),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'local_invoices.status',
                allowedValues: LocalInvoice::STATUSES,
                sortable: true,
                filterable: $lockedStatus === null,
            ),
            GridColumn::number(
                key: 'payment_term',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $expr = self::PAYMENT_TERM_SQL;
                    $q->orderByRaw("(({$expr}) IS NULL) ASC, ({$expr}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryNumeric($q, self::PAYMENT_TERM_SQL, [], $criterion);
                },
            ),
        ];

        if (! $isSupplier) {
            $cols[] = GridColumn::text(
                key: 'supplier_name',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw('('.self::SUPPLIER_NAME_SQL.") {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    self::applyExpressionTextFilter($q, self::SUPPLIER_NAME_SQL, $criterion);
                },
            );
            $cols[] = GridColumn::date('due_date', 'local_invoices.due_date', sortable: true, filterable: true);

            if ($includePaymentDate) {
                $cols[] = GridColumn::date('scheduled_payment_date', 'local_invoices.scheduled_payment_date', sortable: true, filterable: true);
            }
        }

        return GridColumnMap::make($cols);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(
        LocalInvoice $row,
        Request $request,
        string $profile,
        bool $includePaymentDate,
    ): array {
        $detailRoute = match ($profile) {
            self::PROFILE_ACCOUNTING => 'accounting.invoices.show',
            self::PROFILE_LOCAL_SUPPLIER => 'local-supplier.invoices.show',
            default => 'finance.invoices.show',
        };
        $detailUrl = PortalPath::routePath($detailRoute, $row, $request);
        $receiptNumber = $row->receipt?->receipt_number;
        $poNumber = $row->po_number ?: '—';

        $submittedCell = $row->submitted_at
            ? GridCells::datetime(
                raw: $row->submitted_at,
                formatted: $this->formatter->timestamp($row->submitted_at, 'date'),
                tz: '',
                subtitle: $this->formatter->time($row->submitted_at),
            )
            : GridCells::datetime(null, '—', '');

        $normalizedAmount = Money::normalize($row->invoice_amount ?? '0', 2);
        $normalizedTax = Money::normalize($row->tax_amount ?? '0', 2);
        $amountCell = GridCells::money(
            raw: $normalizedAmount,
            formatted: 'Rp '.$this->formatter->money($normalizedAmount, 0, 'indonesian'),
            currency: 'IDR',
            scale: 2,
            subtitle: 'PPN: Rp '.$this->formatter->money($normalizedTax, 0, 'indonesian'),
        );

        $statusBadges = [];
        if ($row->overpaymentRefund) {
            if ($row->overpaymentRefund->status === SupplierOverpaymentRefund::STATUS_OPEN) {
                $statusBadges[] = [
                    'label' => __('local_invoice.closure.overpayment_refund', [
                        'amount' => $this->formatter->money($row->overpaymentRefund->overpayment_amount ?? '0', 0, 'indonesian'),
                    ]),
                    'tone' => 'warning',
                    'icon' => 'triangle-alert',
                ];
            } elseif ($row->overpaymentRefund->status === SupplierOverpaymentRefund::STATUS_SETTLED) {
                $statusBadges[] = [
                    'label' => __('finance.refund.completed'),
                    'tone' => 'success',
                    'icon' => 'circle-check',
                ];
            }
        }

        $statusValue = (string) $row->status;
        $statusCell = GridCells::status(
            raw: $statusValue,
            label: StatusHelper::localInvoiceLabel($statusValue),
            tone: StatusHelper::localInvoiceTone($statusValue),
            badges: $statusBadges,
        );

        $term = $row->effectivePaymentTermDays();
        $termCell = GridCells::text(
            raw: $term !== null ? (string) $term : null,
            formatted: $term !== null ? trans_choice('common.final_review.net_days', $term, ['count' => $term]) : '—',
        );

        $actions = [
            GridAction::make(
                key: 'detail',
                label: __('common.actions.details'),
                url: $detailUrl,
                primary: true,
                icon: 'eye',
            ),
        ];

        $smartPanelUrl = PortalPath::routePath('context-panel.show', [
            'entityType' => 'local-invoice',
            'hash' => $row->getRouteKey(),
        ], $request);

        if ($profile === self::PROFILE_LOCAL_SUPPLIER) {
            return GridResponse::row(
                id: (string) $row->getRouteKey(),
                cells: [
                    'submission_number' => GridCells::link(
                        raw: (string) $row->submission_number,
                        href: $detailUrl,
                        formatted: (string) $row->submission_number,
                        subtitle: $receiptNumber ? (string) $receiptNumber : null,
                    ),
                    'invoice_number' => GridCells::text(
                        raw: (string) $row->invoice_number,
                        formatted: (string) $row->invoice_number,
                        subtitle: 'PO: '.$poNumber,
                    ),
                    'submitted_at' => $submittedCell,
                    'invoice_amount' => $amountCell,
                    'status' => $statusCell,
                    'payment_term' => $termCell,
                ],
                actions: $actions,
                mmtRef: (string) $row->invoice_number,
                smartPanelUrl: $smartPanelUrl,
            );
        }

        $supplierName = $row->supplier?->supplier?->company_name ?: ($row->supplier?->name ?? '—');
        $supplierCell = GridCells::text($supplierName, $supplierName);

        $dueSubtitle = null;
        $dueSubtitleTone = null;
        if ($row->due_date !== null && ! $row->isPaid()) {
            $rem = $row->remainingDays();
            if ($rem !== null) {
                if ($rem < 0) {
                    $dueSubtitle = trans_choice('local_invoice.table.overdue_days', abs($rem));
                    $dueSubtitleTone = 'error';
                } elseif ($rem <= 3) {
                    $dueSubtitle = trans_choice('local_invoice.table.remaining_days', $rem);
                    $dueSubtitleTone = 'warning';
                } else {
                    $dueSubtitle = trans_choice('local_invoice.table.remaining_days', $rem);
                }
            }
        }
        $dueDateCell = GridCells::date(
            raw: $row->due_date?->toDateString(),
            formatted: $row->due_date ? ($this->formatter->date($row->due_date, 'human') ?? '—') : '—',
            subtitle: $dueSubtitle,
            subtitleTone: $dueSubtitleTone,
        );

        $paymentDateCell = $includePaymentDate
            ? GridCells::date(
                raw: $row->scheduled_payment_date?->toDateString(),
                formatted: $row->scheduled_payment_date ? ($this->formatter->date($row->scheduled_payment_date, 'human') ?? '—') : '—',
            )
            : null;

        if ($profile === self::PROFILE_FINANCE || $profile === self::PROFILE_FINANCE_MASTER) {
            $docBadges = [];
            if ($receiptNumber) {
                $docBadges[] = [
                    'label' => (string) $receiptNumber,
                    'tone' => 'info',
                    'icon' => 'file-text',
                ];
            }

            $cells = [
                'invoice_number' => GridCells::link(
                    raw: (string) $row->invoice_number,
                    href: $detailUrl,
                    formatted: (string) $row->invoice_number,
                    subtitle: 'PO: '.$poNumber.' · '.$row->submission_number,
                    badges: $docBadges,
                ),
                'supplier_name' => $supplierCell,
                'submitted_at' => $submittedCell,
                'invoice_amount' => $amountCell,
                'payment_term' => $termCell,
                'due_date' => $dueDateCell,
            ];
            if ($paymentDateCell !== null) {
                $cells['scheduled_payment_date'] = $paymentDateCell;
            }
            $cells['status'] = $statusCell;
        } else {
            $cells = [
                'submission_number' => GridCells::link(
                    raw: (string) $row->submission_number,
                    href: $detailUrl,
                    formatted: (string) $row->submission_number,
                    subtitle: $receiptNumber ? (string) $receiptNumber : null,
                ),
                'invoice_number' => GridCells::text(
                    raw: (string) $row->invoice_number,
                    formatted: (string) $row->invoice_number,
                    subtitle: 'PO: '.$poNumber,
                ),
                'supplier_name' => $supplierCell,
                'submitted_at' => $submittedCell,
                'invoice_amount' => $amountCell,
                'status' => $statusCell,
                'payment_term' => $termCell,
                'due_date' => $dueDateCell,
            ];
            if ($paymentDateCell !== null) {
                $cells['scheduled_payment_date'] = $paymentDateCell;
            }
        }

        return GridResponse::row(
            id: (string) $row->getRouteKey(),
            cells: $cells,
            actions: $actions,
            mmtRef: (string) $row->invoice_number,
            smartPanelUrl: $smartPanelUrl,
        );
    }

    /**
     * Compute exact BCMath IDR totals (invoice_amount + PPN subtitle) across the entire filtered dataset.
     *
     * @return array<string, array<string, mixed>>
     */
    private function computeFilteredTotals(
        Builder $baseQuery,
        GridRequest $gridRequest,
        GridColumnMap $columnMap,
        string $profile,
    ): array {
        $filtered = GridQueryApplier::applySearchAndFilters(
            (clone $baseQuery)->setEagerLoads([]),
            $gridRequest,
            $columnMap,
        )['query'];

        $totalAmount = Money::ZERO;
        $totalTax = Money::ZERO;

        $filtered
            ->reorder()
            ->select(['local_invoices.id', 'local_invoices.invoice_amount', 'local_invoices.tax_amount'])
            ->chunkById(1000, static function ($rows) use (&$totalAmount, &$totalTax): void {
                foreach ($rows as $row) {
                    $totalAmount = Money::add($totalAmount, $row->invoice_amount ?? '0', 2);
                    $totalTax = Money::add($totalTax, $row->tax_amount ?? '0', 2);
                }
            }, 'local_invoices.id', 'id');

        $labelCol = in_array($profile, [self::PROFILE_FINANCE, self::PROFILE_FINANCE_MASTER], true)
            ? 'invoice_number'
            : 'submission_number';

        return [
            $labelCol => GridCells::text(
                __('table.totals.filtered_total'),
                __('table.totals.filtered_total'),
            ),
            'invoice_amount' => GridCells::money(
                raw: $totalAmount,
                formatted: 'Rp '.$this->formatter->money($totalAmount, 0, 'indonesian'),
                currency: 'IDR',
                scale: 2,
                subtitle: 'PPN: Rp '.$this->formatter->money($totalTax, 0, 'indonesian'),
            ),
        ];
    }

    /**
     * Apply a parameterized text QBE filter against a trusted SQL expression with explicit ESCAPE '!'.
     */
    public static function applyExpressionTextFilter(
        Builder $query,
        string $exprSql,
        GridFilterCriterion $criterion,
    ): void {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("TRIM(({$exprSql})) = ''");

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("TRIM(({$exprSql})) != ''");

            return;
        }
        if ($op === GridFilterCriterion::OP_IN) {
            if ($criterion->values === []) {
                return;
            }
            $placeholders = implode(', ', array_fill(0, count($criterion->values), '?'));
            $query->whereRaw("({$exprSql}) IN ({$placeholders})", $criterion->values);

            return;
        }

        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            $query->whereRaw("({$exprSql}) = ?", [$val]);

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereRaw("({$exprSql}) != ?", [$val]);

            return;
        }

        $escaped = GridQueryApplier::escapeLike($val, '!');
        $pattern = match ($op) {
            GridFilterCriterion::OP_CONTAINS, GridFilterCriterion::OP_NOT_CONTAINS => '%'.$escaped.'%',
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => null,
        };

        if ($pattern === null) {
            return;
        }

        $sqlOp = $op === GridFilterCriterion::OP_NOT_CONTAINS ? 'NOT LIKE' : 'LIKE';
        $query->whereRaw("({$exprSql}) {$sqlOp} ? ESCAPE '!'", [$pattern]);
    }
}
