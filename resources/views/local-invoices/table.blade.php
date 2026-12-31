@if(! empty($gridDataUrl ?? null) && ! empty($gridTableKey ?? null))
    @php
        // Grid-first opt-in (PR-6). Every key is optional; omitting them all renders the legacy grid
        // bound to #invoiceFilterForm. `gridSearchable` moves `q` into the grid Find and drops the
        // external filter bar, so it is only for callers that no longer include local-invoices.filters.
        $gridCommandBar = (bool) ($gridCommandBar ?? false);
        $gridSearchable = $gridCommandBar && (bool) ($gridSearchable ?? false);
        $gridReferences = $gridCommandBar ? ($gridReferences ?? []) : [];
        $gridCreate = $gridCommandBar ? ($gridCreate ?? null) : null;
        $gridExportKey = $gridCommandBar ? ($gridExportKey ?? null) : null;
        $gridHelp = $gridCommandBar ? ($gridHelp ?? ($gridDescription ?? null)) : null;
    @endphp
    <x-ui.ag-grid
        :id="$gridId ?? 'localInvoicesGrid'"
        variant="index"
        :title="$gridTitle ?? null"
        :description="$gridCommandBar ? null : ($gridDescription ?? null)"
        :aria-label="$gridAriaLabel ?? ($gridTitle ?? __('local_invoice.list.title'))"
        :table-key="$gridTableKey"
        drill-action="detail"
        :data-url="$gridDataUrl"
        :views-endpoint="$tableViewPayload['views_endpoint'] ?? null"
        :initial-view="$tableViewPayload['initial_view'] ?? null"
        :saved-views="$tableViewPayload['saved_views'] ?? []"
        :can-share-team-views="$tableViewPayload['can_share_team_views'] ?? false"
        :columns="$gridColumns ?? []"
        :initial-rows="$gridInitialRows ?? null"
        :initial-pagination="$gridInitialPagination ?? null"
        :initial-totals="$gridInitialTotals ?? null"
        :initial-extra-params="$gridInitialExtraParams ?? []"
        :page-size="$gridPageSize ?? 25"
        :empty-title="__('local_invoice.empty.invoice')"
        :empty-description="__('local_invoice.empty.search_hint')"
        :filter-bar-selector="$gridSearchable ? null : '#invoiceFilterForm'"
        :filter-chips-selector="$gridSearchable ? null : '#invoiceFilterChips'"
        :initial-filters="$gridInitialFilters ?? []"
        :scope-chips="$gridScopeChips ?? []"
        :command-bar="$gridCommandBar"
        :searchable="$gridSearchable"
        :search-name="$gridSearchable ? 'q' : 'search'"
        :initial-search="$gridSearchable ? (string) ($gridInitialSearch ?? '') : ''"
        :search-placeholder="$gridSearchable ? __('local_invoice.filters.search') : null"
        :search-label="$gridSearchable ? __('local_invoice.actions.search') : null"
    >
        @if($gridCreate)
            <x-slot:create>
                <x-ui.grid-command
                    create
                    :href="$gridCreate['href']"
                    :disabled="(bool) ($gridCreate['disabled'] ?? false)"
                    :aria-label="$gridCreate['label']"
                    :title="($gridCreate['disabled'] ?? false) ? ($gridCreate['tooltip'] ?? null) : null"
                    :data-ui-tooltip="($gridCreate['disabled'] ?? false) ? ($gridCreate['tooltip'] ?? null) : null"
                    :aria-describedby="($gridCreate['disabled'] ?? false) ? ($gridCreate['describedby'] ?? null) : null"
                />
            </x-slot:create>
        @endif
        @if($gridExportKey)
            <x-slot:export>
                <x-export.grid-menu :export-key="$gridExportKey" />
            </x-slot:export>
        @endif
        @if($gridReferences !== [])
            <x-slot:references>
                @foreach($gridReferences as $gridReference)
                    <x-ui.grid-command-item :icon="$gridReference['icon']" :href="$gridReference['href']">
                        {{ $gridReference['label'] }}
                    </x-ui.grid-command-item>
                @endforeach
            </x-slot:references>
        @endif
        @if($gridHelp)
            <x-slot:help>{{ $gridHelp }}</x-slot:help>
        @endif
    </x-ui.ag-grid>
