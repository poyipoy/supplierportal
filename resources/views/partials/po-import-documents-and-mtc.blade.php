{{--
    Merged Import Documents + Shipment MTC panel (Infor LN Flush two-band layout).
    Used inside <x-ui.record-pane id="po-documents"> for both Purchasing and Supplier PO details.
--}}
@php
    $portal = $portal ?? 'purchasing';
    $isPurchasing = $portal === 'purchasing';
    $regionalFormatter = $regionalFormatter ?? app(\App\Services\RegionalDisplayFormatter::class);
    $customsSummary = $customsSummary ?? $po->customsDocumentationSummary();
    $customsProgress = $customsProgress ?? $po->customsDocumentationProgress();
    $usesShipmentWorkflow = (bool) ($customsProgress['uses_shipment_workflow'] ?? false);
    $poDocsReadOnly = $isPurchasing
        ? \App\Support\Procurement\ProcurementFeatures::poDocumentStatusReadOnly()
        : true;

    if (! isset($docProgress)) {
        $completionMeta = app(\App\Services\Procurement\PurchaseOrderDeliveryMetricsService::class)
            ->customsCompletionMeta($customsSummary);
        $docProgress = $completionMeta['docProgress'];
    }

    $docProgressTone = str_contains($docProgress['class'], 'success')
        ? 'success'
        : (str_contains($docProgress['class'], 'danger') ? 'error' : 'warning');

    $poShipments = $po->shipments();
    $showMtc = \App\Support\Procurement\ProcurementFeatures::shipmentMtcEnabled()
        || $poShipments->contains(fn ($shipment) => $shipment->mtcAttachments->isNotEmpty());

    $shipmentShowRoute = $isPurchasing ? 'purchasing.shipments.show' : 'supplier.shipments.show';
    $shipmentsIndexRoute = $isPurchasing ? 'purchasing.shipments.index' : 'supplier.shipments.index';

    $docIcons = [
        'invoice' => 'receipt',
        'bl' => 'truck',
        'packing_list' => 'list-checks',
        'form_e' => 'file-badge',
    ];

    $purchasingDocConfig = [
        'invoice' => ['label' => __('purchasing.copy.invoice_document'), 'icon' => 'receipt', 'statuses' => ['pending' => __('purchasing.copy.not_available'), 'received' => __('purchasing.copy.accepted'), 'verified' => __('purchasing.copy.verified')]],
        'bl' => ['label' => __('purchasing.copy.bill_of_lading'), 'icon' => 'truck', 'statuses' => ['pending' => __('purchasing.copy.not_available'), 'received' => __('purchasing.copy.accepted'), 'verified' => __('purchasing.copy.verified')]],
        'packing_list' => ['label' => __('purchasing.copy.packing_list'), 'icon' => 'list-checks', 'statuses' => ['pending' => __('purchasing.copy.not_available'), 'received' => __('purchasing.copy.accepted'), 'verified' => __('purchasing.copy.verified')]],
        'form_e' => ['label' => 'Form-E', 'icon' => 'file-badge', 'statuses' => ['pending' => __('purchasing.copy.not_available'), 'received' => __('purchasing.copy.accepted'), 'verified' => __('purchasing.copy.verified')]],
    ];

    $supplierStatusLabels = [
        'pending' => __('supplier.copy.not_available'),
        'received' => \App\Support\StatusHelper::shipmentDocLabel('received'),
        'verified' => __('supplier.copy.verified'),
        'issued' => __('supplier.copy.issued'),
        'processing' => __('supplier.copy.processing'),
        'done' => __('supplier.copy.completed'),
    ];
@endphp

<section
    id="sec-document"
    aria-labelledby="sec-import-docs-title"
    @class(['tw:min-w-0', 'tw:grid tw:gap-4' => ! \App\Support\Ui\Surface::flush()])
