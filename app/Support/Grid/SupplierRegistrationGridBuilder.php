<?php

namespace App\Support\Grid;

use App\Models\SupplierRegistrationAttempt;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Server-side AG Grid builder for Supplier Registrations Review (`supplier_registrations.attempts`).
 *
 * Security & correctness invariants:
 * - Authorized for `admin`, `finance`, `purchasing` (`team_eligible: true`).
 * - Timestamp column (`submitted_at`) uses `GridColumn::datetime()` + BusinessTime-aligned UTC filtering.
 * - All LIKE searches use parameterized bindings with explicit `ESCAPE '!'`.
 */
final class SupplierRegistrationGridBuilder
{
    public const TABLE_KEY = 'supplier_registrations.attempts';

    /** @var list<string> */
    public const ALLOWED_STATUSES = [
        SupplierRegistrationAttempt::STATUS_PENDING,
        SupplierRegistrationAttempt::STATUS_REVISION,
        SupplierRegistrationAttempt::STATUS_APPROVED,
        SupplierRegistrationAttempt::STATUS_REJECTED,
    ];

    private const REFERENCE_SQL = "COALESCE((SELECT ra.registration_reference FROM supplier_registration_access AS ra WHERE ra.user_id = supplier_registration_attempts.user_id ORDER BY ra.id ASC LIMIT 1), '')";