@else
<div class="tw:hidden tw:md:block">
    <table class="ui-table ui-table--hover tw:align-middle tw:m-0 tw:text-ui-sm tw:w-full">
        <thead>
            @if(($portal ?? '') === 'finance')
                <tr>
                    <th scope="col">{{ __('local_invoice.labels.documents') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.supplier') }}</th>
                    <th scope="col">{{ __('ga.labels.submission_date') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('local_invoice.table.amount_ppn') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.term_days') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.due_date') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.status') }}</th>
                    <th scope="col" class="tw:text-end" style="min-width: 88px;">{{ __('common.table.action') }}</th>
                </tr>
            @else
                <tr>
                    <th scope="col">{{ __('local_invoice.table.submission_receipt') }}</th>
                    <th scope="col">{{ __('local_invoice.table.invoice_po') }}</th>
                    @if(($portal ?? '') === 'accounting' || !auth()->user()?->isSupplier())
                        <th scope="col">{{ __('local_invoice.labels.supplier') }}</th>
                    @endif
                    <th scope="col">{{ __('ga.labels.submission_date') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('local_invoice.table.amount_ppn') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.status') }}</th>
                    <th scope="col">{{ __('local_invoice.labels.term_days') }}</th>
                    @if(!auth()->user()?->isSupplier())
                        <th scope="col">{{ __('local_invoice.labels.due_date') }}</th>
                    @endif
                    @if($payments ?? false)
                        <th scope="col">{{ __('local_invoice.labels.payment_date') }}</th>
                    @endif
                    <th scope="col" class="tw:text-end" style="min-width: 88px;">{{ __('common.table.action') }}</th>
                </tr>
            @endif
        </thead>
        <tbody>
            @forelse($invoices as $row)
                @if(($portal ?? '') === 'finance')
                    <tr class="tw:transition-colors">
                        <td>
                            <span class="tw:font-semibold tw:text-on-surface">{{ $row->invoice_number }}</span>
                            <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5">
                                PO: {{ $row->po_number }} &middot; {{ $row->submission_number }}
                            </span>
                            @if($row->receipt?->receipt_number)
                                <span class="tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:text-primary tw:mt-0.5">
                                    <x-ui.icon name="receipt" size="xs" class="tw:inline" /> {{ $row->receipt->receipt_number }}
                                </span>
                            @endif
                        </td>
                        <td>
                            <span class="tw:font-semibold tw:text-on-surface">
                                {{ $row->supplier->supplier?->company_name ?: $row->supplier->name }}
                            </span>
                        </td>
                        <td>
                            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                {{ $row->submitted_at ? $regionalFormatter->timestamp($row->submitted_at, 'date') : '-' }}
                            </span>
                            <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $row->submitted_at ? $regionalFormatter->time($row->submitted_at) : '-' }}
                            </span>
                        </td>
                        <td class="tw:text-end">
                            <span class="tw:font-semibold ui-tabular-nums tw:text-on-surface">
                                Rp {{ $regionalFormatter->number(number_format($row->invoice_amount, 0, ',', '.'), 'indonesian') }}
                            </span>
                            <span class="tw:block tw:text-ui-xs ui-tabular-nums tw:text-on-surface-variant">
                                PPN: Rp {{ $regionalFormatter->number(number_format($row->tax_amount, 0, ',', '.'), 'indonesian') }}
                            </span>
                        </td>
                        <td>
                            @php $term = $row->effectivePaymentTermDays(); @endphp
                            @if($term)
                                <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                    {{ trans_choice('common.final_review.net_days', $term, ['count' => $term]) }}
                                </span>
                            @else
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                            @endif
                        </td>
                        <td>
                            @if($row->due_date)
                                <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                    {{ $regionalFormatter->date($row->due_date, 'human') }}
                                </span>
                                @php $rem = $row->isPaid() ? null : $row->remainingDays(); @endphp
                                @if($rem !== null)
                                    @if($rem < 0)
                                        <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:text-ui-xs tw:font-semibold tw:bg-error-container tw:text-on-error-container tw:mt-0.5">
                                            <x-ui.icon name="alert-triangle" size="xs" /> {{ trans_choice('local_invoice.table.overdue_days', abs($rem)) }}
                                        </span>
                                    @elseif($rem <= 3)
                                        <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground tw:mt-0.5">
                                            <x-ui.icon name="clock" size="xs" /> {{ trans_choice('local_invoice.table.remaining_days', $rem) }}
                                        </span>
                                    @else
                                        <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">
                                            {{ trans_choice('local_invoice.table.remaining_days', $rem) }}
                                        </span>
                                    @endif
                                @endif
                            @else
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                            @endif
                        </td>
                        <td>
                            <div class="tw:flex tw:flex-col tw:items-start tw:gap-1">
                                <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($row->status)">
                                    {{ \App\Support\StatusHelper::localInvoiceLabel($row->status) }}
                                </x-ui.status-chip>
                                @if($row->overpaymentRefund)
                                    @if($row->overpaymentRefund->status === \App\Models\SupplierOverpaymentRefund::STATUS_OPEN)
                                        <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground tw:w-fit tw:max-w-full">
                                            <x-ui.icon name="alert-circle" size="xs" class="tw:shrink-0" />
                                            {{ __('local_invoice.closure.overpayment_refund', ['amount' => $regionalFormatter->number(number_format((float) $row->overpaymentRefund->overpayment_amount, 0, ',', '.'), 'indonesian')]) }}
                                        </span>
                                    @elseif($row->overpaymentRefund->status === \App\Models\SupplierOverpaymentRefund::STATUS_SETTLED)
                                        <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-success-container tw:text-success-container-foreground tw:w-fit tw:max-w-full">
                                            <x-ui.icon name="check-circle" size="xs" class="tw:shrink-0" />
                                            {{ __('finance.refund.completed') }}
                                        </span>
                                    @endif
                                @endif
                            </div>
                        </td>
                        <td class="tw:text-end tw:whitespace-nowrap">
                            <x-ui.row-action
                                :href="route($portal.'.invoices.show', $row)"
                                :context="$row->invoice_number"
                            />
                        </td>
                    </tr>
                @else
                    <tr class="tw:transition-colors">
                        <td>
                            <span class="tw:font-semibold tw:text-on-surface">{{ $row->submission_number }}</span>
                            @if($row->receipt?->receipt_number)
                                <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5">
                                    <x-ui.icon name="receipt" size="sm" class="tw:inline" /> {{ $row->receipt->receipt_number }}
                                </span>
                            @endif
                        </td>
                        <td>
                            <span class="tw:font-semibold tw:text-on-surface">{{ $row->invoice_number }}</span>
                            <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5">
                                PO: {{ $row->po_number }}
                            </span>
                        </td>
                        @if(($portal ?? '') === 'accounting' || !auth()->user()?->isSupplier())
                            <td>
                                <span class="tw:font-semibold tw:text-on-surface">
                                    {{ $row->supplier->supplier?->company_name ?: $row->supplier->name }}
                                </span>
                            </td>
                        @endif
                        <td>
                            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                {{ $row->submitted_at ? $regionalFormatter->timestamp($row->submitted_at, 'date') : '-' }}
                            </span>
                            <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">
                                {{ $row->submitted_at ? $regionalFormatter->time($row->submitted_at) : '-' }}
                            </span>
                        </td>
                        <td class="tw:text-end">
                            <span class="tw:font-semibold ui-tabular-nums tw:text-on-surface">
                                Rp {{ $regionalFormatter->number(number_format($row->invoice_amount, 0, ',', '.'), 'indonesian') }}
                            </span>
                            <span class="tw:block tw:text-ui-xs ui-tabular-nums tw:text-on-surface-variant">
                                PPN: Rp {{ $regionalFormatter->number(number_format($row->tax_amount, 0, ',', '.'), 'indonesian') }}
                            </span>
                        </td>
                        <td>
                            <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($row->status)">
                                {{ \App\Support\StatusHelper::localInvoiceLabel($row->status) }}
                            </x-ui.status-chip>
                            @if($row->overpaymentRefund)
                                @if($row->overpaymentRefund->status === \App\Models\SupplierOverpaymentRefund::STATUS_OPEN)
                                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground tw:mt-1 tw:w-fit tw:max-w-full">
                                        <x-ui.icon name="alert-circle" size="xs" />
                                        {{ __('local_invoice.closure.overpayment_refund', ['amount' => $regionalFormatter->number(number_format((float) $row->overpaymentRefund->overpayment_amount, 0, ',', '.'), 'indonesian')]) }}
                                    </span>
                                @elseif($row->overpaymentRefund->status === \App\Models\SupplierOverpaymentRefund::STATUS_SETTLED)
                                    <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-2 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-success-container tw:text-success-container-foreground tw:mt-1 tw:w-fit tw:max-w-full">
                                        <x-ui.icon name="check-circle" size="xs" />
                                        {{ __('finance.refund.completed') }}
                                    </span>
                                @endif
                            @endif
                        </td>
                        <td>
                            @php $term = $row->effectivePaymentTermDays(); @endphp
                            @if($term)
                                <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                    {{ trans_choice('common.final_review.net_days', $term, ['count' => $term]) }}
                                </span>
                            @else
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                            @endif
                        </td>
                        @if(!auth()->user()?->isSupplier())
                        <td>
                            @if($row->due_date)
                                <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                    {{ $regionalFormatter->date($row->due_date, 'human') }}
                                </span>
                                @php $rem = $row->isPaid() ? null : $row->remainingDays(); @endphp
                                @if($rem !== null)
                                    @if($rem < 0)
                                        <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:text-ui-xs tw:font-semibold tw:bg-error-container tw:text-on-error-container tw:mt-0.5">
                                            <x-ui.icon name="alert-triangle" size="sm" /> {{ trans_choice('common.final_review.overdue_days', abs($rem), ['count' => abs($rem)]) }}
                                        </span>
                                    @elseif($rem <= 3)
                                        <span class="tw:inline-flex tw:items-center tw:gap-1 tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-warning-container tw:text-warning-container-foreground tw:mt-0.5">
                                            <x-ui.icon name="clock" size="sm" /> {{ trans_choice('common.final_review.remaining_days', $rem, ['count' => $rem]) }}
                                        </span>
                                    @else
                                        <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">
                                            {{ trans_choice('common.final_review.remaining_days', $rem, ['count' => $rem]) }}
                                        </span>
                                    @endif
                                @endif
                            @else
                                <span class="tw:text-ui-xs tw:text-on-surface-variant">-</span>
                            @endif
                        </td>
                        @endif
                        @if($payments ?? false)
                            <td>
                                <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                                    {{ $row->scheduled_payment_date ? $regionalFormatter->date($row->scheduled_payment_date, 'human') : '-' }}
                                </span>
                            </td>
                        @endif
                        <td class="tw:text-end tw:whitespace-nowrap">
                            <x-ui.row-action
                                :href="route($portal.'.invoices.show', $row)"
                                :context="$row->invoice_number"
                            />
                        </td>
                    </tr>
                @endif
            @empty
                <tr>
                    <td colspan="{{ ($portal ?? '') === 'finance' ? 8 : ((in_array(($portal ?? ''), ['accounting', 'finance', 'purchasing']) || !auth()->user()?->isSupplier() ? 1 : 0) + (!auth()->user()?->isSupplier() ? 1 : 0) + (($payments ?? false) ? 1 : 0) + 7) }}">
                        <x-ui.empty-state
                            icon="inbox"
                            :title="__('local_invoice.empty.invoice')"
                            :description="__('local_invoice.empty.search_hint')"
                        />
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>

{{-- Mobile Adaptive Card View (Rendered only on < 768px viewports) --}}
<div class="tw:md:hidden tw:flex tw:flex-col tw:gap-3 tw:p-3">
    @forelse($invoices as $row)
        <x-ui.mobile-card
            :title="$row->invoice_number"
            :subtitle="'PO: ' . $row->po_number . ' · ' . $row->submission_number"
            :href="route($portal.'.invoices.show', $row)"
        >
            <x-slot:statusSlot>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::localInvoiceTone($row->status)">
                    {{ \App\Support\StatusHelper::localInvoiceLabel($row->status) }}
                </x-ui.status-chip>
            </x-slot:statusSlot>

            @if(!auth()->user()?->isSupplier())
                <x-ui.mobile-card-row :label="__('local_invoice.labels.supplier')" :fullWidth="true">
                    {{ $row->supplier->supplier?->company_name ?: $row->supplier->name }}
                </x-ui.mobile-card-row>
            @endif

            <x-ui.mobile-card-row :label="__('ga.labels.submission_date')">
                {{ $row->submitted_at ? $regionalFormatter->timestamp($row->submitted_at, 'date') : '-' }}
            </x-ui.mobile-card-row>

            <x-ui.mobile-card-row :label="__('local_invoice.labels.due_date')">
                {{ $row->due_date ? $regionalFormatter->date($row->due_date, 'human') : '-' }}
            </x-ui.mobile-card-row>

            <x-ui.mobile-card-row :label="__('local_invoice.table.amount_ppn')" :fullWidth="true">
                <span class="tw:font-bold ui-tabular-nums tw:text-on-surface">
                    Rp {{ $regionalFormatter->number(number_format($row->invoice_amount, 0, ',', '.'), 'indonesian') }}
                </span>
                <span class="tw:block tw:text-ui-xs ui-tabular-nums tw:text-on-surface-variant">
                    PPN: Rp {{ $regionalFormatter->number(number_format($row->tax_amount, 0, ',', '.'), 'indonesian') }}
                </span>
            </x-ui.mobile-card-row>

            <x-slot:actions>
                <x-ui.row-action
                    :href="route($portal.'.invoices.show', $row)"
                    :context="$row->invoice_number"
                    class="tw:w-full tw:min-h-11"
                />
            </x-slot:actions>
        </x-ui.mobile-card>
    @empty
        <x-ui.empty-state
            icon="inbox"
            :title="__('local_invoice.empty.invoice')"
            :description="__('local_invoice.empty.search_hint')"
        />
    @endforelse
</div>
@endif
