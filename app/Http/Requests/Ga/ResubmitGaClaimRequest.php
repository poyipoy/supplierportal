<?php

namespace App\Http\Requests\Ga;

use App\Models\GaClaim;
use App\Support\BusinessTime;
use App\Support\Ga\ClaimRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResubmitGaClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        $claim = $this->route('claim');

        return $claim instanceof GaClaim && ($this->user()?->can('resubmit', $claim) ?? false);
    }

    protected function prepareForValidation(): void
    {
        $claimType = (string) $this->input('claim_type');
        if ($claimType === GaClaim::TYPE_ENTERTAINMENT_SALES) {
            $items = ClaimRules::normalizeEntertainmentItems(
                $this->all(),
                is_scalar($this->input('amount')) ? (string) $this->input('amount') : null
            );
            $merged = ['entertainment_items' => $items];
            $sum = ClaimRules::sumEntertainmentAmounts($items);
            if ($sum !== null) {
                $merged['amount'] = $sum;
            }
            if (! $this->filled('claim_date')) {
                $merged['claim_date'] = ClaimRules::earliestEntertainmentDate($items) ?? BusinessTime::today()->toDateString();
            }
            $this->merge($merged);
        } elseif (in_array($claimType, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true)) {
            $items = ClaimRules::normalizeUpdItems($this->all());
            $merged = ['upd_items' => $items];
            $sum = ClaimRules::sumUpdAmounts($items);
            if ($sum !== null) {
                $merged['amount'] = $sum;
            }
            if (! $this->filled('claim_date')) {
                $merged['claim_date'] = ClaimRules::earliestUpdDate($items) ?? BusinessTime::today()->toDateString();
            }
            $this->merge($merged);
        }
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
        $claimType = (string) $this->input('claim_type');
        $originalType = $claim instanceof GaClaim ? (string) $claim->claim_type : null;
        $allowedTypes = ($originalType !== null && GaClaim::issuesVoucherOnSubmit($originalType))
            ? [$originalType]
            : array_values(array_filter(
                GaClaim::CLAIM_TYPES,
                static fn (string $t): bool => ! GaClaim::issuesVoucherOnSubmit($t) || $t === $originalType
            ));
        $isEntertainment = $claimType === GaClaim::TYPE_ENTERTAINMENT_SALES;
        $isUpd = in_array($claimType, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true);
        $requiresSupporting = ClaimRules::requiresSupportingAttachment($claimType) && ! $hasDocument;
        $fileRules = ['file', 'mimes:pdf,jpg,jpeg,png,xlsx,xls,doc,docx', 'max:10240'];

        $rules = [
            'employee_bank_account_id' => [
                'nullable',
                'integer',
                Rule::exists('employee_bank_accounts', 'id')->where(fn ($query) => $query
                    ->where('employee_id', $employeeId)
                    ->where('is_active', true)),
            ],
            'claim_type' => ['required', Rule::in($allowedTypes)],
            'claim_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];

        if (is_array($this->file('supporting'))) {
            $rules['supporting'] = [Rule::requiredIf($requiresSupporting), 'nullable', 'array', 'max:'.(int) config('ga_claims.evidence_max_files', 5)];
            $rules['supporting.*'] = $fileRules;
        } else {
            $rules['supporting'] = [Rule::requiredIf($requiresSupporting), 'nullable', ...$fileRules];
        }

        if ($isEntertainment) {
            return array_merge($rules, ClaimRules::entertainment());
        }

        return $isUpd ? array_merge($rules, ClaimRules::upd()) : $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'employee_bank_account_id.exists' => __('ga.validation.bank_account_invalid'),
            'supporting.required' => __('ga.validation.supporting_required'),
            ...ClaimRules::messages(),
        ];
    }
}
