<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Requests\Department\MoveDepartmentMemberRequest;
use App\Http\Requests\Department\StoreDepartmentRequest;
use App\Http\Requests\Department\UpdateDepartmentRequest;
use App\Http\Requests\Department\UpdateDepartmentStatusRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\Employee\DepartmentService;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridInlineBatch;
use App\Support\Grid\GridInlineConflictException;
use App\Support\Grid\GridInlineVersion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\HashidCodec;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DepartmentController extends Controller
{
    public function __construct(
        private readonly DepartmentService $departments,
    ) {}

    public function index(Request $request, UserPreferenceService $preferences): View|JsonResponse
    {
        Gate::authorize('viewAny', Department::class);

        $rawSearch = $request->input('search', '');
        $search = is_string($rawSearch) ? trim($rawSearch) : '';
        $rawStatus = $request->input('status', '');
        $status = is_string($rawStatus) && in_array($rawStatus, ['active', 'inactive'], true) ? $rawStatus : '';

        if ($request->expectsJson()) {
            $query = Department::query()
                ->with([
                    'head:id,user_id,name,department,department_id,is_active',
                    'head.user:id,name,email,is_active,account_status',
                    'head.departmentRef:id,name',
                ])
                ->withCount(['activeEmployees', 'employees']);

            if ($search !== '') {
                $escaped = '%'.addcslashes($search, '%_').'%';
                $query->where(function ($q) use ($escaped): void {
                    $q->where('name', 'like', $escaped)
                        ->orWhereHas('head', fn ($h) => $h->where('name', 'like', $escaped));
                });
            }
            if ($status !== '') {
                $query->where('is_active', $status === 'active');
            }

            $departments = $query->orderBy('name')->paginate(20)->withQueryString();

            return response()->json([
                'data' => collect($departments->items())
                    ->map(fn (Department $dept): array => $this->serializeDepartment($dept))
                    ->values()
                    ->all(),
                'total' => $departments->total(),
            ]);
        }

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $routePrefix = $this->routePrefix($request);
        $headCandidates = $this->departments->eligibleHeadCandidates();
        $headOptions = $headCandidates->map(static function (Employee $candidate): array {
            $originDept = $candidate->departmentRef?->name ?? $candidate->department;

            return [
                'value' => $candidate->hash,
                'label' => $candidate->name,
                ...($originDept ? ['sublabel' => $originDept] : []),
            ];
        })->values()->all();

        $initialFilters = [];
        if ($status !== '') {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => $status,
            ];
        }

        return view('departments.index', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'departments.index', $request),
            'gridColumns' => $this->gridColumnDefinitions($headOptions),
            'initialSearch' => $search,
            'initialFilters' => $initialFilters,
            'headCandidates' => $headCandidates,
            'routePrefix' => $routePrefix,
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Master Departments.
     */
    public function gridData(Request $request): GridResponse
    {
        Gate::authorize('viewAny', Department::class);

        $routePrefix = $this->routePrefix($request);
        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = Department::query()
            ->with([
                'head:id,user_id,name,department,department_id,is_active',
                'head.user:id,name,email,is_active,account_status',
                'head.departmentRef:id,name',
            ])
            ->withCount(['activeEmployees', 'employees']);

        $rawStatus = $request->query('status');
        if (is_string($rawStatus) && in_array($rawStatus, ['active', 'inactive'], true)) {
            $query->where('departments.is_active', $rawStatus === 'active');
        }

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('departments.name');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('departments.id');
            },
        );

        $response = GridResponse::fromPage(
            page: $page,
            rowMapper: fn (Department $dept): array => $this->mapGridRow($dept, $request, $routePrefix),
        );

        PurchasingNavigation::rememberRowWindow($routePrefix.'.index', $response->rows);

        return $response;
    }

    public function inlineUpdate(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Department::class);

        $routePrefix = $this->routePrefix($request);
        $entries = GridInlineBatch::parse($request, ['name', 'head_name', 'status'], GridInlineBatch::ID_HASHID);

        return GridInlineBatch::execute($entries, function (array $entry) use ($request, $routePrefix): array {
            /** @var Department $department */
            $department = Department::query()
                ->with([
                    'head:id,user_id,name,department,department_id,is_active',
                    'head.user:id,name,email,is_active,account_status',
                    'head.departmentRef:id,name',
                ])
                ->withCount(['activeEmployees', 'employees'])
                ->whereKey($entry['modelId'])
                ->lockForUpdate()
                ->firstOrFail();

            Gate::authorize('update', $department);
            $changes = $entry['changes'];
            if (array_key_exists('status', $changes)) {
                Gate::authorize('toggleStatus', $department);
            }

            $snapshot = $this->inlineSnapshot($department);
            if (! GridInlineVersion::matches($entry['version'], $department, $snapshot)) {
                throw new GridInlineConflictException(
                    __('table.inline.conflict_message'),
                    $this->mapGridRow($department, $request, $routePrefix),
                );
            }

            $headChanged = array_key_exists('head_name', $changes);
            $nextName = array_key_exists('name', $changes)
                ? Department::normalizeName((string) ($changes['name'] ?? ''))
                : $department->name;
            $nextHeadId = $department->head_employee_id !== null ? (int) $department->head_employee_id : null;

            if ($headChanged) {
                $rawHead = $changes['head_name'];
                $trimmedHead = is_string($rawHead) ? trim($rawHead) : '';
                if ($rawHead === null || $trimmedHead === '') {
                    $nextHeadId = null;
                } else {
                    $decodedHeadId = is_string($rawHead) ? HashidCodec::decode($trimmedHead) : null;
                    if ($decodedHeadId === null || ! Employee::query()->whereKey($decodedHeadId)->exists()) {
                        throw ValidationException::withMessages([
                            'head_name' => [__('departments.validation.head_invalid')],
                        ]);
                    }
                    $nextHeadId = $decodedHeadId;
                }
            }

            $statusChanged = array_key_exists('status', $changes);
            $validated = Validator::make([
                'name' => $nextName,
                'status' => $statusChanged ? trim((string) ($changes['status'] ?? '')) : ($department->is_active ? 'active' : 'inactive'),
            ], [
                'name' => ['required', 'string', 'max:100'],
                'status' => ['required', Rule::in(['active', 'inactive'])],
            ])->validate();

            $working = $department;
            if (array_key_exists('name', $changes) || $headChanged) {
                try {
                    $working = $this->departments->update(
                        $working,
                        $validated['name'],
                        $nextHeadId,
                        $request->user(),
                        null,
                        skipUnchangedHeadValidation: ! $headChanged,
                    );
                } catch (ValidationException $e) {
                    if (array_key_exists('head_employee_id', $e->errors())) {
                        GridInlineBatch::rethrowMappedValidation($e->errors(), ['head_employee_id' => 'head_name']);
                    }
                    throw $e;
                }
            }

            if ($statusChanged) {
                try {
                    $working = $this->departments->setActive(
                        $working,
                        $validated['status'] === 'active',
                        $request->user(),
                    );
                } catch (BusinessRuleException $e) {
                    throw ValidationException::withMessages([
                        'status' => [$e->getMessage()],
                    ]);
                }
            }

            $fresh = $working->fresh([
                'head:id,user_id,name,department,department_id,is_active',
                'head.user:id,name,email,is_active,account_status',
                'head.departmentRef:id,name',
            ]);
            $fresh?->loadCount(['activeEmployees', 'employees']);

            return $this->mapGridRow($fresh ?? $working, $request, $routePrefix);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function inlineSnapshot(Department $dept): array
    {
        return [
            'name' => (string) $dept->name,
            'head_name' => $dept->head?->hash,
            'status' => $dept->is_active ? 'active' : 'inactive',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapGridRow(Department $dept, Request $request, string $routePrefix): array
    {
        $showUrl = PortalPath::routePath($routePrefix.'.show', $dept, $request);
        $updateUrl = PortalPath::routePath($routePrefix.'.update', $dept, $request);
        $statusUrl = PortalPath::routePath($routePrefix.'.status', $dept, $request);
        $destroyUrl = PortalPath::routePath($routePrefix.'.destroy', $dept, $request);

        $nameBadges = [];
        if ($dept->dept_head_approval_mode && $dept->dept_head_approval_mode !== Department::DEPT_HEAD_MODE_DEFAULT) {
            $nameBadges[] = [
                'label' => Department::deptHeadModeLabel($dept->dept_head_approval_mode),
                'tone' => $dept->dept_head_approval_mode === Department::DEPT_HEAD_MODE_REQUIRED ? 'warning' : 'info',
            ];
        }

        $isInvalidHead = $dept->hasInvalidHead();
        $headCell = $dept->head
            ? GridCells::text(
                raw: $dept->head->name,
                formatted: $dept->head->name,
                subtitle: $isInvalidHead ? __('departments.status.invalid_head') : null,
                subtitleTone: $isInvalidHead ? 'warning' : null,
            )
            : GridCells::text(null, __('departments.status.no_head'));

        $activeCount = (int) ($dept->active_employees_count ?? 0);
        $snapshot = $this->inlineSnapshot($dept);
        $extraOptions = [];
        if ($dept->head !== null && $isInvalidHead) {
            $extraOptions['head_name'] = [[
                'value' => $dept->head->hash,
                'label' => $dept->head->name.' ('.__('departments.status.invalid_head').')',
            ]];
        }

        return GridResponse::row(
            id: $dept->getRouteKey(),
            cells: [
                'name' => GridCells::link(
                    raw: $dept->name,
                    href: $showUrl,
                    formatted: $dept->name,
                    badges: $nameBadges,
                ),
                'head_name' => $headCell,
                'active_members' => GridCells::number($activeCount, number_format($activeCount), 0),
                'status' => GridCells::status(
                    raw: $dept->is_active ? 'active' : 'inactive',
                    label: __($dept->is_active ? 'departments.status.active' : 'departments.status.inactive'),
                    tone: $dept->is_active ? 'success' : 'neutral',
                ),
            ],
            actions: [
                GridAction::make(
                    key: 'detail',
                    label: __('departments.actions.detail'),
                    url: $showUrl,
                    primary: true,
                    icon: 'eye',
                ),
                GridAction::make(
                    key: 'edit_department',
                    label: __('departments.actions.edit'),
                    url: $updateUrl,
                    method: 'PUT',
                    tone: 'default',
                    icon: 'pencil',
                ),
                GridAction::make(
                    key: 'toggle_department_status',
                    label: __($dept->is_active ? 'departments.actions.deactivate' : 'departments.actions.activate'),
                    url: $statusUrl,
                    method: 'PATCH',
                    tone: $dept->is_active ? 'warning' : 'success',
                    icon: $dept->is_active ? 'pause-circle' : 'play-circle',
                ),
                GridAction::make(
                    key: 'delete_department',
                    label: __('departments.actions.delete'),
                    url: $destroyUrl,
                    method: 'DELETE',
                    tone: 'danger',
                    confirm: true,
                    confirmTitle: __('departments.confirm.delete_title'),
                    confirmMessage: __('departments.confirm.delete_text', ['name' => $dept->name]),
                    icon: 'trash-2',
                ),
            ],
            mmtRef: $dept->name,
            extraMeta: [
                'department' => [
                    'hash' => $dept->hash,
                    'name' => $dept->name,
                    'head_hash' => $dept->hasValidHead() ? ($dept->head?->hash ?? '') : '',
                    'head_name' => $dept->hasValidHead() ? ($dept->head?->name ?? '') : '',
                    'has_invalid_head' => $isInvalidHead,
                    'dept_head_approval_mode' => $dept->deptHeadApprovalMode(),
                    'is_active' => (bool) $dept->is_active,
                    'update_url' => $updateUrl,
                    'status_url' => $statusUrl,
                ],
                'inline' => [
                    'editable' => Gate::allows('update', $dept),
                    'version' => GridInlineVersion::token($dept, $snapshot),
                    'values' => $snapshot,
                    'disabled_fields' => [],
                    ...($extraOptions !== [] ? ['extra_options' => $extraOptions] : []),
                ],
            ],
        );
    }

    public function show(Request $request, Department $department, UserPreferenceService $preferences): View|JsonResponse
    {
        Gate::authorize('view', $department);

        $department->load([
            'head:id,user_id,name,department,department_id,is_active',
            'head.user:id,name,email,is_active,account_status',
            'head.departmentRef:id,name',
        ]);
        $department->loadCount(['activeEmployees', 'employees']);

        $rawMemberSearch = $request->input('search', '');
        $memberSearch = is_string($rawMemberSearch) ? trim($rawMemberSearch) : '';

        if ($request->expectsJson()) {
            $membersQuery = Employee::query()
                ->where('department_id', $department->id)
                ->with(['user:id,name,email,role,is_active,account_status', 'primaryBankAccount']);

            if ($memberSearch !== '') {
                $escaped = '%'.addcslashes($memberSearch, '%_').'%';
                $membersQuery->where(function ($q) use ($escaped): void {
                    $q->where('name', 'like', $escaped)
                        ->orWhere('account_number', 'like', $escaped)
                        ->orWhere('bank_name', 'like', $escaped)
                        ->orWhereHas('user', fn ($u) => $u->where('email', 'like', $escaped));
                });
            }

            $members = $membersQuery
                ->orderByDesc('is_active')
                ->orderBy('name')
                ->paginate(20)
                ->withQueryString();

            return response()->json([
                'department' => $this->serializeDepartment($department),
                'members' => collect($members->items())
                    ->map(static fn (Employee $member): array => [
                        'hash' => $member->hash,
                        'name' => $member->name,
                        'is_active' => (bool) $member->is_active,
                        'has_portal_account' => $member->user !== null,
                    ])
                    ->values()
                    ->all(),
            ]);
        }

        $assignableEmployees = Employee::query()
            ->where(function ($q) use ($department): void {
                $q->whereNull('department_id')
                    ->orWhere('department_id', '!=', $department->id);
            })
            ->with('departmentRef:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'department', 'department_id', 'is_active']);

        $otherActiveDepartments = Department::query()
            ->active()
            ->where('id', '!=', $department->id)
            ->orderBy('name')
            ->get(['id', 'name']);

        $headCandidates = $this->departments->eligibleHeadCandidates();
        $routePrefix = $this->routePrefix($request);
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $membersPageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        if (! in_array($membersPageSize, GridRequest::ALLOWED_PAGE_SIZES, true)) {
            $membersPageSize = GridRequest::DEFAULT_PAGE_SIZE;
        }
        $membersTableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'departments.members', $request);
        $membersGridColumns = $this->memberGridColumns();
        $canDrillToEmployee = $this->employeeShowRoute($request->user()) !== null;
        $recordNav = PurchasingNavigation::recordWindowNavigation($routePrefix.'.index', $routePrefix.'.show', $department->getRouteKey());

        return view('departments.show', compact(
            'recordNav',
            'department',
            'memberSearch',
            'assignableEmployees',
            'otherActiveDepartments',
            'headCandidates',
            'routePrefix',
            'membersPageSize',
            'membersTableViewPayload',
            'membersGridColumns',
            'canDrillToEmployee',
        ));
    }

    public function membersGridData(Request $request, Department $department): GridResponse
    {
        Gate::authorize('view', $department);

        $hasOtherActiveDepartments = Department::query()
            ->active()
            ->where('id', '!=', $department->id)
            ->exists();
        $routePrefix = $this->routePrefix($request);
        $showUrl = PortalPath::routePath($routePrefix.'.show', $department, $request);
        $employeeShowRoute = $this->employeeShowRoute($request->user());

        $query = Employee::query()
            ->where('employees.department_id', $department->id)
            ->with(['user:id,name,email,role,is_active,account_status', 'primaryBankAccount']);

        $page = GridQueryApplier::apply(
            query: $query,
            request: GridRequest::fromHttpRequest($request),
            columns: $this->memberGridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('employees.is_active')->orderBy('employees.name');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('employees.id');
            },
        );

        return GridResponse::fromPage($page, static function (Employee $member) use ($hasOtherActiveDepartments, $showUrl, $employeeShowRoute, $request): array {
            $portalCell = $member->user !== null
                ? GridCells::text(
                    raw: $member->user->email,
                    formatted: $member->user->email,
                    subtitle: strtoupper((string) $member->user->role),
                )
                : GridCells::text(null, formatted: __('ga.account.not_linked'));

            $bankName = trim((string) ($member->primaryBankAccount?->bank_name ?? $member->bank_name ?? ''));
            $bankNum = trim((string) ($member->primaryBankAccount?->account_number ?? $member->account_number ?? ''));
            $bankFormatted = trim(implode(' · ', array_filter([$bankName, $bankNum])));

            $actions = [];
            if ($employeeShowRoute !== null) {
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: PortalPath::routePath($employeeShowRoute, $member, $request),
                    icon: 'eye',
                    primary: true,
                );
            }
            if ($hasOtherActiveDepartments) {
                $actions[] = GridAction::make(
                    key: 'move_member',
                    label: __('departments.actions.move_member'),
                    url: $showUrl,
                    method: 'POST',
                    primary: $employeeShowRoute === null,
                    tone: 'primary',
                    icon: 'arrow-right-left',
                );
            }

            return GridResponse::row(
                id: $member->hash,
                cells: [
                    'name' => GridCells::text($member->name, $member->name),
                    'portal_account' => $portalCell,
                    'bank_account' => GridCells::text(null, formatted: $bankFormatted !== '' ? $bankFormatted : '—'),
                    'status' => GridCells::status(
                        raw: $member->is_active ? 'active' : 'inactive',
                        label: __($member->is_active ? 'departments.status.active' : 'departments.status.inactive'),
                        tone: $member->is_active ? 'success' : 'neutral',
                    ),
                ],
                actions: $actions,
                mmtRef: $member->name,
                extraMeta: [
                    'member' => [
                        'hash' => $member->hash,
                        'name' => $member->name,
                    ],
                ],
            );
        });
    }

    public function store(StoreDepartmentRequest $request): RedirectResponse|JsonResponse
    {
        $department = $this->departments->create(
            $request->validated('name'),
            $request->headEmployeeId(),
            $request->user(),
            $request->validated('dept_head_approval_mode'),
        );

        $message = __('departments.feedback.created', ['name' => $department->name]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'hash' => $department->hash,
            ], 201);
        }

        return redirect()
            ->route($this->routePrefix($request).'.index')
            ->with('success', $message);
    }

    public function update(UpdateDepartmentRequest $request, Department $department): RedirectResponse|JsonResponse
    {
        $updated = $this->departments->update(
            $department,
            $request->validated('name'),
            $request->headEmployeeId(),
            $request->user(),
            $request->validated('dept_head_approval_mode'),
        );

        $message = __('departments.feedback.updated', ['name' => $updated->name]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        }

        if ($request->input('_redirect_to') === 'show') {
            return redirect()
                ->route($this->routePrefix($request).'.show', $updated)
                ->with('success', $message);
        }

        return redirect()
            ->route($this->routePrefix($request).'.index')
            ->with('success', $message);
    }

    public function status(UpdateDepartmentStatusRequest $request, Department $department): RedirectResponse|JsonResponse
    {
        $isActive = (bool) $request->validated('is_active');
        $updated = $this->departments->setActive($department, $isActive, $request->user());

        $message = $updated->is_active
            ? __('departments.feedback.activated', ['name' => $updated->name])
            : __('departments.feedback.deactivated', ['name' => $updated->name]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'is_active' => $updated->is_active,
                'message' => $message,
            ]);
        }

        return back(302, [], route($this->routePrefix($request).'.index'))->with('success', $message);
    }

    public function destroy(Request $request, Department $department): RedirectResponse|JsonResponse
    {
        Gate::authorize('delete', $department);

        $outcome = $this->departments->delete($department, $request->user());

        if (! $outcome->deleted) {
            $message = $this->departments->formatDeleteRefusalMessage($outcome->counts);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'counts' => $outcome->counts,
                ], 422);
            }

            return back(302, [], route($this->routePrefix($request).'.index'))->with('error', $message);
        }

        $message = __('departments.feedback.deleted');

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        }

        return redirect()
            ->route($this->routePrefix($request).'.index')
            ->with('success', $message);
    }

    public function addMember(MoveDepartmentMemberRequest $request, Department $department): RedirectResponse|JsonResponse
    {
        $employee = $this->departments->moveEmployee(
            $request->employee(),
            $department,
            $request->user(),
        );

        $message = __('departments.feedback.member_moved', [
            'employee' => $employee->name,
            'department' => $department->name,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        }

        return back(302, [], route($this->routePrefix($request).'.show', $department))->with('success', $message);
    }

    /**
     * @param  list<array<string, mixed>>  $headOptions
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(array $headOptions = []): array
    {
        $statusOptions = [
            ['value' => 'active', 'label' => __('departments.status.active'), 'tone' => 'success'],
            ['value' => 'inactive', 'label' => __('departments.status.inactive'), 'tone' => 'neutral'],
        ];

        return [
            [
                'field' => 'name',
                'headerName' => __('departments.fields.name'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.4,
                'minWidth' => 210,
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'required' => true,
                    'maxLength' => 100,
                ],
            ],
            [
                'field' => 'head_name',
                'headerName' => __('departments.fields.head'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.2,
                'minWidth' => 180,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'searchable' => true,
                    'nullable' => true,
                    'nullLabel' => __('departments.status.no_head'),
                    'options' => $headOptions,
                ],
            ],
            [
                'field' => 'active_members',
                'headerName' => __('departments.fields.active_members'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 150,
                'minWidth' => 120,
            ],
            [
                'field' => 'status',
                'headerName' => __('departments.fields.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'active', 'label' => __('departments.status.active')],
                    ['value' => 'inactive', 'label' => __('departments.status.inactive')],
                ],
                'width' => 145,
                'minWidth' => 120,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $statusOptions,
                ],
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 160,
                'minWidth' => 136,
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        $activeCountSql = 'SELECT COUNT(*) FROM employees AS emp_act WHERE emp_act.department_id = departments.id AND emp_act.is_active = 1';

        return GridColumnMap::make([
            GridColumn::text('name', 'departments.name', searchable: true, filterable: true, sortable: true),
            GridColumn::text(
                key: 'head_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('head', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'employees.name', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'head', 'employees.name', $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("(SELECT COALESCE(e.name, '') FROM employees AS e WHERE e.id = departments.head_employee_id LIMIT 1) {$direction}");
                },
            ),
            GridColumn::number(
                key: 'active_members',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($activeCountSql): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$activeCountSql}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($activeCountSql): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $activeCountSql, [], $criterion);
                },
            ),
            GridColumn::enum(
                key: 'status',
                allowedValues: ['active', 'inactive'],
                searchable: false,
                filterable: true,
                sortable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    $statusSql = "CASE WHEN departments.is_active = 1 THEN 'active' ELSE 'inactive' END";
                    GridEloquentFilters::applySubqueryEnum($q, $statusSql, $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderBy('departments.is_active', $direction);
                },
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeDepartment(Department $department): array
    {
        return [
            'hash' => $department->hash,
            'name' => $department->name,
            'dept_head_approval_mode' => $department->deptHeadApprovalMode(),
            'is_active' => (bool) $department->is_active,
            'active_employees_count' => (int) ($department->active_employees_count ?? 0),
            'employees_count' => (int) ($department->employees_count ?? 0),
            'head' => $department->head ? [
                'hash' => $department->head->hash,
                'name' => $department->head->name,
                'is_valid' => $department->hasValidHead(),
            ] : null,
        ];
    }

    private function routePrefix(Request $request): string
    {
        $name = (string) $request->route()?->getName();

        if (str_starts_with($name, 'purchasing.master-data.departments.')) {
            return 'purchasing.master-data.departments';
        }

        if (str_starts_with($name, 'finance.departments.')) {
            return 'finance.departments';
        }

        return 'admin.departments';
    }

    private function employeeShowRoute(?User $user): ?string
    {
        return match ($user?->role) {
            'admin', 'finance' => 'finance.employees.show',
            'ga' => 'ga.employees.show',
            default => null,
        };
    }

    private function memberGridColumnMap(): GridColumnMap
    {
        return new GridColumnMap([
            GridColumn::text(
                key: 'name',
                dbColumn: 'employees.name',
                searchable: true,
                sortable: true,
                filterable: true,
                searchUsing: static function (Builder $q, string $search): void {
                    GridQueryApplier::applyLike($q, 'employees.name', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                    GridQueryApplier::applyLike($q, 'employees.bank_name', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    $q->orWhereHas('user', static function (Builder $u) use ($search): void {
                        GridQueryApplier::applyLike($u, 'users.email', $search, GridFilterCriterion::OP_CONTAINS);
                    });
                },
            ),
            GridColumn::text(
                key: 'portal_account',
                searchable: true,
                sortable: false,
                filterable: true,
                searchUsing: static function (Builder $q, string $search): void {
                    $q->whereHas('user', static function (Builder $u) use ($search): void {
                        GridQueryApplier::applyLike($u, 'users.email', $search, GridFilterCriterion::OP_CONTAINS);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'user', 'users.email', $criterion);
                },
            ),
            GridColumn::text(
                key: 'bank_account',
                searchable: false,
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryText(
                        $q,
                        "TRIM(CONCAT_WS(' ', COALESCE(employees.bank_name, ''), COALESCE(employees.account_holder_name, '')))",
                        $criterion,
                    );
                },
            ),
            GridColumn::enum(
                key: 'status',
                allowedValues: ['active', 'inactive'],
                sortable: true,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    $statusSql = "CASE WHEN employees.is_active = 1 THEN 'active' ELSE 'inactive' END";
                    GridEloquentFilters::applySubqueryEnum($q, $statusSql, $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderBy('employees.is_active', $direction);
                },
            ),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function memberGridColumns(): array
    {
        return [
            [
                'field' => 'name',
                'headerName' => __('departments.fields.employee'),
                'type' => 'text',
                'minWidth' => 200,
                'flex' => 1.2,
                'sortable' => true,
                'filter' => 'text',
                'pinned' => 'left',
                'lockPinned' => true,
                'required' => true,
                'nameColumn' => true,
            ],
            [
                'field' => 'portal_account',
                'headerName' => __('departments.fields.portal_account'),
                'type' => 'text',
                'minWidth' => 210,
                'flex' => 1.2,
                'sortable' => false,
                'filter' => 'text',
            ],
            [
                'field' => 'bank_account',
                'headerName' => __('departments.fields.bank_account'),
                'type' => 'text',
                'minWidth' => 200,
                'flex' => 1.1,
                'sortable' => false,
                'filter' => 'text',
            ],
            [
                'field' => 'status',
                'headerName' => __('departments.fields.status'),
                'type' => 'status',
                'width' => 130,
                'minWidth' => 115,
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'active', 'label' => __('departments.status.active')],
                    ['value' => 'inactive', 'label' => __('departments.status.inactive')],
                ],
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'width' => 140,
                'minWidth' => 120,
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
            ],
        ];
    }
}
