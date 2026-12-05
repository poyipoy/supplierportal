{{-- Mission 05 (Q6B): MTC per shipment on the Purchasing PO page (read only). --}}
@php($mtcShipments = $po->shipments()->filter(fn ($shipment) => $shipment->mtcAttachments->isNotEmpty()))
@if(\App\Support\Procurement\ProcurementFeatures::shipmentMtcEnabled() || $mtcShipments->isNotEmpty())
    <x-ui.card :title="__('shipments.mtc.purchasing_title')" id="sec-mtc" class="tw:scroll-mt-24" data-po-mtc>
        @forelse($mtcShipments as $shipment)
            <div class="tw:py-2 @if(! $loop->first) tw:border-t tw:border-outline-variant @endif">
                <a href="{{ route('purchasing.shipments.show', $shipment) }}" class="tw:text-ui-xs tw:font-semibold tw:text-primary tw:no-underline">{{ $shipment->shipment_number }}</a>
                <ul class="tw:list-none tw:ps-0 tw:m-0 tw:mt-1 tw:grid tw:gap-1 tw:text-ui-xs">
                    @foreach($shipment->mtcAttachments as $file)
                        <li>
                            <a href="{{ route('attachments.show', $file) }}" target="_blank" rel="noopener" class="tw:inline-flex tw:items-center tw:gap-1 tw:no-underline tw:max-w-full tw:min-w-0" data-ui-tooltip="{{ $file->file_name }}" data-ui-tooltip-when="overflow">
                                <x-ui.icon name="file-text" size="sm" class="tw:shrink-0" />
                                <span class="tw:truncate" data-ui-tooltip-measure>{{ $file->file_name }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @empty
            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('shipments.mtc.none') }}</p>
        @endforelse
    </x-ui.card>
@endif
