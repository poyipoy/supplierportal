@extends('layouts.app')
@section('title', __('ga.dashboard.page_title'))
@section('page-title', __('ga.dashboard.title'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('ga.dashboard.title')"
        :description="__('ga.dashboard.employee_overview_help')"
        :eyebrow="__('ga.review.internal')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('ga.employees.index')" variant="outline">
                <x-ui.icon name="users" size="sm" />
                <span>{{ __('navigation.employee_master') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('ga.payment-vouchers.create')" variant="primary">
                <x-ui.icon name="plus" size="sm" />
                <span>{{ __('payment_voucher.actions.new') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <x-ui.dashboard-layout audience="ga">
        <x-slot:statuses>
            <div class="tw:grid tw:grid-cols-2 tw:md:grid-cols-4 tw:gap-4">
                <x-ui.metric-card
                    :label="__('ga.dashboard.total_employees')"
                    :value="$regionalFormatter->number((string) ($kpis['total_employees'] ?? 0), 'plain')"
                    icon="users"
                    tone="primary"
                    :href="route('ga.employees.index')"
                />
                <x-ui.metric-card
                    :label="__('ga.dashboard.active_employees')"
                    :value="$regionalFormatter->number((string) ($kpis['active_employees'] ?? 0), 'plain')"
                    icon="badge-check"
                    tone="success"
                    :href="route('ga.employees.index', ['status' => 'active'])"
                />
                <x-ui.metric-card
                    :label="__('ga.dashboard.linked_accounts')"
                    :value="$regionalFormatter->number((string) ($kpis['linked_accounts'] ?? 0), 'plain')"
                    icon="user-check"
                    tone="info"
                    :href="route('ga.employees.index')"
                />
                <x-ui.metric-card
                    :label="__('ga.dashboard.active_bank_accounts')"
                    :value="$regionalFormatter->number((string) ($kpis['active_bank_accounts'] ?? 0), 'plain')"
                    icon="building-2"
                    tone="neutral"
                    :href="route('ga.employees.index')"
                />
            </div>
        </x-slot:statuses>

        <x-slot:employees>
            <x-ui.data-table
                :title="__('ga.dashboard.recent_employees')"
                :description="__('ga.dashboard.recent_employees_help')"
            >
                <x-slot:toolbar>
                    <x-ui.button :href="route('ga.employees.index')" variant="outline" size="sm">
                        <span>{{ __('ga.dashboard.manage_employees') }}</span>
                        <x-ui.icon name="arrow-right" size="sm" />
                    </x-ui.button>
                </x-slot:toolbar>

                <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('ga.labels.employee') }}</th>
                            <th scope="col">{{ __('local_invoice.labels.department') }}</th>
                            <th scope="col">{{ __('ga.labels.bank_account') }}</th>
                            <th scope="col">{{ __('local_invoice.labels.status') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($recentEmployees as $employee)
                            @php
                                $primaryBank = $employee->activeBankAccounts->first();
                                $bankCount = $employee->activeBankAccounts->count();
                            @endphp
                            <tr>
                                <td>
                                    <strong class="tw:text-on-surface">{{ $employee->name }}</strong>
                                    @if($employee->user)
                                        <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ $employee->user->email }}</span>
                                    @endif
                                </td>
                                <td>{{ $employee->department }}</td>
                                <td>
                                    @if($primaryBank)
                                        <strong class="tw:text-on-surface">{{ $primaryBank->bank_name }}</strong>
                                        <span class="ui-tabular-nums tw:text-on-surface-variant"> · {{ $primaryBank->account_number }}</span>
                                        @if($bankCount > 1)
                                            <span class="tw:ms-1 tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-surface-container tw:text-on-surface-variant">+{{ $bankCount - 1 }}</span>
                                        @endif
                                    @else
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                                    @endif
                                </td>
                                <td>
                                    <x-ui.status-chip :tone="$employee->is_active ? 'success' : 'neutral'">
                                        {{ $employee->is_active ? __('ga.employee_status.active') : __('ga.employee_status.inactive') }}
                                    </x-ui.status-chip>
                                </td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="route('ga.employees.show', $employee)"
                                        :context="$employee->name"
                                    />
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="tw:text-center tw:py-8 tw:text-on-surface-variant tw:text-ui-sm">
                                    {{ __('ga.dashboard.empty_employees') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </x-ui.data-table>
        </x-slot:employees>
    </x-ui.dashboard-layout>
</div>
@endsection
