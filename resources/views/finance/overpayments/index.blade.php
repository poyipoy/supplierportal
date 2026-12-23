@extends('layouts.app')
@section('title', __('finance.refund_ui.page_title'))
@section('page-title', __('finance.refund.register'))

@section('content')
<div class="tw:grid tw:gap-4">
    <x-ui.grid-page-title :title="__('finance.refund.register')" />

    <x-ui.ag-grid
        id="financeOverpaymentsGrid"
        :title="__('finance.refund.receivable')"
        variant="index"
        table-key="finance.overpayments"
        :data-url="route('finance.overpayments.grid-data')"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-totals="$gridInitialTotals"
        :initial-search="$initialSearch ?? ''"
        :initial-filters="$initialFilters ?? []"
        :scope-chips="$scopeChips ?? []"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-description="__('finance.refund.empty')"
        command-bar
        searchable
        search-name="q"
        :search-placeholder="__('finance.refund_surface.search')"
        :search-label="__('table.search.overpayments_label')"
    >
        <x-slot:help>{{ __('finance.refund_surface.overpayment_help') }}</x-slot:help>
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
                                    {{ __('finance.refund_ui.proof') }} <span class="tw:text-error" aria-hidden="true">*</span>
                                </label>
                                <x-ui.file-upload
                                    name="proof"
                                    id="settle_refund_proof"
                                    variant="infor"
                                    :label="__('finance.refund_ui.proof')"
                                    accept=".pdf,.jpg,.jpeg,.png"
                                    :allowedExtensions="['pdf', 'jpg', 'jpeg', 'png']"
                                    :maxSizeMb="10"
                                    :required="true"
                                />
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
            if (proofInputEl) {
                proofInputEl.value = '';
                // The upload component clears its preview on an empty change.
                proofInputEl.dispatchEvent(new Event('change'));
            }
            if (notesInputEl) notesInputEl.value = '';

            const instance = window.AdasiModal?.getOrCreateInstance?.(dialog);
            if (instance && typeof instance.show === 'function') {
                instance.show(detail.buttonEl || null);
            } else if (typeof dialog.showModal === 'function' && !dialog.open) {
                dialog.showModal();
            }
        });
    })();
</script>
@endpush
@endonce
@endsection
