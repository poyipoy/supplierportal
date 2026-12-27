@extends('layouts.app')
@section('title', __('accounting.overview.title').' - '.__('navigation.roles.accounting'))
@section('page-title', __('accounting.overview.title'))

@section('content')
@php
    $count = static fn (int $value): string => $regionalFormatter->number((string) $value, 'plain');
    $totalInvoices = (int) $counts->sum();
    $scheduledTotal = (int) (($counts['READY_TO_PAY'] ?? 0) + ($counts['APPROVED'] ?? 0) + ($counts['PAYMENT_SCHEDULED'] ?? 0));
    $waitingPhysical = (int) ($counts['WAITING_PHYSICAL_DOCUMENT'] ?? 0);
    $needRevision = (int) ($counts['NEED_REVISION'] ?? 0);
@endphp

<div @class(['tw:grid', 'tw:gap-5' => ! \App\Support\Ui\Surface::flush()])>
    <x-ui.infor-session-bar
        :title="__('local_invoice.dashboard.page_heading')"
        :description="__('dashboard.infor.accounting.description')"
        :eyebrow="__('accounting.overview.audience')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('accounting.payment-schedule')" variant="outline" size="sm">
                <x-ui.icon name="calendar-clock" size="sm" />
                <span>{{ __('local_invoice.labels.payment_date') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('accounting.physical-verification')" variant="outline" size="sm">
                <x-ui.icon name="file-check" size="sm" />
                <span>{{ __('accounting.titles.physical') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('accounting.invoices.index')" variant="primary" size="sm">
                <x-ui.icon name="list" size="sm" />
                <span>{{ __('local_invoice.list.title') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.infor-session-bar>

    <div class="ui-infor-figures">
        <x-ui.dashboard-layout audience="accounting">
            <x-slot:statuses>
                <div class="ui-infor-analytics-grid ui-infor-analytics-grid--two">
                    <x-ui.infor-figure-group
                        id="accountingQueueHeading"
                        :title="__('dashboard.infor.accounting.group_queue')"
                        :columns="3"
                    >
                        <x-ui.infor-figure-tile
                            :value="$count($waitingPhysical)"
                            :label="__('accounting.overview.waiting')"
                            :tone="$waitingPhysical > 0 ? 'warning' : 'neutral'"
                            :href="route('accounting.physical-verification')"
                        />
                        <x-ui.infor-figure-tile
                            :value="$count($needRevision)"
                            :label="__('status.local_invoice.need_revision')"
                            :tone="$needRevision > 0 ? 'error' : 'neutral'"
                            :href="route('accounting.invoices.index', ['status' => 'NEED_REVISION'])"
                        />
                        <x-ui.infor-figure-tile
                            :value="$count((int) $overdue)"
                            :label="__('accounting.overview.overdue')"
                            :primary="$overdue > 0"
                            :tone="$overdue > 0 ? 'error' : 'neutral'"
                            :href="route('accounting.payment-schedule', ['overdue' => 1])"
                        />
                    </x-ui.infor-figure-group>

                    <x-ui.infor-figure-group
                        id="accountingScheduleHeading"
                        :title="__('dashboard.infor.accounting.group_schedule')"
                        :columns="2"
                    >
                        <x-ui.infor-figure-tile
                            :value="$count($totalInvoices)"
                            :label="__('accounting.overview.total')"
                            tone="info"
                            :href="route('accounting.invoices.index')"
                        />
                        <x-ui.infor-figure-tile
                            :value="$count($scheduledTotal)"
                            :label="__('local_invoice.labels.ready_to_pay')"
                            tone="success"
                            :href="route('accounting.payment-schedule')"
                        />
                    </x-ui.infor-figure-group>
                </div>
            </x-slot:statuses>

            <x-slot:lifecycle>
                <div class="ui-infor-meta-strip" aria-label="{{ __('accounting.overview.lifecycle') }}">
                    <div class="tw:min-w-0">
                        <span class="ui-infor-meta-strip__val">{{ __('accounting.overview.lifecycle') }}</span>
                        <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ __('accounting.overview.lifecycle_help') }}</span>
                    </div>
                    <div class="ui-infor-meta-strip__items">
                        <span class="ui-infor-meta-strip__item ui-tabular-nums">
                            <span class="ui-infor-meta-strip__key">{{ __('local_invoice.labels.submitted') }}:</span>
                            <span class="ui-infor-meta-strip__val">{{ $count((int) ($counts['SUBMITTED'] ?? 0)) }}</span>
                        </span>
                        <span class="ui-infor-meta-strip__item ui-tabular-nums">
                            <span class="ui-infor-meta-strip__key">{{ __('status.local_invoice.under_review') }}:</span>
                            <span class="ui-infor-meta-strip__val">{{ $count((int) (($counts['UNDER_VERIFICATION'] ?? 0) + ($counts['UNDER_REVIEW'] ?? 0))) }}</span>
                        </span>
                        <span class="ui-infor-meta-strip__item ui-tabular-nums">
                            <span class="ui-infor-meta-strip__key">{{ __('local_invoice.payment_category.completed') }}:</span>
                            <span class="ui-infor-meta-strip__val">{{ $count((int) (($counts['PAID'] ?? 0) + ($counts['COMPLETED'] ?? 0))) }}</span>
                        </span>
                        <span class="ui-infor-meta-strip__item ui-tabular-nums">
                            <span class="ui-infor-meta-strip__key">{{ __('terms.rejected') }}:</span>
                            <span class="ui-infor-meta-strip__val">{{ $count((int) ($counts['REJECTED'] ?? 0)) }}</span>
                        </span>
                    </div>
                </div>
            </x-slot:lifecycle>

            <x-slot:invoices>
                <x-ui.data-table
                    :title="__('accounting.overview.recent')"
                    :description="__('accounting.overview.recent_help')"
                >
                    <x-slot:toolbar>
                        <x-ui.button :href="route('accounting.invoices.index')" variant="outline" size="sm">
                            <span>{{ __('local_invoice.dashboard.all') }}</span>
                            <x-ui.icon name="arrow-right" size="sm" />
                        </x-ui.button>
                    </x-slot:toolbar>

                    @include('local-invoices.table', ['portal' => 'accounting', 'payments' => false])
                </x-ui.data-table>
            </x-slot:invoices>
        </x-ui.dashboard-layout>
    </div>
</div>
@endsection
