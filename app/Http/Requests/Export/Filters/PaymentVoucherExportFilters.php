<?php

namespace App\Http\Requests\Export\Filters;

use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Single source of the Payment Voucher list filters. The index page and every
 * export path (POST export, preview count, suggestions, presets) go through
 * apply(), so a filtered list and its export always match.
 */
final class PaymentVoucherExportFilters
{
    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', Rule::in(PaymentVoucher::DEPARTMENTS)],
            'status' => ['nullable', Rule::in(PaymentVoucher::STATUSES)],
            'payee_type' => ['nullable', Rule::in(PaymentVoucher::PAYEE_TYPES)],
            'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }

    public static function validated(Request $request): array
    {
        return validator($request->all(), self::rules())->validate();
    }

    public static function apply(Builder $query, array $filters): void
    {
        if (filled($filters['q'] ?? null)) {
            $search = '%'.addcslashes(trim((string) $filters['q']), '%_').'%';
            $query->where(function ($sub) use ($search): void {
                $sub->where('voucher_number', 'like', $search)
                    ->orWhere('payee_name_snapshot', 'like', $search)
                    ->orWhere('reference_number', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        foreach (['department' => 'source_department', 'status' => 'status', 'payee_type' => 'payee_type'] as $input => $column) {
            if (filled($filters[$input] ?? null)) {
                $query->where($query->qualifyColumn($column), $filters[$input]);
            }
        }

        if (filled($filters['claim_type'] ?? null)) {
            $claimType = (string) $filters['claim_type'];
            $query->whereHas('gaClaim', static fn (Builder $claim): Builder => $claim->where('claim_type', $claimType));
        }

        if (filled($filters['date_from'] ?? null)) {
            $query->where($query->qualifyColumn('voucher_date'), '>=', $filters['date_from']);
        }
        if (filled($filters['date_to'] ?? null)) {
            $query->where($query->qualifyColumn('voucher_date'), '<=', $filters['date_to']);
        }
    }

    public static function schema(): array
    {
        return [
            [
                'name' => 'q',
                'type' => 'text',
                'placeholder' => 'exports.advanced.filters.placeholders.payment_voucher_search',
                'hint' => 'exports.advanced.filters.hints.payment_voucher_search',
            ],
            ['name' => 'status', 'type' => 'select', 'labels' => [
                PaymentVoucher::STATUS_PENDING_APPROVAL => 'status.finance.pending_approval',
                PaymentVoucher::STATUS_FINAL => 'status.finance.final',
                PaymentVoucher::STATUS_CANCELLED => 'status.finance.cancelled',
            ], 'options' => PaymentVoucher::STATUSES],
            ['name' => 'department', 'type' => 'select', 'labels' => [
                PaymentVoucher::DEPT_FINANCE => 'payment_voucher.departments.finance',
                PaymentVoucher::DEPT_PURCHASING => 'payment_voucher.departments.purchasing',
                PaymentVoucher::DEPT_GA => 'payment_voucher.departments.ga',
                PaymentVoucher::DEPT_ADMIN => 'payment_voucher.departments.admin',
            ], 'options' => PaymentVoucher::DEPARTMENTS],
            ['name' => 'payee_type', 'type' => 'select', 'labels' => [
                PaymentVoucher::PAYEE_SUPPLIER => 'payment_voucher.payee_types.supplier',
                PaymentVoucher::PAYEE_EMPLOYEE => 'payment_voucher.payee_types.employee',
                PaymentVoucher::PAYEE_MANUAL => 'payment_voucher.payee_types.manual',
            ], 'options' => PaymentVoucher::PAYEE_TYPES],
            ['name' => 'claim_type', 'type' => 'select', 'labels' => [
                GaClaim::TYPE_ENTERTAINMENT_SALES => 'ga.types.entertainment_sales',
                GaClaim::TYPE_BUSINESS_TRAVEL => 'ga.types.business_travel',
                GaClaim::TYPE_REIMBURSE_CLAIM => 'ga.types.reimbursement',
                GaClaim::TYPE_UPD_EMPLOYEE => 'ga.types.upd_employee',
                GaClaim::TYPE_UPD_SALES => 'ga.types.upd_sales',
                GaClaim::TYPE_ADVANCE_PAYMENT => 'ga.types.advance_payment',
            ], 'options' => GaClaim::CLAIM_TYPES],
            ['name' => 'date_from', 'type' => 'date', 'label' => 'exports.advanced.filters.voucher_date_from'],
            ['name' => 'date_to', 'type' => 'date', 'label' => 'exports.advanced.filters.voucher_date_to'],
        ];
    }
}
