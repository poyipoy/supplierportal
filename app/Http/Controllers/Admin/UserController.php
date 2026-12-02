<?php

namespace App\Http\Controllers\Admin;

use App\Events\AuthSecurityEvent;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LocalInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Auth\PasswordHistoryService;
use App\Services\Auth\RememberTokenService;
use App\Services\Ga\EmployeeAccountService;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Services\NotificationService;
use App\Support\BusinessTime;
use App\Support\Ui\RowAction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Yajra\DataTables\Facades\DataTables;

class UserController extends Controller
{
    /**
     * Display a listing of the users.
     */
    public function index(Request $request)
    {
        if ($request->ajax()) {
            $query = User::with('supplier:id,user_id,company_name')->orderBy('created_at', 'desc');

            return DataTables::eloquent($query)
                ->addIndexColumn()
                ->addColumn('name_display', function ($user) {
                    $html = '<div class="tw:font-semibold tw:text-on-surface">'.e($user->name).'</div>';
                    if ($user->role === 'supplier' && $user->supplier) {
                        $html .= '<div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1">'.e($user->supplier->company_name).'</div>';
                    }

                    return $html;
                })
                ->addColumn('role_badge', function ($user) {
                    return match ($user->role) {
                        'admin' => '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('admin.copy.admin')).'</span>',
                        'purchasing' => '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('admin.copy.purchasing')).'</span>',
                        'supplier' => '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('admin.copy.supplier')).'</span>',
                        'qc' => '<span class="ui-status-chip ui-status-chip--neutral">QC</span>',
                        'accounting' => '<span class="ui-status-chip ui-status-chip--info">'.e(__('navigation.roles.accounting')).'</span>',
                        'finance' => '<span class="ui-status-chip ui-status-chip--info">'.e(__('admin.copy.finance')).'</span>',
                        'ga' => '<span class="ui-status-chip ui-status-chip--info">'.e(__('admin.copy.general_affairs')).'</span>',
                        'employee' => '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('admin.copy.employee')).'</span>',
                        default => '<span class="ui-status-chip ui-status-chip--neutral">'.e($user->role).'</span>',
                    };
                })
                ->addColumn('status_badge', fn ($user) => $user->is_active
                    ? '<span class="ui-status-chip ui-status-chip--success">'.e(__('admin.copy.active')).'</span>'
                    : '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('admin.copy.inactive')).'</span>')
                ->addColumn('mfa_badge', fn ($user) => $user->hasTwoFactorAuthentication()
                    ? '<span class="ui-status-chip ui-status-chip--success">'.e(__('admin.copy.enabled')).'</span>'
                    : '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('admin.copy.not_enabled')).'</span>')
                ->addColumn('created_date', fn ($user) => BusinessTime::format($user->created_at, 'd M Y', false))
                ->addColumn('action', function ($user) {
                    $html = '<div class="tw:inline-flex tw:items-center tw:gap-1">'
                        .RowAction::link(route('admin.users.edit', $user), __('admin.copy.edit'), 'primary', $user->name, [
                            'aria-label' => __('admin.copy.edit').' - '.__('purchasing.action_names.edit', ['name' => $user->name]),
                        ]);
                    if ($user->id !== auth()->id()) {
                        $html .= '<div class="dropdown">'
                            .'<button type="button" class="ui-data-action ui-focus-ring dropdown-toggle" data-ui-dropdown-trigger popovertarget="dd-user-'.e($user->hash).'" aria-controls="dd-user-'.e($user->hash).'" aria-haspopup="menu" aria-expanded="false" aria-label="'.e(__('purchasing.action_names.more_actions_for', ['name' => $user->name])).'">'.e(__('admin.copy.more')).'</button>'
                            .'<ul id="dd-user-'.e($user->hash).'" popover="auto" data-ui-dropdown-menu class="dropdown-menu dropdown-menu-end">'
                            .'<li><form action="'.route('admin.users.destroy', $user).'" method="POST" class="delete-form">'.csrf_field().method_field('DELETE').'<button type="button" class="dropdown-item tw:text-error btn-delete">'.e(__('admin.copy.delete_user')).'</button></form></li>'
                            .'</ul></div>';
                    }

                    return $html.'</div>';
                })
                ->rawColumns(['name_display', 'role_badge', 'status_badge', 'mfa_badge', 'action'])
                ->only(['DT_RowIndex', 'name_display', 'email', 'role_badge', 'status_badge', 'mfa_badge', 'created_date', 'action'])
                ->make(true);
        }

        return view('admin.users.index');
    }

    /**
     * Show the form for creating a new user.
     */
    public function create()
    {
        return view('admin.users.create');
    }

    /**
     * Store a newly created user in storage.
     */
    public function store(Request $request)
    {
        if ($request->role === 'supplier') {
            if ($request->filled('supplier_scope_preset') && ! $request->has('supplier_scopes')) {
                $scopes = match ($request->input('supplier_scope_preset')) {
                    'both' => ['import', 'local'],
                    'local' => ['local'],
                    default => ['import'],
                };
                $request->merge(['supplier_scopes' => $scopes]);
            } elseif (! $request->has('supplier_scopes_present') && ! $request->has('supplier_scopes')) {
                $request->merge(['supplier_scopes' => ['import']]);
            }
        }
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            'role' => 'required|in:admin,purchasing,supplier,qc,accounting,finance,ga,employee',
            'is_active' => 'boolean',

            // Supplier specific fields
            'company_name' => 'required_if:role,supplier|nullable|string|max:255',
            'address' => 'required_if:role,supplier|nullable|string',
            'phone' => 'required_if:role,supplier|nullable|string|max:50',
            'npwp' => 'required_if:role,supplier|nullable|string|max:50',
            'category' => 'required_if:role,supplier|nullable|string|max:100',
            'supplier_scope_preset' => ['nullable', 'string', 'in:import,local,both'],
            'supplier_scopes' => ['required_if:role,supplier', 'array', 'min:1'],
            'supplier_scopes.*' => ['required', 'in:import,local', 'distinct'],
            'payment_term_days' => [Rule::requiredIf($request->role === 'supplier' && in_array('local', (array) $request->input('supplier_scopes', []), true)), 'nullable', 'integer', 'between:1,365'],
        ]);

        try {
            DB::beginTransaction();

            $user = User::create([
                'name' => $request->name,
                'email' => Str::lower(trim($request->email)),
                'password' => Hash::make($request->password),
                'role' => $request->role,
                'is_active' => $request->has('is_active') ? true : false,
                'account_status' => User::ACCOUNT_STATUS_ACTIVE,
                'must_change_password' => true,
            ]);

            app(PasswordHistoryService::class)->record($user, (string) $user->password);

            if ($request->role === 'supplier') {
                Supplier::create([
                    'user_id' => $user->id,
                    'company_name' => $request->company_name,
                    'address' => $request->address,
                    'phone' => $request->phone,
                    'npwp' => $request->npwp,
                    'category' => $request->category,
                    'payment_term_days' => $request->payment_term_days,
                ]);
            }

            if ($request->role === 'supplier') {
                $user->supplierScopes()->whereNotIn('scope', $request->input('supplier_scopes'))->delete();
                foreach ($request->input('supplier_scopes') as $scope) {
                    $user->supplierScopes()->firstOrCreate(['scope' => $scope]);
                }
                $user->forgetSupplierScopes();
            }
            DB::commit();

            event(new AuthSecurityEvent('password_changed', $user, metadata: ['actor_user_id' => $request->user()->id, 'reason' => 'admin_create']));
            $this->notifyPasswordSet($user);

            return redirect()->route('admin.users.index')->with('success', __('admin.copy.user_successfully_added'));

        } catch (\Exception $e) {
            DB::rollBack();
            report($e);

            return back()->withInput($request->except(['password', 'password_confirmation']))->with('error', __('admin.copy.an_error_occurred_while_saving_the_user_please_try_again'));
        }
    }

