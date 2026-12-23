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
    $isActiveShipment = in_array($shipment->status, \App\Support\Procurement\CustomsDocumentationProgressCalculator::ACTIVE_SHIPMENT_STATUSES, true);
    $showMtc = \App\Support\Procurement\ProcurementFeatures::shipmentMtcEnabled() || $shipment->mtcAttachments->isNotEmpty();
    $shipmentItemsLocal = \App\Support\Grid\ProcurementDetailLocalGrids::purchasingShipmentItems($shipment->items, $regionalFormatter, request(), $shipment);

    // Bottom pane: one satellite tab per 1:N collection of the shipment (Infor LN record pattern).
    $bottomTabs = [
        ['id' => 'shipment-lines', 'label' => __('shipments.record.tab_lines'), 'count' => $shipment->items->count()],
        ['id' => 'shipment-documents', 'label' => __('common.record_workspace.tab_documents'), 'count' => $shipment->documents->count()],
    ];
    if ($isArrived) {
        $bottomTabs[] = ['id' => 'shipment-qc', 'label' => __('shipments.record.tab_qc'), 'count' => $shipment->qcInspections->count()];
    }
    if ($showMtc) {
        $bottomTabs[] = ['id' => 'shipment-mtc', 'label' => __('shipments.record.tab_mtc'), 'count' => $shipment->mtcAttachments->count()];
    }
    $bottomTabs[] = ['id' => 'shipment-psi', 'label' => __('shipments.record.tab_psi')];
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
                    ? __('purchasing.copy.estimated_arrival').': '.$regionalFormatter->date($shipment->estimated_arrival_date, 'human')
                    : __('shipments.audit_ui.eta_pending')),
            'state' => $stepState($isArrived && $hasQc, $isArrived && ! $hasQc),
        ],
        [
            'label' => __('shipments.copy.qc_inspection'),
            'detail' => $hasQc
                ? trans_choice('shipments.audit_ui.inspection_reports', $shipment->qcInspections->count(), ['count' => $shipment->qcInspections->count()])
                : ($isArrived ? __('shipments.audit_ui.pending_qc') : __('shipments.audit_ui.awaiting_delivery')),
            'state' => $hasQc
                ? ($allQcOk ? $stepState(true, false) : ['tone' => 'error', 'label' => \App\Support\StatusHelper::qcLabel('ng')])
                : $stepState(false, false),
        ],
    ];
@endphp

