<?php

namespace App\Http\Controllers\Ga;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Services\Ga\EmployeeBankAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class EmployeeBankAccountController extends Controller
{
    private function routePrefix(Request $request): string
    {
        return $request->routeIs('finance.employees.*') ? 'finance.employees' : 'ga.employees';
    }

    public function store(Request $request, Employee $employee, EmployeeBankAccountService $service): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:50'],
            'account_holder_name' => ['required', 'string', 'max:150'],
            'label' => ['nullable', 'string', 'max:60'],
            'is_primary' => ['nullable', 'boolean'],
        ]);

        $account = $service->create(
            $employee,
            $validated,
            $request->user(),
            $request->boolean('is_primary')
        );

        return $this->respondBack(
            $request,
            $employee,
            __('ga.bank_accounts.feedback_added', ['bank' => $account->bank_name, 'account' => $account->account_number])
        );
    }

    public function update(Request $request, Employee $employee, EmployeeBankAccount $bankAccount, EmployeeBankAccountService $service): RedirectResponse|JsonResponse
    {
        abort_unless((int) $bankAccount->employee_id === (int) $employee->id, 404);

        $validated = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:50'],
            'account_holder_name' => ['required', 'string', 'max:150'],
            'label' => ['nullable', 'string', 'max:60'],
        ]);

        $updated = $service->update($employee, $bankAccount, $validated, $request->user());

        return $this->respondBack(
            $request,
            $employee,
            __('ga.bank_accounts.feedback_updated', ['bank' => $updated->bank_name, 'account' => $updated->account_number])
        );
    }

    public function setPrimary(Request $request, Employee $employee, EmployeeBankAccount $bankAccount, EmployeeBankAccountService $service): RedirectResponse|JsonResponse
    {
        abort_unless((int) $bankAccount->employee_id === (int) $employee->id, 404);

        $primary = $service->setPrimary($employee, $bankAccount, $request->user());

        return $this->respondBack(
            $request,
            $employee,
            __('ga.bank_accounts.feedback_primary_set', ['bank' => $primary->bank_name, 'account' => $primary->account_number])
        );
    }

    public function toggleStatus(Request $request, Employee $employee, EmployeeBankAccount $bankAccount, EmployeeBankAccountService $service): RedirectResponse|JsonResponse
    {
        abort_unless((int) $bankAccount->employee_id === (int) $employee->id, 404);

        $validated = $request->validate([
            'target_active' => ['sometimes', 'required', 'boolean'],
        ]);

        $targetActive = array_key_exists('target_active', $validated)
            ? filter_var($validated['target_active'], FILTER_VALIDATE_BOOLEAN)
            : ! $bankAccount->is_active;

        $updated = $service->toggleActive($employee, $bankAccount, $targetActive, $request->user());

        return $this->respondBack(
            $request,
            $employee,
            __($updated->is_active ? 'ga.bank_accounts.feedback_activated' : 'ga.bank_accounts.feedback_deactivated', [
                'bank' => $updated->bank_name,
                'account' => $updated->account_number,
            ])
        );
    }

    private function respondBack(Request $request, Employee $employee, string $message): RedirectResponse|JsonResponse
    {
        $redirectUrl = route($this->routePrefix($request).'.show', $employee);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirectUrl]);
        }

        return redirect($redirectUrl)->with('success', $message);
    }
}
