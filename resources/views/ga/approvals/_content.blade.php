{{-- Swapped by server tabs: filters, mobile cards, queue table, pagination, and empty state. --}}
@php
    use App\Http\Controllers\Ga\GaApprovalController;
    use App\Models\GaClaim;
    use App\Support\StatusHelper;

    $activeTab = ($tab ?? 'pending') === 'history' ? 'history' : 'pending';
    $isHistory = $activeTab === 'history';
    $baseIndexUrl = route('ga.approvals.index', ['tab' => $activeTab]);
    $baseFilters = array_filter([
        'q' => filled($filters['q'] ?? null) ? trim((string) $filters['q']) : null,
        'type' => filled($filters['type'] ?? null) ? (string) $filters['type'] : null,
    ], static fn ($value): bool => $value !== null && $value !== '');

    $typeOptions = [];
    foreach (GaClaim::GA_APPROVAL_CLAIM_TYPES as $claimType) {
        $typeOptions[$claimType] = GaClaim::claimTypeLabel($claimType);
    }
    $typeOptions[GaApprovalController::FILTER_SETTLEMENT] = __('ga.ga_approval.filters.advance_settlement');

    $buildRemoveUrl = static function (array $dropKeys) use ($activeTab, $baseFilters): string {
        $query = ['tab' => $activeTab, ...$baseFilters];
        foreach ($dropKeys as $key) {
            unset($query[$key]);
        }

        return route('ga.approvals.index', $query);
    };

    $activeChips = [];
    if (! empty($filters['q'])) {
        $activeChips[] = ['key' => 'q', 'label' => __('payment_voucher.filters.search'), 'value' => (string) $filters['q'], 'removeUrl' => $buildRemoveUrl(['q'])];
    }
    if (! empty($filters['type'])) {
        $activeChips[] = ['key' => 'type', 'label' => __('ga.ga_approval.filters.type'), 'value' => $typeOptions[$filters['type']] ?? (string) $filters['type'], 'removeUrl' => $buildRemoveUrl(['type'])];
    }

    // One row model for cards and table: what GA decides (claim or settlement), its amount, status and decision.
    $rowFor = static function (GaClaim $claim) {
        $settlement = $claim->advanceSettlement;
        // Advance requests are never GA-gated themselves, so an advance row is always its settlement.
        $isSettlement = $claim->isAdvanceRequest() && $settlement !== null;
        $settlementStatus = $isSettlement ? $settlement->statusEnum() : null;

        $decidedBy = null;
        $decidedAt = null;
        $rejected = false;
        if ($claim->ga_approved_at) {
            [$decidedBy, $decidedAt] = [$claim->gaApprover?->name, $claim->ga_approved_at];
        } elseif ($claim->ga_rejected_at) {
            [$decidedBy, $decidedAt, $rejected] = [$claim->gaRejector?->name, $claim->ga_rejected_at, true];
        } elseif ($isSettlement && $settlement->ga_approved_at) {
            [$decidedBy, $decidedAt] = [$settlement->gaApprover?->name, $settlement->ga_approved_at];
        }

        return [
            'is_settlement' => $isSettlement,
            'amount' => $isSettlement ? $settlement->realization_amount : $claim->amount,
            'status_tone' => $settlementStatus?->tone() ?? StatusHelper::gaClaimTone($claim->status),
            'status_label' => $settlementStatus?->label() ?? StatusHelper::gaClaimLabel($claim->status),
            'submitted_at' => $isSettlement ? $settlement->submitted_at : $claim->submitted_at,
            'decided_by' => $decidedBy,
            'decided_at' => $decidedAt,
            'rejected' => $rejected,
        ];
    };
@endphp

<x-ui.data-table
    :title="$isHistory ? __('ga.ga_approval.table.history_title') : __('ga.ga_approval.table.title')"
    :description="__('ga.ga_approval.table.summary', ['count' => $regionalFormatter->number((string) $claims->total())])"
    :empty="$claims->isEmpty()"
    :scrollLabel="__('ga.ga_approval.table.scroll_label')"
