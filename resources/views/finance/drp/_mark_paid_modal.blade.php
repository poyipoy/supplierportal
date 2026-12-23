@php
    $batchHash = $batch->getRouteKey();
@endphp
<dialog class="ui-native-dialog" id="markPaidModal-{{ $batchHash }}" aria-labelledby="markPaidModalTitle-{{ $batchHash }}" closedby="any"
     x-data="{
         hasAdjustment: false,
         adjustments: {},
         updateItem(id, expected, actualVal) {
             const actual = parseFloat(actualVal) || 0;
             const diff = Math.round((actual - expected) * 100) / 100;
             this.adjustments[id] = { expected, actual, diff };
         },
         get totalOverpayment() {
             if (!this.hasAdjustment) return 0;
             let total = 0;
             for (const key in this.adjustments) {
                 if (this.adjustments[key] && this.adjustments[key].diff > 0.009) {
                     total += this.adjustments[key].diff;
                 }
             }
             return Math.round(total * 100) / 100;
         },
         get overpaidCount() {
             if (!this.hasAdjustment) return 0;
             let count = 0;
             for (const key in this.adjustments) {
                 if (this.adjustments[key] && this.adjustments[key].diff > 0.009) count++;
             }
             return count;
         }
     }">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable {{ $batch->batch_type === \App\Models\PaymentBatch::TYPE_SUPPLIER ? 'modal-lg' : '' }}">
        <form method="POST" action="{{ route('finance.drp.paid.mark-paid', $batch) }}">
            @csrf
            <div class="modal-content">
                <div class="modal-header">
                    <h5 id="markPaidModalTitle-{{ $batchHash }}" class="modal-title tw:text-ui-lg tw:font-bold tw:text-on-surface tw:flex tw:items-center tw:gap-2">
                        <x-ui.icon name="badge-check" size="sm" class="tw:text-success" />
                        <span>{{ __('finance.drp_ui.mark_paid_title', ['number' => $batch->batch_number]) }}</span>
                    </h5>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                </div>
                <div class="modal-body tw:space-y-2.5">
                    <div class="tw:rounded-lg tw:bg-surface-container tw:p-2.5 tw:text-ui-xs tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-2">
                        <div class="tw:flex tw:flex-col tw:gap-0.5">
                            <span class="tw:text-on-surface-variant">{{ __('finance.drp.batch_type') }}</span>
                            <span class="tw:font-semibold tw:text-on-surface">{{ __('finance.closure.batch_type_'.strtolower($batch->batch_type)) }}</span>
                        </div>
                        <div class="tw:flex tw:flex-col tw:gap-0.5">
                            <span class="tw:text-on-surface-variant">{{ rtrim((string) __('finance.drp_ui.account_count_label'), ': ') }}</span>
                            <span class="tw:font-semibold tw:text-on-surface">{{ trans_choice('finance.drp_ui.account_count', $batch->groups_count) }}</span>
                        </div>
                        <div class="tw:flex tw:flex-col tw:gap-0.5 tw:sm:text-end">
                            <span class="tw:text-on-surface-variant">{{ __('finance.drp.total_net') }}</span>
                            <span class="tw:font-bold ui-tabular-nums tw:text-on-surface">
                                Rp {{ $regionalFormatter->money($batch->total_net_amount, 0) }}
                            </span>
                        </div>
                        @if($batch->status === \App\Models\PaymentBatch::STATUS_PARTIALLY_PAID)
                            <div class="tw:sm:col-span-3 tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-2 tw:border-t tw:border-outline-variant tw:pt-2">
                                <div class="tw:flex tw:justify-between">
                                    <span class="tw:text-on-surface-variant">{{ __('local_invoice.labels.paid') }}:</span>
                                    <span class="tw:font-bold ui-tabular-nums tw:text-success">
                                        Rp {{ $regionalFormatter->money($batch->actual_paid_amount, 0) }}
                                    </span>
                                </div>
                                <div class="tw:flex tw:justify-between">
                                    <span class="tw:text-warning-container-foreground tw:font-semibold">{{ __('local_invoice.labels.remaining') }}:</span>
                                    <span class="tw:font-bold ui-tabular-nums tw:text-warning-container-foreground">
                                        Rp {{ $regionalFormatter->money($batch->remaining_amount, 0) }}
                                    </span>
                                </div>
                            </div>
                        @endif
                    </div>

                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('finance.drp_ui.confirm_payment_help') }}
                    </p>

                    <div class="tw:space-y-2.5">
                        <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:gap-3 tw:items-start">
                            <div>
                                <x-ui.date-picker
                                    id="transfer_date_{{ $batchHash }}"
                                    name="transfer_date"
                                    :value="\App\Support\BusinessTime::today()->toDateString()"
                                    :label="__('finance.payment.bank_date')"
                                    size="sm"
                                    required="true"
                                />
                            </div>

                            <div class="tw:grid tw:gap-1.5">
                                <label for="transfer_reference_{{ $batchHash }}" class="ui-label tw:mb-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('finance.drp_ui.reference_optional_label') }}
                                </label>
                                <input
                                    id="transfer_reference_{{ $batchHash }}"
                                    type="text"
                                    name="transfer_reference"
                                    class="ui-input ui-input--sm"
                                    placeholder="{{ __('finance.drp_ui.reference_example') }}"
                                    maxlength="100"
                                >
                            </div>
                        </div>

                        <div class="tw:grid tw:gap-1.5">
                            <label for="payment_notes_{{ $batchHash }}" class="ui-label tw:mb-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('finance.payment.settlement_notes') }}
                            </label>
                            <textarea
                                id="payment_notes_{{ $batchHash }}"
                                name="payment_notes"
                                class="ui-textarea"
                                rows="2"
                                placeholder="{{ __('finance.drp_ui.notes_example') }}"
                                maxlength="1000"
                            ></textarea>
                        </div>

                        @if($batch->batch_type === \App\Models\PaymentBatch::TYPE_SUPPLIER)
                            <div class="tw:pt-3 tw:border-t tw:border-outline-variant">
                                <div class="ui-check-group tw:mb-2">
                                    <input class="ui-check"
                                           type="checkbox"
                                           id="has_adjustment_{{ $batchHash }}"
                                           x-model="hasAdjustment"
                                    >
                                    <label class="ui-check-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="has_adjustment_{{ $batchHash }}">
                                        {{ __('finance.payment.actual_adjustment') }}
                                    </label>
                                </div>

                                <div x-show="hasAdjustment"
                                     x-transition
                                     x-cloak
                                     class="tw:space-y-3 tw:bg-surface-container/50 tw:p-3 tw:rounded-lg tw:border tw:border-outline-variant">
                                    <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0">
                                        {{ __('finance.drp_ui.adjustment_help') }}
                                    </p>

                                    <template x-if="hasAdjustment && totalOverpayment > 0.009">
                                        <div class="tw:rounded-lg tw:border tw:border-warning-container-foreground/35 tw:bg-warning-container/40 tw:p-3 tw:text-ui-xs">
                                            <div class="tw:flex tw:items-center tw:gap-2 tw:text-warning-container-foreground tw:font-bold">
                                                <x-ui.icon name="alert-circle" size="sm" />
                                                <span>{{ __('finance.drp_ui.overpayment_warning') }}</span>
                                            </div>
                                            <div class="tw:mt-1 tw:text-on-surface">
                                                <span x-text="{{ json_encode(__('finance.drp_ui.overpayment_summary'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}.replace(':amount', () => totalOverpayment.toLocaleString('id-ID')).replace(':count', () => String(overpaidCount))"></span>
                                            </div>
                                            <p class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1 tw:mb-0">
                                                {{ __('finance.drp_ui.overpayment_notice') }}
                                            </p>
                                        </div>
                                    </template>

                                    <div class="tw:space-y-2.5">
                                        @php $hasActiveItem = false; @endphp
                                        @foreach($batch->groups as $group)
                                            @foreach($group->items as $item)
                                                @if($item->status === \App\Models\PaymentItem::STATUS_ACTIVE)
                                                    @php
                                                        $hasActiveItem = true;
                                                        $voucher = $item->localInvoiceVoucher;
                                                        $payment = $item->localInvoicePayment;
                                                        $expectedAmount = (float) ($voucher ? $voucher->amount : ($item->amount ?? 0));
                                                        $alreadyPaid = $payment ? (float) $payment->actual_paid_total : 0.0;
                                                        $itemRemaining = $payment ? max(0.0, (float) $payment->expected_amount - $alreadyPaid) : $expectedAmount;
                                                        $isCorrectionRequired = $payment && $payment->status === \App\Models\LocalInvoicePayment::STATUS_CORRECTION_REQUIRED;
                                                        $isAlreadyFinal = $payment && $payment->status === \App\Models\LocalInvoicePayment::STATUS_FINALIZED;
                                                        $defaultPayAmount = $isCorrectionRequired ? $itemRemaining : $expectedAmount;
                                                    @endphp
                                                    @if($isAlreadyFinal)
                                                        <div class="tw:bg-surface tw:p-2.5 tw:rounded-sm tw:border tw:border-outline-variant tw:opacity-80">
                                                            <div class="tw:flex tw:justify-between tw:items-center">
                                                                <div>
                                                                    <span class="tw:font-semibold tw:text-ui-xs tw:text-on-surface">{{ $group->payee_name }}</span>
                                                                    <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">
                                                                        {{ __('finance.drp_ui.invoice_reference', ['invoice' => $item->payable?->invoice_number ?? $item->item_reference, 'po' => $item->payable?->po_number ?? '-']) }}
                                                                    </span>
                                                                </div>
                                                                <div class="tw:text-end">
                                                                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-full tw:text-ui-xs tw:font-semibold tw:bg-success/10 tw:text-success">
                                                                        <x-ui.icon name="check-circle" size="sm" /> {{ __('finance.drp_ui.settled_amount', ['amount' => $regionalFormatter->money($alreadyPaid, 0)]) }}
                                                                    </span>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    @else
                                                        <div class="tw:bg-surface tw:p-2.5 tw:rounded-sm tw:border tw:border-outline-variant"
                                                             x-data="{
                                                                 expected: {{ (float) $defaultPayAmount }},
                                                                 actual: '{{ (float) $defaultPayAmount }}',
                                                                 get diff() {
                                                                     return Math.round(((parseFloat(this.actual) || 0) - this.expected) * 100) / 100;
                                                                 },
                                                                 init() {
                                                                     updateItem('{{ $item->id }}', this.expected, this.actual);
                                                                     this.$watch('actual', val => updateItem('{{ $item->id }}', this.expected, val));
                                                                 }
                                                             }">
                                                            <div class="tw:flex tw:justify-between tw:items-start tw:mb-1.5">
                                                                <div>
                                                                    <div class="tw:flex tw:items-center tw:gap-1.5">
                                                                        <span class="tw:font-semibold tw:text-ui-xs tw:text-on-surface">{{ $group->payee_name }}</span>
                                                                        @if($isCorrectionRequired)
                                                                            <span class="tw:inline-flex tw:items-center tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning/10 tw:text-warning-container-foreground">
                                                                                {{ __('finance.drp_ui.underpaid') }}
                                                                            </span>
                                                                        @endif
                                                                    </div>
                                                                    <span class="tw:text-ui-xs tw:text-on-surface-variant tw:block">
                                                                        {{ __('finance.drp_ui.invoice_reference', ['invoice' => $item->payable?->invoice_number ?? $item->item_reference, 'po' => $item->payable?->po_number ?? '-']) }}
                                                                    </span>
                                                                </div>
                                                                <div class="tw:text-end">
                                                                    @if($isCorrectionRequired)
                                                                        <div class="tw:text-ui-xs tw:text-on-surface-variant">
                                                                            {{ __('common.labels_review.voucher_label') }} <span class="ui-tabular-nums tw:font-semibold tw:text-on-surface">Rp {{ $regionalFormatter->money($expectedAmount, 0) }}</span>
                                                                        </div>
                                                                        <div class="tw:text-ui-xs ui-tabular-nums">
                                                                            <span class="tw:text-success tw:font-semibold">{{ __('finance.paid_ui.paid_amount', ['amount' => $regionalFormatter->money($alreadyPaid, 0)]) }}</span>
                                                                            <span class="tw:text-on-surface-variant">·</span>
                                                                            <span class="tw:text-warning-container-foreground tw:font-bold">{{ __('finance.paid_ui.remaining', ['amount' => $regionalFormatter->money($itemRemaining, 0)]) }}</span>
                                                                        </div>
                                                                    @else
                                                                        <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('common.labels_review.voucher_label') }}</span>
                                                                        @if($voucher)
                                                                            <span class="ui-tabular-nums tw:text-ui-xs tw:font-bold tw:text-primary">
                                                                                Rp {{ $regionalFormatter->money($expectedAmount, 0) }}
                                                                            </span>
                                                                        @else
                                                                            <span class="ui-tabular-nums tw:text-ui-xs tw:font-bold tw:text-warning" title="{{ __('finance.voucher.no_voucher') }}">
                                                                                {{ __('finance.drp_ui.estimated_amount', ['amount' => $regionalFormatter->money($expectedAmount, 0)]) }}
                                                                            </span>
                                                                        @endif
                                                                    @endif
                                                                </div>
                                                            </div>

                                                            <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:gap-2 tw:items-end">
                                                                <div>
                                                                    <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1">
                                                                        {{ $isCorrectionRequired ? __('finance.drp_ui.remaining_transfer') : __('finance.drp_ui.actual_transfer') }}
                                                                    </label>
                                                                    <input
                                                                        type="number"
                                                                        step="0.01"
                                                                        min="0.01"
                                                                        name="custom_amounts[{{ $item->id }}]"
                                                                        x-model="actual"
                                                                        class="ui-input ui-input--sm ui-tabular-nums"
                                                                        :disabled="!hasAdjustment"
                                                                        :required="hasAdjustment"
                                                                    >
                                                                </div>
                                                                <div>
                                                                    <template x-if="diff > 0.009">
                                                                        <div class="tw:text-ui-xs tw:font-semibold tw:text-primary tw:py-1">
                                                                            <x-ui.icon name="arrow-up-right" size="sm" /> <span x-text="{{ json_encode(__('finance.drp_ui.overpayment_diff'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}.replace(':amount', () => Math.abs(diff).toLocaleString('id-ID'))"></span>
                                                                        </div>
                                                                    </template>
                                                                    <template x-if="diff < -0.009">
                                                                        <div>
                                                                            <div class="tw:text-ui-xs tw:font-semibold tw:text-warning tw:py-1">
                                                                                <x-ui.icon name="arrow-down-right" size="sm" /> <span x-text="{{ json_encode(__('finance.drp_ui.underpayment_diff'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) }}.replace(':amount', () => Math.abs(diff).toLocaleString('id-ID'))"></span>
                                                                            </div>
                                                                            <input
                                                                                type="text"
                                                                                name="correction_reasons[{{ $item->id }}]"
                                                                                placeholder="{{ __('finance.payment.underpayment_reason') }}"
                                                                                class="ui-input ui-input--sm tw:text-ui-xs tw:mt-1"
                                                                                :disabled="!hasAdjustment"
                                                                            >
                                                                        </div>
                                                                    </template>
                                                                    <template x-if="Math.abs(diff) <= 0.009">
                                                                        <div class="tw:text-ui-xs tw:text-success tw:py-1">
                                                                            <x-ui.icon name="check" size="sm" /> {{ __($isCorrectionRequired ? 'finance.closure.remaining_settlement' : 'finance.closure.matches_voucher') }}
                                                                        </div>
                                                                    </template>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    @endif
                                                @endif
                                            @endforeach
                                        @endforeach

                                        @if(! $hasActiveItem)
                                            <div class="tw:p-2 tw:rounded-sm tw:bg-surface tw:border tw:border-outline-variant tw:text-ui-xs tw:text-on-surface-variant tw:text-center">
                                                {{ __('finance.drp.empty_items') }}
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('local_invoice.actions.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">
                        <x-ui.icon name="badge-check" size="sm" />
                        <span>{{ __('local_invoice.interaction.confirm') }}</span>
                    </x-ui.button>
                </div>
            </div>
        </form>
    </div>
</dialog>