>
    <x-ui.data-table
        id="sec-import-docs"
        density="compact"
        :title="$isPurchasing ? __('purchasing.copy.import_document_tracking') : __('supplier.copy.customs_documentation_progress')"
        :description="$isPurchasing
            ? ($poDocsReadOnly
                ? __('documents.sync.po_read_only_use_shipment')
                : __('purchasing.copy.status_tracking_for_4_mandatory_import_customs_documents_invoice_bill_of_lading_packing_list_and_for'))
            : __('supplier.copy.document_status_synchronized_with_your_shipments')"
        :description-id="($isPurchasing && $poDocsReadOnly) ? 'poDocsReadOnlyBanner' : null"
        :scroll-label="$isPurchasing ? __('purchasing.copy.import_document_tracking') : __('supplier.copy.customs_documentation_progress')"
    >
        <x-slot:toolbar>
            @if($isPurchasing && $usesShipmentWorkflow && ! $poDocsReadOnly)
                <x-ui.button type="button" variant="outline" size="sm" id="btnOpenBatchPoDocDialog">
                    <x-ui.icon name="layers" size="sm" class="tw:me-1" />
                    <span>{{ __('purchasing.copy.batch_update_po_docs') }}</span>
                </x-ui.button>
            @endif
            <span class="ui-status-chip ui-status-chip--{{ $docProgressTone }}" id="docProgressBadge" data-ui-tooltip="{{ $docProgress['description'] }}">
                {{ $docProgress['label'] }}
            </span>
        </x-slot:toolbar>

        <table class="ui-table ui-table--sm ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs">
            <thead>
                <tr>
                    <th scope="col">{{ __('purchasing.copy.document') }}</th>
                    <th scope="col">{{ __('purchasing.copy.status') }}</th>
                    <th scope="col">{{ __('documents.po_table.shipments_files') }}</th>
                    <th scope="col">{{ __('documents.po_table.updated') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('documents.po_table.col_actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($customsSummary as $summaryDocType => $summaryItem)
                    @php
                        $doc = $summaryItem['po_doc'] ?? new \App\Models\PoDocument([
                            'doc_type' => $summaryDocType,
                            'status' => \App\Models\PoDocument::STATUSES[0],
                        ]);
                        $docKey = $doc->exists ? $doc->id : 'type-'.$summaryDocType;
                        $effectiveStatus = $summaryItem['status'] ?? $doc->status;

                        if ($isPurchasing) {
                            $config = $purchasingDocConfig[$doc->doc_type] ?? [
                                'label' => $summaryItem['label'] ?? $doc->doc_type,
                                'icon' => $docIcons[$doc->doc_type] ?? 'file-text',
                                'statuses' => [],
                            ];
                            $docLabel = $config['label'];
                            $iconName = $config['icon'];
                            $statusLabel = $config['statuses'][$effectiveStatus] ?? \App\Support\StatusHelper::shipmentDocLabel($effectiveStatus);
                        } else {
                            $docLabel = $summaryItem['label'] ?? $doc->doc_type;
                            $iconName = $docIcons[$summaryDocType] ?? 'file-text';
                            $statusLabel = $supplierStatusLabels[$effectiveStatus] ?? \App\Support\StatusHelper::shipmentDocLabel($effectiveStatus);
                        }

                        $chipClasses = match ($effectiveStatus) {
                            'pending' => 'ui-status-chip--neutral',
                            'received', 'issued', 'processing' => 'ui-status-chip--info',
                            'verified', 'done' => 'ui-status-chip--success',
                            default => 'ui-status-chip--neutral',
                        };

                        $progressItem = $customsProgress['documents'][$summaryDocType] ?? null;
                        $activeShipmentCount = (int) ($progressItem['active_shipment_count'] ?? 0);
                        $receivedShipmentCount = (int) ($progressItem['received_count'] ?? 0);
                        $verifiedShipmentCount = (int) ($progressItem['verified_count'] ?? 0);
                        $evidenceGapCount = (int) ($progressItem['evidence_gap_count'] ?? 0);
                        $isWaitingForShipment = $usesShipmentWorkflow && $activeShipmentCount === 0;

                        $shipmentDocs = collect($summaryItem['shipment_documents'] ?? []);
                        $uploadedDocs = $shipmentDocs->filter(fn ($sd) => ! empty($sd['attachment']));
                        $firstLinkedShipment = $shipmentDocs->first()['shipment'] ?? $poShipments->first();
                    @endphp
                    <tr id="doc-row-{{ $docKey }}">
                        <td class="ui-col-data-name tw:whitespace-nowrap">
                            <span class="tw:inline-flex tw:items-center tw:gap-2">
                                <x-ui.icon :name="$iconName" size="sm" class="tw:text-on-surface-variant tw:shrink-0" />
                                <span class="tw:font-semibold tw:text-on-surface">{{ $docLabel }}</span>
                            </span>
                        </td>
                        <td>
                            <div class="tw:flex tw:flex-col tw:items-start tw:gap-1">
                                <span class="ui-status-chip {{ $chipClasses }} doc-status-badge" id="doc-badge-{{ $docKey }}" data-status="{{ $effectiveStatus }}">
                                    {{ $statusLabel }}
                                </span>
                                @if($isPurchasing)
                                    @if($usesShipmentWorkflow && $activeShipmentCount > 0)
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums" data-doc-shipment-counters="{{ $doc->doc_type }}">
                                            {{ __('documents.sync.received_counter', ['received' => $receivedShipmentCount, 'total' => $activeShipmentCount]) }}
                                            <span class="tw:text-on-surface-variant" aria-hidden="true">&middot;</span>
                                            {{ __('documents.sync.verified_counter', ['verified' => $verifiedShipmentCount, 'total' => $activeShipmentCount]) }}
                                        </span>
                                        @if($evidenceGapCount > 0)
                                            <span class="tw:text-ui-xs tw:text-warning" data-doc-evidence-gap="{{ $doc->doc_type }}">
                                                {{ __('documents.sync.evidence_gap_warning', ['count' => $evidenceGapCount]) }}
                                            </span>
                                        @endif
                                    @elseif($usesShipmentWorkflow)
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant" data-doc-waiting-shipment="{{ $doc->doc_type }}">
                                            {{ __('documents.sync.waiting_for_shipment') }}
                                        </span>
                                    @else
                                        <span class="tw:text-ui-xs tw:text-on-surface-variant">
                                            {{ __('documents.sync.legacy_manual_status') }}
                                        </span>
                                    @endif
                                @endif
                            </div>
                        </td>
                        <td>
                            @if($uploadedDocs->isNotEmpty())
                                <ul class="tw:list-none tw:ps-0 tw:m-0 tw:grid tw:gap-1">
                                    @foreach($uploadedDocs as $sDoc)
                                        <li class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-1.5 tw:gap-y-0.5 tw:min-w-0">
                                            <a href="{{ route($shipmentShowRoute, $sDoc['shipment']) }}"
                                               class="tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline tw:shrink-0"
                                               title="{{ __('common.final_review.open_shipment', ['number' => $sDoc['shipment_number']]) }}">
                                                {{ $sDoc['shipment_number'] }}
                                            </a>
                                            <span class="tw:text-on-surface-variant" aria-hidden="true">&middot;</span>
                                            <a href="{{ route('attachments.show', $sDoc['attachment']) }}"
                                               target="_blank"
                                               rel="noopener noreferrer"
                                               class="tw:inline-flex tw:items-center tw:gap-1 tw:text-on-surface tw:hover:text-primary tw:no-underline tw:hover:underline tw:min-w-0"
                                               data-ui-tooltip="{{ $sDoc['attachment']->file_name }}"
                                               data-ui-tooltip-when="overflow">
                                                <x-ui.icon name="file-text" size="xs" class="tw:text-primary tw:shrink-0" />
                                                <span class="tw:truncate" style="max-width: 16rem;" data-ui-tooltip-measure>{{ $sDoc['attachment']->file_name }}</span>
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <span class="tw:text-on-surface-variant">{{ __('documents.po_table.no_files') }}</span>
                            @endif
                        </td>
                        <td class="ui-tabular-nums tw:whitespace-nowrap tw:text-on-surface-variant" id="doc-date-{{ $docKey }}">
                            @if($effectiveStatus !== 'pending' && $doc->updated_at)
                                {{ $regionalFormatter->timestamp($doc->updated_at, 'datetime_comma') }}
                            @else
                                &mdash;
                            @endif
                        </td>
                        <td class="tw:text-end tw:whitespace-nowrap">
                            @if($isPurchasing)
                                @if($poDocsReadOnly)
                                    <x-ui.button :href="$firstLinkedShipment ? route('purchasing.shipments.show', $firstLinkedShipment) : route('purchasing.shipments.index')" variant="outline" size="sm">
                                        <x-ui.icon :name="$firstLinkedShipment ? 'external-link' : 'truck'" size="sm" class="tw:me-1" />
                                        <span>{{ __('documents.sync.open_shipment_to_update') }}</span>
                                    </x-ui.button>
                                @elseif($usesShipmentWorkflow)
                                    @if($isWaitingForShipment)
                                        <x-ui.button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            disabled
                                            aria-disabled="true"
                                            data-doc-type="{{ $doc->doc_type }}"
                                            :aria-label="__('purchasing.copy.update_status').' - '.$docLabel"
                                            :title="__('documents.sync.waiting_for_shipment')"
                                        >
                                            <x-ui.icon name="square-pen" size="sm" class="tw:me-1" />
                                            <span>{{ __('purchasing.copy.update_status') }}</span>
                                        </x-ui.button>
                                    @else
                                        <x-ui.button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            class="btn-open-shipment-doc-dialog"
                                            data-doc-id="{{ $docKey }}"
                                            data-doc-type="{{ $doc->doc_type }}"
                                            data-doc-label="{{ $docLabel }}"
                                            data-update-url="{{ route('purchasing.purchase-orders.documents.shipments.update', ['id' => $po, 'doc_type' => $doc->doc_type]) }}"
                                            :data-doc-statuses="json_encode($config['statuses'])"
                                            :aria-label="__('purchasing.copy.update_status').' - '.$docLabel"
                                            :title="__('purchasing.copy.update_status')"
                                        >
                                            <x-ui.icon name="square-pen" size="sm" class="tw:me-1" />
                                            <span>{{ __('purchasing.copy.update_status') }}</span>
                                        </x-ui.button>
                                    @endif
                                @elseif($doc->exists)
                                    {{-- Legacy endpoint updates an existing po_documents row by id. --}}
                                    <x-ui.button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        class="btn-update-doc"
                                        data-doc-id="{{ $docKey }}"
                                        data-doc-type="{{ $doc->doc_type }}"
                                        data-doc-label="{{ $docLabel }}"
                                        data-doc-status="{{ $effectiveStatus }}"
                                        data-doc-status-label="{{ $statusLabel }}"
                                        :data-doc-statuses="json_encode($config['statuses'])"
                                        :aria-label="__('purchasing.copy.update_status').' - '.$docLabel"
                                        :title="__('purchasing.copy.update_status')"
                                    >
                                        <x-ui.icon name="square-pen" size="sm" class="tw:me-1" />
                                        <span>{{ __('purchasing.copy.update_status') }}</span>
                                    </x-ui.button>
                                @else
                                    <span class="tw:text-on-surface-variant">&mdash;</span>
                                @endif
                            @elseif($firstLinkedShipment)
                                <x-ui.button :href="route($shipmentShowRoute, $firstLinkedShipment)" variant="outline" size="sm">
                                    <x-ui.icon name="external-link" size="sm" class="tw:me-1" />
                                    <span>{{ __('documents.sync.open_shipment_to_update') }}</span>
                                </x-ui.button>
                            @else
                                <span class="tw:text-on-surface-variant">&mdash;</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-ui.data-table>

    @if($showMtc)
        @include('shipments._po_mtc_list', [
            'po' => $po,
            'shipmentRoute' => $shipmentShowRoute,
            'shipmentsIndexRoute' => $shipmentsIndexRoute,
            'regionalFormatter' => $regionalFormatter,
        ])
    @endif
</section>
