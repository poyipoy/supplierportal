<?php

namespace App\Support\Grid;

use App\Http\Controllers\Purchasing\SupplierAuditController;
use App\Models\SupplierAudit;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Server-side AG Grid builder for Purchasing -> Supplier Audits (`purchasing.supplier_audits`).
 *
 * Preserves the single-query `withAnswerProgress()` invariant (`SupplierAuditUxTest`),
 * queue filtering across all 5 `AdasiServerTabs` queues, and strict Hashids decoding on `supplier`.
 */
final class SupplierAuditGridBuilder
{
    public const TABLE_KEY = 'purchasing.supplier_audits';

    private const SUPPLIER_NAME_SQL = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = supplier_audits.supplier_id LIMIT 1), ''), (SELECT u.name FROM users AS u WHERE u.id = supplier_audits.supplier_id LIMIT 1), '')";

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
    {
        $statusOptions = array_map(
            static fn (string $status): array => ['value' => $status, 'label' => StatusHelper::supplierAuditLabel($status)],
            SupplierAudit::STATUSES,
        );

        return [
            ['field' => 'supplier_name', 'headerName' => __('supplier_audit.fields.supplier'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 245, 'minWidth' => 195],
            ['field' => 'period_label', 'headerName' => __('supplier_audit.fields.period'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 145, 'minWidth' => 120],
            ['field' => 'progress', 'headerName' => __('supplier_audit.columns.progress'), 'type' => 'text', 'filter' => false, 'sortable' => false, 'heatScale' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'due_date', 'headerName' => __('supplier_audit.fields.due_date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 210, 'minWidth' => 170],
            ['field' => 'status', 'headerName' => __('supplier_audit.fields.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 160, 'minWidth' => 135],
            ['field' => 'submitted_at', 'headerName' => __('supplier_audit.fields.submitted_at'), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 185, 'minWidth' => 155],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 135, 'minWidth' => 115, 'align' => 'right'],
        ];
    }

    public function gridResponse(Request $request): GridResponse
    {
        $rawQueue = GridRequest::queryString($request, 'queue', 'review');
        $queue = array_key_exists($rawQueue, SupplierAuditController::QUEUES) ? $rawQueue : 'review';
        $period = GridRequest::queryString($request, 'period');
        $supplier = $this->resolveSupplierFilter($request->query('supplier'));

        $resolved = $this->execute($request, $queue, $period !== '' ? $period : null, $supplier);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    public function ssrPayload(
        Request $request,
        string $queue,
        ?string $period,
        ?User $supplier,
    ): array {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $queue, $period, $supplier, $pageSize);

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
            'audits' => $paginator,
            'gridColumns' => $this->columnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
        ];
    }

    public function resolveSupplierFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }
        abort_unless(is_string($value), 404);
        $trimmed = trim($value);
        abort_unless($trimmed !== '' && ! ctype_digit($trimmed), 404);
        $supplier = (new User)->resolveRouteBinding($trimmed);
        abort_unless($supplier instanceof User && $supplier->isLocalEligible(), 404);

        return $supplier;
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>}
     */
    private function execute(
        Request $request,
        string $queue,
        ?string $period,
        ?User $supplier,
        ?int $defaultPerPage = null,
    ): array {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $queueStatuses = SupplierAuditController::QUEUES[$queue] ?? null;

        $query = SupplierAudit::query()
            ->when($period !== null && $period !== '', static fn (Builder $q) => $q->where('supplier_audits.period_label', $period))
            ->when($supplier !== null, static fn (Builder $q) => $q->where('supplier_audits.supplier_id', $supplier->id))
            ->with(['supplier.supplier'])
            ->withAnswerProgress()
            ->when($queue === 'late', static fn (Builder $q) => $q->late())
            ->when($queue !== 'late' && $queueStatuses !== null, static fn (Builder $q) => $q->whereIn('supplier_audits.status', $queueStatuses));

        $columns = new GridColumnMap([
            GridColumn::text(
                key: 'supplier_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::SUPPLIER_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryText($q, self::SUPPLIER_NAME_SQL, $c),
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('supplier', static function (Builder $sup) use ($term): void {
                        $sup->where(static function (Builder $sub) use ($term): void {
                            GridQueryApplier::applyLike($sub, 'users.name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            GridQueryApplier::applyLike($sub, 'users.email', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            $sub->orWhereHas('supplier', static fn (Builder $p) => GridQueryApplier::applyLike($p, 'suppliers.company_name', $term, GridFilterCriterion::OP_CONTAINS));
                        });
                    });
                },
            ),
            GridColumn::text('period_label', dbColumn: 'supplier_audits.period_label', sortable: true, filterable: true, searchable: true),
            GridColumn::date('due_date', dbColumn: 'supplier_audits.due_date', sortable: true, filterable: true),
            GridColumn::enum('status', dbColumn: 'supplier_audits.status', allowedValues: SupplierAudit::STATUSES, sortable: true, filterable: true),
            GridColumn::datetime('submitted_at', dbColumn: 'supplier_audits.submitted_at', sortable: true, filterable: true),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('supplier_audits.id'),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('supplier_audits.id'),
        );

        $rows = [];
        /** @var SupplierAudit $audit */
        foreach ($page->rows as $audit) {
            $showUrl = PortalPath::routePath('purchasing.supplier-audits.show', $audit, $request);
            $total = (int) $audit->total_answers_count;
            $filled = (int) $audit->completed_answers_count;
            $percent = $total > 0 ? (int) round($filled / $total * 100) : 0;

            $dueSubtitle = null;
            $dueSubtitleTone = null;
            if ($audit->due_date && $audit->isEditableBySupplier()) {
                if ($audit->isLate()) {
                    $dueSubtitle = $audit->dueRelativeLabel().' · '.__('supplier_audit.invoice_block.chip');
                    $dueSubtitleTone = 'error';
                } else {
                    $dueSubtitle = $audit->dueRelativeLabel();
                }
            }

            $actionLabel = $audit->status === SupplierAudit::STATUS_SUBMITTED
                ? __('supplier_audit.row_actions.review')
                : __('common.actions.details');

            $rows[] = GridResponse::row(
                id: (string) $audit->getRouteKey(),
                cells: [
                    'supplier_name' => GridCells::link(
                        raw: $audit->supplierName(),
                        href: $showUrl,
                        formatted: $audit->supplierName(),
                        subtitle: $audit->supplier?->email ? (string) $audit->supplier->email : null,
                    ),
                    'period_label' => GridCells::text((string) $audit->period_label, (string) $audit->period_label),
                    'progress' => [
                        ...GridCells::text(
                            raw: "{$filled}/{$total}",
                            formatted: "{$filled}/{$total} ({$percent}%)",
                        ),
                        'heat_bucket' => match (true) {
                            $total === 0 => null,
                            $percent >= 90 => 5,
                            $percent >= 75 => 4,
                            $percent >= 50 => 3,
                            $percent >= 25 => 2,
                            default => 1,
                        },
                    ],
                    'due_date' => $audit->due_date
                        ? GridCells::date(
                            raw: $audit->due_date,
                            formatted: $this->formatter->date($audit->due_date) ?? '—',
                            subtitle: $dueSubtitle,
                            subtitleTone: $dueSubtitleTone,
                        )
                        : GridCells::text(null, __('supplier_audit.fields.no_deadline')),
                    'status' => GridCells::status(
                        raw: (string) $audit->status,
                        label: StatusHelper::supplierAuditLabel((string) $audit->status),
                        tone: StatusHelper::supplierAuditTone((string) $audit->status),
                    ),
                    'submitted_at' => GridCells::datetime(
                        raw: $audit->submitted_at,
                        formatted: $audit->submitted_at ? $this->formatter->timestamp($audit->submitted_at) : '—',
                        tz: '',
                    ),
                ],
                actions: [
                    GridAction::make(
                        key: 'open',
                        label: $actionLabel,
                        url: $showUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                ],
            );
        }

        PurchasingNavigation::rememberRowWindow('purchasing.supplier-audits.index', $rows);

        return ['page' => $page, 'rows' => $rows];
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

    private static function applySubqueryText(Builder $query, string $subSql, GridFilterCriterion $criterion): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$subSql}) = ''");

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$subSql}) != ''");

            return;
        }
        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }
        if ($op === GridFilterCriterion::OP_EQ) {
            $query->whereRaw("({$subSql}) = ?", [$val]);

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereRaw("({$subSql}) != ?", [$val]);

            return;
        }
        $escaped = GridQueryApplier::escapeLike((string) $val, '!');
        $pattern = match ($op) {
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => '%'.$escaped.'%',
        };
        $operator = $op === GridFilterCriterion::OP_NOT_CONTAINS ? 'NOT LIKE' : 'LIKE';
        $query->whereRaw("({$subSql}) {$operator} ? ESCAPE '!'", [$pattern]);
    }
}
