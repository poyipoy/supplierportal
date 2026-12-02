<?php

namespace App\Http\Requests\Ga;

use App\Models\GaClaim;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResubmitGaClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        $claim = $this->route('claim');

        return $claim instanceof GaClaim && ($this->user()?->can('resubmit', $claim) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var GaClaim|null $claim */
        $claim = $this->route('claim');
        $hasDocument = $claim instanceof GaClaim && $claim->documents()->exists();
        $employeeId = $claim instanceof GaClaim ? (int) $claim->employee_id : 0;

        return [
            'employee_bank_account_id' => [
                'nullable',
                'integer',
                Rule::exists('employee_bank_accounts', 'id')->where(fn ($query) => $query
                    ->where('employee_id', $employeeId)
                    ->where('is_active', true)),
            ],
            'claim_type' => ['required', Rule::in(GaClaim::CLAIM_TYPES)],
            'claim_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'description' => ['nullable', 'string', 'max:1000'],
            'supporting' => [
                Rule::requiredIf(! $hasDocument),
                'nullable',
                'file',
                'mimes:pdf,jpg,jpeg,png,xlsx,xls,doc,docx',
                'max:10240',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'employee_bank_account_id.exists' => __('ga.validation.bank_account_invalid'),
            'supporting.required' => __('ga.validation.supporting_required'),
        ];
    }
}
