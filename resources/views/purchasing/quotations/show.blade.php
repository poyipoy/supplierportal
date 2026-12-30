@extends('layouts.app')
@section('title', __('supplier.titles.quotation', ['number' => $quotation->purchaseRequisition->pr_number ?? '-']))
@section('page-title', __('purchasing.copy.quotation_details'))

@section('content')
@php
    $relatedPrBaseUrl = route('purchasing.requisitions.show', $quotation->purchaseRequisition);
    $relatedPrPath = parse_url($relatedPrBaseUrl, PHP_URL_PATH);
    $returnUrl = request(\App\Support\PurchasingNavigation::RETURN_URL_KEY);
    $returnPath = is_string($returnUrl) ? parse_url($returnUrl, PHP_URL_PATH) : null;
    $relatedPrUrl = (
        $returnPath === $relatedPrPath
        && \App\Support\PurchasingNavigation::isSafeUrl($returnUrl)
    )
        ? $returnUrl
        : route('purchasing.requisitions.show', [
            $quotation->purchaseRequisition,
            \App\Support\PurchasingNavigation::RETURN_URL_KEY => \App\Support\PurchasingNavigation::backUrl('purchasing.quotations.index'),
        ]);
    $validityMeta = \App\Support\StatusHelper::quotationValidityMeta($quotation->validity_period, $quotation->status);
    $defaultDirectPort = old(
        'port_of_discharge',
        $quotation->purchaseRequisition?->port_of_discharge
            ?? (\App\Support\Procurement\LogisticsTerms::ports()[0] ?? 'TANJUNG_PRIOK')
    );
    $reopenGeneratePoModal = $canCreatePo && (
        $errors->hasAny(['estimated_arrival', 'notes', 'port_of_discharge', 'confirm_port_of_discharge'])
        || collect($errors->keys())->contains(fn ($key) => str_starts_with($key, 'order_qty.') || str_starts_with($key, 'accept_spec.'))
    );

    // Review state. The same server-side rules as before decide which decision controls render.
    $reviewStatus = $quotation->status;
    $isExpired = $quotation->isExpired();
    $inReviewState = in_array($reviewStatus, ['submitted', 'all_unavailable'], true)
        && $quotation->purchaseOrders->isEmpty()
        && ! $isExpired;
    $reviewOpen = $inReviewState && ! $reviewLocked && $canDecideConversation;
    $canAccept = $reviewOpen && $hasAvailableItems && $reviewStatus === 'submitted';
    $canReviseNow = $reviewOpen && $canRequestRevision;
    $canReject = $reviewOpen && $hasAvailableItems;
    $poBranch = match (true) {
        (bool) $canCreatePo => 'create',
        ! $hasAvailableItems
            && in_array($reviewStatus, ['submitted', 'accepted'], true)
            && $quotation->purchaseOrders->isEmpty()
            && $reviewStatus === 'accepted' => 'none_available',
        $reviewStatus === 'submitted' && $isExpired => 'expired',
        $reviewStatus === 'revision_requested' => 'revision_pending',
        (bool) $quotation->first_purchase_order => 'po_created',
        default => null,
    };
    $validityUpdate = $poBranch === 'expired' && $canRequestRevision;
    $revisionDialog = $canReviseNow || $validityUpdate;

    // Bottom pane: satellite tabs (the item table, the supplier profile and attachments).
    $bottomTabs = [
        ['id' => 'quotation-items', 'label' => __('procurement.quotation.detail_title'), 'count' => $quotation->items->count()],
        ['id' => 'quotation-supplier', 'label' => __('purchasing.copy.supplier_profile')],
    ];
    if ($quotation->attachments->count() > 0) {
        $bottomTabs[] = ['id' => 'quotation-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $quotation->attachments->count()];
    }
    $refDialogFmt = fn ($value, int $decimals = 2) => $value === null
        ? '—'
        : $regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($value, $decimals), 'decimal');
    $refDialogFmtPrice = fn ($value, int $decimals = 2) => $value === null
        ? '—'
        : $regionalFormatter->groupedDecimal($value, $decimals);
@endphp