>
    <x-slot:filters>
        <x-ui.filter-bar
            id="gaApprovalsFilterForm"
            :action="route('ga.approvals.index')"
            :aria-label="$isHistory ? __('ga.ga_approval.table.history_title') : __('ga.ga_approval.table.title')"
            variant="embedded"
            :server-tabs="true"
            :has-active-filters="count($activeChips) > 0"
            :reset-url="$baseIndexUrl"
            :reset-label="__('payment_voucher.actions.reset_filters')"
            :submit-label="__('payment_voucher.actions.apply_filters')"
        >
            <x-slot:hidden>
                <input type="hidden" name="tab" value="{{ $activeTab }}">
            </x-slot:hidden>

            <x-slot:search>
                <label for="gaa-filter-q" class="tw:sr-only">{{ __('ga.ga_approval.filters.search') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="gaa-filter-q"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="{{ __('ga.ga_approval.filters.search') }}"
                    maxlength="120"
                    autocomplete="off"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                >
            </x-slot:search>

            <x-slot:filters>
                <label for="gaa-filter-type" class="tw:sr-only">{{ __('ga.ga_approval.filters.type') }}</label>
                <select id="gaa-filter-type" name="type" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[200px]">
                    <option value="">{{ __('ga.ga_approval.filters.all_types') }}</option>
                    @foreach($typeOptions as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['type'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </x-slot:filters>

            @if(count($activeChips) > 0)
                <x-slot:chips>
                    <x-ui.filter-chips :items="$activeChips" :clear-url="$baseIndexUrl" :server-tabs="true" />
                </x-slot:chips>
            @endif
        </x-ui.filter-bar>
    </x-slot:filters>

    <x-slot:emptyState>
        <x-ui.empty-state
            icon="clipboard-check"
            :title="$isHistory ? __('ga.ga_approval.table.empty_history') : __('ga.ga_approval.table.empty_pending')"
        >
            @if(count($activeChips) > 0)
                <x-ui.button :href="$baseIndexUrl" variant="outline" size="sm" class="tw:mt-5" data-server-tabs-reset>
                    <x-slot:leading><x-ui.icon name="rotate-ccw" size="sm" /></x-slot:leading>
                    {{ __('payment_voucher.actions.reset_filters') }}
                </x-ui.button>
            @endif
        </x-ui.empty-state>
    </x-slot:emptyState>

    <x-slot:cards>
        @foreach($claims as $claim)
            @php $row = $rowFor($claim); @endphp
            <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2.5">
                <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                    <div class="tw:min-w-0">
                        <a href="{{ route('ga.approvals.show', $claim) }}" class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface tw:no-underline tw:hover:text-primary tw:hover:underline ui-focus-ring tw:rounded-ui-xs">
                            {{ $claim->claim_number }}
                        </a>
                        <div class="ui-tabular-nums tw:text-ui-xs tw:text-on-surface-variant">{{ $claim->paymentVoucher?->voucher_number ?? '-' }}</div>
                    </div>
                    <div class="tw:flex tw:flex-wrap tw:justify-end tw:gap-1.5">
                        @if($row['is_settlement'])
                            <x-ui.status-chip tone="info">{{ __('ga.ga_approval.badges.settlement') }}</x-ui.status-chip>
                        @endif
                        <x-ui.status-chip :tone="$row['status_tone']">{{ $row['status_label'] }}</x-ui.status-chip>
                    </div>
                </div>
                <div class="tw:text-ui-xs tw:text-on-surface">
                    <strong>{{ $claim->employee?->name ?? '-' }}</strong>
                    <span class="tw:text-on-surface-variant">· {{ $claim->resolvedDepartmentName() ?? '-' }}</span>
                </div>
                <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $claim->typeDisplay() }}</div>
                <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5">
                    <strong class="ui-tabular-nums tw:text-ui-sm tw:text-primary">Rp {{ $regionalFormatter->money($row['amount'], 2) }}</strong>
                    <x-ui.row-action
                        :href="route('ga.approvals.show', $claim)"
                        :label="__('ga.ga_approval.table.review')"
                        :aria-label="__('ga.ga_approval.table.review').' '.$claim->claim_number"
                    />
                </div>
            </article>
        @endforeach
    </x-slot:cards>

    <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
        <thead>
            <tr>
                <th scope="col">{{ __('ga.ga_approval.table.claim_voucher') }}</th>
                <th scope="col">{{ __('ga.ga_approval.table.employee_dept') }}</th>
                <th scope="col">{{ __('ga.ga_approval.table.type') }}</th>
                <th scope="col" class="tw:text-right">{{ __('ga.ga_approval.table.amount') }}</th>
                <th scope="col">{{ __('ga.ga_approval.table.status') }}</th>
                <th scope="col">{{ $isHistory ? __('ga.ga_approval.table.decision') : __('ga.ga_approval.table.submitted') }}</th>
                <th scope="col" class="tw:text-right">{{ __('ga.ga_approval.table.actions') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($claims as $claim)
                @php $row = $rowFor($claim); @endphp
                <tr>
                    <td>
                        <a href="{{ route('ga.approvals.show', $claim) }}" class="ui-tabular-nums tw:font-bold tw:text-on-surface tw:no-underline tw:hover:text-primary tw:hover:underline ui-focus-ring tw:rounded-ui-xs">
                            {{ $claim->claim_number }}
                        </a>
                        <div class="ui-tabular-nums tw:text-ui-xs tw:text-on-surface-variant">{{ $claim->paymentVoucher?->voucher_number ?? '-' }}</div>
                    </td>
                    <td>
                        <div class="tw:font-semibold tw:text-on-surface">{{ $claim->employee?->name ?? '-' }}</div>
                        <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $claim->resolvedDepartmentName() ?? '-' }}</div>
                    </td>
                    <td class="tw:max-w-xs">
                        <div class="tw:font-semibold tw:text-ui-xs tw:text-on-surface">{{ $claim->typeDisplay() }}</div>
                        @if($row['is_settlement'])
                            <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.ga_approval.badges.settlement') }}</div>
                        @endif
                    </td>
                    <td class="tw:text-right ui-tabular-nums tw:font-semibold tw:text-on-surface tw:whitespace-nowrap">
                        Rp {{ $regionalFormatter->money($row['amount'], 2) }}
                    </td>
                    <td>
                        <x-ui.status-chip :tone="$row['status_tone']">{{ $row['status_label'] }}</x-ui.status-chip>
                    </td>
                    <td class="tw:text-ui-xs tw:text-on-surface-variant tw:whitespace-nowrap">
                        @if($isHistory)
                            @if($row['decided_at'])
                                <div class="tw:font-semibold {{ $row['rejected'] ? 'tw:text-error' : 'tw:text-on-surface' }}">{{ $row['decided_by'] ?? '-' }}</div>
                                <div class="ui-tabular-nums">{{ $regionalFormatter->timestamp($row['decided_at'], 'short_datetime') }}</div>
                            @else
                                -
                            @endif
                        @else
                            <span class="ui-tabular-nums">{{ $row['submitted_at'] ? $regionalFormatter->timestamp($row['submitted_at'], 'short_datetime') : '-' }}</span>
                        @endif
                    </td>
                    <td class="tw:text-right tw:whitespace-nowrap">
                        <x-ui.row-action
                            :href="route('ga.approvals.show', $claim)"
                            :label="__('ga.ga_approval.table.review')"
                            :aria-label="__('ga.ga_approval.table.review').' '.$claim->claim_number"
                        />
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if($claims->hasPages())
        <x-slot:pagination>
            {{ $claims->links() }}
        </x-slot:pagination>
    @endif
</x-ui.data-table>
