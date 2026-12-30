@extends('layouts.app')

@section('title', __('supplier.copy.quotation_price_form_adasi_portal'))
@section('page-title', __('supplier.copy.create_quotation'))

@section('content')
<div class="quotation-page tw:grid tw:min-w-0 tw:max-w-full tw:gap-4">
    <x-ui.page-header
        :title="$quotation?->status === 'revision_requested' ? __('supplier.audit_ui.revise_quotation') : __('supplier.copy.create_quotation')"
        :eyebrow="__('supplier.copy.supplier_proposal_entry')"
        :description="__($shipmentMtcEnabled ? 'supplier.page.quotation_help_shipment_mtc' : 'supplier.page.quotation_help', ['reference' => $pr->pr_number ?? __('terms.purchase_requisition')])"
        :breadcrumbs="[
            __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
            __('purchasing.breadcrumbs.quotation_periods') => route('supplier.quotations.index'),
            ($pr->period->display_label ?? __('purchasing.breadcrumbs.requisitions')) => route('supplier.quotations.period', $pr->period_id),
            ($quotation?->status === 'revision_requested' ? __('purchasing.breadcrumbs.revise_quotation') : __('purchasing.breadcrumbs.submit_quotation')) => null,
        ]"
    >
        <x-slot:meta>
            @if($quotation?->status === 'revision_requested')
                <span class="ui-status-chip ui-status-chip--warning">
                    <x-ui.icon name="rotate-ccw" size="sm" class="tw:me-1" />{{ __('supplier.copy.revision_requested') }}
                </span>
            @else
                <span class="ui-status-chip ui-status-chip--neutral">
                    <x-ui.icon name="square-pen" size="sm" class="tw:me-1" />{{ __('supplier.copy.new_offer') }}
                </span>
            @endif
        </x-slot:meta>
        <x-slot:actions>
            <x-ui.button :href="route('supplier.quotations.period', $pr->period_id)" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('supplier.copy.back_to_requisitions') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Mid-form Cancellation Alert (assertive live region in active non-inert DOM) --}}
    <div
        data-quotation-cancelled-banner
        role="alert"
        tabindex="-1"
        hidden
        class="tw:rounded-ui-md tw:border tw:border-error tw:bg-error-container tw:p-4 tw:text-on-error-container"
    >
        <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
            <div class="tw:flex tw:min-w-0 tw:items-start tw:gap-3">
                <x-ui.icon name="x-circle" size="md" class="tw:mt-0.5 tw:shrink-0" aria-hidden="true" />
                <div class="tw:min-w-0">
                    <p class="tw:m-0 tw:text-ui-sm tw:font-semibold">{{ __('supplier_requests.availability.banner_title') }}</p>
                    <p data-quotation-cancelled-message class="tw:m-0 tw:mt-1 tw:text-ui-xs">{{ __('supplier_requests.availability.pr_cancelled_banner') }}</p>
                </div>
            </div>
            <x-ui.button
                :href="route('supplier.requests.show', $pr)"
                variant="outline"
                size="sm"
                data-quotation-cancelled-link
            >
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('supplier_requests.availability.view_summary_action') }}</span>
            </x-ui.button>
        </div>
    </div>

    {{-- Main Sectioned Form --}}
    <form
        id="quotationForm"
        class="quotation-form"
        action="{{ route('supplier.quotations.store', $pr) }}"
        method="POST"
        enctype="multipart/form-data"
        data-async-submit
        data-quotation-availability-guard
        data-pr-hash="{{ $pr->hash }}"
        data-availability-url="{{ route('supplier.quotations.availability', $pr) }}"
        data-detail-url="{{ route('supplier.requests.show', $pr) }}"
        data-draft-key="quotation_draft_{{ (int) auth()->id() }}_{{ $pr->hash }}"
        data-pr-cancelled-message="{{ __('supplier_requests.availability.pr_cancelled_banner') }}"
        data-invitation-cancelled-message="{{ __('supplier_requests.availability.invitation_cancelled_banner') }}"
        data-fallback-cancelled-message="{{ __('supplier_requests.availability.pr_cancelled_banner') }}"
    >
        @csrf
        <input type="hidden" name="action" id="formAction" value="draft">

        <div class="tw:grid tw:gap-5">
            {{-- Section 1: Procurement Context --}}
            <x-ui.form-section
                :title="__('supplier.copy.procurement_context')"
                :description="__('supplier.copy.general_requisition_parameters_and_notes_established_by_adasi_purchasing')"
            >
                <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2 tw:lg:grid-cols-3">
                    <div class="tw:p-2.5 tw:bg-surface-low tw:border tw:border-outline-variant tw:rounded-ui-md">
                        <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.procurement_period') }}</div>
                        <div class="tw:font-bold tw:text-on-surface tw:text-ui-sm tw:mt-0.5">{{ $pr->period->display_label }}</div>
                    </div>
                    <div class="tw:p-2.5 tw:bg-surface-low tw:border tw:border-outline-variant tw:rounded-ui-md">
                        <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.requisition_reference') }}</div>
                        <div class="tw:font-bold tw:text-primary tw:text-ui-sm tw:mt-0.5">{{ $pr->pr_number ?? 'PR -' }}</div>
                    </div>
                    <div class="tw:min-w-0 tw:sm:col-span-2 tw:lg:col-span-1 tw:p-2.5 tw:bg-surface-low tw:border tw:border-outline-variant tw:rounded-ui-md">
                        <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('supplier.copy.purchasing_instructions') }}</div>
                        <div class="tw:text-on-surface tw:text-ui-xs tw:mt-0.5">{{ $pr->notes ?: __('supplier.copy.no_additional_notes_provided') }}</div>
                    </div>
                </div>

                <div class="tw:mt-3">
                    @include('partials.procurement-logistics', ['port' => $pr->port_of_discharge, 'incoterm' => $pr->incoterm])
                </div>

                @php $deadlineLocks = $pr->quotation_deadline_at !== null && $quotation?->status !== 'revision_requested'; @endphp
                <div class="tw:mt-3 tw:p-2.5 tw:bg-surface-low tw:border tw:border-outline-variant tw:rounded-ui-md">
                    <div class="tw:text-on-surface-variant tw:text-ui-xs tw:font-semibold tw:uppercase">{{ __('procurement.deadline.label') }}</div>
                    <div class="tw:text-on-surface tw:text-ui-sm tw:mt-0.5">
                        <x-procurement.quotation-deadline
                            :pr="$pr"
                            :lock-selector="$deadlineLocks ? '#btnSubmitQuotation' : null"
                            reason-id="quotationDeadlineReason"
                            :reason-text="__('procurement.deadline.closed_reason')"
                        />
                    </div>
                    @if($pr->hasSealedOffers())
                        <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('procurement.sealed.supplier_notice') }}</p>
                    @endif
                </div>
            </x-ui.form-section>

            {{-- Section 2: Commercial Terms & Logistics --}}
            <x-ui.form-section
                :title="__('supplier.copy.commercial_terms_and_logistics')"
                :description="__('supplier.copy.specify_estimated_delivery_timeline_proposal_validity_duration_and_payment_arrangements')"
            >
                <x-ui.alert id="allUnavailableTermsNotice" tone="info" class="tw:mb-4 tw:hidden">
                    {{ __('common.final_review.all_unavailable') }}
                </x-ui.alert>

                <div class="tw:grid tw:gap-4 tw:sm:grid-cols-2">
                    <x-ui.date-picker
                        name="estimated_delivery"
                        :label="__('supplier.copy.supplier_estimate_delivery')"
                        :value="optional($quotation?->estimated_delivery)->format('Y-m-d')"
                        :helper="__('supplier.copy.estimated_date_material_will_be_ready_for_dispatch_from_your_facility')"
                        required
                    />
                    <x-ui.date-picker
                        name="validity_period"
                        id="validityPeriod"
                        :label="__('supplier.copy.quotation_valid_until')"
                        :value="optional($quotation?->validity_period)->format('Y-m-d')"
                        :min="now()->toDateString()"
                        :helper="__('supplier.copy.required_for_final_submission_prices_remain_firm_until_this_date')"
                    />
                    <x-ui.textarea
                        name="payment_terms"
                        :label="__('supplier.copy.payment_terms')"
                        :rows="2"
                        maxlength="100"
                        required
                        :placeholder="__('supplier.copy.e_g_t_t_30_days_after_b_l_date_l_c_at_sight_cad')"
                        :value="$revisionDraftVersion ? $quotation->payment_terms : ($quotation->payment_terms ?? 'TT 30 Days')"
                    />
                    <x-ui.textarea
                        name="general_notes"
                        :label="__('supplier.copy.general_supplier_notes')"
                        :rows="2"
                        :placeholder="__('supplier.copy.e_g_cif_tanjung_priok_sea_freight_in_wooden_cases_valid_14_days')"
                        :value="$quotation->general_notes ?? ''"
                    />
                </div>
            </x-ui.form-section>

            {{-- Section 3: Status & Follow-up --}}
            <x-ui.form-section
                :title="__('procurement.quotation.status_follow_up')"
                :description="__('procurement.quotation.status_follow_up_description')"
                data-quotation-section="status"
            >
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    <span class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:text-on-surface-variant">{{ __('procurement.quotation.current_status') }}</span>
                    @if($quotation)
                        <x-status-badge type="quotation" :status="$quotation->status" />
                    @else
                        <span class="ui-status-chip ui-status-chip--neutral">{{ __('procurement.quotation.not_yet_submitted') }}</span>
                    @endif
                </div>
                @if($quotation?->status === 'revision_requested')
                    <x-ui.alert tone="warning" :title="__('supplier.copy.quotation_revision_requested')" class="tw:mt-3">
                        {{ __('supplier.copy.purchasing_asked_this_quotation_to_be_resubmitted_update_unit_prices_delivery_schedule_validity_date') }}
                        @if($revisionDraftItemsChanged)
                            <p class="tw:mt-2 tw:mb-0">{{ __('supplier.copy.revision_draft_items_changed') }}</p>
                        @endif
                    </x-ui.alert>
                @endif
                @if($revisionDraftSavedAt)
                    <p class="tw:mt-2 tw:mb-0 tw:text-ui-sm tw:text-on-surface-variant">{{ __('supplier.copy.revision_draft_saved_at', ['time' => $revisionDraftSavedAt]) }}</p>
                @endif
                @if($quotation?->reviewer_notes)
                    <div class="tw:mt-3 tw:p-2.5 tw:bg-warning-container tw:border tw:border-warning tw:rounded-ui-md tw:text-ui-xs tw:text-warning-container-foreground">
                        <span class="tw:font-bold tw:block tw:mb-0.5"><x-ui.icon name="square-pen" size="sm" class="tw:me-1" />{{ __('supplier.copy.purchasing_reviewer_notes') }}</span>
                        {{ $quotation->reviewer_notes }}
                    </div>
                @elseif($quotation?->status !== 'revision_requested')
                    <p class="tw:m-0 tw:mt-2 tw:text-ui-xs tw:text-on-surface-variant">{{ __('procurement.quotation.no_follow_up') }}</p>
                @endif
            </x-ui.form-section>

            {{-- Section 4: Detail Quotation (material pricing & availability) --}}
            <x-ui.form-section
                class="quotation-material-section"
                :title="__('supplier.copy.material_commercial_offer')"
                :description="__($shipmentMtcEnabled ? 'supplier.copy.specify_your_availability_dimensions_and_price_per_kg_shipment_mtc' : 'supplier.copy.specify_your_availability_dimensions_price_per_kg_and_attach_mtc_certificates')"
            >
                <x-slot:actions>
                    <div class="quotation-material-toolbar tw:flex tw:min-w-0 tw:items-center tw:gap-2 tw:flex-wrap tw:justify-end">
                        {{-- Autosave Indicator --}}
                        <span id="autoSaveBadge" class="ui-status-chip ui-status-chip--success tw:hidden">
                            <x-ui.icon name="check" size="sm" class="tw:me-1" />{{ __('supplier.copy.draft_saved') }}
                        </span>

                        {{-- Import Controls --}}
                        @include('supplier.quotations._import_controls')

                        {{-- Copy All Requested --}}
                        <x-ui.button type="button" id="copyAllRequested" variant="outline" size="sm">
                            <x-ui.icon name="clipboard-check" size="sm" />
                            <span>{{ __('supplier.copy.copy_all_requested_values') }}</span>
                        </x-ui.button>

                        {{-- Currency Select --}}
                        <div class="tw:flex tw:items-center tw:gap-1.5 tw:ps-2 tw:border-s tw:border-outline-variant">
                            <label for="quotationCurrency" class="tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-0">{{ __('supplier.copy.currency_b66c8f') }}</label>
                            <select name="currency" id="quotationCurrency" class="ui-select ui-select--sm tw:font-bold @error('currency') is-invalid @enderror" style="width: 100px;" required>
                                <option value="" disabled @selected($supplierCurrency === '')>{{ __('supplier.copy.select') }}</option>
                                @foreach($currencyOptions as $currency)
                                    <option value="{{ $currency }}" @selected(old('currency', $supplierCurrency) === $currency)>{{ $currency }}</option>
                                @endforeach
                            </select>
                            @error('currency')
                                <div class="ui-field-error">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </x-slot:actions>

                <x-ui.alert id="currencyRateWarning" tone="warning" :title="__('supplier.copy.exchange_rate_required')" class="tw:mb-2 {{ $supplierCurrency && ! $supplierRate ? '' : 'tw:hidden' }}">
                    {{ __('supplier.copy.exchange_rate_for') }} <strong id="currencyWarningLabel">{{ $supplierCurrency ?: '-' }}</strong> {{ __('supplier.copy.is_not_recorded_in_master_exchange_rates_contact_admin_before_final_submission') }}
                </x-ui.alert>

                @if($surplusOffersAllowed)
                    <x-ui.alert tone="info" class="tw:mb-2">{{ __('procurement.quotation.surplus_hint') }}</x-ui.alert>
                @endif
                @php
                    $quotationDimensionOrder = \App\Models\PrItem::FIXED_DIMENSION_ORDER;
                    $quotationScalarDimensionOrder = array_values(array_filter(
                        $quotationDimensionOrder,
                        static fn (string $field): bool => $field !== 'length',
                    ));
                @endphp

                {{-- Material Entry Table --}}
                <div class="tw:border tw:border-outline-variant tw:rounded-ui-md tw:overflow-hidden">
                    <div id="quotationTableScrollHint" class="tw:bg-surface-low tw:border-b tw:border-outline-variant tw:px-3 tw:py-1.5 tw:text-on-surface-variant tw:text-ui-xs tw:flex tw:items-center tw:gap-1.5">
                        <x-ui.icon name="move-horizontal" size="sm" />
                        <span>{{ __('supplier.copy.scroll_horizontally_to_compare_requested_and_offer_values_for_each_material') }}</span>
                    </div>

                    <div class="ui-table-responsive quotation-table-scroll ui-table-sticky" role="region" tabindex="0" aria-label="{{ __('supplier.copy.material_quotation_price_entry') }}" aria-describedby="quotationTableScrollHint">
                        <table class="ui-table ui-table--bordered tw:align-middle tw:m-0 quotation-items-table tw:text-ui-xs @unless($shipmentMtcEnabled) has-mtc-column @endunless" data-adasi-matrix>
                            <caption class="tw:sr-only">{{ __('supplier.copy.supplier_quotation_entry_table_with_paired_requested_and_offer_rows_for_each_material') }}</caption>
                            <colgroup>
                                <col class="quotation-col-number">
                                <col class="quotation-col-material">
                                <col class="quotation-col-row-type">
                                <col class="quotation-col-qty">
                                <col class="quotation-col-dimension">
                                <col class="quotation-col-dimension">
                                <col class="quotation-col-dimension">
                                <col class="quotation-col-dimension">
                                <col class="quotation-col-length">
                                <col class="quotation-col-weight">
                                <col class="quotation-col-total-weight">
                                <col class="quotation-col-commercial">
                                <col class="quotation-col-amount">
                                <col class="quotation-col-notes">
                                @unless($shipmentMtcEnabled)
                                <col class="quotation-col-mtc">
                                @endunless
                                <col class="quotation-col-availability">
                            </colgroup>
                            <thead class="tw:text-center">
                                <tr class="quotation-field-header">
                                    <th scope="col" class="quotation-sticky-number" data-matrix-sticky="start" data-matrix-col="number">{{ __('supplier.copy.no') }}</th>
                                    <th scope="col" class="quotation-sticky-material ui-table-sticky-col" data-matrix-sticky="start" data-matrix-col="material">{{ __('supplier.copy.material') }}</th>
                                    <th scope="col" class="quotation-sticky-row-type" data-matrix-sticky="start" data-matrix-col="row-type">{{ __('supplier.copy.row_type') }}</th>
                                    <th scope="col">{{ __('supplier.copy.qty') }}</th>
                                    @foreach($quotationDimensionOrder as $dimensionField)
                                        <th scope="col">{{ \App\Models\PrItem::dimensionLabel($dimensionField) }}</th>
                                    @endforeach
                                    <th scope="col">{{ __('supplier.copy.kg_per_unit') }}</th>
                                    <th scope="col">{{ __('supplier.copy.total_kg') }}</th>
                                    <th scope="col">{{ __('supplier.copy.price_kg') }}<span class="currency-label">{{ $supplierCurrency ?: '-' }}</span>)</th>
                                    <th scope="col">{{ __('supplier.copy.amount') }}<span class="currency-label">{{ $supplierCurrency ?: '-' }}</span>)</th>
                                    <th scope="col">{{ __('supplier.copy.notes') }}</th>
                                    @unless($shipmentMtcEnabled)
                                    <th scope="col">MTC</th>
                                    @endunless
                                    <th scope="col">{{ __('supplier.copy.availability') }}</th>
                                </tr>
                            </thead>
                            @foreach($pr->items as $index => $item)
                                @php
                                    $qItem = $quotation?->items?->firstWhere('pr_item_id', $item->id);
                                    $mtcAttachment = $qItem?->attachments?->first();
                                    $relevantDimensions = \App\Models\PrItem::relevantDimensionFields($item->shape);
                                    $storedLength = '';
                                    if ($qItem?->available_length_min !== null && $qItem?->available_length_max !== null) {
                                        $storedLength = \App\Models\PrItem::formatDimensionValue($qItem->available_length_min)
                                            .'-'.\App\Models\PrItem::formatDimensionValue($qItem->available_length_max);
                                    } elseif ($qItem?->available_length !== null) {
                                        $storedLength = \App\Models\PrItem::formatDimensionValue($qItem->available_length);
                                    }
                                    $availabilityInput = old("items.{$index}.is_available", $qItem?->is_available ?? true);
                                    $itemIsAvailable = \App\Models\QuotationItem::normalizeAvailabilityState($availabilityInput);
                                    $manualWeightOverride = old(
                                        "items.{$index}.offered_weight_manual_override",
                                        $qItem?->is_estimated_weight ? '1' : '0',
                                    );
                                @endphp
                                <tbody
                                    class="quotation-item-group"
                                    data-pr-item-id="{{ $item->id }}"
                                    data-material-name="{{ $item->material_name }}"
                                    data-shape="{{ $item->shape }}"
                                    data-density-profile="{{ $item->materialMaster?->density_profile ?? 'steel' }}"
                                    data-requested-qty="{{ $item->quantity_value }}"
                                    data-requested-weight="{{ $item->weight_needed }}"
                                    data-requested-total-weight="{{ $item->total_weight }}"
                                >
                                    <tr class="quotation-requested-row">
                                        <td rowspan="2" class="tw:text-center quotation-sticky-number tw:text-on-surface-variant ui-tabular-nums" data-matrix-sticky="start" data-matrix-col="number">{{ $index + 1 }}</td>
                                        <td rowspan="2" class="quotation-sticky-material ui-table-sticky-col tw:align-top" data-matrix-sticky="start" data-matrix-col="material">
                                            <div class="tw:font-bold tw:text-on-surface" data-quotation-material-label>{{ $item->material_name }}</div>
                                            <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-0.5">
                                                {{ $item->hs_code ? 'HS '.$item->hs_code.' · ' : '' }}{{ $item->shape ?: '-' }}
                                            </div>
                                            @if($item->remark)
                                                <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-1">{{ $item->remark }}</div>
                                            @endif
                                            <x-ui.button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                class="copy-from-pr-btn tw:mt-2"
                                                data-requested-qty="{{ $item->quantity_value }}"
                                                data-requested-thickness="{{ $item->thickness !== null ? (float) $item->thickness : '' }}"
                                                data-requested-d-outer="{{ $item->d_outer !== null ? (float) $item->d_outer : '' }}"
                                                data-requested-d-inner="{{ $item->d_inner !== null ? (float) $item->d_inner : '' }}"
                                                data-requested-width="{{ $item->width !== null ? (float) $item->width : '' }}"
                                                data-requested-length="{{ $item->length !== null ? (float) $item->length : '' }}"
                                                data-requested-weight="{{ $item->weight_needed }}"
                                                :title="__('supplier.copy.copy_requested_quantity_dimensions_and_kg_unit_into_the_offer_row')"
                                            >
                                                <x-ui.icon name="clipboard-check" size="sm" /> {{ __('supplier.copy.copy_requested') }}
                                            </x-ui.button>
                                            <input type="hidden" name="items[{{ $index }}][pr_item_id]" value="{{ $item->id }}">
                                            <input type="hidden" name="items[{{ $index }}][is_available]" class="item-availability-input" value="{{ $itemIsAvailable ? '1' : '0' }}">
                                            @error("items.{$index}.pr_item_id")
                                                <div class="tw:text-error tw:text-ui-xs tw:mt-1">{{ $message }}</div>
                                            @enderror
                                        </td>
                                        <td class="quotation-sticky-row-type" data-matrix-sticky="start" data-matrix-col="row-type"><span class="quotation-row-label">{{ __('supplier.copy.requested') }}</span></td>
                                        <td class="tw:text-center tw:font-semibold ui-tabular-nums">{{ $item->quantity_value }}</td>
                                        @foreach($quotationScalarDimensionOrder as $dimension)
                                            <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant">
                                                {{ in_array($dimension, $relevantDimensions, true) ? \App\Support\NumberFormat::maxDecimals($item->{$dimension}) : '—' }}
                                            </td>
                                        @endforeach
                                        <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant">
                                            {{ in_array('length', $relevantDimensions, true) ? \App\Support\NumberFormat::maxDecimals($item->length) : '—' }}
                                        </td>
                                        <td class="tw:text-end ui-tabular-nums tw:text-on-surface-variant">{{ \App\Support\NumberFormat::maxDecimals($item->weight_needed) }}</td>
                                        <td class="tw:text-end tw:font-semibold ui-tabular-nums">{{ \App\Support\NumberFormat::maxDecimals($item->total_weight) }}</td>
                                        <td class="tw:text-end ui-tabular-nums requested-price-display">—</td>
                                        <td class="tw:text-end ui-tabular-nums">
                                            <span class="requested-amount-display quotation-calculated" aria-live="polite">—</span>
                                        </td>
                                        <td class="tw:text-start tw:text-on-surface-variant">{{ $item->remark ?: '—' }}</td>
                                        @unless($shipmentMtcEnabled)
                                        <td class="tw:text-center tw:text-on-surface-variant">—</td>
                                        @endunless
                                        <td class="tw:text-center"><span class="ui-status-chip ui-status-chip--neutral">{{ __('supplier.copy.requested') }}</span></td>
                                    </tr>
                                    <tr class="quotation-offer-row {{ $itemIsAvailable ? '' : 'is-unavailable' }}">
                                        <td class="quotation-sticky-row-type" data-matrix-sticky="start" data-matrix-col="row-type"><span class="quotation-row-label quotation-row-label--offer">{{ __('supplier.copy.offer') }}</span></td>
                                        <td>
                                            <input
                                                id="availableQty{{ $index }}"
                                                type="number"
                                                min="1"
                                                @unless($surplusOffersAllowed) max="{{ $item->quantity_value }}" @endunless
                                                step="1"
                                                name="items[{{ $index }}][available_qty]"
                                                class="ui-input ui-input--sm availability-input offer-disable-when-unavailable quotation-editable tw:text-end ui-tabular-nums @error("items.{$index}.available_qty") is-invalid @enderror"
                                                data-availability-field="qty"
                                                value="{{ old("items.{$index}.available_qty", $qItem?->available_qty) }}"
                                                aria-label="{{ $surplusOffersAllowed
                                                    ? __('procurement.quotation.offer_quantity_a11y', ['material' => $item->material_name, 'requested' => $item->quantity_value])
                                                    : __('supplier.a11y.offer_quantity', ['material' => $item->material_name, 'maximum' => $item->quantity_value]) }}"
                                                aria-describedby="availableQtyFeedback{{ $index }}"
                                            >
                                            <div id="availableQtyFeedback{{ $index }}" class="ui-field-error offer-qty-feedback @error("items.{$index}.available_qty") tw:block @enderror">
                                                @error("items.{$index}.available_qty"){{ $message }}@enderror
                                            </div>
                                        </td>
                                        @foreach($quotationScalarDimensionOrder as $dimension)
                                            <td>
                                                @if(in_array($dimension, $relevantDimensions, true))
                                                    <input
                                                        type="number"
                                                        min="0.0001"
                                                        step="0.0001"
                                                        name="items[{{ $index }}][available_{{ $dimension }}]"
                                                        class="ui-input ui-input--sm availability-input offer-disable-when-unavailable quotation-editable tw:text-end ui-tabular-nums @error("items.{$index}.available_{$dimension}") is-invalid @enderror"
                                                        data-availability-field="{{ $dimension }}"
                                                        value="{{ old("items.{$index}.available_{$dimension}", $qItem?->{'available_'.$dimension}) }}"
                                                        aria-label="{{ __('supplier.a11y.offer_dimension', ['dimension' => \App\Models\PrItem::dimensionLabel($dimension), 'material' => $item->material_name]) }}"
                                                    >
                                                    @error("items.{$index}.available_{$dimension}")<div class="ui-field-error tw:block" data-matrix-cell-error>{{ $message }}</div>@enderror
                                                @else
                                                    <div class="tw:text-center tw:text-on-surface-variant" aria-label="{{ __('supplier.copy.not_applicable') }}">—</div>
                                                @endif
                                            </td>
                                        @endforeach
                                        <td>
                                            @if(in_array('length', $relevantDimensions, true))
                                                <input
                                                    id="availableLength{{ $index }}"
                                                    type="text"
                                                    inputmode="decimal"
                                                    name="items[{{ $index }}][available_length_input]"
                                                    class="ui-input ui-input--sm availability-input offer-length-input offer-disable-when-unavailable quotation-editable tw:text-end ui-tabular-nums @error("items.{$index}.available_length_input") is-invalid @enderror"
                                                    data-availability-field="length"
                                                    value="{{ old("items.{$index}.available_length_input", $storedLength) }}"
                                                    placeholder="{{ __('supplier.copy.length_placeholder') }}"
                                                    aria-label="{{ __('supplier.a11y.offer_length', ['material' => $item->material_name]) }}"
                                                    aria-describedby="availableLengthHelp{{ $index }} availableLengthFeedback{{ $index }}"
                                                >
                                                <div id="availableLengthHelp{{ $index }}" class="quotation-value-secondary">{{ __('supplier.copy.exact_or_min_max') }}</div>
                                                <div id="availableLengthFeedback{{ $index }}" class="ui-field-error offer-length-feedback @error("items.{$index}.available_length_input") tw:block @enderror">
                                                    @error("items.{$index}.available_length_input"){{ $message }}@enderror
                                                </div>
                                            @else
                                                <div class="tw:text-center tw:text-on-surface-variant" aria-label="{{ __('supplier.copy.not_applicable') }}">—</div>
                                            @endif
                                        </td>
                                        <td>
                                            <div class="offer-weight-control">
                                                <input
                                                    type="number"
                                                    min="0.0001"
                                                    step="0.0001"
                                                    name="items[{{ $index }}][offered_weight_per_unit]"
                                                    class="ui-input ui-input--sm offered-weight-input offer-disable-when-unavailable quotation-editable tw:text-end ui-tabular-nums @error("items.{$index}.offered_weight_per_unit") is-invalid @enderror"
                                                    value="{{ old("items.{$index}.offered_weight_per_unit", $qItem?->offered_weight_per_unit) }}"
                                                    aria-label="{{ __('supplier.a11y.offer_weight', ['material' => $item->material_name]) }}"
                                                >
                                                <span class="ui-status-chip ui-status-chip--warning offer-weight-indicator {{ $manualWeightOverride ? '' : 'tw:hidden' }}">{{ __('supplier.copy.est_weight') }}</span>
                                            </div>
                                            <input type="hidden" name="items[{{ $index }}][offered_weight_manual_override]" class="offered-weight-manual-override" value="{{ $manualWeightOverride }}">
                                            @error("items.{$index}.offered_weight_per_unit")<div class="ui-field-error tw:block" data-matrix-cell-error>{{ $message }}</div>@enderror
                                        </td>
                                        <td class="tw:text-end ui-tabular-nums">
                                            <span class="offer-total-weight-display quotation-calculated" aria-live="polite">—</span>
                                        </td>
                                        <td>
                                            <input
                                                type="number"
                                                step="0.0001"
                                                min="0.0001"
                                                name="items[{{ $index }}][price_per_kg]"
                                                class="ui-input ui-input--sm price-input offer-disable-when-unavailable quotation-editable tw:text-end ui-tabular-nums @error("items.{$index}.price_per_kg") is-invalid @enderror"
                                                value="{{ old("items.{$index}.price_per_kg", $qItem?->price_per_kg) }}"
                                                aria-label="{{ __('supplier.a11y.price_weight', ['material' => $item->material_name]) }}"
                                                placeholder="{{ __('supplier.copy.e_g_4_2500') }}"
                                            >
                                            @error("items.{$index}.price_per_kg")<div class="ui-field-error tw:block" data-matrix-cell-error>{{ $message }}</div>@enderror
                                        </td>
                                        <td class="tw:text-end ui-tabular-nums">
                                            <span class="offer-amount-display quotation-calculated" aria-live="polite">—</span>
                                        </td>
                                        <td class="quotation-notes-cell">
                                            @php $currentNote = old("items.{$index}.notes", $qItem?->notes); @endphp
                                            <textarea
                                                name="items[{{ $index }}][notes]"
                                                class="quotation-item-notes quotation-editable @error("items.{$index}.notes") is-invalid @enderror"
                                                data-matrix-note-field
                                                aria-label="{{ __('supplier.a11y.offer_notes', ['material' => $item->material_name]) }}"
                                                tabindex="-1"
                                            >{{ $currentNote }}</textarea>

                                            <button
                                                type="button"
                                                class="quotation-notes-trigger ui-motion ui-focus-ring @error("items.{$index}.notes") is-invalid @enderror {{ !empty($currentNote) ? 'has-notes' : '' }}"
                                                data-notes-trigger
                                                data-matrix-note-trigger
                                                data-matrix-cell
                                                aria-haspopup="dialog"
                                                aria-expanded="false"
                                                aria-label="{{ __('supplier.a11y.edit_notes', ['material' => $item->material_name]) }}"
                                                title="{{ $currentNote ?: __('supplier.copy.click_to_add_notes') }}"
                                            >
                                                <x-ui.icon name="file-text" size="sm" class="quotation-notes-trigger__icon" aria-hidden="true" />
                                                <span class="quotation-notes-trigger__text tw:truncate">{{ $currentNote ?: __('supplier.copy.add_note') }}</span>
                                                @if(!empty($currentNote))
                                                    <span class="quotation-notes-trigger__badge" title="{{ __('supplier.copy.note_entered') }}" aria-hidden="true"></span>
                                                @endif
                                            </button>
                                            @error("items.{$index}.notes")<div class="ui-field-error tw:block" data-matrix-cell-error>{{ $message }}</div>@enderror

                                            <div class="quotation-notes-popover" data-notes-popover data-matrix-note-popover hidden role="dialog" aria-modal="false" aria-label="{{ __('supplier.a11y.offer_notes', ['material' => $item->material_name]) }}">
                                                <div class="quotation-notes-popover__header">
                                                    <div>
                                                        <span class="quotation-notes-popover__title">{{ __('supplier.copy.offer_notes') }}</span>
                                                        <span class="quotation-notes-popover__subtitle tw:truncate">{{ $item->material_name }}</span>
                                                    </div>
                                                    <button type="button" class="quotation-notes-popover__close ui-focus-ring" data-notes-cancel data-matrix-note-cancel aria-label="{{ __('supplier.copy.close_notes_popover') }}">
                                                        <x-ui.icon name="x" size="sm" />
                                                    </button>
                                                </div>
                                                <div class="quotation-notes-popover__body">
                                                    <textarea
                                                        class="ui-textarea tw:text-ui-xs tw:px-2 tw:py-1 quotation-notes-draft"
                                                        data-matrix-note-draft
                                                        rows="4"
                                                        placeholder="{{ __('supplier.copy.e_g_mill_tolerance_0_5mm_prime_grade_mtc_included') }}"
                                                        aria-label="{{ __('supplier.a11y.draft_notes', ['material' => $item->material_name]) }}"
                                                    >{{ $currentNote }}</textarea>
                                                    <div class="quotation-notes-popover__hint">{{ __('supplier.copy.provide_tolerances_specs_or_availability_details') }}</div>
                                                </div>
                                                <div class="quotation-notes-popover__footer">
                                                    <x-ui.button type="button" variant="ghost" size="sm" class="quotation-notes-btn-cancel" data-notes-cancel data-matrix-note-cancel>{{ __('supplier.copy.cancel') }}</x-ui.button>
                                                    <x-ui.button type="button" variant="primary" size="sm" class="quotation-notes-btn-save" data-notes-save data-matrix-note-save>
                                                        <x-ui.icon name="check" size="sm" /> {{ __('supplier.copy.save') }}
                                                    </x-ui.button>
                                                </div>
                                            </div>
                                        </td>
                                        @unless($shipmentMtcEnabled) {{-- Mission 05: MTC moved to the shipment --}}
                                        <td>
                                            @php $hasMtc = !empty($mtcAttachment); @endphp
                                            <div class="mtc-upload-container @error("items.{$index}.mtc_file") tw:border-error @enderror" data-mtc-container data-existing-attachment-id="{{ $mtcAttachment?->id ?? '' }}">
                                                <input
                                                    id="mtcFile{{ $index }}"
                                                    type="file"
                                                    name="items[{{ $index }}][mtc_file]"
                                                    class="tw:sr-only mtc-file-input offer-disable-when-unavailable @error("items.{$index}.mtc_file") is-invalid @enderror"
                                                    accept=".pdf,.jpg,.jpeg,.png"
                                                    aria-label="{{ __('supplier.a11y.mtc_file', ['material' => $item->material_name]) }}"
                                                    aria-describedby="mtcFileHelp{{ $index }}"
                                                >
                                                <input
                                                    type="hidden"
                                                    name="items[{{ $index }}][copy_from_attachment_id]"
                                                    class="mtc-copy-attachment-id"
                                                    value=""
                                                >
                                                <input
                                                    type="hidden"
                                                    name="items[{{ $index }}][keep_existing_attachment]"
                                                    class="mtc-keep-existing-attachment"
                                                    value="{{ $hasMtc ? '1' : '0' }}"
                                                >

                                                {{-- State 1: Empty State (Upload MTC Button) --}}
                                                <div class="mtc-empty-state {{ $hasMtc ? 'tw:hidden' : '' }}" data-mtc-empty>
                                                    <label for="mtcFile{{ $index }}" class="mtc-file-label ui-motion ui-focus-ring" title="{{ __('supplier.copy.accepted_files_pdf_jpg_or_png_maximum_5mb') }}">
                                                        <x-ui.icon name="paperclip" size="sm" class="tw:me-1.5" />
                                                        <span>{{ __('supplier.copy.upload_mtc') }}</span>
                                                    </label>
                                                    <div id="mtcFileHelp{{ $index }}" class="mtc-file-hint">{{ __('supplier.copy.pdf_jpg_png_max_5mb') }}</div>
                                                </div>

                                                {{-- State 2: File Pill/Card State (Attached / Selected) --}}
                                                <div class="mtc-file-card {{ $hasMtc ? '' : 'tw:hidden' }}" data-mtc-card>
                                                    <div class="mtc-file-card__main">
                                                        <x-ui.icon name="file-text" size="sm" class="mtc-file-card__icon" />
                                                        <span class="mtc-file-name tw:truncate" data-default-name="{{ $mtcAttachment?->file_name ?? '' }}" title="{{ $mtcAttachment?->file_name ?? '' }}">
                                                            {{ $mtcAttachment?->file_name ?? '' }}
                                                        </span>
                                                    </div>
                                                    <div class="mtc-file-card__actions">
                                                        @if($mtcAttachment)
                                                            <a href="{{ route('attachments.show', $mtcAttachment) }}" class="mtc-file-action-link" data-pdf-preview title="{{ __('supplier.copy.view_attached_file') }}" data-mtc-server-link>
                                                                <x-ui.icon name="external-link" size="sm" />
                                                                <span>{{ __('supplier.copy.view') }}</span>
                                                            </a>
                                                        @endif
                                                        <div class="dropdown tw:inline-block mtc-copy-dropdown">
                                                            <button
                                                                type="button"
                                                                class="mtc-file-action-btn ui-focus-ring"
                                                                data-ui-dropdown-trigger
                                                                popovertarget="dd-qitem-{{ $item->id }}"
                                                                aria-controls="dd-qitem-{{ $item->id }}"
                                                                aria-expanded="false"
                                                                title="{{ __('supplier.copy.copy_mtc_to_other_items') }}"
                                                                aria-label="{{ __('supplier.copy.copy_mtc_to_other_items') }}"
                                                                data-mtc-copy-trigger
                                                            >
                                                                <x-ui.icon name="copy" size="sm" />
                                                            </button>
                                                            <ul id="dd-qitem-{{ $item->id }}" popover="auto" data-ui-dropdown-menu class="dropdown-menu dropdown-menu-end tw:shadow-ui-2" style="font-size: 0.75rem; min-width: 220px; z-index: 1060;">
                                                                <li>
                                                                    <button type="button" class="dropdown-item tw:py-1.5 tw:px-3 tw:flex tw:items-center tw:gap-1.5" data-mtc-apply="same_material">
                                                                        <x-ui.icon name="layers" size="sm" class="tw:text-on-surface-variant tw:shrink-0" />
                                                                        <span>{{ __('supplier.copy.apply_to_same_material') }}<strong class="tw:truncate tw:inline-block tw:align-bottom" style="max-width: 105px;">{{ $item->material_name }}</strong>)</span>
                                                                    </button>
                                                                </li>
                                                                <li>
                                                                    <button type="button" class="dropdown-item tw:py-1.5 tw:px-3 tw:flex tw:items-center tw:gap-1.5" data-mtc-apply="all_available">
                                                                        <x-ui.icon name="check-check" size="sm" class="tw:text-on-surface-variant tw:shrink-0" />
                                                                        <span>{{ __('supplier.copy.apply_to_all_available_items') }}</span>
                                                                    </button>
                                                                </li>
                                                            </ul>
                                                        </div>
                                                        <button
                                                            type="button"
                                                            class="mtc-file-action-btn ui-focus-ring"
                                                            title="{{ __('supplier.copy.change_file') }}"
                                                            aria-label="{{ __('supplier.copy.change_file') }}"
                                                            data-mtc-trigger-input="mtcFile{{ $index }}"
                                                        >
                                                            <x-ui.icon name="refresh-cw" size="sm" />
                                                        </button>
                                                        <button type="button" class="mtc-file-action-btn ui-focus-ring tw:text-error" title="{{ __('supplier.copy.remove_file') }}" data-mtc-remove aria-label="{{ __('supplier.copy.remove_selected_mtc_file') }}">
                                                            <x-ui.icon name="x" size="sm" />
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                            @error("items.{$index}.mtc_file")<div class="ui-field-error tw:block">{{ $message }}</div>@enderror
                                        </td>
                                        @endunless
                                        <td>
                                            <div class="availability-control">
                                                <button
                                                    type="button"
                                                    class="availability-toggle ui-motion ui-focus-ring {{ $itemIsAvailable ? 'is-available' : 'is-unavailable' }}"
                                                    data-availability-toggle
                                                    data-matrix-cell
                                                    role="switch"
                                                    aria-checked="{{ $itemIsAvailable ? 'true' : 'false' }}"
                                                    aria-label="{{ __('supplier.a11y.toggle_availability', ['material' => $item->material_name]) }}"
                                                >
                                                    <input
                                                        id="notAvailable{{ $index }}"
                                                        type="checkbox"
                                                        class="item-not-available-toggle tw:sr-only"
                                                        {{ $itemIsAvailable ? '' : 'checked' }}
                                                        tabindex="-1"
                                                        aria-hidden="true"
                                                    >
                                                    <span class="availability-toggle__icon" aria-hidden="true">
                                                        <x-ui.icon :name="$itemIsAvailable ? 'check' : 'x'" size="sm" />
                                                    </span>
                                                    <span class="availability-toggle__label item-availability-label">
                                                        {{ $itemIsAvailable ? __('status.availability.available') : __('supplier.copy.not_available') }}
                                                    </span>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            @endforeach
                            <tfoot class="tw:bg-surface-container tw:font-bold tw:border-t tw:border-outline-variant">
                                <tr>
                                    <th scope="row" colspan="3" class="tw:text-end tw:text-on-surface quotation-sticky-total" data-matrix-col="number">{{ __('procurement.quotation.total_offered') }}</th>
                                    <td class="tw:text-end tw:text-on-surface ui-tabular-nums">
                                        <span id="totalOfferedQty" aria-label="{{ __('procurement.quotation.total_offered_qty') }}">0</span>
                                    </td>
                                    <td colspan="6"></td>
                                    <td class="tw:text-end tw:text-on-surface ui-tabular-nums">
                                        <span id="totalOfferedKg" aria-label="{{ __('procurement.quotation.total_offered_kg') }}">0</span>
                                    </td>
                                    <td class="tw:text-end tw:text-on-surface">{{ __('supplier.copy.total_offer_amount') }}</td>
                                    <td class="tw:text-end tw:text-on-surface ui-tabular-nums">
                                        <span id="totalAmount">0</span>
                                    </td>
                                    <td colspan="{{ $shipmentMtcEnabled ? 2 : 3 }}"></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </x-ui.form-section>

        </div>

        {{-- Sticky Action Bar --}}
        <x-ui.action-bar class="tw:mt-6">
            <x-slot:left>
                <x-ui.button :href="route('supplier.quotations.period', $pr->period_id)" variant="ghost">
                    <x-ui.icon name="arrow-left" size="sm" />
                    <span>{{ __('supplier.copy.cancel') }}</span>
                </x-ui.button>
                {{-- Why the submit button is off; empty while offers are open. --}}
                <p id="quotationDeadlineReason" role="status" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error">{{ $deadlineLocks && $pr->isQuotationClosed() ? __('procurement.deadline.closed_reason') : '' }}</p>
            </x-slot:left>

            <x-slot:right>
                <x-ui.button type="button" variant="outline" id="btnSaveDraft" data-quotation-submit="draft">
                    <span>{{ $quotation?->status === 'revision_requested' ? __('supplier.copy.save_revision_draft') : __('supplier.copy.save_draft') }}</span>
                </x-ui.button>
                <x-ui.button type="button" id="btnSubmitQuotation" data-quotation-submit="final">
                    <x-ui.icon name="send" size="sm" />
                    <span>{{ $quotation?->status === 'revision_requested' ? __('supplier.copy.resubmit_quotation') : __('supplier.copy.submit_final_quotation') }}</span>
                </x-ui.button>
            </x-slot:right>
        </x-ui.action-bar>
    </form>
