<?php

namespace App\Http\Requests\Payment;

use App\Http\Requests\Ga\StoreGaClaimRequest;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Services\Drafts\FormDraftService;
use App\Support\Ga\ClaimRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreManualPaymentVoucherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', PaymentVoucher::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $isEmployeeClaim = (string) $this->input('payee_type') === PaymentVoucher::PAYEE_EMPLOYEE;

        $this->merge([
            'payment_method' => $this->filled('payment_method')
                ? $this->input('payment_method')
                : PaymentVoucher::METHOD_BANK,
            'ppn_amount' => (! $isEmployeeClaim && $this->filled('ppn_amount')) ? $this->input('ppn_amount') : '0',
            'pph_amount' => (! $isEmployeeClaim && $this->filled('pph_amount')) ? $this->input('pph_amount') : '0',
            'bank_fee' => (! $isEmployeeClaim && $this->filled('bank_fee')) ? $this->input('bank_fee') : '0',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $payeeType = (string) $this->input('payee_type');
        $isEmployeeClaim = $payeeType === PaymentVoucher::PAYEE_EMPLOYEE;
        $isManual = $payeeType === PaymentVoucher::PAYEE_MANUAL;

        if ($this->isDraftIntent()) {
            return [
                ...ClaimRules::draft(),
                'payee_type' => ['nullable', Rule::in(PaymentVoucher::PAYEE_TYPES)],
                'intent' => ['required', Rule::in(['draft'])],
            ];
        }

        $rules = [
            'payee_type' => ['required', Rule::in(PaymentVoucher::PAYEE_TYPES)],
            'payee_supplier_hash' => [
                Rule::requiredIf($payeeType === PaymentVoucher::PAYEE_SUPPLIER),
                'nullable',
                'string',
                'max:64',
            ],
            'payee_employee_id' => [
                Rule::requiredIf($isEmployeeClaim),
                'nullable',
                'integer',
                Rule::exists('employees', 'id')->where(fn ($query) => $query->where('is_active', true)),
            ],
            'employee_bank_account_id' => [
                'nullable',
                'integer',
            ],
            'claim_type' => [
                Rule::requiredIf($isEmployeeClaim),
                'nullable',
                Rule::in(GaClaim::CLAIM_TYPES),
            ],
            'payee_name' => [
                Rule::requiredIf($isManual),
                'nullable',
                'string',
                'max:150',
            ],
            'npwp' => ['nullable', 'string', 'max:50'],
            'bank_name' => [
                Rule::requiredIf($isManual),
                'nullable',
                'string',
                'max:100',
            ],
            'account_number' => [
                Rule::requiredIf($isManual),
                'nullable',
                'string',
                'max:50',
            ],
            'account_holder_name' => [
                Rule::requiredIf($isManual),
                'nullable',
                'string',
                'max:150',
            ],
            'voucher_date' => ['required', 'date_format:Y-m-d'],
            'payment_method' => ['required', Rule::in([PaymentVoucher::METHOD_BANK])],
            'reference_number' => ['nullable', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'dpp_amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'ppn_amount' => ['nullable', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'pph_amount' => ['nullable', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'bank_fee' => ['nullable', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'supporting' => [
                Rule::requiredIf($this->input('intent') !== 'draft'
                    && FormDraftService::parseKeptIds((array) $this->input('kept_document_ids', []))['d'] === []),
                'nullable',
            ],
            'intent' => ['nullable', Rule::in(['draft', 'submit'])],
            'draft' => ['nullable', 'string', 'max:64'],
            'kept_document_ids' => ['nullable', 'array', 'max:30'],
            'kept_document_ids.*' => ['string', 'max:32'],
        ];

        $fileRules = ['file', 'mimes:pdf,jpg,jpeg,png,xlsx,xls,doc,docx', 'max:10240'];
        if (is_array($this->file('supporting'))) {
            $rules['supporting'] = [...$rules['supporting'], 'array', 'max:'.(int) config('ga_claims.evidence_max_files', 5)];
            $rules['supporting.*'] = $fileRules;
        } else {
            $rules['supporting'] = [...$rules['supporting'], ...$fileRules];
        }

        return $isEmployeeClaim
            ? array_merge($rules, StoreGaClaimRequest::typeRules((string) $this->input('claim_type')))
            : $rules;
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
            'payment_method.in' => __('payment_voucher.validation.bank_only'),
            'supporting.required' => __('ga.validation.supporting_required'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'payee_type' => __('payment_voucher.fields.payee_type'),
            'payee_supplier_hash' => __('payment_voucher.fields.supplier'),
            'payee_employee_id' => __('payment_voucher.fields.employee'),
            'employee_bank_account_id' => __('ga.bank_accounts.destination_account'),
            'claim_type' => __('ga.fields.claim_type'),
            'payee_name' => __('payment_voucher.fields.payee_name'),
            'bank_name' => __('payment_voucher.fields.bank_name'),
            'account_number' => __('payment_voucher.fields.account_number'),
            'account_holder_name' => __('payment_voucher.fields.account_holder'),
            'voucher_date' => __('payment_voucher.fields.voucher_date'),
            'payment_method' => __('payment_voucher.fields.payment_method'),
            'description' => __('payment_voucher.fields.description'),
            'dpp_amount' => __('payment_voucher.fields.dpp_amount'),
            'ppn_amount' => __('payment_voucher.fields.ppn_amount'),
            'pph_amount' => __('payment_voucher.fields.pph_amount'),
            'bank_fee' => __('payment_voucher.fields.bank_fee'),
            'supporting' => __('payment_voucher.fields.supporting_file'),
        ];
    }
}