<x-ui.record-workspace
    id="quotation-ws"
    storage-key="purchasing.quotation"
    :bottom-tabs="$bottomTabs"
    bottom-active="quotation-items"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="purchasing-quotation-menu"
            :title="__('purchasing.closure.quotation_title', ['number' => $quotation->purchaseRequisition->pr_number ?? '-'])"
            :eyebrow="__('purchasing.copy.commercial_evaluation')"
            :description="__('purchasing.page.quotation_help', ['reference' => $quotation->purchaseRequisition->pr_number ?? __('purchasing.copy.quotation'), 'supplier' => $supplierDisplayName])"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('purchasing.dashboard'),
                __('purchasing.breadcrumbs.quotation_list') => route('purchasing.quotations.index'),
                __('purchasing.breadcrumbs.quotation_details') => null,
            ]"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:status>
                <x-status-badge type="quotation" :status="$quotation->status" size="lg" />
            </x-slot:status>
            <x-slot:actions>
                @if($chatAvailable)
                    <form action="{{ route('purchasing.conversations.start.pr', ['pr_id' => $quotation->purchaseRequisition, 'supplier_id' => $quotation->supplier]) }}" method="POST" data-chat-start-form data-managed-submit>
                        @csrf
                        <input type="hidden" name="return_url" value="{{ \App\Support\PurchasingNavigation::currentUrlForReturn() }}">
                        <x-ui.button type="submit" variant="outline" size="sm">
                            <x-ui.icon name="message-square" size="sm" />
                            <span>{{ __('purchasing.copy.chat_with_supplier') }}</span>
                        </x-ui.button>
                    </form>
                @endif
                @if($canAccept)
                    @if($poBranch === 'create')
                        <x-ui.button type="button" variant="outline-primary" size="sm" data-ui-modal-open="#generatePoModal" :disabled="! $poGenerationEnabled">
                            <x-ui.icon name="receipt" size="sm" />
                            <span>{{ __('purchasing.copy.generate_purchase_order') }}</span>
                        </x-ui.button>
                    @endif
                    <form action="{{ route('purchasing.quotations.accept', $quotation) }}" method="POST">
                        @csrf
                        <input type="hidden" name="expected_offer_version" value="{{ $quotation->displayedOfferVersion() }}">
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-ui.icon name="circle-check" size="sm" />
                            <span>{{ __('purchasing.copy.accept_quotation') }}</span>
                        </x-ui.button>
                    </form>
                @elseif($poBranch === 'create')
                    <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#generatePoModal" :disabled="! $poGenerationEnabled">
                        <x-ui.icon name="receipt" size="sm" />
                        <span>{{ __('purchasing.copy.generate_purchase_order') }}</span>
                    </x-ui.button>
                @elseif($poBranch === 'none_available')
                    <x-ui.status-chip tone="neutral" icon="ban" :title="__('purchasing.copy.supplier_marked_all_items_as_not_available')">
                        {{ __('purchasing.copy.cannot_create_po_not_available') }}
                    </x-ui.status-chip>
                @elseif($poBranch === 'expired')
                    @if($validityUpdate)
                        <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#requestRevisionModal">
                            <x-ui.icon name="rotate-ccw" size="sm" />
                            <span>{{ __('purchasing.copy.request_validity_update') }}</span>
                        </x-ui.button>
                    @else
                        <x-ui.status-chip tone="error" icon="lock">
                            {{ __('purchasing.copy.quotation_expired') }}
                        </x-ui.status-chip>
                    @endif
                @endif
            </x-slot:actions>
            <x-slot:references>
                <x-ui.grid-command-item
                    icon="clipboard-list"
                    :href="$relatedPrUrl"
                >{{ __('purchasing.copy.view_related_pr') }}</x-ui.grid-command-item>
                @if($poBranch === 'create')
                    <x-ui.grid-command-item
                        icon="chart-column"
                        :href="\App\Support\PurchasingNavigation::toRoute('purchasing.comparison.inter-supplier', ['pr_id' => $quotation->purchaseRequisition])"
                    >{{ __('purchasing.copy.open_inter_supplier_comparison') }}</x-ui.grid-command-item>
                @endif
            </x-slot:references>
            <x-slot:menu>
                @if($canReviseNow)
                    <x-ui.grid-command-item icon="rotate-ccw" modal="#requestRevisionModal">{{ __('purchasing.copy.request_revision') }}</x-ui.grid-command-item>
                @endif
                @if($canReject)
                    <x-ui.grid-command-item icon="circle-x" modal="#rejectQuotationModal">{{ __('purchasing.copy.reject_quotation') }}</x-ui.grid-command-item>
                @endif
                @if($canReviseNow || $canReject)
                    <x-ui.grid-command-item :separator="true" />
                @endif
                <x-ui.grid-command-item
                    icon="history"
                    modal="#quotationReferenceSourcesModal"
                >{{ __('materials.reference_prices.historical.view_sources_menu') }}</x-ui.grid-command-item>
                <x-ui.grid-command-item
                    icon="file-spreadsheet"
                    :href="route('purchasing.export.quotations.detail', $quotation)"
                    data-async-export
                    data-export-source-singular="{{ __('exports.sources.quotation') }}"
                    data-export-source-plural="{{ __('exports.sources.quotations') }}"
                    data-export-source-count="1"
                    data-export-filtered="false"
                    data-export-row-label="{{ __('purchasing.copy.quotation_item_rows') }}"
                    data-export-row-explanation="{{ __('purchasing.copy.each_quotation_item_will_be_written_as_a_separate_excel_row') }}"
                >{{ __('purchasing.copy.export_excel') }}</x-ui.grid-command-item>
            </x-slot:menu>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top pane: the quotation's own fields (General | Control | Text), same order as the Supplier form. --}}
    <x-ui.record-columns :count="3">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')" data-quotation-section="context">
            <x-ui.record-field :label="__('purchasing.copy.pr_number')" :value="$quotation->purchaseRequisition->pr_number" />
            <x-ui.record-field :label="__('purchasing.copy.procurement_period')" :value="$quotation->purchaseRequisition->period->display_label ?? $quotation->purchaseRequisition->period->name ?? null" />
            <x-ui.record-field :label="__('purchasing.copy.supplier')" :value="$supplierDisplayName" />
            <x-ui.record-field :label="__('purchasing.copy.currency')">
                <span class="ui-status-chip ui-status-chip--neutral">{{ $quotation->currency }}</span>
            </x-ui.record-field>
            <x-ui.record-field :label="__('procurement.logistics.port_of_discharge')" :value="\App\Support\Procurement\LogisticsTerms::portLabel($quotation->purchaseRequisition->port_of_discharge)" />
            <x-ui.record-field :label="__('procurement.logistics.incoterm')" :value="\App\Support\Procurement\LogisticsTerms::incotermLabel($quotation->purchaseRequisition->incoterm)" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')" data-quotation-section="terms">
            <x-ui.record-field :label="__('common.fields.status')" data-quotation-section="status">
                <x-status-badge type="quotation" :status="$quotation->status" />
            </x-ui.record-field>
            <x-ui.record-field :label="__('purchasing.copy.date_submitted')" :value="$quotation->submitted_at ? $regionalFormatter->timestamp($quotation->submitted_at, 'datetime_comma') : null" :numeric="true" />
            <x-ui.record-field :label="__('purchasing.copy.supplier_estimate_delivery')" :value="$quotation->estimated_delivery ? $regionalFormatter->date($quotation->estimated_delivery) : null" :numeric="true" />
            <x-ui.record-field :label="__('purchasing.copy.quotation_valid_until')" :numeric="true">
                @if($quotation->validity_period)
                    {{ $regionalFormatter->date($quotation->validity_period) }}
                    {!! \App\Support\StatusHelper::badgeWithTooltip($validityMeta['class'] . ' ms-1', $validityMeta['label'], $validityMeta['description']) !!}
                @else
                    {!! \App\Support\StatusHelper::badgeWithTooltip($validityMeta['class'], $validityMeta['label'], $validityMeta['description']) !!}
                @endif
            </x-ui.record-field>
            <x-ui.record-field :label="__('purchasing.copy.conversion_rate_snapshot')" :numeric="true">
                @if($quotationRate)
                    1 {{ $quotation->currency }} = Rp {{ $regionalFormatter->groupedDecimal($quotationRate->rate_to_idr) }}
                    <span class="tw:font-normal tw:text-on-surface-variant">{{ __('common.final_review.snapshot_date', ['date' => $regionalFormatter->date($quotationRate->valid_from)]) }}</span>
                @else
                    <x-ui.status-chip tone="warning" size="sm">{{ __('purchasing.copy.exchange_rate_unavailable') }}</x-ui.status-chip>
                    <span class="tw:font-normal tw:text-on-surface-variant">{{ __('common.final_review.missing_snapshot', ['currency' => $quotation->currency]) }}</span>
                @endif
            </x-ui.record-field>
        </x-ui.record-fields>

        <div class="tw:grid tw:min-w-0 tw:content-start tw:gap-3">
            <x-ui.record-fields :title="__('common.record_workspace.group_text')">
                <x-ui.record-field :label="__('purchasing.copy.payment_terms_conditions')" :value="$quotation->payment_terms" :wide="true" />
                @if($quotation->general_notes)
                    <x-ui.record-field :label="__('purchasing.copy.supplier_notes')" :value="$quotation->general_notes" :wide="true" />
                @endif
                @if($quotation->reviewer_notes)
                    <x-ui.record-field :label="__('purchasing.copy.purchasing_reviewer_notes')" :value="$quotation->reviewer_notes" :wide="true" />
                @endif
            </x-ui.record-fields>

            {{-- Follow-up: the state notices that used to sit in the review cards. --}}
            @if($quotation->status === 'revision_requested')
                <x-ui.alert tone="warning" :title="__('purchasing.copy.revision_requested')">{{ __('purchasing.copy.the_supplier_must_resubmit_the_quotation_with_updated_pricing_and_validity') }}</x-ui.alert>
            @elseif($isExpired)
                <x-ui.alert tone="error" :title="__('purchasing.copy.quotation_expired')">{{ __('purchasing.copy.the_supplier_must_resubmit_a_valid_offer_before_a_po_can_be_created') }}</x-ui.alert>
            @endif
            @if($inReviewState)
                @if($reviewLocked)
                    <x-ui.alert tone="info">{{ __('notifications.conversation.quotation_in_use') }}</x-ui.alert>
                @elseif(! ($hasAvailableItems && $quotation->status === 'submitted'))
                    <x-ui.alert tone="warning" :title="__('purchasing.copy.no_available_materials')">
                        {{ __('purchasing.copy.all_requested_materials_in_this_quotation_are_marked_as_not_available') }}
                    </x-ui.alert>
                @endif
            @endif
            @if($poBranch === 'create' && ! $poGenerationEnabled)
                <x-ui.alert tone="warning">{{ __('procurement.po_generation.disabled_notice') }}</x-ui.alert>
            @elseif($poBranch === 'none_available')
                <x-ui.alert tone="warning" :title="__('purchasing.copy.no_available_materials')">
                    {{ __('purchasing.copy.all_requested_materials_in_this_quotation_are_marked_as_not_available_a_purchase_order_cannot_be_cre') }}
                </x-ui.alert>
            @elseif($poBranch === 'expired' && ! $canRequestRevision && $reviewLocked)
                <x-ui.alert tone="info">{{ __('notifications.conversation.quotation_in_use') }}</x-ui.alert>
            @elseif($poBranch === 'revision_pending')
                <x-ui.alert tone="warning" :title="__('purchasing.copy.revised_quotation_pending')">{{ __('purchasing.copy.waiting_for_the_supplier_to_resubmit') }}</x-ui.alert>
            @elseif($poBranch === 'po_created')
                <x-ui.alert tone="success" :title="__('purchasing.copy.po_created_ba9049')"><a href="{{ \App\Support\PurchasingNavigation::toRoute('purchasing.purchase-orders.show', $quotation->first_purchase_order) }}" class="tw:font-semibold tw:underline">{{ $quotation->first_purchase_order->po_number }}</a></x-ui.alert>
            @endif
        </div>
    </x-ui.record-columns>

    <x-slot:bottom>
        {{-- Item table: requested vs offer, read-only (shared partial, semantic paired rows). --}}
        <x-ui.record-pane id="quotation-items" :active="true">
            <div class="tw:min-w-0" data-quotation-section="detail">
                @include('quotations._items_readonly_table', [
                    'quotation' => $quotation,
                    'referencePrices' => $referencePrices,
                    'showReferenceSourceLinks' => false,
                ])
            </div>
        </x-ui.record-pane>

        <x-ui.record-pane id="quotation-supplier">
            <x-ui.record-columns :count="2">
                <x-ui.record-fields :title="__('purchasing.copy.supplier_profile')">
                    <x-ui.record-field :label="__('purchasing.copy.supplier')" :value="$supplierDisplayName" />
                    <x-ui.record-field :label="__('common.fields.email')" :value="$quotation->supplier->email" />
                    <x-ui.record-field :label="__('supplier_contact.profile.address')" :value="$quotation->supplier->supplier?->address" />
                    <x-ui.record-field :label="__('supplier_contact.profile.phone')" :value="$quotation->supplier->supplier?->phone" />
                </x-ui.record-fields>
                {{-- Decision 10: Supplier PIC ("–" when absent). --}}
                <div class="tw:min-w-0">
                    @include('quotations._supplier_pic', ['profile' => $quotation->supplier->supplier])
                </div>
            </x-ui.record-columns>
        </x-ui.record-pane>

        @if($quotation->attachments->count() > 0)
            <x-ui.record-pane id="quotation-documents">
                <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ trans_choice('common.closure.attachment_count', $quotation->attachments->count()) }}</h2>
                <div class="tw:divide-y tw:divide-outline-variant tw:border tw:border-outline-variant">
                    @foreach($quotation->attachments as $att)
                        <a href="{{ route('attachments.show', $att) }}" class="tw:py-2 tw:px-3 tw:text-ui-xs tw:flex tw:justify-between tw:items-center tw:bg-surface tw:transition-colors tw:hover:bg-surface-container tw:no-underline tw:text-on-surface" data-pdf-preview>
                            <span class="tw:truncate"><x-ui.icon name="paperclip" size="sm" class="tw:me-1.5 tw:text-on-surface-variant" />{{ $att->file_name }}</span>
                            <x-ui.icon name="download" size="sm" class="tw:text-on-surface-variant" />
                        </a>
                    @endforeach
                </div>
            </x-ui.record-pane>
        @endif
    </x-slot:bottom>
