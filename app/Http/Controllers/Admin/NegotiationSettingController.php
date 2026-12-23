<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Negotiation\NegotiationApprovalPolicyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * NEG-15: Admin edits the negotiation approval gate (K-01 off by default).
 * Routes are registered by the route owner (manifest in the Wave 1 handoff):
 * role:admin + password.confirm, PUT throttled.
 */
class NegotiationSettingController extends Controller
{
    public function __construct(private readonly NegotiationApprovalPolicyService $policy) {}

    public function edit(Request $request): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        return view('admin.negotiation-settings.edit', [
            'settings' => $this->policy->settings(),
            'purchasingUsers' => User::query()->where('role', 'purchasing')
                ->orderBy('name')->get(['id', 'name', 'email', 'is_active', 'account_status']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $data = $request->validate([
            'is_enabled' => ['nullable', 'boolean'],
            'threshold_idr' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999999'],
            'approver_user_ids' => ['nullable', 'array', 'max:50'],
            'approver_user_ids.*' => ['integer', 'distinct', 'min:1'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $this->policy->update(
            $request->user(),
            (bool) ($data['is_enabled'] ?? false),
            isset($data['threshold_idr']) ? (string) $data['threshold_idr'] : null,
            array_map('intval', $data['approver_user_ids'] ?? []),
            trim($data['reason']),
        );

        return redirect()->route('admin.negotiation-settings.edit')
            ->with('success', __('negotiation_flow.settings.saved'));
    }
}
