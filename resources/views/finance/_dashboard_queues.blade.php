{{-- Finance bottom worklist pane: fixed 3-tab operational queues under the horizontal splitter. --}}
@php
    $varianceCount = ($threeWayVarianceInvoices ?? collect())->count();
    $batchCount = ($recentBatches ?? collect())->count();
    $invoiceList = $recentInvoices ?? $invoices ?? collect();
    $defaultTab = $varianceCount > 0 ? 'financeQueueVariances' : 'financeQueueInvoices';
@endphp

<div class="ui-infor-queues">
    <x-ui.tab-list
        :label="__('dashboard.infor.finance.queues_label')"
        :active="$defaultTab"
        :tabs="[
            ['id' => 'financeQueueVariances', 'label' => __('dashboard.infor.finance.tab_variances'), 'icon' => 'alert-triangle', 'count' => $varianceCount, 'tone' => 'warning'],
            ['id' => 'financeQueueBatches', 'label' => __('dashboard.infor.finance.tab_batches'), 'icon' => 'wallet', 'count' => $batchCount],
            ['id' => 'financeQueueInvoices', 'label' => __('dashboard.infor.finance.tab_invoices'), 'icon' => 'receipt', 'count' => count($invoiceList)],
        ]"
    />

    <div class="tab-content">
        <div @class(['tab-pane ui-infor-queues__pane', 'active' => $defaultTab === 'financeQueueVariances']) id="financeQueueVariances" role="tabpanel" aria-labelledby="financeQueueVariances-tab" tabindex="0" @if($defaultTab !== 'financeQueueVariances') hidden @endif>
            <x-ui.data-table
                :title="__('dashboard.widgets.three_way_match_exceptions')"
                :description="__('local_invoice.three_way_match.queue_description')"
                :empty="($threeWayVarianceInvoices ?? collect())->isEmpty()"
            >
                <x-slot:emptyState>
                    <x-ui.empty-state
                        icon="check-circle"
                        :title="__('local_invoice.three_way_match.queue_empty_title')"
                        :description="__('local_invoice.three_way_match.queue_empty_description')"
                    />
                </x-slot:emptyState>

                <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('terms.invoice') }}</th>
                            <th scope="col">{{ __('purchasing.copy.supplier') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('local_invoice.three_way_match.expected_gr_dpp') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('local_invoice.three_way_match.submitted_dpp') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('local_invoice.three_way_match.dpp_variance') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($threeWayVarianceInvoices ?? [] as $varInv)
                            <tr>
                                <td class="ui-tabular-nums tw:font-semibold">{{ $varInv->invoice_number }}</td>
                                <td>{{ $varInv->supplier?->supplier?->company_name ?: $varInv->supplier?->name ?? '-' }}</td>
                                <td class="tw:text-end ui-tabular-nums">Rp {{ $regionalFormatter->money($varInv->expected_gr_dpp_amount ?? '0.00') }}</td>
                                <td class="tw:text-end ui-tabular-nums">Rp {{ $regionalFormatter->money($varInv->invoice_amount) }}</td>
                                <td class="tw:text-end ui-tabular-nums tw:text-warning tw:font-semibold">
                                    @php $dashVariance = (string) ($varInv->gr_dpp_variance_amount ?? '0.00'); @endphp
                                    {{ \App\Support\Money::compare($dashVariance, '0.00') < 0 ? '-' : '+' }}Rp {{ $regionalFormatter->money(ltrim($dashVariance, '+-')) }}
                                </td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="route('finance.invoices.show', $varInv)"
                                        :label="__('purchasing.copy.review')"
                                        :context="$varInv->invoice_number"
                                    />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-ui.data-table>
        </div>

        <div class="tab-pane ui-infor-queues__pane" id="financeQueueBatches" role="tabpanel" aria-labelledby="financeQueueBatches-tab" tabindex="0" hidden>
            <x-ui.data-table
                :title="__('finance.review.recent_batches')"
                :description="__('finance.labels.batch_recent_help')"
            >
                <x-slot:toolbar>
                    <x-ui.button :href="route('finance.drp.supplier')" variant="outline" size="sm">
                        <span>{{ __('finance.review.manage_drp') }}</span>
                        <x-ui.icon name="arrow-right" size="sm" />
                    </x-ui.button>
                </x-slot:toolbar>

                <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('finance.copy_review.batch_number') }}</th>
                            <th scope="col">{{ __('local_invoice.labels.type') }}</th>
                            <th scope="col">{{ __('local_invoice.labels.status') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('finance.drp.total_amount') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('finance.drp.total_fee') }}</th>
                            <th scope="col">{{ __('local_invoice.labels.created_by') }}</th>
                            <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($recentBatches as $batch)
                            <tr>
                                <td>
                                    <span class="tw:font-bold ui-tabular-nums tw:text-on-surface">{{ $batch->batch_number }}</span>
                                    <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">{{ $regionalFormatter->timestamp($batch->created_at, 'datetime') }}</span>
                                </td>
                                <td>
                                    <span class="tw:inline-flex tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold {{ $batch->batch_type === 'SUPPLIER' ? 'tw:bg-primary/10 tw:text-primary' : 'tw:bg-info/10 tw:text-info' }}">
                                        {{ __('finance.closure.batch_type_'.strtolower($batch->batch_type)) }}
                                    </span>
                                </td>
                                <td>
                                    <x-ui.status-chip :tone="\App\Support\StatusHelper::paymentBatchTone($batch->status)">
                                        {{ \App\Support\StatusHelper::localFinanceLabel($batch->status) }}
                                    </x-ui.status-chip>
                                </td>
                                <td class="tw:text-end ui-tabular-nums tw:font-semibold tw:text-on-surface">
                                    Rp {{ $regionalFormatter->number(number_format($batch->total_subtotal, 0, ',', '.'), 'indonesian') }}
                                </td>
                                <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant">
                                    Rp {{ $regionalFormatter->number(number_format($batch->total_bank_fee, 0, ',', '.'), 'indonesian') }}
                                </td>
                                <td>
                                    <span class="tw:text-ui-xs">{{ $batch->creator?->name ?? __('common.final_copy.system') }}</span>
                                </td>
                                <td class="tw:text-end">
                                    <x-ui.row-action
                                        :href="route('finance.drp.show', $batch)"
                                        :context="$batch->batch_number"
                                    />
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="tw:text-center tw:py-8 tw:text-on-surface-variant tw:text-ui-sm">
                                    {{ __('finance.drp.empty') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </x-ui.data-table>
        </div>

        <div @class(['tab-pane ui-infor-queues__pane', 'active' => $defaultTab === 'financeQueueInvoices']) id="financeQueueInvoices" role="tabpanel" aria-labelledby="financeQueueInvoices-tab" tabindex="0" @if($defaultTab !== 'financeQueueInvoices') hidden @endif>
            <x-ui.data-table
                :title="__('finance.review.recent_submissions')"
                :description="__('finance.labels.invoice_recent_help')"
            >
                <x-slot:toolbar>
                    <x-ui.button :href="route('finance.invoices.index')" variant="outline" size="sm">
                        <span>{{ __('finance.review.open_register') }}</span>
                        <x-ui.icon name="arrow-right" size="sm" />
                    </x-ui.button>
                </x-slot:toolbar>

                @include('local-invoices.table', ['invoices' => $invoiceList, 'portal' => 'finance', 'payments' => false])
            </x-ui.data-table>
        </div>
    </div>
</div>
