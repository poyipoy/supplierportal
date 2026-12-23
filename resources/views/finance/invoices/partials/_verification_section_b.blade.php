@php
    $ppnStatusVal = old('ppn_status', $verification->ppn_status ?? 'SESUAI');
    $verifiedPpnVal = old('verified_ppn', $verification->verified_ppn ?? $invoice->tax_amount);
    $pph23AppVal = (bool) old('pph_23_applicable', $verification->pph_23_applicable ?? false);
    $pph23BaseVal = old('pph_23_base', $verification->pph_23_base ?? $invoice->invoice_amount);
    $pph23RateVal = old('pph_23_rate', $verification->pph_23_rate ?? 2);
    $pph23AmountVal = old('pph_23_amount', $verification->pph_23_amount ?? 0);
    $pph42AppVal = (bool) old('pph_4_2_applicable', $verification->pph_4_2_applicable ?? false);
    $pph42AmountVal = old('pph_4_2_amount', $verification->pph_4_2_amount ?? 0);
    $pph21AppVal = (bool) old('pph_21_applicable', $verification->pph_21_applicable ?? false);
    $pph21AmountVal = old('pph_21_amount', $verification->pph_21_amount ?? 0);
    $taxNotesVal = old('tax_notes', $verification->tax_notes ?? '');
@endphp

<section
    class="ui-invoice-verify__panel"
    id="section-b"
    data-section-a-ready="{{ $sectionAPassed ? 'true' : 'false' }}"
    aria-labelledby="section-b-title"
