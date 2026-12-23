<div class="ui-invoice-cashier">
    <section class="ui-invoice-verify__panel" aria-labelledby="cashier-receipt-title">
        <div class="ui-invoice-verify__section-head">
            <div class="ui-invoice-verify__section-title-group">
                <h2 id="cashier-receipt-title" class="ui-invoice-verify__section-title">{{ __('common.final_review.cashier_receipt') }}</h2>
                <p class="ui-invoice-verify__section-sub">{{ __('finance.labels.physical_received_help') }}</p>
            </div>
            <x-ui.status-chip tone="warning" size="sm">{{ __('finance.verify_ui.step_cashier') }}</x-ui.status-chip>
        </div>

        <form method="POST" action="{{ route('finance.invoices.receive-physical', $invoice) }}">
            @csrf
            <div class="ui-invoice-verify__tax-body">
                <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.verify_ui.cashier_help') }}</p>

                <div class="ui-invoice-cashier__rows">
                    <div class="ui-invoice-cashier__row">
                        <label for="receipt_qr" class="ui-invoice-cashier__label">{{ __('finance.labels.scan_receipt') }} <span class="tw:text-error" aria-hidden="true">*</span></label>
                        <div class="tw:min-w-0 tw:flex-1">
                            <input
                                type="text"
                                name="receipt_qr"
                                id="receipt_qr"
                                class="ui-input ui-input--sm @error('receipt_qr') is-invalid @enderror"
                                inputmode="none"
                                autocomplete="off"
                                autofocus
                                required
                                maxlength="2048"
                                placeholder="{{ __('finance.labels.scan_instruction') }}"
                            >
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.invoice_ui.qr_help') }} {{ __('finance.verify_ui.cashier_qr_hint') }}</p>
                            <x-ui.field-error :messages="$errors->get('receipt_qr')" />
                        </div>
                    </div>

                    <div class="ui-invoice-cashier__row">
                        <label for="cashier-notes" class="ui-invoice-cashier__label">{{ __('finance.labels.cashier_notes') }}</label>
                        <div class="tw:min-w-0 tw:flex-1">
                            <input
                                type="text"
                                name="notes"
                                id="cashier-notes"
                                class="ui-input ui-input--sm @error('notes') is-invalid @enderror"
                                maxlength="1000"
                                value="{{ old('notes') }}"
                                placeholder="{{ __('finance.copy_review.cashier_example') }}"
                            >
                            <x-ui.field-error :messages="$errors->get('notes')" />
                        </div>
                    </div>
                </div>
            </div>

            <div class="ui-invoice-verify__section-footer">
                <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ $invoice->submission_number }}</span>
                <x-ui.button type="submit" variant="primary" size="sm">
                    <x-ui.icon name="inbox" size="sm" />
                    <span>{{ __('finance.invoice_ui.receive') }}</span>
                </x-ui.button>
            </div>
        </form>
    </section>

    <aside class="ui-invoice-verify__panel" aria-labelledby="cashier-context-title">
        <div class="ui-invoice-verify__section-head">
            <div class="ui-invoice-verify__section-title-group">
                <h2 id="cashier-context-title" class="ui-invoice-verify__section-title">{{ __('finance.verify_ui.cashier_title') }}</h2>
            </div>
        </div>
        <div class="ui-invoice-verify__context-grid">
            <div class="ui-invoice-verify__kv">
                <span class="ui-invoice-verify__kv-label">{{ __('local_invoice.receipt.invoice_number') }}</span>
                <span class="ui-invoice-verify__kv-value ui-tabular-nums">{{ $invoice->invoice_number }}</span>
            </div>
            <div class="ui-invoice-verify__kv">
                <span class="ui-invoice-verify__kv-label">{{ __('local_invoice.form.total_summary') }}</span>
                <span class="ui-invoice-verify__kv-value ui-tabular-nums">{{ $rupiah($invoice->invoice_amount + $invoice->tax_amount) }}</span>
            </div>
            <div class="ui-invoice-verify__kv">
                <span class="ui-invoice-verify__kv-label">{{ __('finance.verify_ui.scheduled_physical_label') }}</span>
                <span class="ui-invoice-verify__kv-value ui-tabular-nums">
                    {{ $invoice->scheduled_physical_delivery_date ? $regionalFormatter->date($invoice->scheduled_physical_delivery_date, 'human') : '—' }}
                </span>
            </div>
            <div class="ui-invoice-verify__kv">
                <span class="ui-invoice-verify__kv-label">{{ __('finance.verify_ui.vendor_tax_profile') }}</span>
                <span class="ui-invoice-verify__kv-value">
                    {{ $invoice->supplier?->supplier?->is_pkp ? __('finance.verify_ui.pkp_label') : __('finance.verify_ui.non_pkp_label') }}
                </span>
            </div>
        </div>
    </aside>
</div>
