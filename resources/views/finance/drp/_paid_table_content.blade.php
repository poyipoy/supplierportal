{{-- Finance DRP Paid — Table content partial (rendered standalone for AJAX, @included in paid.blade.php for SSR) --}}
<x-ui.data-table
    :title="__('finance.drp.paid_monitor')"
    :description="trans_choice('finance.closure.batch_export_count', $batches->total())"
>
    <x-slot:toolbar>
        <x-ui.button
            type="button"
            variant="primary"
            size="sm"
            id="btnExportTransferPaid"
            disabled
            :title="__('finance.drp_surface.choose_supplier_batch')"
        >
            <x-ui.icon name="download" size="sm" />
            <span>{{ __('exports.actions.transfer') }}</span>
            <span id="exportTransferCountPaid" class="tw:hidden tw:ml-1.5 tw:inline-flex tw:items-center tw:justify-center tw:rounded-full tw:bg-primary-foreground/15 tw:text-primary-foreground tw:text-ui-xs tw:font-bold tw:px-1.5 tw:py-0.5"></span>
        </x-ui.button>
    </x-slot:toolbar>
    <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
            <thead>
                <tr>
                    <th scope="col" style="width: 40px;">
                        <input type="checkbox" class="ui-check" id="selectAllBatchesPaid" title="{{ __('finance.drp_surface.all_supplier_batches') }}">
                    </th>
                    <th scope="col" class="tw:whitespace-nowrap">{{ __('finance.drp_surface.batch_number') }}</th>
                    <th scope="col" class="tw:whitespace-nowrap">{{ __('common.labels_review.type_date') }}</th>
                    <th scope="col" class="tw:text-center tw:whitespace-nowrap">{{ __('finance.drp.group_items') }}</th>
                    <th scope="col" class="tw:text-end tw:whitespace-nowrap">{{ __('local_invoice.labels.total_amount') }}</th>
                    <th scope="col" class="tw:text-end tw:whitespace-nowrap">{{ __('common.final_copy.net_payment_rp') }}</th>
                    <th scope="col" class="tw:text-center tw:whitespace-nowrap">{{ __('local_invoice.labels.status') }}</th>
                    <th scope="col" class="tw:whitespace-nowrap">{{ __('local_invoice.labels.payment_info') }}</th>
                    <th scope="col" class="tw:text-end tw:whitespace-nowrap">{{ __('common.table.action') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($batches as $batch)
                    <tr>
                        <td>
                            @if(in_array($batch->batch_type, \App\Services\Payment\PaymentTransferGuard::ELIGIBLE_BATCH_TYPES, true) && in_array($batch->status, \App\Services\Payment\PaymentTransferGuard::ELIGIBLE_STATUSES, true))
                                <input type="checkbox" class="ui-check batch-checkbox-paid" value="{{ $batch->hash }}" data-batch-number="{{ $batch->batch_number }}" aria-label="{{ __('finance.drp_surface.select_batch_export', ['number' => $batch->batch_number]) }}">
                            @elseif(in_array($batch->batch_type, \App\Services\Payment\PaymentTransferGuard::ELIGIBLE_BATCH_TYPES, true) && $batch->status === \App\Models\PaymentBatch::STATUS_DRAFT)
                                <input type="checkbox" class="ui-check tw:opacity-40 tw:cursor-not-allowed" disabled title="{{ __('finance.paid_ui.finalize_required') }}" aria-label="{{ __('finance.drp_surface.finalize_before_export', ['number' => $batch->batch_number]) }}">
                            @endif
                        </td>
                        <td>
                            <a href="{{ route('finance.drp.show', $batch) }}" class="ui-tabular-nums tw:font-semibold tw:text-primary tw:hover:text-primary tw:no-underline tw:hover:underline tw:whitespace-nowrap">
                                {{ $batch->batch_number }}
                            </a>
                        </td>
                        <td>
                            <div class="tw:flex tw:items-center tw:gap-1.5 tw:whitespace-nowrap">
                                <span class="tw:inline-flex tw:items-center tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold {{ $batch->batch_type === 'SUPPLIER' ? 'tw:bg-primary/10 tw:text-primary' : 'tw:bg-secondary/10 tw:text-secondary' }}">
                                    {{ __('finance.closure.batch_type_'.strtolower($batch->batch_type)) }}
                                </span>
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ $regionalFormatter->date($batch->created_at, 'human') }}</span>
                            </div>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5 tw:truncate tw:max-w-[170px]" data-ui-tooltip="{{ $batch->creator?->name ?? __('ga.detail.system') }}" data-ui-tooltip-when="overflow">
                                {{ __('ga.detail.actor', ['name' => $batch->creator?->name ?? __('ga.detail.system')]) }}
                            </div>
                        </td>
                        <td class="tw:text-center tw:whitespace-nowrap">
                            <span class="tw:font-semibold ui-tabular-nums">{{ $batch->groups_count }}</span>
                            <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.paid_ui.accounts') }}</span>
                        </td>
                        <td class="tw:text-end ui-tabular-nums tw:whitespace-nowrap">
                            Rp {{ $regionalFormatter->money($batch->total_subtotal, 0) }}
                        </td>
                        <td class="tw:text-end ui-tabular-nums tw:whitespace-nowrap">
                            <div class="tw:font-bold tw:text-on-surface">
                                Rp {{ $regionalFormatter->money($batch->total_net_amount, 0) }}
                            </div>
                            @if($batch->hasOverpayment())
                                <div class="tw:text-ui-xs tw:text-warning-container-foreground tw:font-semibold tw:mt-0.5" title="{{ __('finance.drp_surface.exceeds_net') }}">
                                    {{ __('finance.paid_ui.transferred', ['amount' => $regionalFormatter->money($batch->actual_transferred_amount, 0)]) }}
                                </div>
                            @endif
                            @if($batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID)
                                <div class="tw:text-ui-xs tw:text-warning-container-foreground tw:font-semibold tw:mt-0.5" title="{{ __('finance.drp_surface.remaining_unpaid') }}">
                                    {{ __('finance.paid_ui.remaining', ['amount' => $regionalFormatter->money($batch->remaining_amount, 0)]) }}
                                </div>
                            @endif
                        </td>
                        <td class="tw:text-center tw:whitespace-nowrap">
                            <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)">
                                {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                            </x-ui.status-chip>
                        </td>
                        <td>
                            @if($batch->status === \App\Models\PaymentBatch::STATUS_PAID)
                                @php
                                    $sampleGroup = $batch->groups->firstWhere('status', 'PAID');
                                @endphp
                                <div class="tw:text-ui-xs tw:text-success tw:font-semibold tw:flex tw:items-center tw:gap-1 tw:whitespace-nowrap">
                                    <x-ui.icon name="check-circle" size="sm" />
                                    <span>{{ __('finance.paid_ui.paid_date', ['date' => $regionalFormatter->date($batch->paid_at, 'human') ?? '-']) }}</span>
                                </div>
                                @if($sampleGroup?->transfer_reference)
                                    <div class="tw:text-ui-xs ui-tabular-nums tw:text-on-surface-variant tw:truncate tw:max-w-[200px]" data-ui-tooltip="{{ $sampleGroup->transfer_reference }}" data-ui-tooltip-when="overflow">
                                        {{ __('finance.drp_ui.transfer_reference_short', ['reference' => $sampleGroup->transfer_reference]) }}
                                    </div>
                                @endif
                                @if($batch->hasOverpayment())
                                    @if($batch->hasOpenOverpayment())
                                        <a href="{{ route('finance.overpayments.index', ['q' => $batch->batch_number]) }}"
                                           class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground tw:mt-1 tw:no-underline tw:hover:underline ui-tabular-nums tw:whitespace-nowrap"
                                           title="{{ __('finance.drp_surface.open_refund') }}">
                                            <x-ui.icon name="alert-circle" size="xs" />
                                            <span>{{ __('finance.paid_ui.overpayment', ['amount' => $regionalFormatter->money($batch->total_overpayment_amount, 0)]) }}</span>
                                        </a>
                                    @else
                                        <a href="{{ route('finance.overpayments.index', ['q' => $batch->batch_number]) }}"
                                           class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-success-container tw:text-success-container-foreground tw:mt-1 tw:no-underline tw:hover:underline ui-tabular-nums tw:whitespace-nowrap"
                                           title="{{ __('finance.drp_surface.refund_history') }}">
                                            <x-ui.icon name="check-circle" size="xs" />
                                            <span>{{ __('finance.paid_ui.overpayment_settled', ['amount' => $regionalFormatter->money($batch->total_overpayment_amount, 0)]) }}</span>
                                        </a>
                                    @endif
                                @endif
                            @elseif($batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID)
                                <div class="tw:flex tw:flex-col tw:gap-0.5">
                                    <span class="tw:text-ui-xs tw:text-primary tw:font-semibold">{{ __('finance.paid_ui.partial') }}</span>
                                    <div class="tw:text-ui-xs ui-tabular-nums tw:text-on-surface-variant tw:whitespace-nowrap">
                                        <span class="tw:text-success tw:font-semibold">{{ __('finance.paid_ui.paid_amount', ['amount' => $regionalFormatter->money($batch->actual_paid_amount, 0)]) }}</span>
                                        <span class="tw:text-on-surface-variant">·</span>
                                        <span class="tw:text-warning-container-foreground tw:font-bold">{{ __('finance.paid_ui.remaining', ['amount' => $regionalFormatter->money($batch->remaining_amount, 0)]) }}</span>
                                    </div>
                                    @if($batch->hasOverpayment())
                                        @if($batch->hasOpenOverpayment())
                                            <a href="{{ route('finance.overpayments.index', ['q' => $batch->batch_number]) }}"
                                               class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground tw:mt-0.5 tw:no-underline tw:hover:underline ui-tabular-nums tw:whitespace-nowrap"
                                               title="{{ __('finance.drp_surface.open_refund') }}">
                                               <x-ui.icon name="alert-circle" size="xs" />
                                               <span>{{ __('finance.paid_ui.overpayment', ['amount' => $regionalFormatter->money($batch->total_overpayment_amount, 0)]) }}</span>
                                            </a>
                                        @else
                                            <a href="{{ route('finance.overpayments.index', ['q' => $batch->batch_number]) }}"
                                               class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-success-container tw:text-success-container-foreground tw:mt-0.5 tw:no-underline tw:hover:underline ui-tabular-nums tw:whitespace-nowrap"
                                               title="{{ __('finance.drp_surface.refund_history') }}">
                                               <x-ui.icon name="check-circle" size="xs" />
                                               <span>{{ __('finance.paid_ui.overpayment_settled', ['amount' => $regionalFormatter->money($batch->total_overpayment_amount, 0)]) }}</span>
                                            </a>
                                        @endif
                                    @endif
                                    @if($batch->hasUnvoucheredSupplierItems())
                                        <span class="tw:text-ui-xs tw:text-warning-container-foreground tw:font-semibold tw:flex tw:items-center tw:gap-1 tw:mt-0.5 tw:whitespace-nowrap">
                                            <x-ui.icon name="alert-triangle" size="sm" />
                                            <span>{{ __('finance.voucher.pending') }}</span>
                                        </span>
                                    @endif
                                </div>
                            @elseif($batch->status === \App\Models\PaymentBatch::STATUS_FINALIZED)
                                @if($batch->hasUnvoucheredSupplierItems())
                                    <div class="tw:flex tw:flex-col tw:gap-0.5">
                                        <span class="tw:text-ui-xs tw:text-warning-container-foreground tw:font-semibold tw:flex tw:items-center tw:gap-1 tw:whitespace-nowrap">
                                            <x-ui.icon name="alert-triangle" size="sm" />
                                            <span>{{ __('finance.voucher.incomplete') }}</span>
                                        </span>
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.paid_ui.generate_detail') }}</span>
                                    </div>
                                @else
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold">{{ __('finance.paid_ui.ready') }}</span>
                                @endif
                            @elseif($batch->status === \App\Models\PaymentBatch::STATUS_CANCELLED)
                                <span class="tw:text-ui-xs tw:text-error tw:font-semibold">{{ __('local_invoice.labels.cancelled') }}</span>
                            @elseif($batch->status === \App\Models\PaymentBatch::STATUS_DRAFT)
                                <span class="tw:text-ui-xs tw:text-warning-container-foreground tw:font-semibold">{{ __('finance.paid_ui.finalize_required') }}</span>
                            @else
                                <span class="tw:text-ui-xs tw:text-on-surface-variant tw:font-semibold">-</span>
                            @endif
                        </td>
                        <td class="tw:text-end">
                            <div class="tw:inline-flex tw:items-center tw:gap-1.5 tw:whitespace-nowrap">
                                <x-ui.row-action
                                    :href="route('finance.drp.show', $batch)"
                                    :context="$batch->batch_number"
                                />

                                @if(in_array($batch->status, [\App\Models\PaymentBatch::STATUS_FINALIZED, \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID]))
                                    @php
                                        $unvoucheredCount = $batch->unvoucheredSupplierItemsCount();
                                    @endphp

                                    @if($unvoucheredCount > 0)
                                        <span class="tw:inline-block" tabindex="0" data-ui-tooltip="{{ __('finance.paid_ui.missing_vouchers', ['count' => $unvoucheredCount]) }}">
                                            <x-ui.button
                                                type="button"
                                                size="sm"
                                                variant="secondary"
                                                disabled
                                                class="tw:opacity-50 tw:cursor-not-allowed"
                                            >
                                                <x-ui.icon name="badge-check" size="sm" />
                                                <span>{{ __('finance.payment.mark_paid') }}</span>
                                            </x-ui.button>
                                        </span>
                                    @else
                                        <x-ui.button
                                            type="button"
                                            size="sm"
                                            variant="primary"
                                            data-ui-modal-open="#markPaidModal-{{ $batch->id }}"
                                        >
                                            <x-ui.icon name="badge-check" size="sm" />
                                            <span>{{ __('finance.payment.mark_paid') }}</span>
                                        </x-ui.button>
                                    @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="tw:text-center tw:py-8 tw:text-on-surface-variant tw:text-ui-sm">
                            {{ __('finance.drp.empty_filtered') }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>

    @if($batches->hasPages())
        <x-slot:pagination>
            {{ $batches->links() }}
        </x-slot:pagination>
    @endif
</x-ui.data-table>