</div>

{{-- Excel Import Modal --}}
<dialog class="ui-native-dialog" id="quotationImportModal" aria-labelledby="quotationImportModalLabel" closedby="any">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="quotationImportModalLabel">{{ __('supplier.copy.import_quotation_items_from_spreadsheet') }}</h2>
                    <div class="tw:text-on-surface-variant tw:text-ui-xs">{{ __('supplier.copy.imported_values_are_mapped_by_pr_item_id_and_are_not_committed_to_database_until_saved') }}</div>
                </div>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('supplier.copy.close')" data-ui-modal-close />
            </div>
            <div class="modal-body tw:p-4">
                <div class="tw:grid tw:grid-cols-12 tw:gap-3">
                    <div class="tw:min-w-0 tw:col-span-12 tw:md:col-span-7">
                        <label for="quotationImportFile" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('supplier.copy.spreadsheet_file_xlsx_xls_csv') }}</label>
                        <input type="file" id="quotationImportFile" class="ui-input ui-input--sm" accept=".xlsx,.xls,.csv">
                        <div class="ui-field-help">{{ __('supplier.copy.use_the_template_for_this_pr_max_10_mb_and_1_000_data_rows') }}</div>
                    </div>
                    <div class="tw:min-w-0 tw:col-span-12 tw:md:col-span-5">
                        <label for="quotationImportMode" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('supplier.copy.import_mode') }}</label>
                        <select id="quotationImportMode" class="ui-select ui-select--sm" aria-describedby="quotationImportModeHelp">
                            <option value="fill_empty" selected>{{ __('supplier.copy.fill_empty_fields_only') }}</option>
                            <option value="replace">{{ __('supplier.copy.replace_imported_fields') }}</option>
                        </select>
                        <div id="quotationImportModeHelp" class="ui-field-help" aria-live="polite"></div>
                    </div>
                </div>

                <div id="quotationImportResult" class="tw:hidden tw:mt-3">
                    <div id="quotationImportSummary" class="tw:mb-2.5 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface-container tw:px-3 tw:py-2 tw:text-ui-xs tw:font-semibold tw:text-on-surface" role="status"></div>

                    <div id="quotationImportWarningsPanel" class="ui-alert tw:hidden tw:mb-2.5 tw:rounded-ui-md tw:border tw:border-warning/40 tw:bg-warning-container tw:px-3 tw:py-2.5 tw:text-ui-xs tw:text-warning-container-foreground" role="status">
                        <div class="tw:font-bold tw:mb-1 tw:flex tw:items-center tw:gap-1.5"><x-ui.icon name="triangle-alert" size="sm" class="tw:shrink-0 tw:text-warning" /><span>{{ __('supplier.copy.warnings') }}</span></div>
                        <ul id="quotationImportWarnings" class="tw:mb-0 tw:ps-3"></ul>
                    </div>

                    <div id="quotationImportErrorsPanel" class="ui-alert tw:hidden tw:mb-2.5 tw:rounded-ui-md tw:border tw:border-error/40 tw:bg-error-container tw:px-3 tw:py-2.5 tw:text-ui-xs tw:text-error-container-foreground" role="alert">
                        <div class="tw:font-bold tw:mb-1 tw:flex tw:items-center tw:gap-1.5"><x-ui.icon name="circle-x" size="sm" class="tw:shrink-0 tw:text-error" /><span>{{ __('supplier.copy.import_errors') }}</span></div>
                        <ul id="quotationImportErrors" class="tw:mb-0 tw:ps-3"></ul>
                    </div>

                    <div id="quotationImportPreviewPanel" class="tw:hidden">
                        <div class="tw:font-bold tw:text-on-surface tw:text-ui-xs tw:mb-1.5">{{ __('supplier.copy.parsed_item_preview') }}</div>
                        <div class="ui-table-responsive tw:border tw:border-outline-variant tw:rounded-ui-md tw:max-h-64">
                            <table class="ui-table ui-table--sm ui-table--striped tw:align-middle tw:m-0 tw:text-ui-xs">
                                <thead class="tw:sticky tw:top-0">
                                    <tr>
                                        {{-- Match canonical template order: ID, Material, Dimensions, Offer Qty, KG/Unit, Price, Notes, Availability --}}
                                        <th scope="col">{{ __('supplier.copy.pr_item_id') }}</th>
                                        <th scope="col">{{ __('supplier.copy.material') }}</th>
                                        @foreach($quotationDimensionOrder as $dimensionField)
                                            <th scope="col">{{ \App\Models\PrItem::dimensionLabel($dimensionField) }}</th>
                                        @endforeach
                                        <th scope="col">{{ __('supplier.copy.offer_qty') }}</th>
                                        <th scope="col">{{ __('supplier.copy.offer_kg_unit') }}</th>
                                        <th scope="col">{{ __('supplier.copy.price_kg') }}</th>
                                        <th scope="col">{{ __('supplier.copy.notes') }}</th>
                                        <th scope="col">{{ __('supplier.copy.availability') }}</th>
                                    </tr>
                                </thead>
                                <tbody id="quotationImportPreviewBody"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('supplier.copy.cancel') }}</x-ui.button>
                <x-ui.button type="button" variant="outline" size="sm" id="btnParseQuotationImport">
                    <span class="ui-spinner tw:me-1 tw:hidden" id="quotationImportSpinner" aria-hidden="true"></span>
                    {{ __('supplier.copy.parse_validate') }}
                </x-ui.button>
                <x-ui.button type="button" size="sm" id="btnApplyQuotationImport" disabled>
                    <x-ui.icon name="circle-check" size="sm" /> {{ __('supplier.copy.apply_to_form') }}
                </x-ui.button>
            </div>
        </div>
    </div>
