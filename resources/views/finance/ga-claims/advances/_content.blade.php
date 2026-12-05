{{-- Swapped by server tabs: filters, summary, table, pagination and empty state of one queue. --}}
@php
    use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters as Queues;
    use App\Models\GaClaim;
    use App\Support\StatusHelper;

    $indexRoute = 'finance.ga-claims.advances.index';
    $resetUrl = route($indexRoute, ['queue' => $queue]);
    $removeUrl = static function (array $dropKeys) use ($indexRoute, $queue): string {
        $query = request()->query();
        $query['queue'] = $queue;
        unset($query['page']);
        foreach ($dropKeys as $key) {
            unset($query[$key]);
        }

        return route($indexRoute, $query);
    };

    $advancedCount = collect([
        ! empty($filters['disbursed_from']) || ! empty($filters['disbursed_to']),
        ! empty($filters['overdue']),
    ])->filter()->count();

    $chips = [];
    if (! empty($filters['q'])) {
        $chips[] = ['key' => 'q', 'label' => __('ga.monitoring.filters.search'), 'value' => (string) $filters['q'], 'removeUrl' => $removeUrl(['q'])];
    }
    if ($selectedDepartment) {
        $chips[] = ['key' => 'department', 'label' => __('departments.filters.department_label'), 'value' => $selectedDepartment->name, 'removeUrl' => $removeUrl(['department'])];
    }
    if (! empty($filters['category'])) {
        $chips[] = ['key' => 'category', 'label' => __('ga.advance.category'), 'value' => GaClaim::advanceCategoryLabel($filters['category']), 'removeUrl' => $removeUrl(['category'])];
    }
    if (! empty($filters['disbursed_from']) || ! empty($filters['disbursed_to'])) {
        $chips[] = [
            'key' => 'disbursed',
            'label' => __('ga.advance.disbursed_on'),
            'value' => trim(($filters['disbursed_from'] ?? '').' - '.($filters['disbursed_to'] ?? ''), ' -'),
            'removeUrl' => $removeUrl(['disbursed_from', 'disbursed_to']),
        ];
    }
    if (! empty($filters['overdue'])) {
        $chips[] = ['key' => 'overdue', 'label' => __('ga.monitoring.filters.overdue_chip'), 'value' => __('ga.advance.overdue_badge', ['days' => $alertDays]), 'removeUrl' => $removeUrl(['overdue'])];
    }

    $money = static fn ($value): string => $value === null ? '-' : 'Rp '.$regionalFormatter->money((string) $value, 2);
    $agedStates = [GaClaim::ADVANCE_STATE_OPEN, GaClaim::ADVANCE_STATE_AWAITING_FINANCE, GaClaim::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT];

    /** @return array<string, mixed> Display values of one row, shared by the table and the mobile cards. */
    $row = static function (GaClaim $advance) use ($regionalFormatter, $agedStates): array {
        $state = $advance->advanceState();
        $settlement = $advance->advanceSettlement;
        $disbursedOn = $advance->disbursedOn();
        $note = match (true) {
            $state === GaClaim::ADVANCE_STATE_OPEN && $settlement?->status === 'NEED_REVISION' => __('ga.monitoring.status_note.revision_requested'),
            in_array($state, [GaClaim::ADVANCE_STATE_AWAITING_FINANCE, GaClaim::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT], true) && $settlement?->submitted_at !== null
                => __('ga.monitoring.status_note.submitted', ['date' => $regionalFormatter->timestamp($settlement->submitted_at, 'date')]),
            $state === GaClaim::ADVANCE_STATE_SETTLED && $settlement?->completed_at !== null
                => __('ga.monitoring.status_note.settled', ['date' => $regionalFormatter->timestamp($settlement->completed_at, 'date')]),
            default => null,
        };
        $directionKey = Queues::differenceDirectionKey($settlement?->outcome);

        return [
            'state' => $state,
            'settlement' => $settlement,
            'detailUrl' => route('finance.ga-claims.show', $advance),
            'voucher' => $advance->paymentVoucher,
            'disbursedText' => $disbursedOn !== null ? $regionalFormatter->date($disbursedOn) : '-',
            'days' => in_array($state, $agedStates, true) ? $advance->daysSinceDisbursement() : null,
            'overdue' => $advance->isAdvanceSettlementOverdue(),
            'note' => $note,
            'direction' => $directionKey !== null ? __($directionKey) : null,
        ];
    };
@endphp

<x-ui.data-table
    :title="__('ga.monitoring.queues.'.$queue)"
    :description="__('ga.monitoring.summary', ['count' => $regionalFormatter->money((string) $advances->total(), 0), 'total' => $regionalFormatter->money($totalAmount, 2)])"
    :empty="$advances->isEmpty()"
    :scrollLabel="__('ga.monitoring.scroll_label')"
