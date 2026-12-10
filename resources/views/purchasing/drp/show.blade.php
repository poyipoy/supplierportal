@extends('layouts.app')
@section('title', __('finance.closure.batch_title', ['number' => $batch->batch_number, 'audience' => 'Purchasing']))
@section('page-title', __('finance.drp.payment_plan_detail'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('finance.closure.batch_heading', ['number' => $batch->batch_number])"
        :description="__('finance.closure.batch_description', ['type' => __('finance.closure.batch_type_'.strtolower($batch->batch_type)), 'date' => $regionalFormatter->timestamp($batch->created_at, 'datetime'), 'name' => $batch->creator?->name ?? __('common.final_copy.system')])"
        :eyebrow="__('finance.drp_surface.purchasing_audience')"
    >
        <x-slot:actions>
            <x-ui.button :href="\App\Support\PurchasingNavigation::backUrl($batch->batch_type === 'SUPPLIER' ? 'purchasing.drp.supplier' : 'purchasing.drp.ga')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.labels_review.back_list') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Batch Summary Cards --}}
    <div class="tw:grid tw:grid-cols-2 tw:sm:grid-cols-3 {{ $batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID ? 'tw:lg:grid-cols-6' : 'tw:md:grid-cols-4' }} tw:gap-4">
        <x-ui.card>
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.batch_status') }}</span>
            <div class="tw:mt-1">
                <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)">
                    {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                </x-ui.status-chip>
            </div>
        </x-ui.card>
        <x-ui.card>
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.total_gross') }}</span>
            <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-on-surface tw:block tw:mt-1">
                Rp {{ $regionalFormatter->money($batch->total_subtotal, 0) }}
            </span>
        </x-ui.card>
        <x-ui.card>
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.total_bank_fee') }}</span>
            <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-error tw:block tw:mt-1">
                Rp {{ $regionalFormatter->money($batch->total_bank_fee, 0) }}
            </span>
        </x-ui.card>
        <x-ui.card>
            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp.total_net') }}</span>
            <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-on-surface tw:block tw:mt-1">
                Rp {{ $regionalFormatter->money($batch->total_net_amount, 0) }}
            </span>
        </x-ui.card>
        @if($batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID)
            <x-ui.card>
                <span class="tw:text-ui-xs tw:text-success tw:font-semibold tw:block">{{ __('local_invoice.labels.paid') }}</span>
                <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-success tw:block tw:mt-1">
                    Rp {{ $regionalFormatter->money($batch->actual_paid_amount, 0) }}
                </span>
            </x-ui.card>
            <x-ui.card>
                <span class="tw:text-ui-xs tw:text-warning-container-foreground tw:font-semibold tw:block">{{ __('local_invoice.labels.remaining') }}</span>
                <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-warning-container-foreground tw:block tw:mt-1">
                    Rp {{ $regionalFormatter->money($batch->remaining_amount, 0) }}
                </span>
            </x-ui.card>
        @endif
    </div>

    {{-- Groups & Items --}}
    <div class="tw:space-y-6">
        @foreach($batch->groups as $groupIndex => $group)
            <x-ui.card>
                <div class="tw:flex tw:flex-col tw:md:flex-row tw:md:items-center tw:md:justify-between tw:gap-4 tw:border-b tw:border-outline-variant tw:pb-4 tw:mb-4">
                    <div>
                        <div class="tw:flex tw:items-center tw:gap-2.5">
                            <h3 class="tw:text-ui-base tw:font-bold tw:text-on-surface tw:m-0">
                                {{ $group->payee_name }}
                            </h3>
                            <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($group->status)">
                                {{ \App\Support\StatusHelper::localFinanceLabel($group->status) }}
                            </x-ui.status-chip>
                        </div>
                        <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block tw:mt-1">
                            {{ __('common.labels_review.account_label') }} <strong>{{ $group->bank_name }}</strong> — <strong class="ui-tabular-nums">{{ $group->account_number }}</strong> {{ __('finance.drp_surface.account_holder') }} <strong>{{ $group->account_holder_name }}</strong>
                        </span>
                        @if($group->voucher_number)
                            <span class="tw:text-ui-xs tw:text-primary tw:block tw:mt-0.5">
                                {{ __('common.labels_review.voucher_label') }} <strong>{{ $group->voucher_number }}</strong> ({{ __('local_invoice.labels.date') }}: {{ $regionalFormatter->date($group->voucher_date, 'human') }})
                            </span>
                        @endif
                    </div>

                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-4 tw:text-end">
                        <div>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('finance.drp_surface.net_transfer') }}</span>
                            <span class="ui-tabular-nums tw:font-bold tw:text-ui-base tw:text-primary">
                                Rp {{ $regionalFormatter->money($group->net_payment_amount, 0) }}
                            </span>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">{{ __('common.final_copy.bank_fee', ['amount' => $regionalFormatter->money($group->bank_fee, 0)]) }}</span>
                        </div>
                    </div>
                </div>

                {{-- Terbilang info --}}
                <div class="tw:bg-surface-container tw:p-2.5 tw:rounded-sm tw:text-ui-xs tw:text-on-surface tw:mb-4 tw:italic">
                    {{ __('finance.drp_ui.amount_words', ['words' => $voucherService->terbilang($group->net_payment_amount)]) }}
                </div>

                @if($group->status === 'PAID')
                    <div class="tw:bg-success/10 tw:border tw:border-success/20 tw:p-3 tw:rounded-sm tw:text-ui-xs tw:mb-4">
                        <strong class="tw:text-success">{{ __('finance.drp_surface.completed') }}</strong>
                        @if(filled($group->transfer_reference))
                            {{ __('finance.drp_surface.transfer_reference') }}<strong class="ui-tabular-nums">{{ $group->transfer_reference }}</strong> —
                        @endif
                        {{ __('common.final_copy.transfer_date') }} <strong>{{ $regionalFormatter->date($group->transfer_date, 'human') }}</strong>
                        @if($group->payment_notes)
                            <em>{{ __('finance.drp_ui.payment_note', ['notes' => $group->payment_notes]) }}</em>
                        @endif
                    </div>
                @endif

                {{-- Group Items Table --}}
                @php
                    $drpGroupLocal = \App\Support\Grid\FinanceDetailLocalGrids::purchasingDrpGroupItems($batch, $group->items, $regionalFormatter, request());
                @endphp
                <x-ui.ag-grid
                    id="purchasingDrpGroupGrid-{{ $group->id }}"
                    variant="detail"
                    mode="local"
                    :columns="$drpGroupLocal['columns']"
                    :initial-rows="$drpGroupLocal['rows']"
                    :local-total="$drpGroupLocal['total']"
                    :local-truncated="$drpGroupLocal['truncated']"
                    :aria-label="$group->payee_name"
                />
            </x-ui.card>
        @endforeach
    </div>
</div>
@endsection
