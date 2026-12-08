@extends('layouts.app')
@section('title', __('finance.refund_ui.page_title'))
@section('page-title', __('finance.refund.register'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('finance.refund.register')"
        :description="__('finance.refund_surface.overpayment_help')"
        :eyebrow="__('finance.labels.finance_ap')"
    />

    @php
        $opResetUrl = route('finance.overpayments.index');
        $opRemoveUrl = static function (array $dropKeys) use ($opResetUrl): string {
            $query = request()->query();
            foreach ($dropKeys as $key) {
                unset($query[$key]);
            }

            return $query === [] ? $opResetUrl : $opResetUrl.'?'.http_build_query($query);
        };

        $opAdvancedCount = collect([
            request()->filled('supplier_id'),
            request()->filled('date_from') || request()->filled('date_to'),
        ])->filter()->count();

        $opActiveChips = [];
        if (request()->filled('q')) {
            $opActiveChips[] = [
                'key' => 'q',
                'label' => __('finance.refund_ui.search_label'),
                'value' => (string) request('q'),
                'removeUrl' => $opRemoveUrl(['q']),
            ];
        }
        if (request()->filled('status')) {
            $opStatusVal = request('status') === 'OPEN'
                ? __('status.finance.open')
                : (request('status') === 'SETTLED' ? __('status.finance.settled') : (string) request('status'));
            $opActiveChips[] = [
                'key' => 'status',
                'label' => __('local_invoice.labels.status'),
                'value' => $opStatusVal,
                'removeUrl' => $opRemoveUrl(['status']),
            ];
        }
        if (request()->filled('supplier_id')) {
            $selectedOpSupplier = $suppliers->firstWhere('hash', request('supplier_id'));
            $opSupplierLabel = $selectedOpSupplier
                ? ($selectedOpSupplier->supplier?->company_name ?: $selectedOpSupplier->name)
                : (string) request('supplier_id');
            $opActiveChips[] = [
                'key' => 'supplier_id',
                'label' => __('local_invoice.labels.supplier'),
                'value' => $opSupplierLabel,
                'removeUrl' => $opRemoveUrl(['supplier_id']),
            ];
        }
        if (request()->filled('date_from') || request()->filled('date_to')) {
            $opDateVal = request()->filled('date_from') && request()->filled('date_to')
                ? request('date_from').' - '.request('date_to')
                : (string) (request('date_from') ?: request('date_to'));
            $opActiveChips[] = [
                'key' => 'date_range',
                'label' => __('local_invoice.labels.date'),
                'value' => $opDateVal,
                'removeUrl' => $opRemoveUrl(['date_from', 'date_to']),
            ];
        }

        $opInitialExtraParams = array_filter([
            'status' => request('status'),
            'supplier_id' => request('supplier_id'),
            'date_from' => request('date_from'),
            'date_to' => request('date_to'),
        ], static fn ($value) => $value !== null && $value !== '');
    @endphp

    <x-ui.ag-grid
        id="financeOverpaymentsGrid"
        :title="__('finance.refund.receivable')"
        variant="index"
        mode="paginated"
        table-key="finance.overpayments"
        :data-url="route('finance.overpayments.grid-data')"
        filter-bar-selector="#overpaymentFilterForm"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-totals="$gridInitialTotals"
        :initial-search="(string) request('q', '')"
        :initial-extra-params="$opInitialExtraParams"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-description="__('finance.refund.empty')"
    >
        <x-slot:filters>
            <x-ui.filter-bar
                id="overpaymentFilterForm"
                :action="$opResetUrl"
                variant="embedded"
                :aria-label="__('finance.refund_surface.filter_title')"
                advanced-id="overpaymentMoreFilters"
                :advanced-count="$opAdvancedCount"
                :advanced-open="$opAdvancedCount > 0"
                :has-active-filters="count($opActiveChips) > 0"
                :reset-url="$opResetUrl"
                :reset-label="__('common.actions.reset')"
                :submit-label="__('local_invoice.actions.apply_filters')"
            >
                <x-slot:search>
                    <label for="overpayment-q" class="tw:sr-only">{{ __('finance.refund_ui.search_label') }}</label>
                    <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                    <input
                        id="overpayment-q"
                        type="search"
                        name="q"
                        value="{{ request('q') }}"
                        class="ui-input ui-input--sm ui-filter-bar__search-input"
                        placeholder="{{ __('finance.refund_surface.search') }}"
                        maxlength="100"
                        autocomplete="off"
                    >
                </x-slot:search>

                <x-slot:filters>
                    <label for="overpayment-status" class="tw:sr-only">{{ __('local_invoice.labels.status') }}</label>
                    <select id="overpayment-status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44">
                        <option value="">{{ __('local_invoice.labels.all_statuses') }}</option>
                        <option value="OPEN" @selected(request('status') === 'OPEN')>{{ __('status.finance.open') }}</option>
                        <option value="SETTLED" @selected(request('status') === 'SETTLED')>{{ __('status.finance.settled') }}</option>
                    </select>
                </x-slot:filters>

                <x-slot:advanced>
                    <div>
                        <label for="overpayment-supplier" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('local_invoice.labels.supplier') }}</label>
                        <select id="overpayment-supplier" name="supplier_id" class="ui-select ui-select--sm tw:w-full">
                            <option value="">{{ __('local_invoice.labels.all_suppliers') }}</option>
                            @foreach($suppliers as $supplier)
                                <option value="{{ $supplier->hash }}" @selected((string) request('supplier_id') === (string) $supplier->hash)>{{ $supplier->supplier?->company_name ?: $supplier->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('local_invoice.labels.date') }}</label>
                        <x-ui.date-range-picker
                            id="overpayment-date-range"
                            start-name="date_from"
                            end-name="date_to"
                            start-label="{{ __('finance.refund_surface.created_from') }}"
                            end-label="{{ __('finance.refund_surface.created_to') }}"
                            :start-value="request('date_from')"
                            :end-value="request('date_to')"
                            :compact="true"
                        />
                    </div>
                </x-slot:advanced>

                <x-slot:chips>
                    <x-ui.filter-chips :items="$opActiveChips" :clear-url="$opResetUrl" />
                </x-slot:chips>
            </x-ui.filter-bar>
        </x-slot:filters>
    </x-ui.ag-grid>

    {{-- Reusable Refund Settlement Modal (hydrated via pure DOM textContent across all AG Grid pages) --}}
    <dialog
        class="ui-native-dialog"
        id="settleOverpaymentModal"
        aria-labelledby="settleOverpaymentModalLabel"
        closedby="any"
    >
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <form
                id="settleOverpaymentForm"
                method="POST"
                action=""
                enctype="multipart/form-data"
                data-async-submit
            >
                @csrf
                <div class="modal-content tw:rounded-ui-lg tw:border-0 tw:shadow-ui-2">
                    <div class="modal-header tw:border-b tw:border-outline-variant/60 tw:px-6 tw:py-4">
                        <div class="tw:flex tw:items-center tw:gap-3">
                            <div class="tw:w-10 tw:h-10 tw:rounded-ui-md tw:bg-primary/10 tw:text-primary tw:flex tw:items-center tw:justify-center tw:shrink-0">
                                <x-ui.icon name="hand-coins" size="md" />
                            </div>
                            <div>
                                <h2 class="modal-title tw:text-ui-lg tw:font-bold tw:text-on-surface" id="settleOverpaymentModalLabel">
                                    {{ __('finance.refund_ui.heading') }}
                                </h2>
                                <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0">
                                    {{ __('finance.refund.help') }}
                                </p>
                            </div>
                        </div>
                        <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('local_invoice.actions.close') }}"></button>
                    </div>

                    <div class="modal-body tw:px-6 tw:py-5 tw:space-y-4">
                        <div class="tw:rounded-ui-md tw:bg-surface-container tw:border tw:border-outline-variant/50 tw:p-4">
                            <h3 class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface-variant tw:uppercase tw:tracking-wider tw:mb-3">
                                {{ __('finance.refund.summary') }}
                            </h3>
                            <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-3 tw:text-ui-xs">
                                <div>
                                    <span class="tw:text-on-surface-variant tw:block">{{ __('finance.refund_ui.supplier') }}</span>
                                    <strong id="settleModalSupplier" class="tw:text-ui-sm tw:text-on-surface">—</strong>
                                </div>
                                <div>
                                    <span class="tw:text-on-surface-variant tw:block">{{ __('local_invoice.receipt.invoice_number') }}:</span>
                                    <strong id="settleModalInvoice" class="tw:text-ui-sm tw:text-on-surface ui-tabular-nums">—</strong>
                                </div>
                                <div>
                                    <span class="tw:text-on-surface-variant tw:block">{{ __('local_invoice.labels.original_reference') }}:</span>
                                    <div id="settleModalReferences" class="ui-tabular-nums tw:text-ui-xs tw:text-on-surface">—</div>
                                </div>
                                <div>
                                    <span class="tw:text-on-surface-variant tw:block">{{ __('finance.refund_ui.full_amount') }}</span>
                                    <strong id="settleModalAmountText" class="tw:text-ui-base tw:font-bold ui-tabular-nums tw:text-primary">—</strong>
                                </div>
                            </div>
                        </div>

                        <input type="hidden" id="settleModalAmountInput" name="refund_amount" value="">

                        <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-4">
                            <div>
                                <x-ui.date-picker
                                    id="settle_refund_date"
                                    name="refund_date"
                                    :label="__('finance.refund.date')"
                                    :value="\App\Support\BusinessTime::today()->toDateString()"
                                    required
                                />
                            </div>

                            <div class="tw:sm:col-span-2">
                                <label for="settle_refund_proof" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('finance.refund_ui.proof') }} <span class="tw:text-error">*</span>
                                </label>
                                <input
                                    type="file"
                                    id="settle_refund_proof"
                                    name="proof"
                                    accept=".pdf,.jpg,.jpeg,.png"
                                    class="ui-input ui-input--sm"
                                    required
                                >
                                <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1">
                                    {{ __('finance.refund_ui.formats') }}
                                </div>
                            </div>

                            <div class="tw:sm:col-span-2">
                                <label for="settle_refund_notes" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('finance.payment.reconciliation_notes') }}
                                </label>
                                <textarea
                                    id="settle_refund_notes"
                                    name="notes"
                                    class="ui-textarea"
                                    rows="2"
                                    placeholder="{{ __('finance.refund_surface.notes') }}"
                                    maxlength="1000"
                                ></textarea>
                            </div>
                        </div>
                    </div>

                    <div class="modal-footer tw:border-t tw:border-outline-variant/60 tw:px-6 tw:py-3 tw:bg-surface-container-low/50">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>
                            {{ __('local_invoice.actions.cancel') }}
                        </x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-ui.icon name="check-circle" size="sm" />
                            <span>{{ __('finance.refund.save') }}</span>
                        </x-ui.button>
                    </div>
                </div>
            </form>
        </div>
    </dialog>
