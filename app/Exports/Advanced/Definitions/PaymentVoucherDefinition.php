<?php

namespace App\Exports\Advanced\Definitions;

use App\Exports\Advanced\ColumnType;
use App\Exports\Advanced\ExportColumn;
use App\Exports\Advanced\ExportDefinition;
use App\Exports\PaymentVouchersExport;
use App\Http\Requests\Export\Filters\PaymentVoucherExportFilters;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\SpreadsheetCellSanitizer;
use App\Support\StatusHelper;

/**
 * One definition serves three entrypoints (finance, purchasing, ga). The key
 * prefix is the audience; the controller fixes the key, never the request.
 */
final class PaymentVoucherDefinition implements ExportDefinition
{
    private static ?array $catalog = null;

    public function __construct(private readonly string $exportKey) {}

    public function key(): string
    {
        return $this->exportKey;
    }

    public function exportClass(): string
    {
        return PaymentVouchersExport::class;
    }

    public function authorize(User $user): bool
    {
        if (! $user->is_active) {
            return false;
        }

        $roles = match (explode('.', $this->exportKey, 2)[0]) {
            'finance' => ['finance', 'admin'],
            'ga' => ['ga', 'admin'],
            default => ['purchasing'],
        };

        return in_array($user->role, $roles, true);
    }

    public function filterSchema(): array
    {
        return PaymentVoucherExportFilters::schema();
    }

    public static function columns(): array
    {
        $audiences = ['finance', 'purchasing', 'ga'];
        $text = fn ($v) => SpreadsheetCellSanitizer::text($v);
        $money = fn ($v) => $v === null ? null : (float) $v;
        $date = fn ($v) => $text($v?->format('Y-m-d'));
        $stamp = fn ($v) => $text($v ? BusinessTime::format($v, 'Y-m-d H:i', false) : null);
        $suffix = fn () => ' ('.BusinessTime::label().')';

        return self::$catalog ??= [
            new ExportColumn('voucher_number', 'pv_voucher_number', fn (PaymentVoucher $v) => $v->voucher_number, required: true, audiences: $audiences),
            new ExportColumn('voucher_date', 'pv_voucher_date', fn (PaymentVoucher $v) => $date($v->voucher_date), 14, ColumnType::Date, audiences: $audiences),
            new ExportColumn('department', 'pv_department', fn (PaymentVoucher $v) => PaymentVoucher::departmentLabel((string) $v->source_department), audiences: $audiences),
            new ExportColumn('status', 'status', fn (PaymentVoucher $v) => StatusHelper::localFinanceLabel((string) $v->status), 14, audiences: $audiences),
            new ExportColumn('payment_method', 'pv_payment_method', fn (PaymentVoucher $v) => $v->isBankMethod() ? __('payment_voucher.methods.bank') : __('payment_voucher.methods.kas'), audiences: $audiences),
            new ExportColumn('payee_type', 'pv_payee_type', fn (PaymentVoucher $v) => PaymentVoucher::payeeTypeLabel((string) $v->payee_type), 16, audiences: $audiences),
            new ExportColumn('payee_name', 'pv_payee_name', fn (PaymentVoucher $v) => $v->payee_name_snapshot, 30, audiences: $audiences),
            new ExportColumn('payee_department', 'pv_payee_department', fn (PaymentVoucher $v) => $v->payee_department_snapshot, 22, default: false, audiences: $audiences),
            new ExportColumn('reference_number', 'pv_reference_number', fn (PaymentVoucher $v) => $v->reference_number, 22, audiences: $audiences),
            new ExportColumn('description', 'pv_description', fn (PaymentVoucher $v) => $v->description, 40, audiences: $audiences, wrapText: true),
            new ExportColumn('notes', 'pv_notes', fn (PaymentVoucher $v) => $v->notes, 40, default: false, audiences: $audiences, wrapText: true),
            new ExportColumn('dpp_amount', 'pv_dpp_amount', fn (PaymentVoucher $v) => $money($v->dpp_amount), 18, ColumnType::Money, audiences: $audiences),
            new ExportColumn('ppn_amount', 'ppn', fn (PaymentVoucher $v) => $money($v->ppn_amount), 18, ColumnType::Money, audiences: $audiences),
            new ExportColumn('pph_amount', 'pv_pph_amount', fn (PaymentVoucher $v) => $money($v->pph_amount), 18, ColumnType::Money, audiences: $audiences),
            new ExportColumn('bank_fee', 'pv_bank_fee', fn (PaymentVoucher $v) => $money($v->bank_fee), 18, ColumnType::Money, audiences: $audiences),
            new ExportColumn('net_amount', 'pv_net_amount', fn (PaymentVoucher $v) => $money($v->net_amount), 18, ColumnType::Money, audiences: $audiences),
            new ExportColumn('ga_claim_number', 'pv_ga_claim_number', fn (PaymentVoucher $v) => $v->gaClaim?->claim_number, 20, default: false, audiences: $audiences, with: ['gaClaim']),
            new ExportColumn('claim_type', 'pv_ga_claim_type', fn (PaymentVoucher $v) => $v->gaClaim !== null ? GaClaim::claimTypeLabel((string) $v->gaClaim->claim_type) : null, 22, default: false, audiences: ['finance'], with: ['gaClaim']),
            // Bank and tax identity are opt-in: present in the voucher detail, but not exported by default.
            new ExportColumn('bank_name', 'pv_bank_name', fn (PaymentVoucher $v) => $v->bank_name_snapshot, 20, default: false, audiences: $audiences),
            new ExportColumn('bank_account', 'pv_bank_account', fn (PaymentVoucher $v) => $v->bank_account_snapshot, 22, default: false, audiences: $audiences),
            new ExportColumn('bank_account_holder', 'pv_bank_account_holder', fn (PaymentVoucher $v) => $v->bank_account_holder_snapshot, 26, default: false, audiences: $audiences),
            new ExportColumn('npwp', 'pv_npwp', fn (PaymentVoucher $v) => $v->npwp_snapshot, 22, default: false, audiences: $audiences),
            new ExportColumn('created_by', 'pv_created_by', fn (PaymentVoucher $v) => $v->creator?->name, 22, audiences: $audiences, with: ['creator']),
            new ExportColumn('issued_at', 'pv_issued_at', fn (PaymentVoucher $v) => $stamp($v->issued_at), 20, ColumnType::Date, default: false, audiences: $audiences, headingSuffix: $suffix),
            new ExportColumn('voided_at', 'pv_voided_at', fn (PaymentVoucher $v) => $stamp($v->voided_at), 20, ColumnType::Date, audiences: $audiences, headingSuffix: $suffix),
            new ExportColumn('void_reason', 'pv_void_reason', fn (PaymentVoucher $v) => $v->void_reason, 36, audiences: $audiences, wrapText: true),
            new ExportColumn('voided_by', 'pv_voided_by', fn (PaymentVoucher $v) => $v->voider?->name, 22, default: false, audiences: $audiences, with: ['voider']),
        ];
    }
}
