<?php

namespace App\Http\Requests\Export\Filters;

use App\Models\Department;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\HashidCodec;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Single source of the Advance Payment monitoring filters (queue tab included). The Finance
 * page and its export both go through apply(), so a filtered list and its file always match.
 */
final class AdvanceMonitoringFilters
{
    public const QUEUE_NEEDS_SETTLEMENT = 'needs_settlement';

    public const QUEUE_AWAITING_FINANCE = 'awaiting_finance';

    public const QUEUE_AWAITING_SHORTFALL_PAYMENT = 'awaiting_shortfall_payment';

    public const QUEUE_NOT_DISBURSED = 'not_disbursed';

    public const QUEUE_SETTLED = 'settled';

    public const QUEUE_ALL = 'all';

    public const DEFAULT_QUEUE = self::QUEUE_NEEDS_SETTLEMENT;

    /** Queue tab => GaClaim advance states it lists; null lists every state, cancelled included. */
    public const QUEUES = [
        self::QUEUE_NEEDS_SETTLEMENT => [GaClaim::ADVANCE_STATE_OPEN],
        // Entertainment settlements pass GA before Finance (4 Dec 2026); both are review of a submitted settlement.
        self::QUEUE_AWAITING_FINANCE => [GaClaim::ADVANCE_STATE_AWAITING_GA, GaClaim::ADVANCE_STATE_AWAITING_FINANCE],
        self::QUEUE_AWAITING_SHORTFALL_PAYMENT => [GaClaim::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT],
        self::QUEUE_NOT_DISBURSED => [GaClaim::ADVANCE_STATE_AWAITING_DEPT_HEAD, GaClaim::ADVANCE_STATE_AWAITING_DISBURSEMENT],
        self::QUEUE_SETTLED => [GaClaim::ADVANCE_STATE_SETTLED],
        self::QUEUE_ALL => null,
    ];