</div>

@once
@push('scripts')
<script>
    (function () {
        if (window.__adasiOverpaymentModalBound) return;
        window.__adasiOverpaymentModalBound = true;

        const defaultRefundDate = @json(\App\Support\BusinessTime::today()->toDateString());

        document.addEventListener('adasi:ag-grid:action', function (event) {
            const detail = event.detail || {};
            if (detail.gridId !== 'financeOverpaymentsGrid' || detail.action?.key !== 'settle') {
                return;
            }
            event.preventDefault();

            const payload = detail.rowData?.meta?.settle_payload;
            const dialog = document.getElementById('settleOverpaymentModal');
            const form = document.getElementById('settleOverpaymentForm');
            if (!payload || !dialog || !form) return;

            form.setAttribute('action', String(payload.refund_url || detail.action?.url || ''));
            const supplierEl = document.getElementById('settleModalSupplier');
            const invoiceEl = document.getElementById('settleModalInvoice');
            const refsEl = document.getElementById('settleModalReferences');
            const amountTextEl = document.getElementById('settleModalAmountText');
            const amountInputEl = document.getElementById('settleModalAmountInput');
            const dateInputEl = document.getElementById('settle_refund_date');
            const proofInputEl = document.getElementById('settle_refund_proof');
            const notesInputEl = document.getElementById('settle_refund_notes');

            if (supplierEl) supplierEl.textContent = String(payload.supplier_name || '—');
            if (invoiceEl) invoiceEl.textContent = String(payload.invoice_number || '—');
            if (refsEl) refsEl.textContent = String(payload.transfer_references || '—');
            if (amountTextEl) amountTextEl.textContent = String(payload.overpayment_formatted || '—');
            if (amountInputEl) amountInputEl.value = String(payload.overpayment_amount || '');
            if (dateInputEl && !dateInputEl.value) dateInputEl.value = defaultRefundDate;
            if (proofInputEl) proofInputEl.value = '';
            if (notesInputEl) notesInputEl.value = '';

            if (window.AdasiModal && typeof window.AdasiModal.open === 'function') {
                window.AdasiModal.open(dialog);
            } else if (typeof dialog.showModal === 'function' && !dialog.open) {
                dialog.showModal();
            }
        });
    })();
</script>
@endpush
@endonce
@endsection
