@extends('layouts.app')

@section('title', __('shipments.titles.detail', ['number' => $shipment->shipment_number]))
@section('page-title', __('shipments.copy.shipment_details'))

@section('content')
@php
    $pos = $shipment->purchaseOrders();
    $totalQty = (int) $shipment->items->sum('shipped_qty');
    $totalWeight = (float) $shipment->items->sum('actual_weight_kg');
    $hasQc = $shipment->qcInspections->isNotEmpty();
    $isCancelled = $shipment->status === 'cancelled';
    $isArrived = $shipment->status === 'arrived';
    $isSubmitted = $shipment->status === 'submitted';
    $isDraft = $shipment->status === 'draft';
    $invoiceDoc = $shipment->documents->firstWhere('doc_type', 'invoice');
    $invoiceMissing = $isDraft
        && \App\Support\Procurement\ProcurementFeatures::requireCommercialInvoiceForShipment()
        && ($invoiceDoc === null || $invoiceDoc->latestAttachment === null);
    $showMtc = \App\Support\Procurement\ProcurementFeatures::shipmentMtcEnabled() || $shipment->mtcAttachments->isNotEmpty();
    $supplierShipmentItemsLocal = \App\Support\Grid\ProcurementDetailLocalGrids::supplierShipmentItems($shipment->items, $regionalFormatter, request(), $shipment);

    // PSI: editable inline while the shipment is Draft or Submitted (the former Edit PSI dialog is now the PSI header tab).
    $canEditPsi = in_array($shipment->status, [\App\Models\Shipment::STATUS_DRAFT, \App\Models\Shipment::STATUS_SUBMITTED], true);
    $psiEditable = $canEditPsi && ! empty($preshipment);
    $psiHasErrors = collect($errors->keys())->contains(fn ($key) => str_starts_with((string) $key, 'preshipment'));
    $psiInspection = $shipment->preshipmentInspection;
    $psiRevisionCount = (int) ($psiInspection?->revision_count ?? 0);

    // Top pane: the shipment's own record (General | Control) and the long PSI form as a header tab.
    $topTabs = [
        ['id' => 'shipment-info', 'label' => __('shipments.record.tab_shipment')],
        ['id' => 'shipment-psi', 'label' => __('shipments.record.tab_psi')],
    ];
    $topActive = $psiHasErrors ? 'shipment-psi' : 'shipment-info';

    // Bottom pane: one satellite tab per 1:N collection of the shipment (Infor LN record pattern).
    $bottomTabs = [
        ['id' => 'shipment-lines', 'label' => __('shipments.record.tab_lines'), 'count' => $shipment->items->count()],
        ['id' => 'shipment-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $shipment->documents->count()],
    ];
    if ($showMtc) {
        $bottomTabs[] = ['id' => 'shipment-mtc', 'label' => __('shipments.record.tab_mtc'), 'count' => $shipment->mtcAttachments->count()];
    }
    $bottomTabs[] = ['id' => 'shipment-timeline', 'label' => __('common.record_workspace.tab_timeline')];

    // Timeline: the former step cards, as label/value rows with a state.
    $stepState = fn (bool $done, bool $current) => $done
        ? ['tone' => 'success', 'label' => __('common.record_workspace.step_done')]
        : ($current
            ? ['tone' => 'info', 'label' => __('common.record_workspace.step_current')]
            : ['tone' => 'neutral', 'label' => __('common.record_workspace.step_pending')]);
    $allQcOk = $hasQc && $shipment->qcInspections->every(fn ($i) => $i->status === 'ok');
    $timeline = $isCancelled ? [] : [
        [
            'label' => __('shipments.copy.draft_allocation'),
            'detail' => $regionalFormatter->timestamp($shipment->created_at, 'date'),
            'state' => $stepState(! $isDraft, $isDraft),
        ],
        [
            'label' => __('shipments.copy.in_transit'),
            'detail' => $shipment->shipment_date
                ? __('shipments.audit_ui.dispatched_on', ['date' => $regionalFormatter->date($shipment->shipment_date, 'human')])
                : __('shipments.audit_ui.awaiting_dispatch'),
            'state' => $stepState($isArrived, $isSubmitted),
        ],
        [
            'label' => __('shipments.copy.arrived_at_plant'),
            'detail' => $shipment->actual_arrival_date
                ? __('common.final_copy.arrived').' '.$regionalFormatter->date($shipment->actual_arrival_date, 'human')
                : ($shipment->estimated_arrival_date
                    ? __('supplier.copy.estimated_arrival').': '.$regionalFormatter->date($shipment->estimated_arrival_date, 'human')
                    : __('shipments.audit_ui.eta_pending')),
            'state' => $stepState($isArrived && $hasQc, $isArrived && ! $hasQc),
        ],
        [
            'label' => __('shipments.copy.qc_inspection'),
            'detail' => $hasQc
                ? trans_choice('shipments.audit_ui.reports_filed', $shipment->qcInspections->count(), ['count' => $shipment->qcInspections->count()])
                : ($isArrived ? __('shipments.audit_ui.inspection_pending') : __('shipments.audit_ui.awaiting_arrival')),
            'state' => $hasQc
                ? ($allQcOk ? $stepState(true, false) : ['tone' => 'error', 'label' => \App\Support\StatusHelper::qcLabel('ng')])
                : $stepState(false, false),
        ],
    ];
@endphp

<x-ui.record-workspace
    id="supplier-shipment-ws"
    storage-key="supplier.shipment"
    :top-tabs="$topTabs"
    :top-active="$topActive"
    :bottom-tabs="$bottomTabs"
    bottom-active="shipment-lines"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('shipments.closure.title', ['number' => $shipment->shipment_number])"
            :eyebrow="__('shipments.copy.delivery_package_logistics')"
            :description="__('shipments.copy.consolidated_shipment_batch_details_shipping_documentation_upload_and_receiving_status')"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('supplier.dashboard'),
                __('purchasing.breadcrumbs.shipments') => route('supplier.shipments.index'),
                $shipment->shipment_number => null,
            ]"
            :record-nav="$recordNav ?? null"
            menu-id="supplier-shipment-menu"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::shipmentTone($shipment->status)" size="md">
                    {{ \App\Support\StatusHelper::shipmentLabel($shipment->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                @if($isDraft)
                    <x-ui.button :href="route('supplier.shipments.edit', $shipment)" variant="outline" size="sm">
                        <x-slot:leading><x-ui.icon name="pencil" size="sm" /></x-slot:leading>
                        {{ __('shipments.copy.edit_draft_64d64e') }}
                    </x-ui.button>

                    <form method="POST" action="{{ route('supplier.shipments.submit', $shipment) }}" class="tw:inline" id="submitShipmentForm">
                        @csrf
                        <x-ui.button type="button" variant="primary" size="sm" id="btnConfirmSubmit">
                            <x-slot:leading><x-ui.icon name="truck" size="sm" /></x-slot:leading>
                            {{ __('shipments.copy.submit_shipment') }}
                        </x-ui.button>
                    </form>
                @endif

                @if(in_array($shipment->status, ['draft', 'submitted'], true))
                    <form method="POST" action="{{ route('supplier.shipments.cancel', $shipment) }}" class="tw:inline" id="cancelShipmentForm">
                        @csrf
                        <x-ui.button type="button" variant="danger" size="sm" id="btnConfirmCancel">
                            <x-slot:leading><x-ui.icon name="x-circle" size="sm" /></x-slot:leading>
                            {{ __('shipments.copy.cancel_shipment_f1cc5e') }}
                        </x-ui.button>
                    </form>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Header tab: the shipment's own fields (General | Control). --}}
    <x-ui.record-pane id="shipment-info" :active="$topActive === 'shipment-info'">
        <x-ui.record-columns :count="2">
            <x-ui.record-fields :title="__('common.record_workspace.group_general')">
                <x-ui.record-field :label="__('shipments.copy.consolidated_pos')">
                    @if($pos->isNotEmpty())
                        <span class="tw:inline-flex tw:flex-wrap tw:gap-x-3 tw:gap-y-1">
                            @foreach($pos as $po)
                                <a href="{{ route('supplier.purchase-orders.show', $po) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $po->po_number }}</a>
                            @endforeach
                        </span>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('shipments.copy.invoice_number')" :value="$shipment->invoice_number" />
                <x-ui.record-field :label="__('shipments.copy.supplier_reference')" :value="$shipment->supplier_reference" />
                <x-ui.record-field :label="__('shipments.copy.logistics_notes')" :value="$shipment->notes" :wide="true" />
            </x-ui.record-fields>

            <x-ui.record-fields :title="__('common.record_workspace.group_control')">
                <x-ui.record-field :label="__('shipments.copy.status')">
                    <x-ui.status-chip :tone="\App\Support\StatusHelper::shipmentTone($shipment->status)" size="sm">
                        {{ \App\Support\StatusHelper::shipmentLabel($shipment->status) }}
                    </x-ui.status-chip>
                    @if($isCancelled)
                        <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant">{{ __('shipments.copy.delivery_batch_was_cancelled_and_balances_released') }}</span>
                    @endif
                </x-ui.record-field>
                <x-ui.record-field :label="__('common.record_workspace.created')" :value="$regionalFormatter->timestamp($shipment->created_at, 'date')" :numeric="true" />
                <x-ui.record-field :label="__('shipments.copy.shipment_dispatch_date')" :value="$shipment->shipment_date ? $regionalFormatter->date($shipment->shipment_date, 'human') : null" :numeric="true" />
                <x-ui.record-field :label="__('supplier.copy.estimated_arrival')" :value="$shipment->estimated_arrival_date ? $regionalFormatter->date($shipment->estimated_arrival_date, 'human') : null" :numeric="true" />
                <x-ui.record-field :label="__('shipments.copy.actual_arrival')" :value="$shipment->actual_arrival_date ? $regionalFormatter->date($shipment->actual_arrival_date, 'human') : null" :numeric="true" />
                <x-ui.record-field :label="__('shipments.copy.total_consignment_qty')" :value="$regionalFormatter->number(number_format($totalQty), 'international').' pcs'" :numeric="true" />
                <x-ui.record-field :label="__('shipments.copy.actual_weight')" :value="$regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($totalWeight), 'decimal').' Kg'" :numeric="true" />
            </x-ui.record-fields>
        </x-ui.record-columns>
    </x-ui.record-pane>

    {{-- Header tab: Pre-Shipment Inspection. Editable form inline (Draft/Submitted), read-only snapshot otherwise.
         The form keeps its field names, ids (idPrefix "dialog_psi" is historical) and the psiForm Alpine component. --}}
    <x-ui.record-pane id="shipment-psi" :active="$topActive === 'shipment-psi'">
        @if($psiEditable)
            <div
                id="shipmentPreshipmentDetail"
                class="tw:grid tw:gap-4"
                x-data="{ psiManage: false }"
                x-on:psi:panel-mode.window="if ($event.detail?.idPrefix === 'dialog_psi') psiManage = $event.detail.mode === 'manage'"
            >
                <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
                    <div class="tw:min-w-0">
                        <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('shipments.preshipment.edit_psi') }}</h2>
                        <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('shipments.preshipment.description') }}</p>
                        @if($psiRevisionCount > 0 && $psiInspection?->last_revised_at)
                            <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                                {{ __('shipments.copy.last_revised_at', ['date' => $regionalFormatter->timestamp($psiInspection->last_revised_at, 'datetime')]) }}
                            </p>
                        @endif
                    </div>
                    @if($psiRevisionCount > 0)
                        <x-ui.status-chip tone="warning" size="sm">
                            {{ __('shipments.copy.revised_badge', ['count' => $psiRevisionCount]) }}
                        </x-ui.status-chip>
                    @endif
                </div>

                <form
                    method="POST"
                    action="{{ route('supplier.shipments.preshipment.update', $shipment) }}"
                    id="shipmentPsiUpdateForm"
                    data-async-submit
                    data-async-files-hint="false"
                    novalidate
                >
                    @csrf
                    @method('PUT')
                    <div data-async-error-summary hidden></div>
                    @include('supplier.shipments._preshipment_form', [
                        'preshipment' => $preshipment,
                        'allowMasterControls' => $isDraft,
                        'isPostSubmit' => $isSubmitted,
                        'requireCompleteFields' => $isSubmitted,
                        'embedded' => true,
                        'idPrefix' => 'dialog_psi',
                    ])
                    <div class="tw:mt-4 tw:flex tw:justify-end" x-show="! psiManage">
                        <x-ui.button type="submit" variant="primary" size="sm">
                            <x-slot:leading><x-ui.icon name="save" size="sm" /></x-slot:leading>
                            {{ __('shipments.preshipment.save_psi') }}
                        </x-ui.button>
                    </div>
                </form>
            </div>
        @else
            @include('shipments._preshipment_detail', ['shipment' => $shipment])
        @endif
    </x-ui.record-pane>

    <x-slot:bottom>
        {{-- Consignment line items --}}
        <x-ui.record-pane id="shipment-lines" :active="true" :fill="true">
            <x-ui.ag-grid
                id="supplierShipmentItemsGrid"
                variant="detail"
                mode="local"
                drill-action="detail"
                height="var(--ui-record-grid-height, 24rem)"
                :columns="$supplierShipmentItemsLocal['columns']"
                :initial-rows="$supplierShipmentItemsLocal['rows']"
                :local-total="$supplierShipmentItemsLocal['total']"
                :local-truncated="$supplierShipmentItemsLocal['truncated']"
                :aria-label="__('shipments.copy.included_material_items')"
            />
        </x-ui.record-pane>

        {{-- Shared shipping & import documents: per-document upload forms + staged batch upload (selectors kept for the page script). --}}
        <x-ui.record-pane id="shipment-documents">
            <div>
                <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('shipments.copy.shared_shipping_import_documents') }}</h2>
                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('shipments.copy.one_shared_set_of_documents_invoice_packing_list_bl_form_e_covers_all_purchase_orders_consolidated_i') }}</p>
            </div>

            {{-- Staged Batch Action Bar --}}
            <div id="supplierBatchActionBar" class="tw:p-3 tw:rounded-lg tw:border tw:border-primary/30 tw:bg-primary-container/20 tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:hidden">
                <div class="tw:flex tw:items-center tw:gap-2">
                    <x-ui.icon name="files" size="sm" class="tw:text-primary" />
                    <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface" id="stagedFilesSummary">
                        {{ __('shipments.copy.staged_files_summary', ['count' => 0]) }}
                    </span>
                </div>
                <div class="tw:flex tw:items-center tw:gap-2">
                    <x-ui.button type="button" variant="ghost" size="sm" id="btnClearStagedFiles">
                        {{ __('shipments.copy.clear_all_staged') }}
                    </x-ui.button>
                    <x-ui.button type="button" variant="primary" size="sm" id="btnUploadAllStaged">
                        <x-ui.icon name="upload" size="sm" class="tw:me-1" />
                        <span id="btnUploadAllStagedText">{{ __('shipments.copy.upload_all_staged', ['count' => 0]) }}</span>
                    </x-ui.button>
                </div>
            </div>

            <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2 tw:lg:grid-cols-4">
                @foreach($shipment->documents as $doc)
                    @php
                        $docLabel = match($doc->doc_type) {
                            'invoice' => __('shipments.copy.commercial_invoice'),
                            'packing_list' => __('shipments.copy.packing_list'),
                            'bl' => __('shipments.copy.bill_of_lading_bl'),
                            'form_e' => __('shipments.copy.form_e_certificate_of_origin'),
                            default => strtoupper($doc->doc_type),
                        };
                        $latestAtt = $doc->latestAttachment;
                    @endphp
                    <div class="tw:p-3 tw:border tw:border-outline-variant tw:rounded-ui-md tw:bg-surface-low tw:flex tw:flex-col tw:justify-between tw:gap-2 supplier-doc-card" data-doc-type="{{ $doc->doc_type }}">
                        <div>
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-1">
                                <span class="tw:font-bold tw:text-ui-xs tw:text-on-surface">{{ $docLabel }}</span>
                                <x-ui.status-chip :tone="\App\Support\StatusHelper::shipmentDocTone($doc->status)" size="sm">
                                    {{ \App\Support\StatusHelper::shipmentDocLabel($doc->status) }}
                                </x-ui.status-chip>
                            </div>

                            <div class="tw:mt-2 tw:text-ui-xs">
                                @if($doc->document_number)
                                    <div class="tw:text-on-surface-variant tw:mb-1">
                                        <span class="tw:font-semibold">{{ __('common.labels_review.reference') }}</span> {{ $doc->document_number }}
                                    </div>
                                @endif

                                @if($latestAtt)
                                    <a href="{{ route('attachments.show', $latestAtt) }}" data-pdf-preview class="tw:text-primary tw:no-underline tw:inline-flex tw:items-center tw:gap-1 tw:font-semibold" data-ui-tooltip="{{ $latestAtt->file_name }}" data-ui-tooltip-when="overflow">
                                        <x-ui.icon name="file-text" size="sm" />
                                        <span class="tw:truncate" style="max-width: 170px;" data-ui-tooltip-measure>
                                            {{ $latestAtt->file_name }}
                                        </span>
                                    </a>
                                @else
                                    <span class="tw:text-on-surface-variant tw:italic">{{ __('shipments.copy.no_file_uploaded') }}</span>
                                @endif

                                @include('shipments._document_revision', ['doc' => $doc])
                            </div>
                        </div>

                        @if($shipment->status !== 'cancelled' && ! in_array($doc->status, \App\Support\Procurement\CustomsDocumentationProgressCalculator::VERIFIED_STATUSES, true))
                            <form method="POST" action="{{ route('supplier.shipments.documents.upload', [$shipment, $doc]) }}" enctype="multipart/form-data" data-async-submit class="tw:pt-2 tw:border-t tw:border-outline-variant supplier-doc-form" data-doc-type="{{ $doc->doc_type }}">
                                @csrf
                                <input
                                    type="text"
                                    name="document_number"
                                    value="{{ old('document_number', $doc->document_number) }}"
                                    class="ui-input ui-input--sm tw:mb-1.5 tw:text-ui-xs doc-ref-input"
                                    placeholder="{{ __('shipments.copy.doc_ref_no_optional') }}"
                                >
                                <div class="ui-input-group ui-input-group--sm">
                                    <input type="file" name="file" class="ui-input ui-input--sm doc-file-input" required accept=".pdf,.jpg,.jpeg,.png,.xlsx,.doc,.docx" data-doc-type="{{ $doc->doc_type }}">
                                    <button type="submit" class="ui-button ui-button--outline ui-button--sm btn-single-upload" title="{{ __('shipments.copy.upload_file') }}">
                                        <x-ui.icon name="upload" size="sm" />
                                    </button>
                                </div>
                                <div class="staged-file-badge tw:mt-1.5 tw:p-1.5 tw:rounded tw:bg-primary-container/30 tw:border tw:border-primary/20 tw:flex tw:items-center tw:justify-between tw:gap-1 tw:hidden">
                                    <div class="tw:flex tw:items-center tw:gap-1 tw:min-w-0">
                                        <x-ui.icon name="file-check" size="sm" class="tw:text-primary tw:shrink-0" />
                                        <span class="staged-file-info tw:text-ui-xs tw:truncate tw:text-primary tw:font-semibold"></span>
                                    </div>
                                    <x-ui.icon-button type="button" icon="x" variant="ghost" size="xs" :label="__('shipments.copy.clear_all_staged')" class="btn-remove-staged" />
                                </div>
                                <div class="tw:text-on-surface-variant" style="font-size: 10px; margin-top: 3px;">
                                    {{ __('shipments.copy.max_10mb_pdf_image_excel_word') }}
                                </div>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-ui.record-pane>

        @if($showMtc)
            <x-ui.record-pane id="shipment-mtc">
                @include('shipments._mtc_section', ['shipment' => $shipment, 'manageable' => true])
            </x-ui.record-pane>
        @endif

        {{-- Timeline: lifecycle progress (replaces the former step cards). --}}
        <x-ui.record-pane id="shipment-timeline">
            <x-ui.record-fields :title="__('shipments.copy.shipment_delivery_progress')">
                @if($isCancelled)
                    <x-ui.record-field :label="__('shipments.copy.status')">
                        <x-ui.status-chip tone="error" size="sm">{{ __('shipments.copy.cancelled') }}</x-ui.status-chip>
                        <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant">{{ __('shipments.copy.delivery_batch_was_cancelled_and_balances_released') }}</span>
                    </x-ui.record-field>
                @else
                    @foreach($timeline as $step)
                        <x-ui.record-field :label="$step['label']">
                            <x-ui.status-chip :tone="$step['state']['tone']" size="sm">{{ $step['state']['label'] }}</x-ui.status-chip>
                            <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant ui-tabular-nums">{{ $step['detail'] }}</span>
                        </x-ui.record-field>
                    @endforeach
                @endif
            </x-ui.record-fields>
        </x-ui.record-pane>
    </x-slot:bottom>
