@php
    $record = $entry['record'];
    $kind = (string) $entry['kind'];
    $isShipment = str_starts_with($kind, 'shipment_');
    $number = $isShipment ? $record->shipment_number : $record->po_number;
    $kindLabel = __('arrival_schedule.calendar.'.$kind);
    $supplierName = $portal === 'purchasing'
        ? ($record->supplier?->supplier?->company_name ?: ($record->supplier?->name ?: '-'))
        : null;
    $icons = [
        'po_estimate' => 'receipt',
        'po_arrival' => 'circle-check',
        'shipment_estimate' => 'ship',
        'shipment_arrival' => 'package-check',
    ];
    $tooltipParts = [$kindLabel, $number];
    if ($supplierName !== null) {
        $tooltipParts[] = $supplierName;
    }
    if ($entry['superseded']) {
        $tooltipParts[] = __('arrival_schedule.calendar.superseded');
    }
    $tooltip = implode(' · ', $tooltipParts);
@endphp
<li
    @class([
        'ui-arrival-chip',
        'ui-arrival-chip--'.$kind,
        'is-superseded' => (bool) $entry['superseded'],
    ])
    data-entry="{{ $kind }}"
>
    <x-ui.icon :name="$icons[$kind] ?? 'calendar'" size="xs" class="ui-arrival-chip__icon" aria-hidden="true" />
    <a
        href="{{ route($portal.($isShipment ? '.shipments.show' : '.purchase-orders.show'), $record) }}"
        class="ui-arrival-chip__link ui-focus-ring ui-tabular-nums"
        data-number="{{ $number }}"
        data-ui-tooltip="{{ $tooltip }}"
    ><span class="tw:sr-only">{{ $kindLabel }}: </span>{{ $number }}@if($entry['superseded'])<span class="tw:sr-only"> ({{ __('arrival_schedule.calendar.superseded') }})</span>@endif</a>
</li>
