<?php

namespace App\Http\Controllers;

use App\Http\Requests\Department\MoveDepartmentMemberRequest;
use App\Http\Requests\Department\StoreDepartmentRequest;
use App\Http\Requests\Department\UpdateDepartmentRequest;
use App\Http\Requests\Department\UpdateDepartmentStatusRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Services\Employee\DepartmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DepartmentController extends Controller
{
    public function __construct(
        private readonly DepartmentService $departments,
    ) {}

    public function index(Request $request): View|JsonResponse
    {
        Gate::authorize('viewAny', Department::class);

        $query = Department::query()
            ->with([
                'head:id,user_id,name,department,department_id,is_active',
                'head.user:id,name,email,is_active,account_status',
                'head.departmentRef:id,name',
            ])
            ->withCount(['activeEmployees', 'employees']);

        $rawSearch = $request->input('search', '');
        $search = is_string($rawSearch) ? trim($rawSearch) : '';
        if ($search !== '') {
            $escaped = '%'.addcslashes($search, '%_').'%';
            $query->where(function ($q) use ($escaped): void {
                $q->where('name', 'like', $escaped)
                    ->orWhereHas('head', fn ($h) => $h->where('name', 'like', $escaped));
            });
        }

        $rawStatus = $request->input('status', '');
        $status = is_string($rawStatus) ? $rawStatus : '';
        if (in_array($status, ['active', 'inactive'], true)) {
            $query->where('is_active', $status === 'active');
        }

        $departments = $query->orderBy('name')->paginate(20)->withQueryString();
        $totalDepartmentCount = Department::query()->count();
        $headCandidates = $this->departments->eligibleHeadCandidates();
        $routePrefix = $this->routePrefix($request);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => collect($departments->items())
                    ->map(fn (Department $dept): array => $this->serializeDepartment($dept))
                    ->values()
                    ->all(),
                'total' => $departments->total(),
            ]);
        }

        return view('departments.index', compact(
            'departments',
            'totalDepartmentCount',
            'headCandidates',
            'routePrefix',
            'search',
            'status',
        ));
    }

    public function show(Request $request, Department $department): View|JsonResponse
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

        if ($request->expectsJson()) {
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

        return view('departments.show', compact(
            'department',
            'members',
            'memberSearch',
            'assignableEmployees',
            'otherActiveDepartments',
            'headCandidates',
            'routePrefix',
        ));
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
}
