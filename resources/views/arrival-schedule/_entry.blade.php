@php
    $record = $entry['record'];
    $isShipment = str_starts_with($entry['kind'], 'shipment_');
    $number = $isShipment ? $record->shipment_number : $record->po_number;
    $icons = ['po_estimate' => 'receipt', 'po_arrival' => 'circle-check', 'shipment_estimate' => 'ship', 'shipment_arrival' => 'package-check'];
@endphp
<li class="ui-arrival-entry" data-entry="{{ $entry['kind'] }}">
    <span class="ui-arrival-entry__kind">
        <x-ui.icon :name="$icons[$entry['kind']]" size="sm" />
        <span>{{ __('arrival_schedule.calendar.'.$entry['kind']) }}</span>
    </span>
    <a href="{{ route($portal.($isShipment ? '.shipments.show' : '.purchase-orders.show'), $record) }}" class="ui-arrival-card__number ui-focus-ring ui-tabular-nums" data-number="{{ $number }}">{{ $number }}</a>
    @if($portal === 'purchasing')
        <span class="ui-arrival-card__supplier">{{ $record->supplier?->supplier?->company_name ?: ($record->supplier?->name ?: '-') }}</span>
    @endif
    @if($entry['superseded'])
        <span class="ui-arrival-card__meta">{{ __('arrival_schedule.calendar.superseded') }}</span>
    @endif
</li>
