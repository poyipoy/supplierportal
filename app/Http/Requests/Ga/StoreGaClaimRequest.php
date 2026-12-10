<?php

namespace App\Http\Requests\Ga;

use App\Models\Employee;
use App\Models\FormDraft;
use App\Models\GaClaim;
use App\Services\Drafts\FormDraftService;
use App\Support\BusinessTime;
use App\Support\Ga\ClaimRules;
use App\Support\Pdf\FormDocument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGaClaimRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', GaClaim::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    protected function prepareForValidation(): void
    {
        if (! $this->filled('company_branch')) {
            $this->merge(['company_branch' => FormDocument::defaultBranch()]);
        }

        $claimType = (string) $this->input('claim_type');

        if ($claimType === GaClaim::TYPE_ENTERTAINMENT_SALES && ! $this->isDraftIntent()) {
            $items = ClaimRules::normalizeEntertainmentItems(
                $this->all(),
                $this->filled('amount') ? (string) $this->input('amount') : null
            );
            $merged = ['entertainment_items' => $items];

            $sum = ClaimRules::sumEntertainmentAmounts($items);
            if ($sum !== null) {
                $merged['amount'] = $sum;
            }

            $earliestDate = ClaimRules::earliestEntertainmentDate($items);
            if ($earliestDate !== null) {
                $merged['claim_date'] = $earliestDate;
            }

            if (! $this->filled('description') && filled($this->input('entertainment.business_purpose'))) {
                $merged['description'] = trim((string) $this->input('entertainment.business_purpose'));
            }

            $this->merge($merged);
        } elseif (in_array($claimType, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true) && ! $this->isDraftIntent()) {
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

    public function rules(): array
    {
        $user = $this->user();
        $requiresExplicitEmployee = $user !== null && ! $user->isEmployee() && ! $user->isQc();
        $targetEmployeeId = $requiresExplicitEmployee
            ? (int) $this->input('employee_id', 0)
            : (int) (Employee::where('user_id', $user?->id)->where('is_active', true)->value('id') ?? 0);

        if ($this->isDraftIntent()) {
            return [
                ...ClaimRules::draft(),
                'employee_id' => ['nullable', 'integer'],
                'employee_bank_account_id' => ['nullable', 'integer'],
                'claim_date' => ['nullable', 'date_format:Y-m-d'],
                'amount' => ['nullable', 'string', 'max:20'],
                'description' => ['nullable', 'string', 'max:1000'],
                'intent' => ['required', Rule::in(['draft'])],
            ];
        }

        $rules = [
            'employee_id' => [
                Rule::requiredIf($requiresExplicitEmployee),
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->where(fn ($query) => $query->where('is_active', true)),
            ],
            'employee_bank_account_id' => [
                'nullable',
                'integer',
                Rule::exists('employee_bank_accounts', 'id')->where(fn ($query) => $query
                    ->where('employee_id', $targetEmployeeId)
                    ->where('is_active', true)),
            ],
            'claim_type' => ['required', Rule::in(GaClaim::CLAIM_TYPES)],
            'company_branch' => ClaimRules::companyBranch(),
            'claim_date' => [Rule::requiredIf(! in_array((string) $this->input('claim_type'), [GaClaim::TYPE_ENTERTAINMENT_SALES, GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true)), 'nullable', 'date_format:Y-m-d'],
            'amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'description' => ['nullable', 'string', 'max:1000'],
            'intent' => ['nullable', Rule::in(['draft', 'submit'])],
            'draft' => ['nullable', 'string', 'max:64'],
            'kept_document_ids' => ['nullable', 'array', 'max:30'],
            'kept_document_ids.*' => ['string', 'max:32'],
        ];

        return array_merge($rules, self::supportingRules($this), self::typeRules((string) $this->input('claim_type')));
    }

    /**
     * Evidence is optional for Advance Payment requests (nothing is spent yet); kept
     * draft files count toward the requirement. Accepts one file or an array.
     *
     * @return array<string, mixed>
     */
    public static function supportingRules(FormRequest $request, bool $required = true): array
    {
        $type = (string) $request->input('claim_type');
        $keptDraft = app(FormDraftService::class)->hasOwnedKeptDocument(
            $request->user(),
            $request->input('draft'),
            FormDraft::FORM_GA_CLAIM,
            (array) $request->input('kept_document_ids', []),
            'supporting',
        );
        $requires = $required && ClaimRules::requiresSupportingAttachment($type) && ! $keptDraft;
        $fileRules = ['file', 'mimes:pdf,jpg,jpeg,png,xlsx,xls,doc,docx', 'max:10240'];

        return is_array($request->file('supporting'))
            ? ['supporting' => [Rule::requiredIf($requires), 'nullable', 'array', 'max:'.(int) config('ga_claims.evidence_max_files', 5)], 'supporting.*' => $fileRules]
            : ['supporting' => [Rule::requiredIf($requires), 'nullable', ...$fileRules]];
    }

    /**
     * @return array<string, mixed>
     */
    public static function typeRules(string $claimType): array
    {
        return match ($claimType) {
            GaClaim::TYPE_ENTERTAINMENT_SALES => ClaimRules::entertainment(),
            GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES => ClaimRules::upd(),
            GaClaim::TYPE_ADVANCE_PAYMENT => ClaimRules::advanceRequest(),
            default => [],
        };
    }

    public function isDraftIntent(): bool
    {
        return $this->input('intent') === 'draft';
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
