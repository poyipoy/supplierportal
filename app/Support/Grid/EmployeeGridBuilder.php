<?php

namespace App\Support\Grid;

use App\Models\Department;
use App\Models\Employee;
use App\Services\UserPreferenceService;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Server-side AG Grid builder for Employee Master (`ga.employees`),
 * shared between GA (`ga.employees.*`) and Finance (`finance.employees.*`).
 *
 * Emits zero raw HTML and zero raw integer PKs while supplying structured row metadata
 * so Edit Employee modal and Toggle Status confirmation work identically across Page 1 and Page 2+.
 */
final class EmployeeGridBuilder
{
    public const TABLE_KEY = 'ga.employees';

    private const DEPARTMENT_NAME_SQL = "COALESCE((SELECT d.name FROM departments AS d WHERE d.id = employees.department_id LIMIT 1), employees.department, '')";

    private const PORTAL_EMAIL_SQL = "COALESCE((SELECT u.email FROM users AS u WHERE u.id = employees.user_id LIMIT 1), '')";

    private const STATUS_EXPR_SQL = "CASE WHEN employees.is_active = 1 THEN 'active' ELSE 'inactive' END";

    public function __construct(
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $departmentOptions
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(bool $canEditDepartment = false, array $departmentOptions = []): array
    {
        $statusOptions = [
            ['value' => 'active', 'label' => __('ga.employee_status.active')],
            ['value' => 'inactive', 'label' => __('ga.employee_status.inactive')],
        ];
        $inlineStatusOptions = [
            ['value' => 'active', 'label' => __('ga.employee_status.active'), 'tone' => 'success'],
            ['value' => 'inactive', 'label' => __('ga.employee_status.inactive'), 'tone' => 'neutral'],
        ];

        $departmentColumn = [
            'field' => 'department',
            'headerName' => __('local_invoice.labels.department'),
            'type' => 'text',
            'filter' => 'text',
            'sortable' => true,
            'width' => 170,
            'minWidth' => 135,
        ];
        if ($canEditDepartment) {
            $departmentColumn['inline'] = [
                'editable' => true,
                'editor' => 'select',
                'searchable' => true,
                'required' => true,
                'options' => $departmentOptions,
            ];
        }

        return [
            [
                'field' => 'name',
                'headerName' => __('ga.labels.employee_name'),
                'type' => 'link',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 220,
                'minWidth' => 170,
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'required' => true,
                    'maxLength' => 150,
                ],
            ],
            $departmentColumn,
            ['field' => 'portal_account', 'headerName' => __('ga.account.column_header'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 235, 'minWidth' => 185],
            ['field' => 'bank_name', 'headerName' => __('common.labels_review.bank'), 'type' => 'status', 'filter' => 'text', 'sortable' => true, 'width' => 155, 'minWidth' => 125],
            ['field' => 'account_number', 'headerName' => __('ga.detail.bank_number'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 165, 'minWidth' => 135],
            ['field' => 'account_holder_name', 'headerName' => __('local_invoice.labels.account_name'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 195, 'minWidth' => 155],
            [
                'field' => 'status',
                'headerName' => __('local_invoice.labels.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => $statusOptions,
                'sortable' => true,
                'width' => 135,
                'minWidth' => 110,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $inlineStatusOptions,
                ],
            ],
            ['field' => 'actions', 'headerName' => __('local_invoice.labels.actions'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 160, 'minWidth' => 130, 'align' => 'right'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function inlineSnapshot(Employee $emp): array
    {
        return [
            'name' => (string) $emp->name,
            'department' => (string) ($emp->departmentRef?->hash ?? ''),
            'status' => $emp->is_active ? 'active' : 'inactive',
        ];
    }

    public function gridResponse(Request $request, string $routePrefix, ?Department $selectedDepartment): GridResponse
    {
        $resolved = $this->execute($request, $routePrefix, $selectedDepartment);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request, string $routePrefix, ?Department $selectedDepartment): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $routePrefix, $selectedDepartment, $pageSize);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $paginator = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: ['path' => $request->url(), 'query' => $request->query()],
        );

        $canEditDepartment = (bool) ($request->user()?->isFinance() || $request->user()?->isAdmin());
        $departmentOptions = $canEditDepartment
            ? Department::query()
                ->active()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (Department $dept): array => [
                    'value' => $dept->hash,
                    'label' => $dept->name,
                ])
                ->values()
                ->all()
            : [];

        return [
            'employees' => $paginator,
            'gridColumns' => $this->columnDefinitions($canEditDepartment, $departmentOptions),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function mapEmployeeRow(Employee $emp, Request $request, string $routePrefix, bool $canEditDepartment): array
    {
        $showUrl = PortalPath::routePath($routePrefix.'.show', $emp, $request);
        $updateUrl = PortalPath::routePath($routePrefix.'.update', $emp, $request);
        $toggleUrl = PortalPath::routePath($routePrefix.'.toggle-status', $emp, $request);
        $activeBanksCount = (int) ($emp->active_bank_accounts_count ?? $emp->bankAccounts->where('is_active', true)->count());
        $deptName = (string) ($emp->departmentRef?->name ?? $emp->department ?? '—');

        $bankBadges = [];
        if ($activeBanksCount > 1) {
            $bankBadges[] = [
                'label' => '+'.($activeBanksCount - 1),
                'tone' => 'info',
            ];
        }

        $portalCell = $emp->user
            ? GridCells::text(
                raw: (string) $emp->user->email,
                formatted: (string) $emp->user->email,
                subtitle: strtoupper((string) $emp->user->role),
            )
            : GridCells::text(null, __('ga.account.not_linked'));

        $snapshot = self::inlineSnapshot($emp);
        $extraOptions = [];
        if ($canEditDepartment && $emp->departmentRef !== null && ! $emp->departmentRef->is_active) {
            $extraOptions['department'] = [[
                'value' => $emp->departmentRef->hash,
                'label' => $emp->departmentRef->name.' ('.__('departments.status.inactive').')',
            ]];
        }

        return GridResponse::row(
            id: (string) $emp->getRouteKey(),
            cells: [
                'name' => GridCells::link(
                    raw: (string) $emp->name,
                    href: $showUrl,
                    formatted: (string) $emp->name,
                    subtitle: filled($emp->npk) ? __('ga.employees.npk').': '.$emp->npk : null,
                ),
                'department' => GridCells::text($deptName, $deptName),
                'portal_account' => $portalCell,
                'bank_name' => GridCells::status(
                    raw: (string) $emp->bank_name,
                    label: (string) $emp->bank_name,
                    tone: $emp->isBca() ? 'primary' : 'neutral',
                    badges: $bankBadges,
                ),
                'account_number' => GridCells::text((string) $emp->account_number, (string) $emp->account_number),
                'account_holder_name' => GridCells::text((string) $emp->account_holder_name, (string) $emp->account_holder_name),
                'status' => GridCells::status(
                    raw: $emp->is_active ? 'active' : 'inactive',
                    label: __($emp->is_active ? 'ga.employee_status.active' : 'ga.employee_status.inactive'),
                    tone: $emp->is_active ? 'success' : 'neutral',
                ),
            ],
            actions: [
                GridAction::make(
                    key: 'edit',
                    label: __('common.final_copy.edit'),
                    url: $updateUrl,
                    method: 'PATCH',
                    primary: true,
                    tone: 'primary',
                    icon: 'pencil',
                ),
                GridAction::make(
                    key: 'manage_banks',
                    label: __('ga.bank_accounts.manage_short'),
                    url: $showUrl,
                    icon: 'credit-card',
                ),
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $showUrl,
                    method: 'GET',
                    icon: 'eye',
                ),
                GridAction::make(
                    key: 'toggle_status',
                    label: __($emp->is_active ? 'ga.employee_action.deactivate' : 'ga.employee_action.activate'),
                    url: $toggleUrl,
                    method: 'POST',
                    tone: $emp->is_active ? 'danger' : 'success',
                    icon: $emp->is_active ? 'user-x' : 'user-check',
                ),
            ],
            extraMeta: [
                'edit_payload' => [
                    'name' => (string) $emp->name,
                    'npk' => (string) ($emp->npk ?? ''),
                    'department_hash' => (string) ($emp->departmentRef?->hash ?? ''),
                    'department_name' => $deptName,
                    'department_inactive' => $emp->departmentRef !== null && ! $emp->departmentRef->is_active,
                    'is_active' => (bool) $emp->is_active,
                    'bank_name' => (string) $emp->bank_name,
                    'account_number' => (string) $emp->account_number,
                    'active_bank_count' => $activeBanksCount,
                    'linked_email' => $emp->user ? (string) $emp->user->email : null,
                    'linked_role' => $emp->user ? strtoupper((string) $emp->user->role) : null,
                    'linked_user_id' => $emp->user ? (string) $emp->user->id : '',
                    'linked_user_name' => $emp->user ? (string) $emp->user->name : '',
                    'show_url' => $showUrl,
                    'update_url' => $updateUrl,
                ],
                'toggle_payload' => [
                    'target_active' => $emp->is_active ? '0' : '1',
                    'confirm_danger' => $emp->is_active ? '1' : '0',
                    'confirm_title' => __($emp->is_active ? 'ga.closure.deactivate_title' : 'ga.closure.activate_title'),
                    'confirm_text' => __($emp->is_active ? 'ga.closure.deactivate_help' : 'ga.closure.activate_help', ['name' => $emp->name]),
                    'confirm_label' => __($emp->is_active ? 'ga.closure.deactivate_confirm' : 'ga.closure.activate_confirm'),
                    'confirm_cancel' => __('common.actions.cancel'),
                    'toggle_url' => $toggleUrl,
                ],
                'inline' => [
                    'editable' => true,
                    'version' => GridInlineVersion::token($emp, $snapshot),
                    'values' => $snapshot,
                    'disabled_fields' => $canEditDepartment ? [] : ['department'],
                    ...($extraOptions !== [] ? ['extra_options' => $extraOptions] : []),
                ],
            ],
        );
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>}
     */
    private function execute(
        Request $request,
        string $routePrefix,
        ?Department $selectedDepartment,
        ?int $defaultPerPage = null,
    ): array {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        $query = Employee::query()
            ->with([
                'user:id,name,email,role,is_active',
                'bankAccounts',
                'departmentRef:id,name,is_active',
            ])
            ->withCount('activeBankAccounts');

        $topSearch = GridRequest::queryString($request, 'search');
        if ($topSearch === '') {
            $topSearch = GridRequest::queryString($request, 'q');
        }
        if ($topSearch !== '' && $gridRequest->search === '') {
            $this->applyEmployeeSearch($query, $topSearch);
        }

        $rawStatus = $request->query('status', '');
        if (is_string($rawStatus) && in_array($rawStatus, ['active', 'inactive'], true)) {
            $query->where('employees.is_active', $rawStatus === 'active');
        }

        if ($selectedDepartment !== null) {
            $query->where('employees.department_id', $selectedDepartment->id);
        }

        $columns = new GridColumnMap([
            GridColumn::text(
                key: 'name',
                dbColumn: 'employees.name',
                sortable: true,
                filterable: true,
                searchable: true,
                searchUsing: fn (Builder $q, string $term) => $this->applyEmployeeSearch($q, $term),
            ),
            GridColumn::text('npk_search', dbColumn: 'employees.npk', searchable: true),
            GridColumn::text(
                key: 'department',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::DEPARTMENT_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::DEPARTMENT_NAME_SQL, $c),
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->where(static function (Builder $sub) use ($term): void {
                        GridQueryApplier::applyLike($sub, 'employees.department', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        $sub->orWhereHas('departmentRef', static fn (Builder $d) => GridQueryApplier::applyLike($d, 'departments.name', $term, GridFilterCriterion::OP_CONTAINS));
                    });
                },
            ),
            GridColumn::text(
                key: 'portal_account',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::PORTAL_EMAIL_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::PORTAL_EMAIL_SQL, $c),
                searchable: true,
                searchUsing: static fn (Builder $q, string $term) => $q->whereHas(
                    'user',
                    static fn (Builder $u) => GridQueryApplier::applyLike($u, 'users.email', $term, GridFilterCriterion::OP_CONTAINS)
                ),
            ),
            GridColumn::text('bank_name', dbColumn: 'employees.bank_name', sortable: true, filterable: true, searchable: true),
            GridColumn::text('account_number', dbColumn: 'employees.account_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('account_holder_name', dbColumn: 'employees.account_holder_name', sortable: true, filterable: true, searchable: true),
            GridColumn::enum(
                key: 'status',
                allowedValues: ['active', 'inactive'],
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderBy('employees.is_active', $dir === 'desc' ? 'desc' : 'asc'),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryEnum($q, self::STATUS_EXPR_SQL, $c),
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderBy('employees.name')->orderBy('employees.id'),
            tieBreaker: static fn (Builder $q) => $q->orderBy('employees.id'),
        );

        $canEditDepartment = (bool) ($request->user()?->isFinance() || $request->user()?->isAdmin());
        $rows = [];
        /** @var Employee $emp */
        foreach ($page->rows as $emp) {
            $rows[] = $this->mapEmployeeRow($emp, $request, $routePrefix, $canEditDepartment);
        }

        PurchasingNavigation::rememberRowWindow($routePrefix.'.index', $rows);

        return ['page' => $page, 'rows' => $rows];
    }

    private function applyEmployeeSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            GridQueryApplier::applyLike($sub, 'employees.name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($sub, 'employees.npk', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($sub, 'employees.department', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($sub, 'employees.account_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            $sub->orWhereHas('departmentRef', static fn (Builder $d) => GridQueryApplier::applyLike($d, 'departments.name', $term, GridFilterCriterion::OP_CONTAINS));
            $sub->orWhereHas('bankAccounts', static function (Builder $b) use ($term): void {
                $b->where(static function (Builder $bSub) use ($term): void {
                    GridQueryApplier::applyLike($bSub, 'employee_bank_accounts.account_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    GridQueryApplier::applyLike($bSub, 'employee_bank_accounts.bank_name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    GridQueryApplier::applyLike($bSub, 'employee_bank_accounts.label', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                });
            });
            $sub->orWhereHas('user', static fn (Builder $u) => GridQueryApplier::applyLike($u, 'users.email', $term, GridFilterCriterion::OP_CONTAINS));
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
