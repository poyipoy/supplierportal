@extends('layouts.app')
@section('title', __('ga.dept_head.page_title'))
@section('page-title', __('ga.dept_head.heading'))

@section('content')
@php
    use App\Models\GaClaim;
    use App\Support\StatusHelper;

    $isHistory = $tab === 'history';
    $deptNames = $headedDepartments->pluck('name')->implode(', ');
    $pageDescription = match (true) {
        $deptNames !== '' && $isEscalationRole => __('ga.dept_head.description_combined', ['departments' => $deptNames]),
        $deptNames !== '' => __('ga.dept_head.description_departments', ['departments' => $deptNames]),
        default => __('ga.dept_head.description_escalation'),
    };

    $baseIndexUrl = route('dept-head.approvals.index', ['tab' => $tab]);
    $buildRemoveUrl = static function (array $dropKeys) use ($tab): string {
        $query = request()->query();
        $query['tab'] = $tab;
        foreach ($dropKeys as $key) {
            unset($query[$key]);
        }

        return route('dept-head.approvals.index', $query);
    };

    $activeChips = [];
    if (! empty($filters['q'])) {
        $activeChips[] = [
            'key' => 'q',
            'label' => __('payment_voucher.filters.search'),
            'value' => (string) $filters['q'],
            'removeUrl' => $buildRemoveUrl(['q']),
        ];
    }
    if ($selectedDepartment !== null) {
        $activeChips[] = [
            'key' => 'department',
            'label' => __('departments.filters.department_label'),
            'value' => $selectedDepartment->name,
            'removeUrl' => $buildRemoveUrl(['department']),
        ];
    }
    if (! empty($filters['category'])) {
        $activeChips[] = [
            'key' => 'category',
            'label' => __('ga.advance.category'),
            'value' => GaClaim::advanceCategoryLabel((string) $filters['category']),
            'removeUrl' => $buildRemoveUrl(['category']),
        ];
    }
@endphp