>
    <x-slot:filters>
        <x-ui.filter-bar
            id="advanceMonitoringFilterForm"
            :action="route($indexRoute)"
            :aria-label="__('ga.monitoring.filters.aria_label')"
            variant="embedded"
            :server-tabs="true"
            advanced-id="advanceMonitoringMoreFilters"
            :advanced-count="$advancedCount"
            :advanced-open="$advancedCount > 0"
            :has-active-filters="count($chips) > 0"
            :reset-url="$resetUrl"
            :reset-label="__('payment_voucher.actions.reset_filters')"
            :submit-label="__('payment_voucher.actions.apply_filters')"
        >
            <x-slot:hidden>
                <input type="hidden" id="advance-monitoring-queue" name="queue" value="{{ $queue }}">
            </x-slot:hidden>

            <x-slot:search>
                <label for="advance-monitoring-q" class="tw:sr-only">{{ __('ga.monitoring.filters.search') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="advance-monitoring-q"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="{{ __('ga.monitoring.filters.search_placeholder') }}"
                    maxlength="120"
                    autocomplete="off"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                >
            </x-slot:search>

            <x-slot:filters>
                <label for="advance-monitoring-department" class="tw:sr-only">{{ __('departments.filters.department_label') }}</label>
                <select id="advance-monitoring-department" name="department" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[180px]">
                    <option value="">{{ __('departments.filters.all_departments') }}</option>
                    @foreach($filterDepartments as $departmentOption)
                        <option value="{{ $departmentOption->hash }}" @selected(($selectedDepartment?->id ?? null) === $departmentOption->id)>
                            {{ $departmentOption->name }}@if(! $departmentOption->is_active) ({{ __('departments.status.inactive') }})@endif
                        </option>
                    @endforeach
                </select>

                <label for="advance-monitoring-category" class="tw:sr-only">{{ __('ga.advance.category') }}</label>
                <select id="advance-monitoring-category" name="category" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[160px]">
                    <option value="">{{ __('ga.monitoring.filters.all_categories') }}</option>
                    @foreach(GaClaim::ADVANCE_CATEGORIES as $categoryOption)
                        <option value="{{ $categoryOption }}" @selected(($filters['category'] ?? '') === $categoryOption)>{{ GaClaim::advanceCategoryLabel($categoryOption) }}</option>
                    @endforeach
                </select>
            </x-slot:filters>

            <x-slot:advanced>
                <div>
                    <span class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('ga.advance.disbursed_on') }}</span>
                    <x-ui.date-range-picker
                        id="advance-monitoring-disbursed"
                        startName="disbursed_from"
                        endName="disbursed_to"
                        startId="advance-monitoring-disbursed-from"
                        endId="advance-monitoring-disbursed-to"
                        :startValue="$filters['disbursed_from'] ?? null"
                        :endValue="$filters['disbursed_to'] ?? null"
                        compact
                        class="tw:w-full"
                    />
                </div>
                <label class="tw:inline-flex tw:min-h-6 tw:items-center tw:gap-2 tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                    <input type="checkbox" id="advance-monitoring-overdue" name="overdue" value="1" class="ui-check tw:m-0" @checked(! empty($filters['overdue']))>
                    {{ __('ga.monitoring.filters.overdue', ['days' => $alertDays]) }}
                </label>
            </x-slot:advanced>

            <x-slot:chips>
                <x-ui.filter-chips :items="$chips" :clear-url="$resetUrl" :server-tabs="true" />
            </x-slot:chips>
        </x-ui.filter-bar>
    </x-slot:filters>

    <x-slot:emptyState>
        <x-ui.empty-state
            icon="file-text"
            :title="__('ga.monitoring.empty.'.$queue)"
            :actionUrl="$queue !== Queues::QUEUE_ALL ? route($indexRoute, ['queue' => Queues::QUEUE_ALL]) : null"
            :actionText="$queue !== Queues::QUEUE_ALL ? __('ga.monitoring.empty.view_all') : null"
        />
    </x-slot:emptyState>

    <x-slot:cards>
        @foreach($advances as $advance)
            @php $r = $row($advance); @endphp
            <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2.5">
                <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                    <div class="tw:min-w-0">
                        <a href="{{ $r['detailUrl'] }}" class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-primary tw:no-underline tw:hover:underline">{{ $advance->claim_number }}</a>
                        <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">
                            {{ GaClaim::advanceCategoryLabel($advance->advance_category) }}
                            @if($r['voucher']) · <span class="ui-tabular-nums">{{ $r['voucher']->voucher_number }}</span>@endif
                        </p>
                    </div>
                    <x-ui.status-chip :tone="StatusHelper::gaAdvanceStateTone($r['state'])">{{ StatusHelper::gaAdvanceStateLabel($r['state']) }}</x-ui.status-chip>
                </div>
                <div class="tw:min-w-0">
                    <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $advance->employee?->name }}</div>
                    <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $advance->resolvedDepartmentName() }}</div>
                </div>
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5">
                    <span class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $money($advance->amount) }}</span>
                    <span class="tw:inline-flex tw:items-center tw:gap-2 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                        {{ __('ga.advance.disbursed_on') }}: {{ $r['disbursedText'] }}
                        @if($r['days'] !== null) · {{ __('ga.advance.days_open', ['days' => $r['days']]) }}@endif
                        @if($r['overdue'])
                            <x-ui.status-chip tone="warning">{{ __('ga.advance.overdue_badge', ['days' => $alertDays]) }}</x-ui.status-chip>
                        @endif
                    </span>
                </div>
            </article>
        @endforeach
    </x-slot:cards>

    <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
        <caption class="tw:sr-only">{{ __('ga.monitoring.queues.'.$queue) }}</caption>
        <thead>
            <tr>
                <th scope="col">{{ __('ga.monitoring.columns.advance_number') }}</th>
                <th scope="col">{{ __('payment_voucher.labels.voucher_number') }}</th>
                <th scope="col">{{ __('ga.monitoring.columns.employee') }}</th>
                <th scope="col">{{ __('ga.advance.category') }}</th>
                <th scope="col" class="tw:text-end">{{ __('ga.monitoring.columns.amount') }}</th>
                <th scope="col">{{ __('ga.advance.disbursed_on') }}</th>
                <th scope="col" class="tw:text-end">{{ __('ga.monitoring.columns.days') }}</th>
                <th scope="col">{{ __('ga.monitoring.columns.status') }}</th>
                <th scope="col" class="tw:text-end">{{ __('ga.settlement.realization') }}</th>
                <th scope="col" class="tw:text-end">{{ __('ga.monitoring.columns.difference') }}</th>
                <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($advances as $advance)
                @php $r = $row($advance); @endphp
                <tr>
                    <td>
                        <a href="{{ $r['detailUrl'] }}" class="ui-tabular-nums tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline">{{ $advance->claim_number }}</a>
                    </td>
                    <td>
                        @if($r['voucher'])
                            <a href="{{ route('finance.payment-vouchers.show', $r['voucher']) }}" class="ui-tabular-nums tw:text-ui-xs tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline">{{ $r['voucher']->voucher_number }}</a>
                        @else
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                        @endif
                    </td>
                    <td>
                        <div class="tw:font-semibold tw:text-on-surface">{{ $advance->employee?->name }}</div>
                        <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $advance->resolvedDepartmentName() }}</div>
                    </td>
                    <td class="tw:text-ui-xs">{{ GaClaim::advanceCategoryLabel($advance->advance_category) }}</td>
                    <td class="tw:text-end ui-tabular-nums tw:font-semibold tw:text-on-surface tw:whitespace-nowrap">{{ $money($advance->amount) }}</td>
                    <td class="ui-tabular-nums tw:text-ui-xs tw:whitespace-nowrap">{{ $r['disbursedText'] }}</td>
                    <td class="tw:text-end">
                        <div class="tw:inline-flex tw:flex-col tw:items-end tw:gap-1">
                            <span class="ui-tabular-nums">{{ $r['days'] ?? '-' }}</span>
                            @if($r['overdue'])
                                <x-ui.status-chip tone="warning">{{ __('ga.advance.overdue_badge', ['days' => $alertDays]) }}</x-ui.status-chip>
                            @endif
                        </div>
                    </td>
                    <td>
                        <x-ui.status-chip :tone="StatusHelper::gaAdvanceStateTone($r['state'])">{{ StatusHelper::gaAdvanceStateLabel($r['state']) }}</x-ui.status-chip>
                        @if($r['note'])
                            <div class="tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ $r['note'] }}</div>
                        @endif
                    </td>
                    <td class="tw:text-end ui-tabular-nums tw:whitespace-nowrap">{{ $money($r['settlement']?->realization_amount) }}</td>
                    <td class="tw:text-end">
                        @if($r['settlement'] && $r['direction'])
                            <div class="ui-tabular-nums tw:whitespace-nowrap">{{ $money($r['settlement']->difference_amount) }}</div>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $r['direction'] }}</div>
                        @else
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                        @endif
                    </td>
                    <td class="tw:text-end">
                        <x-ui.row-action :href="$r['detailUrl']" :context="$advance->claim_number" />
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if($advances->hasPages())
        <x-slot:pagination>
            {{ $advances->links() }}
        </x-slot:pagination>
    @endif
</x-ui.data-table>