</x-ui.record-workspace>

@if($revisionDialog)
    <dialog class="ui-native-dialog" id="requestRevisionModal" aria-labelledby="requestRevisionModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="{{ route('purchasing.quotations.request-revision', $quotation) }}" method="POST" id="requestRevisionForm" data-managed-submit>
                    @csrf
                    <input type="hidden" name="expected_offer_version" value="{{ $quotation->displayedOfferVersion() }}">
                    <input type="hidden" name="return_url" value="{{ request('return_url') }}">
                    <div class="modal-header">
                        <h2 class="modal-title tw:text-ui-base tw:font-bold" id="requestRevisionModalTitle">{{ $validityUpdate ? __('purchasing.copy.request_validity_update') : __('purchasing.copy.request_revision') }}</h2>
                        <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
                    </div>
                    <div class="modal-body">
                        @if($validityUpdate)
                            <x-ui.alert tone="warning" :title="__('purchasing.copy.validity_update_required')" class="tw:mb-2">{{ __('purchasing.copy.request_the_supplier_to_extend_the_expired_offer') }}</x-ui.alert>
                        @endif
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1" for="revisionNote">{{ __('purchasing.copy.revision_notes') }}</label>
                        <textarea name="revision_note" id="revisionNote" class="ui-textarea" rows="3" maxlength="1000" required placeholder="{{ $validityUpdate ? __('purchasing.copy.please_update_validity_date_and_re_confirm_pricing') : __('purchasing.copy.specify_what_needs_to_be_revised_price_validity_lead_time') }}"></textarea>
                    </div>
                    <div class="modal-footer">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-ui.icon name="rotate-ccw" size="sm" />
                            <span>{{ $validityUpdate ? __('purchasing.copy.request_validity_update') : __('purchasing.copy.request_revision') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>
@endif

@if($canReject)
    <dialog class="ui-native-dialog" id="rejectQuotationModal" aria-labelledby="rejectQuotationModalTitle" closedby="any">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="{{ route('purchasing.quotations.reject', $quotation) }}" method="POST">
                    @csrf
                    <input type="hidden" name="expected_offer_version" value="{{ $quotation->displayedOfferVersion() }}">
                    <div class="modal-header">
                        <h2 class="modal-title tw:text-ui-base tw:font-bold" id="rejectQuotationModalTitle">{{ __('purchasing.copy.reject_quotation') }}</h2>
                        <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
                    </div>
                    <div class="modal-body">
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1" for="reviewerNotes">{{ __('purchasing.copy.rejection_reason') }}</label>
                        <textarea name="reviewer_notes" id="reviewerNotes" class="ui-textarea" rows="3" maxlength="1000" required placeholder="{{ __('purchasing.copy.state_reason_for_rejecting_offer') }}"></textarea>
                    </div>
                    <div class="modal-footer">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" variant="danger" size="sm">
                            <x-ui.icon name="circle-x" size="sm" />
                            <span>{{ __('purchasing.copy.reject_quotation') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>
@endif

@if($canCreatePo)
    <dialog class="ui-native-dialog" id="generatePoModal" aria-labelledby="generatePoModalTitle" closedby="any">
        <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
            <div class="modal-content">
                <form action="{{ route('purchasing.quotations.generate-po', $quotation) }}" method="POST" id="generatePoForm" class="tw:flex tw:flex-col tw:flex-1 tw:min-h-0 tw:overflow-hidden">
                    @csrf
                    <input type="hidden" name="expected_offer_version" value="{{ $quotation->displayedOfferVersion() }}">
                    <div class="modal-header">
                        <div>
                            <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="generatePoModalTitle">{{ __('purchasing.copy.generate_purchase_order') }}</h2>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-0.5">
                                {{ $quotation->purchaseRequisition->pr_number ?? '-' }} &middot; {{ $supplierDisplayName }}
                            </div>
                        </div>
                        <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
                    </div>

                    <div class="modal-body tw:space-y-4">
                        <div class="tw:grid tw:gap-2 tw:sm:grid-cols-2 tw:lg:grid-cols-4">
                            <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-2.5">
                                <div class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:text-on-surface-variant">{{ __('purchasing.copy.pr_number') }}</div>
                                <div class="tw:mt-0.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $quotation->purchaseRequisition->pr_number ?? '-' }}</div>
                            </div>
                            <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-2.5">
                                <div class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:text-on-surface-variant">{{ __('purchasing.copy.supplier') }}</div>
                                <div class="tw:mt-0.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $supplierDisplayName }}</div>
                            </div>
                            <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-2.5">
                                <div class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:text-on-surface-variant">{{ __('purchasing.copy.currency') }}</div>
                                <div class="tw:mt-0.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $quotation->currency }}</div>
                            </div>
                            <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-2.5">
                                <div class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:text-on-surface-variant">{{ __('purchasing.copy.idr_snapshot') }}</div>
                                <div class="tw:mt-0.5 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ $quotationRate ? 'Rp '.$regionalFormatter->groupedDecimal($quotationRate->rate_to_idr) : __('purchasing.copy.exchange_rate_unavailable') }}
                                </div>
                            </div>
                        </div>

                        <div class="ui-table-responsive tw:rounded-ui-sm tw:border tw:border-outline-variant">
                            <table class="ui-table ui-table--sm tw:align-middle tw:mb-0 tw:text-ui-xs">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ __('purchasing.copy.material') }}</th>
                                        <th scope="col" class="tw:text-end">{{ __('purchasing.copy.quantity') }}</th>
                                        @if($orderedQuantityWriteEnabled)
                                            <th scope="col" style="min-width: 11rem;">{{ __('procurement.ordered_quantity.order_qty') }}</th>
                                        @endif
                                        <th scope="col" class="tw:text-end">{{ __('purchasing.copy.total_weight_kg_c45d9d') }}</th>
                                        <th scope="col" class="tw:text-end">{{ __('purchasing.copy.price_kg_5a0171') }}</th>
                                        <th scope="col" class="tw:text-end">{{ __('purchasing.copy.amount') }}</th>
                                        <th scope="col">{{ __('purchasing.copy.po_scope') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($directPoItems as $preview)
                                        @php($previewItem = $preview['item'])
                                        <tr @class(['tw:bg-surface-container-low' => ! $preview['eligible']])>
                                            <td class="tw:font-semibold ui-col-data-name">{{ $previewItem->prItem->material_name ?? '-' }}</td>
                                            <td class="tw:text-end ui-tabular-nums">{{ $previewItem->prItem?->quantity_value ?? '-' }}</td>
                                            @if($orderedQuantityWriteEnabled)
                                                <td>
                                                    @if($preview['eligible'] && $previewItem->prItem)
                                                        @include('procurement._order_qty_control', [
                                                            'prItemId' => $previewItem->pr_item_id,
                                                            'material' => $previewItem->prItem->material_name,
                                                            'requested' => $previewItem->prItem->quantity_value,
                                                            'offered' => (int) $previewItem->fulfillment_quantity,
                                                            'value' => $preview['ordered_qty'],
                                                            'disabled' => false,
                                                            'specDifferent' => $preview['spec_different'],
                                                            'specAccepted' => $preview['spec_accepted'],
                                                            'requestedSpec' => $previewItem->prItem->dimension_label,
                                                            'offeredSpec' => $previewItem->available_dimension_label,
                                                            'idSuffix' => 'Direct'.$previewItem->id,
                                                        ])
                                                    @else
                                                        <span class="tw:text-on-surface-variant">—</span>
                                                    @endif
                                                </td>
                                            @endif
                                            <td class="tw:text-end ui-tabular-nums">
                                                {{ \App\Support\NumberFormat::maxDecimals($previewItem->offered_total_weight ?? $previewItem->prItem?->total_weight ?? 0) }}
                                            </td>
                                            <td class="tw:text-end ui-tabular-nums">
                                                {{ $previewItem->price_per_kg !== null ? $regionalFormatter->groupedDecimal($previewItem->price_per_kg, 4) : '-' }}
                                            </td>
                                            <td class="tw:text-end ui-tabular-nums">
                                                {{ $preview['eligible'] ? $regionalFormatter->groupedDecimal($preview['amount']) : '-' }}
                                            </td>
                                            <td>
                                                @if($preview['eligible'])
                                                    <span class="ui-status-chip ui-status-chip--success">{{ __('purchasing.copy.included_in_po') }}</span>
                                                @else
                                                    <span class="ui-status-chip ui-status-chip--error">{{ $preview['skip_reason'] }}</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot class="tw:bg-surface-container-low tw:font-bold">
                                    <tr>
                                        <td colspan="{{ $orderedQuantityWriteEnabled ? 5 : 4 }}" class="tw:text-end">{{ __('purchasing.copy.po_total') }} ({{ $quotation->currency }})</td>
                                        <td class="tw:text-end ui-tabular-nums">{{ $regionalFormatter->groupedDecimal($directPoTotalAmount) }}</td>
                                        <td></td>
                                    </tr>
                                    <tr>
                                        <td colspan="{{ $orderedQuantityWriteEnabled ? 5 : 4 }}" class="tw:text-end">{{ __('purchasing.copy.estimated_total_idr') }}</td>
                                        <td class="tw:text-end tw:text-primary ui-tabular-nums">
                                            {{ $directPoTotalIdr !== null ? 'Rp '.$regionalFormatter->groupedDecimal($directPoTotalIdr) : '-' }}
                                        </td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        <x-ui.alert tone="warning" :title="__('purchasing.copy.final_item_selection')">
                            {{ __('purchasing.copy.confirming_will_select_every_eligible_line_shown_above_for_this_supplier_and_create_one_purchase_ord') }}
                        </x-ui.alert>

                        <div class="tw:grid tw:gap-3 tw:md:grid-cols-2">
                            <div>
                                <x-ui.date-picker
                                    id="directPoEstimatedArrival"
                                    name="estimated_arrival"
                                    :label="__('purchasing.copy.target_estimated_arrival_date')"
                                    :value="old('estimated_arrival', now()->addDays(14)->format('Y-m-d'))"
                                    required
                                />
                            </div>
                            <div>
                                <label for="directPoNotes" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.copy.po_notes_remarks') }}</label>
                                <textarea
                                    class="ui-textarea"
                                    id="directPoNotes"
                                    name="notes"
                                    rows="2"
                                    maxlength="1000"
                                    placeholder="{{ __('purchasing.copy.optional_delivery_or_commercial_instructions') }}"
                                >{{ old('notes') }}</textarea>
                            </div>
                        </div>

                        <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:p-3">
                            <div class="tw:grid tw:gap-3 tw:md:grid-cols-2 tw:items-start">
                                <div>
                                    <label for="directPoPortOfDischarge" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                        {{ __('purchasing.copy.confirm_port_of_discharge_label') }} <span class="tw:text-error">*</span>
                                    </label>
                                    <select
                                        name="port_of_discharge"
                                        id="directPoPortOfDischarge"
                                        class="ui-select ui-select--sm @error('port_of_discharge') is-invalid @enderror"
                                        required
                                    >
                                        @foreach(\App\Support\Procurement\LogisticsTerms::ports() as $portCode)
                                            <option value="{{ $portCode }}" @selected($defaultDirectPort === $portCode)>
                                                {{ \App\Support\Procurement\LogisticsTerms::portLabel($portCode) }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('port_of_discharge')
                                        <div class="ui-field-error">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="tw:md:pt-6">
                                    <div class="ui-check-group tw:mb-0">
                                        <input
                                            type="checkbox"
                                            name="confirm_port_of_discharge"
                                            id="directConfirmPortOfDischarge"
                                            value="1"
                                            class="ui-check @error('confirm_port_of_discharge') is-invalid @enderror"
                                            required
                                            @checked(old('confirm_port_of_discharge'))
                                        >
                                        <label for="directConfirmPortOfDischarge" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:cursor-pointer">
                                            {{ __('purchasing.copy.confirm_port_of_discharge_checkbox') }}
                                        </label>
                                        @error('confirm_port_of_discharge')
                                            <div class="ui-field-error tw:block">{{ $message }}</div>
                                        @enderror
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="modal-footer">
                        <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                        <x-ui.button type="submit" size="sm" id="generatePoSubmit" data-no-auto-spinner>
                            <span id="generatePoSpinner" class="ui-spinner" hidden aria-hidden="true"></span>
                            <span id="generatePoSubmitLabel">{{ __('purchasing.copy.confirm_generate_po') }}</span>
                        </x-ui.button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>
@endif

@include('procurement._quotation_reference_sources_dialog', [
    'quotation' => $quotation,
    'referencePrices' => $referencePrices,
    'dialogId' => 'quotationReferenceSourcesModal',
    'supplierName' => $supplierDisplayName,
    'fmt' => $refDialogFmt,
    'fmtPrice' => $refDialogFmtPrice,
])
@endsection

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const revisionForm = document.getElementById('requestRevisionForm');
        if (revisionForm) {
            revisionForm.addEventListener('submit', (event) => {
                event.preventDefault();

                AdasiAlert.confirm({
                    title: @json(__('purchasing.copy.request_quotation_revision')),
                    text: @json(__('purchasing.copy.the_supplier_will_be_notified_and_the_quotation_will_be_reopened_for_resubmission')),
                    type: 'warning',
                    confirmText: @json(__('purchasing.copy.yes_request_revision')),
                    cancelText: @json(__('purchasing.copy.cancel'))
                }).then((result) => {
                    if (result.isConfirmed) {
                        const btn = revisionForm.querySelector('button[type="submit"]');
                        window.AdasiButton?.startLoading(btn);
                        revisionForm.submit();
                    }
                });
            });
        }

        const generatePoForm = document.getElementById('generatePoForm');
        generatePoForm?.addEventListener('submit', () => {
            const submitButton = document.getElementById('generatePoSubmit');
            const spinner = document.getElementById('generatePoSpinner');
            const label = document.getElementById('generatePoSubmitLabel');

            if (submitButton) submitButton.disabled = true;
            if (spinner) spinner.hidden = false;
            if (label) label.textContent = @json(__('purchasing.copy.generating_po'));
        });

        @if($reopenGeneratePoModal)
            const generatePoModalEl = document.getElementById('generatePoModal');
            if (generatePoModalEl && window.AdasiModal) {
                window.AdasiModal.getOrCreateInstance(generatePoModalEl)?.show();
            }
        @endif
    });
</script>
@endpush