</dialog>

<div id="exchangeRates" class="tw:hidden"></div>

{{-- Behaviour lives in resources/js/quotation-entry-form.js (lazy, gated by this config island). --}}
@php
    $quotationIsRevision = $quotation?->status === 'revision_requested';
    $quotationEntryConfig = [
        'currencyRates' => $currencyRates,
        'quotationImportPreviewUrl' => route('supplier.quotations.import-preview', $pr),
        'csrfToken' => csrf_token(),
        // UI hint only; the server enforces the effective surplus flag.
        'surplusOffersAllowed' => (bool) $surplusOffersAllowed,
        'draftUserId' => (int) auth()->id(),
        'prHash' => $pr->hash,
        'revisionDraftVersion' => $revisionDraftVersion,
        'submitCopy' => [
            'title' => $quotationIsRevision ? __('supplier.copy.resubmit_quotation') : __('supplier.copy.send_final_quotation'),
            'text' => $quotationIsRevision ? __('supplier.copy.the_revised_quotation_will_be_sent_back_to_purchasing_for_evaluation') : __('supplier.copy.submitted_quotations_cannot_be_modified_after_sending'),
            'confirmText' => $quotationIsRevision ? __('supplier.copy.resubmit_quotation') : __('supplier.copy.submit_final_quotation'),
        ],
        'i18n' => [
            'supplier.copy.not_available' => __('supplier.copy.not_available'),
            'supplier.copy.available' => __('supplier.copy.available'),
            'supplier.copy.select_an_xlsx_xls_or_csv_file_before_continuing' => __('supplier.copy.select_an_xlsx_xls_or_csv_file_before_continuing'),
            'supplier.copy.the_spreadsheet_could_not_be_processed' => __('supplier.copy.the_spreadsheet_could_not_be_processed'),
            'supplier.copy.import_applied' => __('supplier.copy.import_applied'),
            'supplier.copy.replace_existing_item_values' => __('supplier.copy.replace_existing_item_values'),
            'supplier.copy.imported_values_will_replace_values_currently_entered_for_matching_items' => __('supplier.copy.imported_values_will_replace_values_currently_entered_for_matching_items'),
            'supplier.copy.yes_replace_fields' => __('supplier.copy.yes_replace_fields'),
            'supplier.copy.cancel' => __('supplier.copy.cancel'),
            'supplier.copy.offer_qty_is_required_for_an_available_item' => __('supplier.copy.offer_qty_is_required_for_an_available_item'),
            'supplier.copy.offer_qty_must_be_a_whole_number_of_at_least_1' => __('supplier.copy.offer_qty_must_be_a_whole_number_of_at_least_1'),
            'supplier.copy.the_minimum_offer_length_cannot_exceed_the_maximum_length' => __('supplier.copy.the_minimum_offer_length_cannot_exceed_the_maximum_length'),
            'supplier.copy.enter_one_length_e_g_2300_or_a_range_from_minimum_to_maximum_e_g_2300_2500' => __('supplier.copy.enter_one_length_e_g_2300_or_a_range_from_minimum_to_maximum_e_g_2300_2500'),
            'supplier.copy.e_g_out_of_stock_earliest_rolling_schedule_next_quarter' => __('supplier.copy.e_g_out_of_stock_earliest_rolling_schedule_next_quarter'),
            'supplier.copy.e_g_mill_tolerance_0_5mm_prime_grade_mtc_included' => __('supplier.copy.e_g_mill_tolerance_0_5mm_prime_grade_mtc_included'),
            'supplier.copy.values_copied' => __('supplier.copy.values_copied'),
            'supplier.copy.requested_values_copied_to_row' => __('supplier.copy.requested_values_copied_to_row'),
            'supplier.copy.add_note' => __('supplier.copy.add_note'),
            'supplier.copy.click_to_add_notes' => __('supplier.copy.click_to_add_notes'),
            'supplier.copy.price_kg_must_be_greater_than_zero_for_an_available_item' => __('supplier.copy.price_kg_must_be_greater_than_zero_for_an_available_item'),
            'supplier.copy.offer_kg_unit_is_required_and_must_be_greater_than_zero_for_a_final_available_offer' => __('supplier.copy.offer_kg_unit_is_required_and_must_be_greater_than_zero_for_a_final_available_offer'),
            'supplier.copy.submit_quotation_with_all_requested_items_marked_not_available' => __('supplier.copy.submit_quotation_with_all_requested_items_marked_not_available'),
            'supplier.copy.requested_rows_remain_visible_but_this_quotation_contains_no_available_commercial_offer_lines' => __('supplier.copy.requested_rows_remain_visible_but_this_quotation_contains_no_available_commercial_offer_lines'),
            'supplier.copy.draft_saved' => __('supplier.copy.draft_saved'),
            'supplier.copy.save_failed' => __('supplier.copy.save_failed'),
            'supplier.copy.draft_restored' => __('supplier.copy.draft_restored'),
            'supplier.copy.only_fills_offer_fields_that_are_still_empty_existing_values_entered_in_the_form_are_preserved' => __('supplier.copy.only_fills_offer_fields_that_are_still_empty_existing_values_entered_in_the_form_are_preserved'),
            'supplier.copy.replaces_the_matching_offer_fields_for_the_same_pr_items_using_values_from_the_spreadsheet_it_does_n' => __('supplier.copy.replaces_the_matching_offer_fields_for_the_same_pr_items_using_values_from_the_spreadsheet_it_does_n'),
            'supplier.copy.please_upload_or_select_an_mtc_file_first_before_copying' => __('supplier.copy.please_upload_or_select_an_mtc_file_first_before_copying'),
            'supplier.copy.no_other_available_items_found' => __('supplier.copy.no_other_available_items_found'),
            'supplier.copy.overwrite_existing_mtc_files' => __('supplier.copy.overwrite_existing_mtc_files'),
            'supplier.audit_ui.saving' => __('supplier.audit_ui.saving'),
            'common.final_review.note_entered' => __('common.final_review.note_entered'),
            'common.final_review.no_same_material' => __('common.final_review.no_same_material'),
        ],
    ];
@endphp
<script type="application/json" data-quotation-entry-config>@json($quotationEntryConfig)</script>
<template data-quotation-template="availability-icon-available"><x-ui.icon name="check" size="sm" /></template>
<template data-quotation-template="availability-icon-unavailable"><x-ui.icon name="x" size="sm" /></template>
@unless($shipmentMtcEnabled)
<template data-quotation-template="mtc-view-link"><a href="#" class="mtc-file-action-link" data-pdf-preview title="{{ __('supplier.copy.view_attached_file') }}" data-mtc-server-link><x-ui.icon name="external-link" size="sm" /><span>{{ __('supplier.copy.view') }}</span></a></template>
@endunless
@endsection
