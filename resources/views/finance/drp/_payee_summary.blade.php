{{--
    One payee group of a DRP batch, compact: who is paid, into which account and how much. The rest
    (voucher date, amount in words, transfer evidence) sits behind a native disclosure so the line grid
    stays on screen. Shared by the finance and purchasing batch pages. Expects $group and $voucherService.
--}}
<div class="tw:grid tw:min-w-0 tw:gap-1">
    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
        <h3 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $group->payee_name }}</h3>
        <x-ui.status-chip :tone="\App\Support\StatusHelper::localFinanceTone($group->status)" size="sm">
            {{ \App\Support\StatusHelper::localFinanceLabel($group->status) }}
        </x-ui.status-chip>
    </div>

    <dl class="tw:m-0 tw:flex tw:flex-wrap tw:gap-x-6 tw:gap-y-1 tw:text-ui-sm">
        <div class="tw:flex tw:gap-1.5">
            <dt class="tw:text-on-surface-variant">{{ __('finance.drp_record.bank') }}:</dt>
            <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $group->bank_name }} <span class="ui-tabular-nums">{{ $group->account_number }}</span></dd>
        </div>
        <div class="tw:flex tw:gap-1.5">
            <dt class="tw:text-on-surface-variant">{{ __('finance.drp_record.account_holder') }}:</dt>
            <dd class="tw:m-0 tw:font-semibold tw:text-on-surface">{{ $group->account_holder_name }}</dd>
        </div>
        @if($group->voucher_number)
            <div class="tw:flex tw:gap-1.5">
                <dt class="tw:text-on-surface-variant">{{ __('common.labels_review.voucher') }}:</dt>
                <dd class="tw:m-0 tw:font-semibold tw:text-on-surface ui-tabular-nums">{{ $group->voucher_number }}</dd>
            </div>
        @endif
        <div class="tw:flex tw:gap-1.5">
            <dt class="tw:text-on-surface-variant">{{ __('finance.drp_surface.net_transfer') }}:</dt>
            <dd class="tw:m-0 tw:font-bold tw:text-primary ui-tabular-nums">Rp {{ $regionalFormatter->money($group->net_payment_amount, 0) }}</dd>
        </div>
        <div class="tw:flex tw:gap-1.5">
            <dt class="tw:text-on-surface-variant">{{ __('finance.drp_record.bank_fee') }}:</dt>
            <dd class="tw:m-0 tw:font-semibold tw:text-on-surface ui-tabular-nums">Rp {{ $regionalFormatter->money($group->bank_fee, 0) }}</dd>
        </div>
    </dl>

    <details class="tw:text-ui-sm">
        <summary class="ui-focus-ring tw:w-fit tw:min-h-6 tw:cursor-pointer tw:rounded-ui-sm tw:font-semibold tw:text-primary">
            {{ __('finance.drp_record.transfer_details') }}<span class="tw:sr-only"> · {{ $group->payee_name }}</span>
        </summary>
        <dl class="tw:m-0 tw:mt-1 tw:flex tw:flex-wrap tw:gap-x-6 tw:gap-y-1">
            <div class="tw:text-on-surface">
                <dt class="tw:sr-only">{{ __('finance.drp_record.amount_in_words') }}</dt>
                <dd class="tw:m-0 tw:italic">{{ __('finance.drp_ui.amount_words', ['words' => $voucherService->terbilang($group->net_payment_amount)]) }}</dd>
            </div>
            @if($group->voucher_number && $group->voucher_date)
                <div class="tw:flex tw:gap-1.5">
                    <dt class="tw:text-on-surface-variant">{{ __('finance.drp_record.voucher_date') }}:</dt>
                    <dd class="tw:m-0 tw:font-semibold tw:text-on-surface ui-tabular-nums">{{ $regionalFormatter->date($group->voucher_date, 'human') }}</dd>
                </div>
            @endif
            @if($group->status === 'PAID')
                @if(filled($group->transfer_reference))
                    <div class="tw:flex tw:gap-1.5">
                        <dt class="tw:text-on-surface-variant">{{ __('finance.drp_surface.transfer_reference') }}:</dt>
                        <dd class="tw:m-0 tw:font-semibold tw:text-on-surface ui-tabular-nums">{{ $group->transfer_reference }}</dd>
                    </div>
                @endif
                @if($group->transfer_date)
                    <div class="tw:flex tw:gap-1.5">
                        <dt class="tw:text-on-surface-variant">{{ __('common.final_copy.transfer_date') }}:</dt>
                        <dd class="tw:m-0 tw:font-semibold tw:text-on-surface ui-tabular-nums">{{ $regionalFormatter->date($group->transfer_date, 'human') }}</dd>
                    </div>
                @endif
                @if($group->payment_notes)
                    <div class="tw:flex tw:w-full tw:gap-1.5">
                        <dt class="tw:text-on-surface-variant">{{ __('common.record_workspace.notes') }}:</dt>
                        <dd class="tw:m-0 tw:whitespace-pre-line tw:text-on-surface">{{ $group->payment_notes }}</dd>
                    </div>
                @endif
            @endif
        </dl>
    </details>
</div>