    private const COMPANY_NAME_SQL = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = supplier_registration_attempts.user_id LIMIT 1), ''), (SELECT u.name FROM users AS u WHERE u.id = supplier_registration_attempts.user_id LIMIT 1), '')";

    private const PIC_NAME_SQL = "COALESCE((SELECT s.pic_name FROM suppliers AS s WHERE s.user_id = supplier_registration_attempts.user_id LIMIT 1), '')";

    private const REVIEWER_NAME_SQL = "COALESCE((SELECT u.name FROM users AS u WHERE u.id = supplier_registration_attempts.reviewed_by LIMIT 1), '')";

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
            static fn (string $status): array => ['value' => $status, 'label' => StatusHelper::registrationLabel($status)],
            self::ALLOWED_STATUSES,
        );

        return [
            ['field' => 'registration_reference', 'headerName' => __('local_procurement.registration.reference_label'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'company_name', 'headerName' => __('local_procurement.registration.company_label'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 250, 'minWidth' => 195],
            ['field' => 'legal_tax', 'headerName' => __('local_procurement.registration.legal_tax'), 'type' => 'text', 'filter' => 'text', 'sortable' => false, 'width' => 210, 'minWidth' => 170],
            ['field' => 'pic_contact', 'headerName' => __('registration.pic_contact'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 190, 'minWidth' => 150],
            ['field' => 'submitted_at', 'headerName' => __('local_procurement.registration.submitted_date', ['timezone' => BusinessTime::label()]), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 190, 'minWidth' => 155],
            ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 155, 'minWidth' => 130],
            ['field' => 'reviewer_name', 'headerName' => __('local_procurement.registration.last_reviewer'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 165, 'minWidth' => 130],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 125, 'minWidth' => 105, 'align' => 'right'],
        ];
    }

    public function gridResponse(Request $request): GridResponse
    {
        $statusFilter = strtoupper(GridRequest::inputString($request, 'status', 'ALL'));
        $resolved = $this->execute($request, $statusFilter);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request, string $statusFilter): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $statusFilter, $pageSize);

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
            'attempts' => $paginator,
            'gridColumns' => $this->columnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
        ];
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>}
     */
    private function execute(Request $request, string $statusFilter, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        $query = SupplierRegistrationAttempt::query()
            ->with(['user.supplier', 'reviewer', 'user.registrationAccesses']);

        if ($statusFilter !== 'ALL' && in_array($statusFilter, self::ALLOWED_STATUSES, true)) {
            $query->where('supplier_registration_attempts.status', $statusFilter);
        }

        $topSearch = GridRequest::queryString($request, 'search');
        if ($topSearch === '') {
            $topSearch = GridRequest::queryString($request, 'q');
        }
        if ($topSearch !== '' && $gridRequest->search === '') {
            $this->applyRegistrationSearch($query, $topSearch);
        }

        $columns = new GridColumnMap([
            GridColumn::text(
                key: 'registration_reference',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::REFERENCE_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::REFERENCE_SQL, $c),
                searchable: true,
                searchUsing: fn (Builder $q, string $term) => $this->applyRegistrationSearch($q, $term),
            ),
            GridColumn::text(
                key: 'company_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::COMPANY_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::COMPANY_NAME_SQL, $c),
                searchable: true,
                searchUsing: static fn (Builder $q, string $term) => $q->whereHas(
                    'user.supplier',
                    static fn (Builder $s) => GridQueryApplier::applyLike($s, 'suppliers.company_name', $term, GridFilterCriterion::OP_CONTAINS)
                ),
            ),
            GridColumn::text(
                key: 'legal_tax',
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $c): void {
                    $expr = "CONCAT(COALESCE((SELECT s.nib FROM suppliers AS s WHERE s.user_id = supplier_registration_attempts.user_id LIMIT 1), ''), ' ', COALESCE((SELECT s.npwp FROM suppliers AS s WHERE s.user_id = supplier_registration_attempts.user_id LIMIT 1), ''))";
                    GridEloquentFilters::applySubqueryText($q, $expr, $c);
                },
            ),
            GridColumn::text(
                key: 'pic_contact',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::PIC_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::PIC_NAME_SQL, $c),
            ),
            GridColumn::datetime('submitted_at', dbColumn: 'supplier_registration_attempts.submitted_at', sortable: true, filterable: true),
            GridColumn::enum('status', dbColumn: 'supplier_registration_attempts.status', allowedValues: self::ALLOWED_STATUSES, sortable: true, filterable: true),
            GridColumn::text(
                key: 'reviewer_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::REVIEWER_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::REVIEWER_NAME_SQL, $c),
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('supplier_registration_attempts.submitted_at')->orderByDesc('supplier_registration_attempts.id'),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('supplier_registration_attempts.id'),
        );

        $rows = [];
        /** @var SupplierRegistrationAttempt $attempt */
        foreach ($page->rows as $attempt) {
            $supplier = $attempt->user?->supplier;
            $ref = (string) ($attempt->user?->registrationAccesses?->first()?->registration_reference ?? '-');
            $companyDisplay = trim(
                ($supplier?->company_title ? $supplier->company_title.' ' : '')
                .($supplier?->company_name ?? $attempt->user?->name ?? '—')
            );
            $showUrl = PortalPath::routePath('supplier-registrations.show', $attempt->hash, $request);

            $statusBadges = [];
            if ($supplier !== null) {
                $statusBadges[] = [
                    'label' => $supplier->is_pkp ? 'PKP' : 'Non-PKP',
                    'tone' => $supplier->is_pkp ? 'success' : 'neutral',
                ];
            }

            $rows[] = GridResponse::row(
                id: (string) $attempt->getRouteKey(),
                cells: [
                    'registration_reference' => GridCells::link(
                        raw: $ref !== '-' ? $ref : null,
                        href: $showUrl,
                        formatted: $ref,
                        subtitle: __('common.final_copy.attempt_number', ['number' => $attempt->attempt_number]),
                    ),
                    'company_name' => GridCells::text(
                        raw: $companyDisplay,
                        formatted: $companyDisplay,
                        subtitle: $attempt->user?->email ? (string) $attempt->user->email : null,
                    ),
                    'legal_tax' => GridCells::text(
                        raw: trim(($supplier?->nib ?? '').' '.($supplier?->npwp ?? '')) ?: null,
                        formatted: 'NIB: '.($supplier?->nib ?: '-'),
                        subtitle: 'NPWP: '.($supplier?->npwp ?: '-'),
                    ),
                    'pic_contact' => GridCells::text(
                        raw: $supplier?->pic_name ? (string) $supplier->pic_name : null,
                        formatted: $supplier?->pic_name ? (string) $supplier->pic_name : '—',
                        subtitle: $supplier?->pic_phone ? (string) $supplier->pic_phone : null,
                    ),
                    'submitted_at' => GridCells::datetime(
                        raw: $attempt->submitted_at,
                        formatted: $attempt->submitted_at ? $this->formatter->timestamp($attempt->submitted_at, 'datetime_comma') : '—',
                        tz: '',
                    ),
                    'status' => GridCells::status(
                        raw: (string) $attempt->status,
                        label: StatusHelper::registrationLabel((string) $attempt->status),
                        tone: StatusHelper::registrationTone((string) $attempt->status),
                        badges: $statusBadges,
                    ),
                    'reviewer_name' => GridCells::text(
                        raw: $attempt->reviewer?->name ? (string) $attempt->reviewer->name : null,
                        formatted: $attempt->reviewer?->name ? (string) $attempt->reviewer->name : '—',
                    ),
                ],
                actions: [
                    GridAction::make(
                        key: 'review',
                        label: __('common.labels_review.review'),
                        url: $showUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                ],
            );
        }

        return ['page' => $page, 'rows' => $rows];
    }

    private function applyRegistrationSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            $sub->whereHas('user.supplier', static function (Builder $sq) use ($term): void {
                $sq->where(static function (Builder $sSub) use ($term): void {
                    GridQueryApplier::applyLike($sSub, 'suppliers.company_name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    GridQueryApplier::applyLike($sSub, 'suppliers.nib', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    GridQueryApplier::applyLike($sSub, 'suppliers.npwp', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    GridQueryApplier::applyLike($sSub, 'suppliers.pic_name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                });
            })->orWhereHas('user.registrationAccesses', static function (Builder $aq) use ($term): void {
                GridQueryApplier::applyLike($aq, 'supplier_registration_access.registration_reference', $term, GridFilterCriterion::OP_CONTAINS);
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
}