</x-ui.record-workspace>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    // Submit Confirmation via AdasiAlert
    const submitBtn = document.getElementById('btnConfirmSubmit');
    const submitForm = document.getElementById('submitShipmentForm');
    submitBtn?.addEventListener('click', () => {
        const title = @js(__('shipments.confirmations.submit.title'));
        const text = @js(__('shipments.confirmations.submit.body'));

        // E5: warn before the server refuses a submit without the Commercial Invoice file.
        if (@js($invoiceMissing)) {
            const invoiceTitle = @js(__('shipments.copy.commercial_invoice_required_title'));
            const invoiceText = @js(__('shipments.copy.commercial_invoice_required_before_submit'));
            const revealInvoiceCard = () => {
                // The document cards live in the Documents satellite tab: open it before scrolling.
                const docsTab = document.getElementById('shipment-documents-tab');
                if (docsTab) {
                    if (window.AdasiTabs?.show) window.AdasiTabs.show(docsTab);
                    else docsTab.click();
                }
                document.querySelector('.supplier-doc-card[data-doc-type="invoice"]')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            };
            if (window.AdasiAlert) {
                window.AdasiAlert.warning({ title: invoiceTitle, text: invoiceText }).then(revealInvoiceCard);
            } else {
                alert(`${invoiceTitle}\n\n${invoiceText}`);
                revealInvoiceCard();
            }
            return;
        }

        if (window.AdasiAlert) {
            window.AdasiAlert.confirm({
                title: title,
                text: text,
                confirmText: @json(__('shipments.copy.yes_submit_delivery')),
                confirmTone: 'primary'
            }).then(res => {
                if (res.isConfirmed) {
                    window.AdasiButton?.startLoading(submitBtn);
                    submitForm.submit();
                }
            });
        } else if (confirm(`${title}\n\n${text}`)) {
            window.AdasiButton?.startLoading(submitBtn);
            submitForm.submit();
        }
    });

    // Cancel Confirmation via AdasiAlert
    const cancelBtn = document.getElementById('btnConfirmCancel');
    const cancelForm = document.getElementById('cancelShipmentForm');
    cancelBtn?.addEventListener('click', () => {
        const title = @js(__('shipments.confirmations.cancel.title'));
        const text = @js(__('shipments.confirmations.cancel.body'));

        if (window.AdasiAlert) {
            window.AdasiAlert.confirm({
                title: title,
                text: text,
                confirmText: @json(__('shipments.copy.yes_cancel_shipment')),
                confirmTone: 'danger'
            }, true).then(res => {
                if (res.isConfirmed) {
                    window.AdasiButton?.startLoading(cancelBtn);
                    cancelForm.submit();
                }
            });
        } else if (confirm(`${title}\n\n${text}`)) {
            window.AdasiButton?.startLoading(cancelBtn);
            cancelForm.submit();
        }
    });

    // Supplier Batch Document Upload
    const batchBar = document.getElementById('supplierBatchActionBar');
    const summaryText = document.getElementById('stagedFilesSummary');
    const uploadAllBtn = document.getElementById('btnUploadAllStaged');
    const uploadAllText = document.getElementById('btnUploadAllStagedText');
    const clearAllBtn = document.getElementById('btnClearStagedFiles');
    const stagedMap = new Map();

    const stagedSummaryTpl = @js(__('shipments.copy.staged_files_summary', ['count' => ':count']));
    const uploadAllTpl = @js(__('shipments.copy.upload_all_staged', ['count' => ':count']));
    const batchUploadUrl = @js(route('supplier.shipments.documents.batch-upload', $shipment));
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @js(csrf_token());

    function updateBatchUI() {
        const count = stagedMap.size;
        if (count > 0) {
            batchBar?.classList.remove('tw:hidden');
            if (summaryText) summaryText.textContent = stagedSummaryTpl.replace(':count', count);
            if (uploadAllText) uploadAllText.textContent = uploadAllTpl.replace(':count', count);
        } else {
            batchBar?.classList.add('tw:hidden');
        }
    }

    document.querySelectorAll('.doc-file-input').forEach(input => {
        const docType = input.dataset.docType;
        const card = input.closest('.supplier-doc-card');
        const form = input.closest('form');
        const refInput = form?.querySelector('.doc-ref-input');
        const badge = form?.querySelector('.staged-file-badge');
        const info = badge?.querySelector('.staged-file-info');
        const removeBtn = badge?.querySelector('.btn-remove-staged');

        input.addEventListener('change', () => {
            if (input.files && input.files[0]) {
                const file = input.files[0];
                stagedMap.set(docType, {
                    file: file,
                    ref: refInput ? refInput.value : '',
                    input: input,
                    card: card,
                });
                if (info) {
                    const sizeKiB = Math.round(file.size / 1024);
                    info.textContent = `${file.name} (${sizeKiB} KB)`;
                }
                badge?.classList.remove('tw:hidden');
                card?.classList.add('tw:border-primary', 'tw:ring-1', 'tw:ring-primary/40');
            } else {
                stagedMap.delete(docType);
                badge?.classList.add('tw:hidden');
                card?.classList.remove('tw:border-primary', 'tw:ring-1', 'tw:ring-primary/40');
            }
            updateBatchUI();
        });

        refInput?.addEventListener('input', () => {
            if (stagedMap.has(docType)) {
                stagedMap.get(docType).ref = refInput.value;
            }
        });

        removeBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            input.value = '';
            stagedMap.delete(docType);
            badge?.classList.add('tw:hidden');
            card?.classList.remove('tw:border-primary', 'tw:ring-1', 'tw:ring-primary/40');
            updateBatchUI();
        });
    });

    clearAllBtn?.addEventListener('click', () => {
        document.querySelectorAll('.doc-file-input').forEach(input => {
            input.value = '';
            const badge = input.closest('form')?.querySelector('.staged-file-badge');
            const card = input.closest('.supplier-doc-card');
            badge?.classList.add('tw:hidden');
            card?.classList.remove('tw:border-primary', 'tw:ring-1', 'tw:ring-primary/40');
        });
        stagedMap.clear();
        updateBatchUI();
    });

    uploadAllBtn?.addEventListener('click', async () => {
        if (stagedMap.size === 0) return;

        window.AdasiButton?.startLoading(uploadAllBtn);
        uploadAllBtn.disabled = true;

        const formData = new FormData();
        formData.append('_token', csrfToken);

        let idx = 0;
        stagedMap.forEach((val, docType) => {
            formData.append(`documents[${idx}][doc_type]`, docType);
            formData.append(`documents[${idx}][file]`, val.file);
            if (val.ref) {
                formData.append(`documents[${idx}][document_number]`, val.ref);
            }
            idx++;
        });

        try {
            const resp = await fetch(batchUploadUrl, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: formData,
            });

            const data = await resp.json();

            if (! resp.ok) {
                window.AdasiButton?.stopLoading(uploadAllBtn);
                uploadAllBtn.disabled = false;
                const errMessage = data.message || Object.values(data.errors || {})[0]?.[0] || 'Upload failed.';
                if (window.AdasiAlert) {
                    window.AdasiAlert.alert({
                        tone: 'error',
                        title: 'Upload Error',
                        text: errMessage,
                    });
                } else {
                    alert(errMessage);
                }
                return;
            }

            if (data.redirect) {
                window.location.href = data.redirect;
            } else {
                window.location.reload();
            }
        } catch (err) {
            window.AdasiButton?.stopLoading(uploadAllBtn);
            uploadAllBtn.disabled = false;
            if (window.AdasiAlert) {
                window.AdasiAlert.alert({
                    tone: 'error',
                    title: 'Upload Error',
                    text: err.message || 'An error occurred while uploading documents.',
                });
            } else {
                alert('An error occurred while uploading documents.');
            }
        }
    });
});
</script>
@endpush