<div class="tw:grid tw:gap-6 tw:pb-12">
    <x-ui.page-header
        :title="__('ga.dept_head.heading')"
        :description="$pageDescription"
        :eyebrow="__('ga.dept_head.eyebrow')"
    />

    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif

    @if(session('error'))
        <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
    @endif

    {{-- Queue Tabs --}}
    <nav aria-label="{{ __('ga.dept_head.tabs.aria_label') }}" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:border-b tw:border-outline-variant tw:pb-3">
        <a
            href="{{ route('dept-head.approvals.index', ['tab' => 'pending']) }}"
            @if(! $isHistory) aria-current="page" @endif
            class="ui-motion ui-focus-ring tw:inline-flex tw:min-h-10 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:px-3.5 tw:py-2 tw:text-ui-sm tw:font-semibold tw:no-underline {{ ! $isHistory ? 'tw:bg-primary tw:text-on-primary' : 'tw:border tw:border-outline-variant tw:bg-surface tw:text-on-surface tw:hover:bg-surface-low' }}"
        >
            <x-ui.icon name="clock" size="sm" />
            <span>{{ __('ga.dept_head.tabs.pending') }}</span>
            <span class="ui-tabular-nums tw:inline-flex tw:items-center tw:justify-center tw:min-w-5 tw:h-5 tw:px-1.5 tw:rounded-full tw:text-ui-xs tw:font-bold {{ ! $isHistory ? 'tw:bg-on-primary/20 tw:text-on-primary' : 'tw:bg-warning/15 tw:text-warning' }}">
                {{ $pendingCount }}
            </span>
        </a>

        <a
            href="{{ route('dept-head.approvals.index', ['tab' => 'history']) }}"
            @if($isHistory) aria-current="page" @endif
            class="ui-motion ui-focus-ring tw:inline-flex tw:min-h-10 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:px-3.5 tw:py-2 tw:text-ui-sm tw:font-semibold tw:no-underline {{ $isHistory ? 'tw:bg-primary tw:text-on-primary' : 'tw:border tw:border-outline-variant tw:bg-surface tw:text-on-surface tw:hover:bg-surface-low' }}"
        >
            <x-ui.icon name="history" size="sm" />
            <span>{{ __('ga.dept_head.tabs.history') }}</span>
            <span class="ui-tabular-nums tw:inline-flex tw:items-center tw:justify-center tw:min-w-5 tw:h-5 tw:px-1.5 tw:rounded-full tw:text-ui-xs tw:font-bold {{ $isHistory ? 'tw:bg-on-primary/20 tw:text-on-primary' : 'tw:bg-surface-container tw:text-on-surface-variant' }}">
                {{ $historyCount }}
            </span>
        </a>
    </nav>

    <x-ui.data-table
        :title="$isHistory ? __('ga.dept_head.table.history_title') : __('ga.dept_head.table.title')"
        :description="__('ga.dept_head.table.summary', ['count' => $claims->total()])"
        :empty="$claims->isEmpty()"
        :scrollLabel="__('ga.dept_head.table.scroll_label')"
    >
        <x-slot:filters>
            <x-ui.filter-bar
                id="deptHeadApprovalsFilterForm"
                :action="route('dept-head.approvals.index')"
                :aria-label="__('ga.dept_head.heading')"
                variant="embedded"
                :has-active-filters="count($activeChips) > 0"
                :reset-url="$baseIndexUrl"
                :reset-label="__('payment_voucher.actions.reset_filters')"
                :submit-label="__('payment_voucher.actions.apply_filters')"
            >
                <x-slot:hidden>
                    <input type="hidden" name="tab" value="{{ $tab }}">
                </x-slot:hidden>

                <x-slot:search>
                    <label for="dh-filter-q" class="tw:sr-only">{{ __('ga.dept_head.filters.search') }}</label>
                    <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                    <input
                        id="dh-filter-q"
                        type="search"
                        name="q"
                        value="{{ $filters['q'] ?? '' }}"
                        placeholder="{{ __('ga.dept_head.filters.search') }}"
                        maxlength="120"
                        autocomplete="off"
                        class="ui-input ui-input--sm ui-filter-bar__search-input"
                    >
                </x-slot:search>

                <x-slot:filters>
                    @if($filterDepartments->count() > 1)
                        <label for="dh-filter-dept" class="tw:sr-only">{{ __('departments.filters.department_label') }}</label>
                        <select
                            id="dh-filter-dept"
                            name="department"
                            class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[180px]"
                        >
                            <option value="">{{ __('ga.dept_head.filters.all_departments') }}</option>
                            @foreach($filterDepartments as $dept)
                                <option value="{{ $dept->hash }}" @selected($selectedDepartment?->id === $dept->id)>
                                    {{ $dept->name }}
                                </option>
                            @endforeach
                        </select>
                    @endif

                    <label for="dh-filter-category" class="tw:sr-only">{{ __('ga.advance.category') }}</label>
                    <select
                        id="dh-filter-category"
                        name="category"
                        class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[160px]"
                    >
                        <option value="">{{ __('ga.dept_head.filters.all_categories') }}</option>
                        @foreach(GaClaim::ADVANCE_CATEGORIES as $cat)
                            <option value="{{ $cat }}" @selected(($filters['category'] ?? '') === $cat)>
                                {{ GaClaim::advanceCategoryLabel($cat) }}
                            </option>
                        @endforeach
                    </select>
                </x-slot:filters>

                @if(count($activeChips) > 0)
                    <x-slot:chips>
                        <x-ui.filter-chips :items="$activeChips" :clear-url="$baseIndexUrl" />
                    </x-slot:chips>
                @endif
            </x-ui.filter-bar>
        </x-slot:filters>

        <x-slot:emptyState>
            <x-ui.empty-state
                icon="user-check"
                :title="$isHistory ? __('ga.dept_head.table.empty_history') : __('ga.dept_head.table.empty_pending')"
                :actionUrl="count($activeChips) > 0 ? $baseIndexUrl : null"
                :actionText="count($activeChips) > 0 ? __('payment_voucher.actions.reset_filters') : null"
            />
        </x-slot:emptyState>

        <x-slot:cards>
            @foreach($claims as $claim)
                @php
                    $isEscalated = $claim->requiresDeptHeadEscalation($claim->department);
                @endphp
                <article class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-3.5 tw:grid tw:gap-2.5">
                    <div class="tw:flex tw:items-start tw:justify-between tw:gap-2">
                        <div class="tw:min-w-0">
                            <a href="{{ route('dept-head.approvals.show', $claim) }}" class="ui-tabular-nums tw:text-ui-sm tw:font-bold tw:text-on-surface tw:no-underline tw:hover:text-primary tw:hover:underline ui-focus-ring tw:rounded-xs">
                                {{ $claim->claim_number }}
                            </a>
                            <div class="ui-tabular-nums tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $claim->paymentVoucher?->voucher_number ?? '-' }}
                            </div>
                        </div>
                        <div class="tw:flex tw:flex-wrap tw:justify-end tw:gap-1.5">
                            @if($isEscalated)
                                <x-ui.status-chip tone="info">{{ __('ga.dept_head.badges.escalated') }}</x-ui.status-chip>
                            @endif
                            <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">
                                {{ StatusHelper::gaClaimLabel($claim->status) }}
                            </x-ui.status-chip>
                        </div>
                    </div>

                    <div class="tw:text-ui-xs tw:text-on-surface">
                        <strong>{{ $claim->employee?->name ?? '-' }}</strong>
                        <span class="tw:text-on-surface-variant">· {{ $claim->resolvedDepartmentName() ?? '-' }}</span>
                    </div>
                    <div class="tw:text-ui-xs tw:text-on-surface-variant">
                        {{ GaClaim::advanceCategoryLabel($claim->advance_category) }}@if($claim->description) · {{ \Illuminate\Support\Str::limit($claim->description, 90) }}@endif
                    </div>

                    <div class="tw:flex tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2.5">
                        <strong class="ui-tabular-nums tw:text-ui-sm tw:text-primary">
                            Rp {{ $regionalFormatter->money($claim->amount, 2) }}
                        </strong>
                        <a href="{{ route('dept-head.approvals.show', $claim) }}" class="ui-data-action ui-data-action--primary ui-focus-ring">
                            {{ __('ga.dept_head.table.review') }}
                        </a>
                    </div>
                </article>
            @endforeach
        </x-slot:cards>

        <table class="ui-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('ga.dept_head.table.claim_voucher') }}</th>
                    <th scope="col">{{ __('ga.dept_head.table.employee_dept') }}</th>
                    <th scope="col">{{ __('ga.dept_head.table.category_purpose') }}</th>
                    <th scope="col" class="tw:text-right">{{ __('ga.dept_head.table.amount') }}</th>
                    <th scope="col">{{ __('ga.dept_head.table.status') }}</th>
                    <th scope="col">{{ $isHistory ? __('ga.dept_head.table.decision') : __('ga.dept_head.table.submitted') }}</th>
                    <th scope="col" class="tw:text-right">{{ __('ga.dept_head.table.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($claims as $claim)
                    @php
                        $isEscalated = $claim->requiresDeptHeadEscalation($claim->department);
                    @endphp
                    <tr>
                        <td>
                            <a href="{{ route('dept-head.approvals.show', $claim) }}" class="ui-tabular-nums tw:font-bold tw:text-on-surface tw:no-underline tw:hover:text-primary tw:hover:underline ui-focus-ring tw:rounded-xs">
                                {{ $claim->claim_number }}
                            </a>
                            <div class="ui-tabular-nums tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $claim->paymentVoucher?->voucher_number ?? '-' }}
                            </div>
                        </td>
                        <td>
                            <div class="tw:font-semibold tw:text-on-surface">{{ $claim->employee?->name ?? '-' }}</div>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant">{{ $claim->resolvedDepartmentName() ?? '-' }}</div>
                        </td>
                        <td class="tw:max-w-xs">
                            <div class="tw:font-semibold tw:text-ui-xs tw:text-on-surface">{{ GaClaim::advanceCategoryLabel($claim->advance_category) }}</div>
                            <div class="tw:truncate tw:text-ui-xs tw:text-on-surface-variant" title="{{ $claim->description }}">
                                {{ $claim->description ? \Illuminate\Support\Str::limit($claim->description, 70) : '-' }}
                            </div>
                        </td>
                        <td class="tw:text-right ui-tabular-nums tw:font-semibold tw:text-on-surface tw:whitespace-nowrap">
                            Rp {{ $regionalFormatter->money($claim->amount, 2) }}
                        </td>
                        <td>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                                <x-ui.status-chip :tone="StatusHelper::gaClaimTone($claim->status)">
                                    {{ StatusHelper::gaClaimLabel($claim->status) }}
                                </x-ui.status-chip>
                                @if($isEscalated)
                                    <x-ui.status-chip tone="info">{{ __('ga.dept_head.badges.escalated') }}</x-ui.status-chip>
                                @endif
                            </div>
                        </td>
                        <td class="tw:text-ui-xs tw:text-on-surface-variant tw:whitespace-nowrap">
                            @if($isHistory)
                                @if($claim->dept_head_approved_at)
                                    <div class="tw:font-semibold tw:text-on-surface">{{ $claim->deptHeadApprover?->name ?? '-' }}</div>
                                    <div class="ui-tabular-nums">{{ $regionalFormatter->timestamp($claim->dept_head_approved_at, 'short_datetime') }}</div>
                                @elseif($claim->dept_head_rejected_at)
                                    <div class="tw:font-semibold tw:text-error">{{ $claim->deptHeadRejector?->name ?? '-' }}</div>
                                    <div class="ui-tabular-nums">{{ $regionalFormatter->timestamp($claim->dept_head_rejected_at, 'short_datetime') }}</div>
                                @else
                                    -
                                @endif
                            @else
                                <span class="ui-tabular-nums">{{ $claim->submitted_at ? $regionalFormatter->timestamp($claim->submitted_at, 'short_datetime') : '-' }}</span>
                            @endif
                        </td>
                        <td class="tw:text-right tw:whitespace-nowrap">
                            <a href="{{ route('dept-head.approvals.show', $claim) }}" class="ui-data-action ui-data-action--primary ui-focus-ring">
                                <span>{{ __('ga.dept_head.table.review') }}</span>
                                <span class="tw:sr-only"> {{ $claim->claim_number }}</span>
                            </a>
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
</div>
@endsection