>
    <div class="ui-invoice-verify__section-head">
        <div class="ui-invoice-verify__section-title-group">
            <h2 id="section-b-title" class="ui-invoice-verify__section-title">{{ __('finance.labels.tax_checks') }}</h2>
            <p class="ui-invoice-verify__section-sub">{{ __('finance.labels.tax_help') }}</p>
        </div>

        @if($verification?->is_section_b_passed)
            <x-ui.status-chip tone="success" size="sm">
                {{ __('finance.invoice_ui.passed') }}
            </x-ui.status-chip>
        @endif
    </div>

    @if($isLocked)
        <x-ui.alert tone="info" :band="true">
            <span>{{ __('finance.labels.tax_locked') }}</span>
        </x-ui.alert>
    @endif

    @unless($isLocked)
        <div data-fv-prereq-banner @if($sectionAPassed) hidden @endif>
            <x-ui.alert tone="warning" :band="true" :title="__('finance.verify_ui.prereq_title')">
                {{ __('finance.verify_ui.prereq_body') }}
            </x-ui.alert>
        </div>
    @endunless

    <form id="form-verify-section-b" method="POST" action="{{ route('finance.invoices.verify-section-b', $invoice) }}">
        @csrf

        <div class="tw:px-3 tw:pt-2" data-fv-form-error hidden>
            <x-ui.alert tone="error">
                <span data-fv-form-error-text></span>
            </x-ui.alert>
        </div>

        <fieldset @disabled($isLocked) class="ui-invoice-verify__fieldset-reset">
            <div class="ui-invoice-verify__tax-body">
                @if($invoice->tax_invoice_number)
                    <div class="ui-invoice-verify__nsfp-strip">
                        <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('local_invoice.detail.tax_number') }}</span>
                        <span class="tw:text-ui-xs tw:font-bold tw:text-on-surface ui-tabular-nums">{{ $invoice->tax_invoice_number }}</span>
                    </div>
                @endif

                <div class="ui-invoice-verify__tax-rows">
                    <div class="ui-invoice-verify__tax-row" data-fv-tax-row>
                        <span id="label-ppn-status" class="ui-invoice-verify__tax-label">{{ __('finance.invoice_ui.ppn_match') }}</span>
                        <div class="ui-invoice-verify__tax-inputs">
                            <fieldset class="ui-invoice-verify__fieldset-reset ui-invoice-verify__segmented" aria-labelledby="label-ppn-status">
                                <legend class="tw:sr-only">{{ __('finance.invoice_ui.ppn_match') }}</legend>
                                <label class="ui-invoice-verify__choice">
                                    <input type="radio" class="tw:sr-only" name="ppn_status" value="SESUAI" @checked($ppnStatusVal === 'SESUAI') required>
                                    <x-ui.icon name="check" size="xs" aria-hidden="true" />
                                    <span>{{ __('finance.labels.tax_conform') }}</span>
                                </label>
                                <label class="ui-invoice-verify__choice">
                                    <input type="radio" class="tw:sr-only" name="ppn_status" value="TIDAK_SESUAI" @checked($ppnStatusVal === 'TIDAK_SESUAI')>
                                    <x-ui.icon name="triangle-alert" size="xs" aria-hidden="true" />
                                    <span>{{ __('finance.labels.tax_mismatch') }}</span>
                                </label>
                            </fieldset>
                        </div>
                    </div>

                    <div class="ui-invoice-verify__tax-row" data-fv-tax-row>
                        <label for="verified-ppn" class="ui-invoice-verify__tax-label">{{ __('finance.invoice_ui.verified_ppn') }}</label>
                        <div class="ui-invoice-verify__tax-inputs">
                            <input
                                id="verified-ppn"
                                type="number"
                                step="0.01"
                                min="0"
                                name="verified_ppn"
                                class="ui-input ui-input--sm ui-tabular-nums @error('verified_ppn') is-invalid @enderror"
                                value="{{ $verifiedPpnVal }}"
                            >
                            <span class="tw:text-ui-xs tw:text-on-surface-variant" data-fv-ppn-hint>
                                {{ $ppnStatusVal === 'SESUAI' ? __('finance.verify_ui.ppn_synced_hint') : __('finance.verify_ui.ppn_manual_hint') }}
                            </span>
                            <x-ui.field-error :messages="$errors->get('verified_ppn')" />
                        </div>
                    </div>

                    <div class="ui-invoice-verify__tax-row ui-invoice-verify__tax-row--top" data-fv-tax-row data-pph-toggle="true" data-pph-active="{{ $pph23AppVal ? 'true' : 'false' }}">
                        <label for="pph23-app" class="ui-invoice-verify__tax-label tw:cursor-pointer">
                            <input type="checkbox" class="ui-check tw:mt-0" name="pph_23_applicable" id="pph23-app" value="1" @checked($pph23AppVal)>
                            <span>{{ __('finance.invoice_ui.deduct_pph23') }}</span>
                        </label>
                        <div class="ui-invoice-verify__tax-inputs">
                            <div class="ui-invoice-verify__tax-triple">
                                <div>
                                    <label for="pph23-base" class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">DPP PPh 23</label>
                                    <input type="number" step="0.01" min="0" id="pph23-base" name="pph_23_base" class="ui-input ui-input--sm ui-tabular-nums" value="{{ $pph23BaseVal }}">
                                </div>
                                <div>
                                    <label for="pph23-rate" class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('finance.invoice_ui.pph23_rate') }}</label>
                                    <input type="number" step="0.01" min="0" max="100" id="pph23-rate" name="pph_23_rate" class="ui-input ui-input--sm ui-tabular-nums" value="{{ $pph23RateVal }}">
                                </div>
                                <div>
                                    <label for="pph23-amount" class="ui-label tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('finance.invoice_ui.pph23_amount') }}</label>
                                    <input type="number" step="0.01" min="0" id="pph23-amount" name="pph_23_amount" class="ui-input ui-input--sm ui-tabular-nums" value="{{ $pph23AmountVal }}">
                                </div>
                            </div>
                            <span id="pph23-calc-hint" class="tw:text-ui-xs tw:text-primary ui-tabular-nums"></span>
                        </div>
                    </div>

                    <div class="ui-invoice-verify__tax-row" data-fv-tax-row data-pph-toggle="true" data-pph-active="{{ $pph42AppVal ? 'true' : 'false' }}">
                        <label for="pph42-app" class="ui-invoice-verify__tax-label tw:cursor-pointer">
                            <input type="checkbox" class="ui-check tw:mt-0" name="pph_4_2_applicable" id="pph42-app" value="1" @checked($pph42AppVal)>
                            <span>PPh 4(2)</span>
                        </label>
                        <div class="ui-invoice-verify__tax-inputs">
                            <label for="pph42-amount" class="tw:sr-only">PPh 4(2) - {{ __('finance.invoice_ui.amount_rp') }}</label>
                            <input id="pph42-amount" type="number" step="0.01" min="0" name="pph_4_2_amount" class="ui-input ui-input--sm ui-tabular-nums" placeholder="{{ __('finance.invoice_ui.amount_rp') }}" value="{{ $pph42AmountVal }}">
                        </div>
                    </div>

                    <div class="ui-invoice-verify__tax-row" data-fv-tax-row data-pph-toggle="true" data-pph-active="{{ $pph21AppVal ? 'true' : 'false' }}">
                        <label for="pph21-app" class="ui-invoice-verify__tax-label tw:cursor-pointer">
                            <input type="checkbox" class="ui-check tw:mt-0" name="pph_21_applicable" id="pph21-app" value="1" @checked($pph21AppVal)>
                            <span>PPh 21</span>
                        </label>
                        <div class="ui-invoice-verify__tax-inputs">
                            <label for="pph21-amount" class="tw:sr-only">PPh 21 - {{ __('finance.invoice_ui.amount_rp') }}</label>
                            <input id="pph21-amount" type="number" step="0.01" min="0" name="pph_21_amount" class="ui-input ui-input--sm ui-tabular-nums" placeholder="{{ __('finance.invoice_ui.amount_rp') }}" value="{{ $pph21AmountVal }}">
                        </div>
                    </div>

                    <div class="ui-invoice-verify__tax-row ui-invoice-verify__tax-row--top" data-fv-tax-row>
                        <label for="tax-notes" class="ui-invoice-verify__tax-label">{{ __('local_invoice.labels.tax_notes') }}</label>
                        <div class="ui-invoice-verify__tax-inputs">
                            <textarea id="tax-notes" name="tax_notes" class="ui-textarea" rows="2" maxlength="2000" placeholder="{{ __('finance.invoice_ui.tax_notes') }}">{{ $taxNotesVal }}</textarea>
                        </div>
                    </div>
                </div>

                <div class="ui-invoice-verify__ledger" data-fv-net-ledger data-net-invalid="false">
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                        <span class="tw:text-ui-xs tw:font-bold tw:text-on-surface">{{ __('finance.verify_ui.net_summary_title') }}</span>
                        <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.verify_ui.tax_preview_note') }}</span>
                    </div>

                    <div class="ui-invoice-verify__ledger-grid">
                        <div class="ui-invoice-verify__ledger-cell">
                            <span class="ui-invoice-verify__ledger-key">{{ __('finance.verify_ui.net_dpp') }}</span>
                            <span class="ui-invoice-verify__ledger-val" data-fv-ledger-dpp>Rp 0</span>
                        </div>
                        <div class="ui-invoice-verify__ledger-cell">
                            <span class="ui-invoice-verify__ledger-key">{{ __('finance.verify_ui.net_ppn') }}</span>
                            <span class="ui-invoice-verify__ledger-val" data-fv-ledger-ppn>+Rp 0</span>
                        </div>
                        <div class="ui-invoice-verify__ledger-cell">
                            <span class="ui-invoice-verify__ledger-key">{{ __('finance.verify_ui.net_pph_total') }}</span>
                            <span class="ui-invoice-verify__ledger-val" data-fv-ledger-pph>Rp 0</span>
                        </div>
                        <div class="ui-invoice-verify__ledger-cell ui-invoice-verify__ledger-cell--total">
                            <span class="ui-invoice-verify__ledger-key">{{ __('finance.verify_ui.net_payable') }}</span>
                            <span class="ui-invoice-verify__ledger-val" data-fv-ledger-net>Rp 0</span>
                        </div>
                    </div>

                    <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" data-fv-net-error hidden>
                        {{ __('finance.verify_ui.net_positive_error') }}
                    </p>
                </div>
            </div>
        </fieldset>

        @unless($isLocked)
            <div class="ui-invoice-verify__section-footer">
                <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('finance.labels.tax_help') }}</span>
                <x-ui.button id="btn-submit-section-b" type="submit" variant="primary" size="sm">
                    <x-ui.icon name="save" size="sm" />
                    <span data-fv-submit-label>{{ __('finance.actions.save_b') }}</span>
                </x-ui.button>
            </div>
        @endunless
    </form>
</section>
