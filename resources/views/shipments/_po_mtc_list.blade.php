{{-- MTC attachments per shipment for a PO (read-only table inside Import Documents tab). --}}
@php
    $regionalFormatter = $regionalFormatter ?? app(\App\Services\RegionalDisplayFormatter::class);
    $shipmentRoute = $shipmentRoute ?? 'purchasing.shipments.show';
    $shipmentsIndexRoute = $shipmentsIndexRoute ?? 'purchasing.shipments.index';

    $poShipments = $po->shipments();
    $mtcShipments = $poShipments->filter(fn ($shipment) => $shipment->mtcAttachments->isNotEmpty());
    $mtcRows = $mtcShipments->flatMap(
        fn ($shipment) => $shipment->mtcAttachments->map(fn ($file) => ['shipment' => $shipment, 'file' => $file])
    )->values();

    $firstLinkedShipment = $poShipments->first();
    $manageShipmentUrl = $firstLinkedShipment
        ? route($shipmentRoute, $firstLinkedShipment)
        : route($shipmentsIndexRoute);
@endphp

@if(\App\Support\Procurement\ProcurementFeatures::shipmentMtcEnabled() || $mtcRows->isNotEmpty())
    <x-ui.data-table
        id="sec-mtc"
        data-po-mtc
        density="compact"
        :title="__('shipments.mtc.section_title')"
        :description="__('documents.po_table.mtc_manage_hint')"
        :scroll-label="__('shipments.mtc.section_title')"
        class="tw:scroll-mt-24"
    >
        <x-slot:toolbar>
            <span class="ui-status-chip ui-status-chip--neutral ui-tabular-nums">{{ $mtcRows->count() }}</span>
        </x-slot:toolbar>

        <table class="ui-table ui-table--sm ui-table--hover tw:align-middle tw:m-0 tw:text-ui-xs">
            <thead>
                <tr>
                    <th scope="col">{{ __('shipments.record.tab_shipment') }}</th>
                    <th scope="col">{{ __('shipments.mtc.file') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('shipments.mtc.size') }}</th>
                    <th scope="col">{{ __('shipments.mtc.uploaded_by') }}</th>
                    <th scope="col">{{ __('shipments.mtc.uploaded_at') }}</th>
                    <th scope="col">{{ __('shipments.mtc.inspection') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($mtcRows as $row)
                    @php
                        $shipment = $row['shipment'];
                        $file = $row['file'];
                        $validated = $file->fileInspection?->status === \App\Models\FileInspection::STATUS_VALIDATED;
                        $bytes = $file->fileInspection?->file_size;
                    @endphp
                    <tr>
                        <td class="ui-tabular-nums tw:whitespace-nowrap">
                            <a href="{{ route($shipmentRoute, $shipment) }}"
                               class="tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline"
                               title="{{ __('common.final_review.open_shipment', ['number' => $shipment->shipment_number]) }}">
                                {{ $shipment->shipment_number }}
                            </a>
                        </td>
                        <td class="ui-col-data-name">
                            <a href="{{ route('attachments.show', $file) }}"
                               target="_blank"
                               rel="noopener noreferrer"
                               class="tw:text-primary tw:no-underline tw:hover:underline tw:inline-flex tw:items-center tw:gap-1.5 tw:font-semibold tw:min-w-0"
                               data-ui-tooltip="{{ $file->file_name }}"
                               data-ui-tooltip-when="overflow">
                                <x-ui.icon name="file-text" size="xs" class="tw:shrink-0" />
                                <span class="tw:truncate" style="max-width: 16rem;" data-ui-tooltip-measure>{{ $file->file_name }}</span>
                            </a>
                        </td>
                        <td class="tw:text-end ui-tabular-nums tw:whitespace-nowrap">
                            {{ $bytes === null ? '—' : $regionalFormatter->number((string) max(1, (int) round($bytes / 1024)), 'plain').' KB' }}
                        </td>
                        <td class="ui-col-data-name">{{ $file->uploader?->name ?? '—' }}</td>
                        <td class="ui-tabular-nums tw:whitespace-nowrap">@bizdt($file->created_at)</td>
                        <td class="tw:whitespace-nowrap">
                            <x-ui.status-chip :tone="$validated ? 'success' : 'warning'" size="sm">
                                {{ $validated ? __('shipments.mtc.validated') : __('shipments.mtc.not_validated') }}
                            </x-ui.status-chip>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="tw:py-3.5 tw:text-on-surface-variant">
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
                                <span>{{ __('shipments.mtc.none') }}</span>
                                @if($firstLinkedShipment)
                                    <x-ui.button :href="$manageShipmentUrl" variant="outline" size="sm">
                                        <x-ui.icon name="external-link" size="xs" class="tw:me-1" />
                                        <span>{{ __('documents.sync.open_shipment_to_update') }}</span>
                                    </x-ui.button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </x-ui.data-table>
@endif