    public static function rules(): array
    {
        return [
            'queue' => ['nullable', Rule::in(array_keys(self::QUEUES))],
            'q' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', Rule::in(GaClaim::ADVANCE_CATEGORIES)],
            'disbursed_from' => ['nullable', 'date_format:Y-m-d'],
            'disbursed_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:disbursed_from'],
            'overdue' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Validated filters with the queue defaulted and `overdue` normalized. A department filter
     * must be a hashid of an existing department: raw ids and unknown hashes are 404.
     *
     * @return array<string, mixed>
     */
    public static function validated(Request $request): array
    {
        $filters = validator($request->all(), self::rules())->validate();
        $filters['queue'] = $filters['queue'] ?? self::DEFAULT_QUEUE;
        $filters['overdue'] = filter_var($filters['overdue'] ?? false, FILTER_VALIDATE_BOOLEAN);
        abort_if(filled($filters['department'] ?? null) && self::departmentId($filters) === null, 404);

        return array_filter($filters, static fn ($value): bool => $value !== null && $value !== '' && $value !== false);
    }

    /** Resolved department id of the `department` hashid filter, or null when absent or unknown. */
    public static function departmentId(array $filters): ?int
    {
        $hash = $filters['department'] ?? null;
        if (! is_string($hash) || trim($hash) === '') {
            return null;
        }
        $id = HashidCodec::decode(trim($hash));

        return $id !== null && Department::query()->whereKey($id)->exists() ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function apply(Builder $query, array $filters): Builder
    {
        $query->advanceRequests();

        $states = self::QUEUES[$filters['queue'] ?? self::DEFAULT_QUEUE] ?? null;
        if ($states !== null) {
            $query->where(function (Builder $sub) use ($states): void {
                foreach ($states as $state) {
                    $sub->orWhere(fn (Builder $one) => $one->whereAdvanceState($state));
                }
            });
        }

        if (filled($filters['q'] ?? null)) {
            $term = trim((string) $filters['q']);
            $query->where(function (Builder $sub) use ($term): void {
                GridQueryApplier::applyLike($sub, $sub->qualifyColumn('claim_number'), $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                $sub->orWhereHas('paymentVoucher', fn (Builder $voucher) => GridQueryApplier::applyLike($voucher, 'payment_vouchers.voucher_number', $term, GridFilterCriterion::OP_CONTAINS))
                    ->orWhereHas('employee', fn (Builder $employee) => GridQueryApplier::applyLike($employee, 'employees.name', $term, GridFilterCriterion::OP_CONTAINS));
            });
        }

        if (filled($filters['department'] ?? null)) {
            // An unknown hash matches nothing rather than widening the list.
            $query->where($query->qualifyColumn('department_id'), self::departmentId($filters) ?? 0);
        }

        if (filled($filters['category'] ?? null)) {
            $query->where($query->qualifyColumn('advance_category'), $filters['category']);
        }

        if (filled($filters['disbursed_from'] ?? null)) {
            $query->whereDisbursedOn('>=', (string) $filters['disbursed_from']);
        }
        if (filled($filters['disbursed_to'] ?? null)) {
            $query->whereDisbursedOn('<=', (string) $filters['disbursed_to']);
        }

        if (! empty($filters['overdue'])) {
            $query->whereAdvanceSettlementOverdue();
        }

        return $query;
    }

    /** Default order of a queue: whoever has waited longest first; finished work newest first. */
    public static function applyOrder(Builder $query, string $queue): Builder
    {
        $settlementColumn = static fn (string $expression): string => '(select '.$expression.' from ga_advance_settlements'
            .' where ga_advance_settlements.advance_claim_id = ga_claims.id limit 1)';

        return match ($queue) {
            self::QUEUE_NEEDS_SETTLEMENT => $query->orderBy('disbursed_on')->orderBy('ga_claims.id'),
            self::QUEUE_AWAITING_FINANCE => $query->orderByRaw($settlementColumn('submitted_at').' asc')->orderBy('ga_claims.id'),
            self::QUEUE_AWAITING_SHORTFALL_PAYMENT => $query->orderByRaw($settlementColumn('coalesce(verified_at, submitted_at)').' asc')->orderBy('ga_claims.id'),
            self::QUEUE_NOT_DISBURSED => $query->orderBy('ga_claims.submitted_at')->orderBy('ga_claims.id'),
            self::QUEUE_SETTLED => $query->orderByRaw($settlementColumn('completed_at').' desc')->orderByDesc('ga_claims.id'),
            default => $query->orderByDesc('ga_claims.id'),
        };
    }

    /** Relations every monitoring row reads (page and export). */
    public static function eagerLoads(): array
    {
        return [
            'employee:id,name,department',
            'department:id,name',
            'paymentVoucher:id,ga_claim_id,voucher_number,status',
            'advanceSettlement',
            'advanceSettlement.shortfallClaim:id,claim_number',
        ];
    }

    /** Filters offered by the advanced export modal and kept in presets (department is page-only: hashids are not preset data). */
    public static function schema(): array
    {
        return [
            [
                'name' => 'q',
                'type' => 'text',
                'placeholder' => 'exports.advanced.filters.placeholders.advance_search',
                'hint' => 'exports.advanced.filters.hints.advance_search',
            ],
            ['name' => 'queue', 'type' => 'select', 'labels' => array_combine(
                array_keys(self::QUEUES),
                array_map(static fn (string $queue): string => 'ga.monitoring.queues.'.$queue, array_keys(self::QUEUES)),
            ), 'options' => array_keys(self::QUEUES)],
            ['name' => 'category', 'type' => 'select', 'labels' => [
                GaClaim::ADVANCE_PERSONAL => 'ga.advance.categories.personal',
                GaClaim::ADVANCE_ENTERTAINMENT => 'ga.advance.categories.entertainment',
            ], 'options' => GaClaim::ADVANCE_CATEGORIES],
            ['name' => 'disbursed_from', 'type' => 'date', 'label' => 'exports.advanced.filters.disbursed_from'],
            ['name' => 'disbursed_to', 'type' => 'date', 'label' => 'exports.advanced.filters.disbursed_to'],
            ['name' => 'overdue', 'type' => 'boolean'],
        ];
    }

    /** Difference direction label key for a settlement outcome. */
    public static function differenceDirectionKey(?string $outcome): ?string
    {
        return match ($outcome) {
            GaAdvanceSettlement::OUTCOME_REFUND => 'ga.monitoring.difference.refund',
            GaAdvanceSettlement::OUTCOME_SHORTFALL => 'ga.monitoring.difference.shortfall',
            GaAdvanceSettlement::OUTCOME_BALANCED => 'ga.monitoring.difference.balanced',
            default => null,
        };
    }
}
