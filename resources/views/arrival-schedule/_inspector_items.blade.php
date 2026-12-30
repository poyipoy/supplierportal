@php
    $groupDefs = [
        ['key' => 'arrived', 'label' => __('arrival_schedule.calendar.group_arrived')],
        ['key' => 'shipment_estimate', 'label' => __('arrival_schedule.calendar.group_shipment_estimates')],
        ['key' => 'po_estimate', 'label' => __('arrival_schedule.calendar.group_po_estimates')],
    ];
    $icons = [
        'po_estimate' => 'receipt',
        'po_arrival' => 'circle-check',
        'shipment_estimate' => 'ship',
        'shipment_arrival' => 'package-check',
    ];
    $hasAnyItem = ($initialDayCounts['total'] ?? 0) > 0;
@endphp

@if(! $hasAnyItem)
    <div class="ui-arrival-inspector__empty">
        <p class="ui-arrival-inspector__empty-text">{{ __('arrival_schedule.calendar.empty_day') }}</p>
        @if($nearestActiveDay)
            <x-ui.button
                type="button"
                variant="outline"
                size="sm"
                data-arrival-jump-day="{{ $nearestActiveDay }}"
            >
                <span>{{ __('arrival_schedule.calendar.jump_to_nearest', ['date' => $dayLabels[$nearestActiveDay]['short'] ?? $nearestActiveDay]) }}</span>
                <x-ui.icon name="arrow-right" size="xs" aria-hidden="true" />
            </x-ui.button>
        @endif
    </div>
@else
    @foreach($groupDefs as $group)
        @php $items = $initialDayGroups[$group['key']] ?? []; @endphp
        @if($items !== [])
            <section class="ui-arrival-inspector__group" data-inspector-group="{{ $group['key'] }}">
                <header class="ui-arrival-inspector__group-head">
                    <h4 class="ui-arrival-inspector__group-title">{{ $group['label'] }}</h4>
                    <span class="ui-arrival-inspector__group-count ui-tabular-nums">{{ count($items) }}</span>
                </header>
                <ul class="ui-arrival-inspector__list">
                    @foreach($items as $item)
                        <li
                            @class([
                                'ui-arrival-inspector__item',
                                'ui-arrival-inspector__item--'.$item['kind'],
                                'is-superseded' => (bool) $item['superseded'],
                            ])
                            data-inspector-entry="{{ $item['kind'] }}"
                        >
                            <div class="ui-arrival-inspector__item-top">
                                <span class="ui-arrival-inspector__kind ui-arrival-inspector__kind--{{ $item['kind'] }}">
                                    <x-ui.icon :name="$icons[$item['kind']] ?? 'calendar'" size="xs" aria-hidden="true" />
                                    <span>{{ __('arrival_schedule.calendar.'.$item['kind']) }}</span>
                                </span>
                                <a
                                    href="{{ $item['url'] }}"
                                    class="ui-arrival-inspector__number ui-focus-ring ui-tabular-nums"
                                    data-inspector-number="{{ $item['number'] }}"
                                >{{ $item['number'] }}</a>
                            </div>
                            @if($portal === 'purchasing' && $item['supplier'] !== null)
                                <p class="ui-arrival-inspector__supplier">{{ $item['supplier'] }}</p>
                            @endif
                            @if($item['superseded'])
                                <p class="ui-arrival-inspector__meta">
                                    <x-ui.icon name="info" size="xs" aria-hidden="true" />
                                    <span>{{ __('arrival_schedule.calendar.superseded') }}</span>
                                </p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endforeach
@endif
