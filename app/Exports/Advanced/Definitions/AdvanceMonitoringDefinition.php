<?php

namespace App\Exports\Advanced\Definitions;

use App\Exports\Advanced\ColumnType;
use App\Exports\Advanced\ExportColumn;
use App\Exports\Advanced\ExportDefinition;
use App\Exports\AdvanceMonitoringExport;
use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters;
use App\Models\GaClaim;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\SpreadsheetCellSanitizer;
use App\Support\StatusHelper;

/**
 * Advance Payment monitoring list (Tier 1), one row per advance request. Finance and Admin only;
 * the controller fixes the key, never the request. Bank data is deliberately not offered.
 */
final class AdvanceMonitoringDefinition implements ExportDefinition
{
    private static ?array $catalog = null;

    public function __construct(private readonly string $exportKey) {}

    public function key(): string
    {
        return $this->exportKey;
    }

    public function exportClass(): string
    {
        return AdvanceMonitoringExport::class;
    }

    public function authorize(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['finance', 'admin'], true);
    }

    public function filterSchema(): array
    {
        return AdvanceMonitoringFilters::schema();
    }

    public static function columns(): array
    {
        $audiences = ['finance'];
        $text = fn ($v) => SpreadsheetCellSanitizer::text($v);
        $money = fn ($v) => $v === null ? null : (float) $v;
        $date = fn ($v) => $text($v?->format('Y-m-d'));
        $stamp = fn ($v) => $text($v ? BusinessTime::format($v, 'Y-m-d H:i', false) : null);
        $suffix = fn () => ' ('.BusinessTime::label().')';
        $aged = [GaClaim::ADVANCE_STATE_OPEN, GaClaim::ADVANCE_STATE_AWAITING_FINANCE, GaClaim::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT];
        $direction = static function (GaClaim $claim) use ($text): ?string {
            $key = AdvanceMonitoringFilters::differenceDirectionKey($claim->advanceSettlement?->outcome);

            return $key === null ? null : $text(__($key));
        };

        return self::$catalog ??= [
            new ExportColumn('advance_number', 'adv_number', fn (GaClaim $c) => $text($c->claim_number), required: true, audiences: $audiences),
            new ExportColumn('voucher_number', 'pv_voucher_number', fn (GaClaim $c) => $text($c->paymentVoucher?->voucher_number), 20, audiences: $audiences, with: ['paymentVoucher']),
            new ExportColumn('employee', 'adv_employee', fn (GaClaim $c) => $text($c->employee?->name), 26, audiences: $audiences, with: ['employee']),
            new ExportColumn('department', 'adv_department', fn (GaClaim $c) => $text($c->resolvedDepartmentName()), 22, audiences: $audiences, with: ['department', 'employee']),
            new ExportColumn('category', 'adv_category', fn (GaClaim $c) => $text(GaClaim::advanceCategoryLabel($c->advance_category)), 16, audiences: $audiences),
            new ExportColumn('amount', 'adv_amount', fn (GaClaim $c) => $money($c->amount), 18, ColumnType::Money, audiences: $audiences),
            new ExportColumn('disbursed_on', 'adv_disbursed_on', fn (GaClaim $c) => $date($c->disbursedOn()), 14, ColumnType::Date, audiences: $audiences),
            new ExportColumn('days_open', 'adv_days_open', fn (GaClaim $c) => in_array($c->advanceState(), $aged, true) ? $c->daysSinceDisbursement() : null, 12, ColumnType::Number, audiences: $audiences, with: ['advanceSettlement']),
            new ExportColumn('overdue', 'adv_overdue', fn (GaClaim $c) => $text($c->isAdvanceSettlementOverdue() ? __('ga.monitoring.yes') : __('ga.monitoring.no')), 12, audiences: $audiences, with: ['advanceSettlement']),
            new ExportColumn('status', 'status', fn (GaClaim $c) => $text(StatusHelper::gaAdvanceStateLabel($c->advanceState())), 30, audiences: $audiences, with: ['advanceSettlement']),
            new ExportColumn('realization', 'adv_realization', fn (GaClaim $c) => $money($c->advanceSettlement?->realization_amount), 18, ColumnType::Money, audiences: $audiences, with: ['advanceSettlement']),
            new ExportColumn('difference', 'adv_difference', fn (GaClaim $c) => $money($c->advanceSettlement?->difference_amount), 18, ColumnType::Money, audiences: $audiences, with: ['advanceSettlement']),
            new ExportColumn('difference_direction', 'adv_difference_direction', $direction, 22, audiences: $audiences, with: ['advanceSettlement']),
            new ExportColumn('purpose', 'adv_purpose', fn (GaClaim $c) => $text($c->description), 40, default: false, audiences: $audiences, wrapText: true),
            new ExportColumn('submitted_at', 'adv_submitted_at', fn (GaClaim $c) => $stamp($c->submitted_at), 20, ColumnType::Date, default: false, audiences: $audiences, headingSuffix: $suffix),
            new ExportColumn('dept_head_approved_at', 'adv_dept_head_approved_at', fn (GaClaim $c) => $stamp($c->dept_head_approved_at), 20, ColumnType::Date, default: false, audiences: $audiences, headingSuffix: $suffix),
            new ExportColumn('settlement_submitted_at', 'adv_settlement_submitted_at', fn (GaClaim $c) => $stamp($c->advanceSettlement?->submitted_at), 20, ColumnType::Date, default: false, audiences: $audiences, with: ['advanceSettlement'], headingSuffix: $suffix),
            new ExportColumn('settled_at', 'adv_settled_at', fn (GaClaim $c) => $stamp($c->advanceSettlement?->completed_at), 20, ColumnType::Date, default: false, audiences: $audiences, with: ['advanceSettlement'], headingSuffix: $suffix),
            new ExportColumn('shortfall_claim_number', 'adv_shortfall_claim_number', fn (GaClaim $c) => $text($c->advanceSettlement?->shortfallClaim?->claim_number), 20, default: false, audiences: $audiences, with: ['advanceSettlement.shortfallClaim']),
            new ExportColumn('refund_transfer_date', 'adv_refund_transfer_date', fn (GaClaim $c) => $date($c->advanceSettlement?->refund_transfer_date), 16, ColumnType::Date, default: false, audiences: $audiences, with: ['advanceSettlement']),
        ];
    }
}