    /**
     * Show the form for editing the specified user.
     */
    public function edit(User $user)
    {
        $user->load('supplier');

        return view('admin.users.edit', compact('user'));
    }

    /**
     * Update the specified user in storage.
     */
    public function update(Request $request, User $user)
    {
        if ($request->role === 'supplier') {
            if ($request->filled('supplier_scope_preset') && ! $request->has('supplier_scopes')) {
                $scopes = match ($request->input('supplier_scope_preset')) {
                    'both' => ['import', 'local'],
                    'local' => ['local'],
                    default => ['import'],
                };
                $request->merge(['supplier_scopes' => $scopes]);
            } elseif (! $request->has('supplier_scopes_present') && ! $request->has('supplier_scopes')) {
                $request->merge(['supplier_scopes' => $user->supplierScopes()->pluck('scope')->all() ?: ['import'], 'payment_term_days' => $request->input('payment_term_days', $user->supplier?->payment_term_days)]);
            }
        }
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['sometimes', 'bail', 'string', Rule::in([$user->email])],
            'password' => ['nullable', 'string', Password::defaults(), 'confirmed'],
            'role' => 'required|in:admin,purchasing,supplier,qc,accounting,finance,ga,employee',
            'is_active' => 'boolean',

            // Supplier specific fields
            'company_name' => 'required_if:role,supplier|nullable|string|max:255',
            'address' => 'required_if:role,supplier|nullable|string',
            'phone' => 'required_if:role,supplier|nullable|string|max:50',
            'npwp' => 'required_if:role,supplier|nullable|string|max:50',
            'category' => 'required_if:role,supplier|nullable|string|max:100',
            'supplier_scope_preset' => ['nullable', 'string', 'in:import,local,both'],
            'supplier_scopes' => ['required_if:role,supplier', 'array', 'min:1'],
            'supplier_scopes.*' => ['required', 'in:import,local', 'distinct'],
            'payment_term_days' => [Rule::requiredIf($request->role === 'supplier' && in_array('local', (array) $request->input('supplier_scopes', []), true)), 'nullable', 'integer', 'between:1,365'],
        ], ['email.in' => __('profile.email_immutable')]);

        try {
            DB::beginTransaction();

            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $oldRole = $user->role;
            $oldScopes = $user->supplierScopes()->orderBy('scope')->pluck('scope')->all();
            $oldActive = (bool) $user->is_active;
            $passwordChanged = $request->filled('password');
            $data = [
                'name' => $request->name,
                'role' => $request->role,
                'is_active' => $request->has('is_active') ? true : false,
            ];

            if ($passwordChanged) {
                $data['password'] = Hash::make($request->password);
                $data['must_change_password'] = true;
            }

            $newScopes = $request->role === 'supplier'
                ? array_values(array_unique((array) $request->input('supplier_scopes', [])))
                : [];
            sort($newScopes);

            $scopesChanged = ($request->role === 'supplier' && $oldScopes !== $newScopes)
                || ($oldRole === 'supplier' && $request->role !== 'supplier' && ! empty($oldScopes));

            $securityChanged = $passwordChanged
                || $oldRole !== $request->role
                || $oldActive !== $request->has('is_active')
                || $scopesChanged;

            if ($securityChanged) {
                $data['auth_session_version'] = ((int) $user->auth_session_version) + 1;
                $data['remember_token'] = Str::random(60);
            }

            if ($passwordChanged) {
                app(PasswordHistoryService::class)->seedIfEmpty($user);
            }

            $user->forceFill($data)->save();

            if ($passwordChanged) {
                app(PasswordHistoryService::class)->record($user, (string) $user->password);
            }

            if ($securityChanged) {
                app(RememberTokenService::class)->revokeOtherTokens($user);
            }

            if ($request->role === 'supplier') {
                Supplier::updateOrCreate(
                    ['user_id' => $user->id],
                    [
                        'company_name' => $request->company_name,
                        'address' => $request->address,
                        'phone' => $request->phone,
                        'npwp' => $request->npwp,
                        'category' => $request->category,
                        'payment_term_days' => $request->payment_term_days,
                    ]
                );
            } else {
                // If role changed from supplier to something else, we might want to delete the supplier record,
                // but for safety, we can just leave it or soft delete if applicable.
                // We will delete it to keep data clean.
                if ($user->supplier && ! LocalInvoice::where('supplier_id', $user->id)->exists()) {
                    $user->supplier()->delete();
                }
            }

            if (! in_array($request->role, EmployeeAccountService::LINKABLE_ROLES, true)) {
                $linkedEmployee = Employee::where('user_id', $user->id)->lockForUpdate()->first();
                if ($linkedEmployee !== null) {
                    $linkedEmployee->update(['user_id' => null]);
                    app(LocalFinanceAuditService::class)->record(
                        $linkedEmployee,
                        'employee_account_unlinked',
                        $request->user(),
                        ['user_id' => $user->id],
                        ['user_id' => null, 'reason' => 'user_role_changed']
                    );
                }
            }

            if ($request->role === 'supplier') {
                $user->supplierScopes()->whereNotIn('scope', $request->input('supplier_scopes'))->delete();
                foreach ($request->input('supplier_scopes') as $scope) {
                    $user->supplierScopes()->firstOrCreate(['scope' => $scope]);
                }
                $user->forgetSupplierScopes();
            }
            DB::commit();

            if ($request->role === 'supplier' && $oldScopes !== $user->supplierScopes()->orderBy('scope')->pluck('scope')->all()) {
                event(new AuthSecurityEvent('supplier_scopes_changed', $user, metadata: [
                    'actor_user_id' => auth()->id(),
                    'reason' => implode(',', $oldScopes).' -> '.$user->supplierScopes()->orderBy('scope')->pluck('scope')->implode(','),
                ]));
            }

            if ($oldActive && ! $user->is_active) {
                event(new AuthSecurityEvent('account_deactivated', $user, metadata: [
                    'actor_user_id' => auth()->id(),
                ]));
            }

            if ($oldRole !== $user->role) {
                event(new AuthSecurityEvent('role_changed', $user, metadata: [
                    'actor_user_id' => auth()->id(),
                    'old_role' => $oldRole,
                    'new_role' => $user->role,
                ]));
            }

            if ($passwordChanged) {
                event(new AuthSecurityEvent('password_changed', $user, metadata: [
                    'actor_user_id' => auth()->id(),
                    'reason' => 'admin_update',
                ]));
                $this->notifyPasswordSet($user);
            }

            return redirect()->route('admin.users.index')->with('success', __('admin.copy.user_successfully_updated'));

        } catch (\Exception $e) {
            DB::rollBack();
            report($e);

            return back()->withInput($request->except(['password', 'password_confirmation']))->with('error', __('admin.copy.an_error_occurred_while_updating_the_user_please_try_again'));
        }
    }

    /**
     * Remove the specified user from storage.
     */
    public function destroy(User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->with('error', __('admin.copy.you_cannot_delete_your_own_account'));
        }

        try {
            DB::beginTransaction();
            if ($user->supplier) {
                $user->supplier()->delete();
            }
            $user->delete();
            DB::commit();

            return redirect()->route('admin.users.index')->with('success', __('admin.copy.user_successfully_deleted'));
        } catch (\Exception $e) {
            DB::rollBack();

            return back()->with('error', __('admin.copy.failed_to_delete_user_make_sure_there_is_no_tightly_related_data'));
        }
    }

    private function notifyPasswordSet(User $user): void
    {
        app(NotificationService::class)->send($user, 'auth.password_set_by_admin', 'auth:password-set:'.$user->id.':'.$user->auth_session_version,
            'finance_controls.password_notice_title', 'finance_controls.password_notice_body', route('profile.security'), 'shield');
    }
}