<x-ui.record-workspace
    id="shipment-ws"
    storage-key="purchasing.shipment"
    :bottom-tabs="$bottomTabs"
    bottom-active="shipment-lines"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            :title="__('shipments.closure.title', ['number' => $shipment->shipment_number])"
            :eyebrow="__('shipments.copy.consignment_logistics_receiving')"
            :description="__('shipments.copy.physical_delivery_verification_consolidated_shipping_documents_and_receiving_status')"
            :breadcrumbs="[
                __('purchasing.breadcrumbs.dashboard') => route('purchasing.dashboard'),
                __('purchasing.breadcrumbs.shipments') => route('purchasing.shipments.index'),
                $shipment->shipment_number => null,
            ]"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="\App\Support\StatusHelper::shipmentTone($shipment->status)" size="md">
                    {{ \App\Support\StatusHelper::shipmentLabel($shipment->status) }}
                </x-ui.status-chip>
            </x-slot:status>
            <x-slot:actions>
                @if($isSubmitted)
                    <x-ui.button type="button" variant="primary" size="sm" data-ui-modal-open="#confirmArrivalModal">
                        <x-ui.icon name="check-circle" size="sm" />
                        <span>{{ __('shipments.copy.confirm_physical_arrival') }}</span>
                    </x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    {{-- Top pane: the shipment's own fields (General | Control). --}}
    <x-ui.record-columns :count="2">
        <x-ui.record-fields :title="__('common.record_workspace.group_general')">
            <x-ui.record-field :label="__('shipments.copy.supplier')" :value="$shipment->supplier->company_name ?? $shipment->supplier->name" />
            <x-ui.record-field :label="__('shipments.copy.consolidated_pos')">
                @if($pos->isNotEmpty())
                    <span class="tw:inline-flex tw:flex-wrap tw:gap-x-3 tw:gap-y-1">
                        @foreach($pos as $po)
                            <a href="{{ route('purchasing.purchase-orders.show', $po) }}" class="tw:text-primary tw:underline tw:underline-offset-2">{{ $po->po_number }}</a>
                        @endforeach
                    </span>
                @endif
            </x-ui.record-field>
            <x-ui.record-field :label="__('shipments.copy.invoice_number')" :value="$shipment->invoice_number" />
            <x-ui.record-field :label="__('shipments.copy.supplier_reference')" :value="$shipment->supplier_reference" />
            <x-ui.record-field :label="__('common.record_workspace.notes')" :value="$shipment->notes" :wide="true" />
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('shipments.copy.status')">
                <x-ui.status-chip :tone="\App\Support\StatusHelper::shipmentTone($shipment->status)" size="sm">
                    {{ \App\Support\StatusHelper::shipmentLabel($shipment->status) }}
                </x-ui.status-chip>
                @if($isCancelled)
                    <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant">{{ __('shipments.copy.delivery_batch_was_revoked') }}</span>
                @endif
            </x-ui.record-field>
            <x-ui.record-field :label="__('common.record_workspace.created')" :value="$regionalFormatter->timestamp($shipment->created_at, 'date')" :numeric="true" />
            <x-ui.record-field :label="__('shipments.copy.shipment_date')" :value="$shipment->shipment_date ? $regionalFormatter->date($shipment->shipment_date, 'human') : null" :numeric="true" />
            <x-ui.record-field :label="__('purchasing.copy.estimated_arrival')" :value="$shipment->estimated_arrival_date ? $regionalFormatter->date($shipment->estimated_arrival_date, 'human') : null" :numeric="true" />
            <x-ui.record-field :label="__('shipments.copy.actual_arrival')" :value="$shipment->actual_arrival_date ? $regionalFormatter->date($shipment->actual_arrival_date, 'human') : null" :numeric="true" />
            <x-ui.record-field :label="__('shipments.copy.total_consignment_qty')" :value="$regionalFormatter->number(number_format($totalQty), 'international').' pcs'" :numeric="true" />
            <x-ui.record-field :label="__('shipments.copy.actual_weight')" :value="$regionalFormatter->number(\App\Support\NumberFormat::maxDecimals($totalWeight), 'decimal').' Kg'" :numeric="true" />
        </x-ui.record-fields>
    </x-ui.record-columns>

    <x-slot:bottom>
        {{-- Consignment line items --}}
        <x-ui.record-pane id="shipment-lines" :active="true" :fill="true">
            <x-ui.ag-grid
                id="purchasingShipmentItemsGrid"
                variant="detail"
                mode="local"
                drill-action="detail"
                height="var(--ui-record-grid-height, 24rem)"
                :columns="$shipmentItemsLocal['columns']"
                :initial-rows="$shipmentItemsLocal['rows']"
                :local-total="$shipmentItemsLocal['total']"
                :local-truncated="$shipmentItemsLocal['truncated']"
                :aria-label="__('shipments.copy.consignment_line_items')"
            />
        </x-ui.record-pane>

        {{-- Shipping & import documents: per-document status forms + batch actions (selectors kept for the page script). --}}
        <x-ui.record-pane id="shipment-documents">
            <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
                <div class="tw:min-w-0">
                    <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('shipments.copy.shipping_import_documents') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('shipments.copy.verify_and_update_shipping_documentation_commercial_invoice_packing_list_bill_of_lading_form_e_for_t') }}</p>
                </div>
                @if($isActiveShipment)
                    <div class="tw:flex tw:items-center tw:gap-2">
                        @php
                            $canVerifyAll = $shipment->documents->contains(fn ($d) => ! in_array($d->status, ['verified', 'done'], true) && $d->latestAttachment !== null);
                        @endphp
                        @if($canVerifyAll)
                            <x-ui.button type="button" variant="primary" size="sm" id="btnVerifyAllDocs">
                                <x-ui.icon name="check-check" size="sm" class="tw:me-1" />
                                <span>{{ __('shipments.copy.verify_all_documents') }}</span>
                            </x-ui.button>
                        @endif
                        <x-ui.button type="button" variant="outline" size="sm" id="btnSaveAllDocStatuses" disabled>
                            <x-ui.icon name="save" size="sm" class="tw:me-1" />
                            <span>{{ __('shipments.copy.save_all_statuses') }}</span>
                        </x-ui.button>
                    </div>
                @endif
            </div>

            <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2 tw:lg:grid-cols-4">
                @foreach($shipment->documents as $doc)
                    @php
                        $attachment = $doc->latestAttachment;
                        $docLabel = match($doc->doc_type) {
                            'invoice' => __('shipments.copy.commercial_invoice'),
                            'packing_list' => __('shipments.copy.packing_list'),
                            'bl' => __('shipments.copy.bill_of_lading_bl'),
                            'form_e' => 'Form E / COO',
                            default => strtoupper($doc->doc_type),
                        };
                    @endphp
                    <div class="tw:p-3 tw:border tw:border-outline-variant tw:rounded-ui-sm tw:bg-surface-low tw:flex tw:flex-col tw:justify-between tw:gap-2" data-purchasing-doc-card="{{ $doc->doc_type }}">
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

                                @if($attachment)
                                    <a href="{{ route('attachments.show', $attachment) }}" data-pdf-preview class="tw:text-primary tw:no-underline tw:inline-flex tw:items-center tw:gap-1 tw:font-semibold" data-ui-tooltip="{{ $attachment->file_name }}" data-ui-tooltip-when="overflow">
                                        <x-ui.icon name="paperclip" size="sm" />
                                        <span class="tw:truncate" style="max-width: 170px;" data-ui-tooltip-measure>
                                            {{ $attachment->file_name }}
                                        </span>
                                    </a>
                                @else
                                    <span class="tw:text-on-surface-variant tw:italic">{{ __('shipments.copy.no_file_uploaded_yet') }}</span>
                                @endif

                                @include('shipments._document_revision', ['doc' => $doc])
                            </div>
                        </div>

                        {{-- Status Update Form: same rules as the PO page dialog --}}
                        @if(in_array($shipment->status, \App\Support\Procurement\CustomsDocumentationProgressCalculator::ACTIVE_SHIPMENT_STATUSES, true))
                            <form method="POST" action="{{ route('purchasing.shipments.documents.status', ['id' => $shipment, 'document_id' => $doc->id]) }}" class="tw:pt-2 tw:border-t tw:border-outline-variant" data-shipment-doc-status-form data-doc-id="{{ $doc->id }}" data-doc-type="{{ $doc->doc_type }}">
                                @csrf
                                @method('PUT')
                                <input type="hidden" name="expected_status" value="{{ $doc->status }}">
                                <input type="hidden" name="expected_attachment" value="{{ $attachment?->hash }}">
                                <div class="ui-input-group ui-input-group--sm">
                                    <select name="status" class="ui-select ui-select--sm" aria-label="{{ __('documents.a11y.change_status', ['document' => $docLabel]) }}">
                                        @php
                                            $docTargets = \App\Support\Procurement\CustomsDocumentationProgressCalculator::ALLOWED_TARGETS[$doc->doc_type] ?? [];
                                        @endphp
                                        @unless(in_array($doc->status, $docTargets, true))
                                            {{-- Historical status outside the current workflow: shown, never resubmitted. --}}
                                            <option value="" disabled selected>{{ \App\Support\StatusHelper::shipmentDocLabel($doc->status) }}</option>
                                        @endunless
                                        @foreach($docTargets as $st)
                                            <option value="{{ $st }}" @selected($doc->status === $st)>
                                                {{ \App\Support\StatusHelper::shipmentDocLabel($st) }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="ui-button ui-button--outline ui-button--sm" title="{{ __('shipments.copy.save_status') }}">
                                        {{ __('shipments.copy.update') }}
                                    </button>
                                </div>
                                <label for="doc-reason-{{ $doc->id }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mt-2 tw:mb-1">{{ __('documents.sync.reason_label') }}</label>
                                <textarea id="doc-reason-{{ $doc->id }}" name="reason" rows="2" maxlength="1000" class="ui-textarea" placeholder="{{ __('documents.sync.reason_placeholder') }}" aria-describedby="doc-reason-hint-{{ $doc->id }}"></textarea>
                                <p id="doc-reason-hint-{{ $doc->id }}" class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('documents.sync.reason_required_hint') }}</p>
                            </form>
                        @else
                            <p class="tw:pt-2 tw:border-t tw:border-outline-variant tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                                {{ __('documents.sync.reasons.invalid_shipment_status') }}
                            </p>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-ui.record-pane>

        {{-- QC inspections recorded for this consignment --}}
        @if($isArrived)
            <x-ui.record-pane id="shipment-qc">
                <div>
                    <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('shipments.copy.quality_control_qc_inspections') }}</h2>
                    <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('shipments.copy.incoming_quality_inspection_events_recorded_for_this_shipment_consignment') }}</p>
                </div>
                @if($shipment->qcInspections->isEmpty())
                    <div class="tw:rounded-ui-sm tw:border tw:border-warning/40 tw:bg-warning-container tw:text-warning-container-foreground tw:px-3 tw:py-2.5 tw:flex tw:items-center tw:gap-2 tw:mb-0 tw:text-ui-xs" role="alert">
                        <x-ui.icon name="triangle-alert" size="sm" />
                        <div>
                            {{ __('shipments.copy.material_arrival_has_been_confirmed_inspection_is_currently_queued_and_awaiting_action_from_the_qual') }}
                        </div>
                    </div>
                @else
                    <div class="ui-table-responsive">
                        <table class="ui-table ui-table--hover tw:align-middle tw:mb-0 tw:text-ui-xs">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('shipments.copy.inspection_date') }}</th>
                                    <th scope="col">{{ __('shipments.copy.inspector') }}</th>
                                    <th scope="col" class="tw:text-center">{{ __('shipments.copy.qc_result') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('common.table.action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($shipment->qcInspections as $insp)
                                    <tr>
                                        <td class="ui-tabular-nums">
                                            {{ $insp->inspected_at ? $regionalFormatter->timestamp($insp->inspected_at, 'datetime_comma') : '-' }}
                                        </td>
                                        <td class="tw:font-semibold ui-col-data-name">
                                            {{ $insp->inspector->name ?? '-' }}
                                        </td>
                                        <td class="tw:text-center">
                                            <x-ui.status-chip :tone="$insp->status === 'ok' ? 'success' : 'error'">
                                                {{ \App\Support\StatusHelper::qcLabel($insp->status) }}
                                            </x-ui.status-chip>
                                        </td>
                                        <td class="tw:text-end">
                                            <x-ui.row-action
                                                :href="route('qc.inspections.show', $insp)"
                                                :context="$insp->inspected_at ? $regionalFormatter->timestamp($insp->inspected_at, 'datetime_comma') : $shipment->shipment_number"
                                            />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.record-pane>
        @endif

        @if($showMtc)
            <x-ui.record-pane id="shipment-mtc">
                @include('shipments._mtc_section', ['shipment' => $shipment, 'manageable' => false])
            </x-ui.record-pane>
        @endif

        <x-ui.record-pane id="shipment-psi">
            @include('shipments._preshipment_detail', ['shipment' => $shipment])
        </x-ui.record-pane>

        {{-- Timeline: lifecycle progress (replaces the former step cards). --}}
        <x-ui.record-pane id="shipment-timeline">
            <x-ui.record-fields :title="__('shipments.copy.shipment_fulfillment_progress')">
                @if($isCancelled)
                    <x-ui.record-field :label="__('shipments.copy.status')">
                        <x-ui.status-chip tone="error" size="sm">{{ __('shipments.copy.cancelled') }}</x-ui.status-chip>
                        <span class="tw:ms-2 tw:font-normal tw:text-on-surface-variant">{{ __('shipments.copy.delivery_batch_was_revoked') }}</span>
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


{{-- Confirm Arrival Modal --}}
@if($isSubmitted)
<dialog class="ui-native-dialog" id="confirmArrivalModal" aria-labelledby="confirmArrivalModalLabel" closedby="any">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="{{ route('purchasing.shipments.confirm-arrival', $shipment) }}">
                @csrf
                <div class="modal-header">
                    <h2 class="modal-title tw:text-ui-base tw:font-bold" id="confirmArrivalModalLabel">{{ __('shipments.copy.confirm_physical_material_arrival') }}</h2>
                    <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('shipments.copy.close') }}"></button>
                </div>
                <div class="modal-body">
                    <p class="tw:text-ui-sm tw:text-on-surface-variant tw:mb-3">
                        {{ __('shipments.copy.recording_physical_arrival_confirms_that_consignment') }} <strong>{{ $shipment->shipment_number }}</strong> {{ __('shipments.copy.has_physically_reached_the_plant_warehouse_this_will_notify_the_qc_department_to_conduct_incoming_ma') }}
                    </p>
                    <div class="tw:mb-3">
                        <x-ui.date-picker
                            name="actual_arrival_date"
                            id="actual_arrival_date"
                            :label="__('shipments.copy.arrival_date')"
                            value="{{ now()->toDateString() }}"
                            max="{{ now()->toDateString() }}"
                            required
                        />
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('shipments.copy.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm">{{ __('shipments.copy.confirm_arrival_notify_qc') }}</x-ui.button>
                </div>
            </form>
        </div>
    </div>
</dialog>
@endif
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const verifyAllBtn = document.getElementById('btnVerifyAllDocs');
    const saveAllBtn = document.getElementById('btnSaveAllDocStatuses');
    const batchStatusUrl = @js(route('purchasing.shipments.documents.batch-status', $shipment));
    const verifyAllUrl = @js(route('purchasing.shipments.documents.verify-all', $shipment));
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @js(csrf_token());

    verifyAllBtn?.addEventListener('click', async () => {
        const title = @js(__('shipments.copy.verify_all_confirm_title'));
        const text = @js(__('shipments.copy.verify_all_confirm_desc'));

        const doVerify = async () => {
            window.AdasiButton?.startLoading(verifyAllBtn);
            verifyAllBtn.disabled = true;

            try {
                const resp = await fetch(verifyAllUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({}),
                });

                const data = await resp.json();

                if (! resp.ok) {
                    window.AdasiButton?.stopLoading(verifyAllBtn);
                    verifyAllBtn.disabled = false;
                    const err = data.message || 'Verification failed.';
                    if (window.AdasiAlert) {
                        window.AdasiAlert.alert({ tone: 'error', title: 'Error', text: err });
                    } else {
                        alert(err);
                    }
                    return;
                }

                window.location.reload();
            } catch (err) {
                window.AdasiButton?.stopLoading(verifyAllBtn);
                verifyAllBtn.disabled = false;
                alert(err.message || 'An error occurred.');
            }
        };

        if (window.AdasiAlert) {
            window.AdasiAlert.confirm({
                title: title,
                text: text,
                confirmText: @js(__('shipments.copy.verify_all_documents')),
                confirmTone: 'primary',
            }).then(res => {
                if (res.isConfirmed) doVerify();
            });
        } else if (confirm(`${title}\n\n${text}`)) {
            doVerify();
        }
    });

    function checkDocStatusChanges() {
        let hasChanges = false;
        const forms = document.querySelectorAll('[data-shipment-doc-status-form]');
        forms.forEach(form => {
            const statusSelect = form.querySelector('select[name="status"]');
            const reasonInput = form.querySelector('textarea[name="reason"]');
            const expectedStatus = form.querySelector('input[name="expected_status"]')?.value;
            if (statusSelect && statusSelect.value && statusSelect.value !== expectedStatus) {
                hasChanges = true;
            }
            if (reasonInput && reasonInput.value.trim().length > 0) {
                hasChanges = true;
            }
        });
        if (saveAllBtn) {
            saveAllBtn.disabled = !hasChanges;
        }
    }

    document.querySelectorAll('[data-shipment-doc-status-form]').forEach(form => {
        form.querySelector('select[name="status"]')?.addEventListener('change', checkDocStatusChanges);
        form.querySelector('textarea[name="reason"]')?.addEventListener('input', checkDocStatusChanges);
    });
    checkDocStatusChanges();

    saveAllBtn?.addEventListener('click', async () => {
        const forms = document.querySelectorAll('[data-shipment-doc-status-form]');
        const documents = [];

        forms.forEach(form => {
            const statusSelect = form.querySelector('select[name="status"]');
            const reasonInput = form.querySelector('textarea[name="reason"]');
            const expectedStatus = form.querySelector('input[name="expected_status"]')?.value;
            const expectedAttachment = form.querySelector('input[name="expected_attachment"]')?.value;
            const docId = form.dataset.docId;
            const docType = form.dataset.docType;

            const isStatusChanged = statusSelect && statusSelect.value && statusSelect.value !== expectedStatus;
            const hasReason = reasonInput && reasonInput.value.trim().length > 0;

            if (isStatusChanged || hasReason) {
                documents.push({
                    document_id: docId,
                    doc_type: docType,
                    status: statusSelect.value,
                    reason: reasonInput ? reasonInput.value.trim() : '',
                    expected_status: expectedStatus,
                    expected_attachment: expectedAttachment,
                });
            }
        });

        if (documents.length === 0) return;

        window.AdasiButton?.startLoading(saveAllBtn);
        saveAllBtn.disabled = true;

        try {
            const resp = await fetch(batchStatusUrl, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ documents }),
            });

            const data = await resp.json();

            if (! resp.ok) {
                window.AdasiButton?.stopLoading(saveAllBtn);
                saveAllBtn.disabled = false;
                const err = data.message || 'Failed to update statuses.';
                if (window.AdasiAlert) {
                    window.AdasiAlert.alert({ tone: 'error', title: 'Update Error', text: err });
                } else {
                    alert(err);
                }
                return;
            }

            window.location.reload();
        } catch (err) {
            window.AdasiButton?.stopLoading(saveAllBtn);
            saveAllBtn.disabled = false;
            alert(err.message || 'An error occurred.');
        }
    });
});
</script>
@endpush
