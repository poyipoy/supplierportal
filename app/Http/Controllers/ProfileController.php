<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\AuthAuditLog;
use App\Models\Department;
use App\Models\SupplierChangeRequest;
use App\Services\Auth\KnownDeviceService;
use App\Services\Auth\SessionInventoryService;
use App\Support\PortalContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /** @var list<string> */
    private const SELF_VISIBLE_SECURITY_EVENTS = [
        'login_success',
        'login_failed',
        'logout',
        'other_device_logout',
        'mfa_enabled',
        'mfa_disabled',
        'mfa_recovery_codes_regenerated',
        'mfa_recovery_code_used',
        'mfa_admin_reset',
        'password_changed',
        'session_revoked',
        'new_device_login',
        'known_device_revoked',
        'concurrent_session_limit_enforced',
        'sso_authorization_completed',
    ];

    public function __construct(
        private readonly SessionInventoryService $sessions,
        private readonly KnownDeviceService $knownDevices,
    ) {}

    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        $user = $request->user();
        $supplierScopes = $user->isSupplier()
            ? array_values(array_intersect(['import', 'local'], $user->supplierScopes()->pluck('scope')->all()))
            : [];

        $employee = $user->isSupplier()
            ? null
            : $user->employee()
                ->with('departmentRef:id,name')
                ->first(['id', 'user_id', 'name', 'npk', 'department', 'department_id', 'is_active']);

        $headedDepartments = ($employee !== null && $employee->is_active)
            ? Department::query()
                ->where('is_active', true)
                ->where('head_employee_id', $employee->id)
                ->orderBy('name')
                ->pluck('name')
                ->all()
            : [];

        $lastSignInLog = AuthAuditLog::query()
            ->where('user_id', $user->id)
            ->where('event', 'login_success')
            ->latest('created_at')
            ->first(['created_at', 'ip_address', 'user_agent']);
        $lastSignInAt = $lastSignInLog?->created_at !== null ? Carbon::parse($lastSignInLog->created_at) : null;
        $lastSignInDeviceLabel = filled($lastSignInLog?->user_agent)
            ? $this->knownDevices->deviceLabel((string) $lastSignInLog->user_agent)
            : null;
        $lastSignInIp = filled($lastSignInLog?->ip_address)
            ? (string) $lastSignInLog->ip_address
            : null;

        $recentFailedSignInsCount = AuthAuditLog::query()
            ->where('user_id', $user->id)
            ->whereIn('event', ['login_failed', 'lockout'])
            ->where('created_at', '>=', now()->subDays(7))
            ->count();

        $activeSessionsCount = count($this->sessions->activeSessionsFor($user, $request->session()->getId()));
        $maxConcurrentSessions = (int) config('auth_security.sessions.max_concurrent', 0);
        $recoveryCodesRemaining = $user->hasTwoFactorAuthentication()
            ? count(is_array($user->two_factor_recovery_codes) ? $user->two_factor_recovery_codes : [])
            : null;

        $supplierProfileLinks = [];
        $supplierSummary = null;
        $pendingSupplierChangeRequestsCount = 0;
        $activeSupplierScope = null;
        $isDualScopeSupplier = false;
        $otherSupplierScope = null;

        if ($user->isSupplier()) {
            $supplierSummary = $user->supplier()
                ->first(['id', 'user_id', 'company_title', 'company_name', 'vendor_category', 'category', 'is_pkp', 'pic_name', 'pic_email']);
            $pendingSupplierChangeRequestsCount = SupplierChangeRequest::query()
                ->where('supplier_id', $user->id)
                ->where('status', SupplierChangeRequest::STATUS_PENDING)
                ->count();

            $activeSupplierScope = PortalContext::current($user);
            $isDualScopeSupplier = PortalContext::isDualScope($user);
            $otherSupplierScope = $activeSupplierScope === PortalContext::SCOPE_IMPORT
                ? PortalContext::SCOPE_LOCAL
                : ($activeSupplierScope === PortalContext::SCOPE_LOCAL ? PortalContext::SCOPE_IMPORT : null);

            if (in_array('import', $supplierScopes, true) && Route::has('supplier.company-profile.show')) {
                $supplierProfileLinks[] = [
                    'scope' => 'import',
                    'label' => __('profile.open_company_profile'),
                    'url' => route('supplier.company-profile.show'),
                ];
            }
            if (in_array('local', $supplierScopes, true) && Route::has('local-supplier.vendor-profile.show')) {
                $supplierProfileLinks[] = [
                    'scope' => 'local',
                    'label' => __('profile.open_vendor_profile'),
                    'url' => route('local-supplier.vendor-profile.show'),
                ];
            }
        }

        $deptHeadApprovalsUrl = ($headedDepartments !== [] && Route::has('dept-head.approvals.index'))
            ? route('dept-head.approvals.index')
            : null;

        return view('profile.edit', [
            'user' => $user,
            'supplierScopes' => $supplierScopes,
            'employee' => $employee,
            'headedDepartments' => $headedDepartments,
            'deptHeadApprovalsUrl' => $deptHeadApprovalsUrl,
            'lastSignInAt' => $lastSignInAt,
            'lastSignInDeviceLabel' => $lastSignInDeviceLabel,
            'lastSignInIp' => $lastSignInIp,
            'recentFailedSignInsCount' => $recentFailedSignInsCount,
            'activeSessionsCount' => $activeSessionsCount,
            'maxConcurrentSessions' => $maxConcurrentSessions,
            'recoveryCodesRemaining' => $recoveryCodesRemaining,
            'supplierSummary' => $supplierSummary,
            'pendingSupplierChangeRequestsCount' => $pendingSupplierChangeRequestsCount,
            'activeSupplierScope' => $activeSupplierScope,
            'isDualScopeSupplier' => $isDualScopeSupplier,
            'otherSupplierScope' => $otherSupplierScope,
            'supplierProfileLinks' => $supplierProfileLinks,
        ]);
    }

    /**
     * Display the current user's account security controls.
     */
    public function security(Request $request): View
    {
        $user = $request->user();
        $recoveryCodesRemaining = $user->hasTwoFactorAuthentication()
            ? count(is_array($user->two_factor_recovery_codes) ? $user->two_factor_recovery_codes : [])
            : null;

        $recentSecurityActivity = AuthAuditLog::query()
            ->where('user_id', $user->id)
            ->whereIn('event', self::SELF_VISIBLE_SECURITY_EVENTS)
            ->latest('created_at')
            ->limit(15)
            ->get(['id', 'event', 'ip_address', 'user_agent', 'created_at']);

        return view('profile.security', [
            'user' => $user,
            'activeSessions' => $this->sessions->activeSessionsFor(
                $user,
                $request->session()->getId(),
            ),
            'knownDevices' => $this->knownDevices->devicesFor(
                $user,
                $this->knownDevices->currentDeviceHash($request),
            ),
            'recoveryCodesRemaining' => $recoveryCodesRemaining,
            'recentSecurityActivity' => $recentSecurityActivity,
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->update($request->safe()->only('name'));

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }
}
