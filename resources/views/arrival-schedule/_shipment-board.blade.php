@php
    $bucketUrl = static fn (string $key): string => route($portal.'.arrival-schedule.index', array_filter([
        ...$keptQuery,
        'tab' => 'shipment',
        'bucket' => $key === 'all_open' ? null : $key,
    ]));

    $tiles = [
        ['key' => 'all_open', 'label' => __('arrival_schedule.kpi.all_shipments'), 'icon' => 'layers', 'danger' => false],
    ];
    if ($viewer->isSupplier) {
        $tiles[] = ['key' => 'drafts', 'label' => __('arrival_schedule.board.drafts'), 'icon' => 'file-pen', 'danger' => false];
    }
    $tiles[] = ['key' => 'late', 'label' => __('arrival_schedule.board.late'), 'icon' => 'clock-alert', 'danger' => true];
    $tiles[] = ['key' => 'in_transit', 'label' => __('arrival_schedule.board.in_transit'), 'icon' => 'ship', 'danger' => false];
    $tiles[] = [
        'key' => 'arrived',
        'label' => __('arrival_schedule.board.arrived', ['days' => \App\Services\Procurement\ArrivalScheduleService::ARRIVED_WINDOW_DAYS]),
        'icon' => 'package-check',
        'danger' => false,
    ];
@endphp

@if(($counts['all_open'] ?? 0) === 0)
    <x-ui.empty-state icon="truck" :description="__($hasFilters ? 'arrival_schedule.empty.shipment_filtered' : 'arrival_schedule.empty.shipment')" />
@else
    <nav class="ui-arrival-kpis" aria-label="{{ __('arrival_schedule.kpi.filter_label') }}">
        @foreach($tiles as $tile)
            @php
                $isActive = $bucket === $tile['key'];
                $value = (int) ($counts[$tile['key']] ?? 0);
            @endphp
            <a
                href="{{ $bucketUrl($tile['key']) }}"
                data-arrival-bucket-link
                data-kpi-bucket="{{ $tile['key'] }}"
                @if($isActive) aria-current="true" @endif
                @class([
                    'ui-arrival-kpi ui-focus-ring',
                    'ui-arrival-kpi--danger' => $tile['danger'],
                    'is-active' => $isActive,
                ])
            >
                <span class="ui-arrival-kpi__head">
                    <x-ui.icon :name="$tile['icon']" size="xs" class="tw:shrink-0" aria-hidden="true" />
                    <span class="ui-arrival-kpi__label">{{ $tile['label'] }}</span>
                </span>
                <span class="ui-arrival-kpi__value ui-tabular-nums" data-kpi-count="{{ $tile['key'] }}">{{ $value }}</span>
            </a>
        @endforeach
    </nav>

    <x-ui.ag-grid
        id="arrivalScheduleShipmentGrid"
        drill-action="detail"
        variant="index"
        :table-key="$tableKey"
        :title="__('arrival_schedule.tabs.shipment')"
        :data-url="route($portal.'.arrival-schedule.shipment.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-extra-params="$gridExtraParams"
        :empty-description="__($hasFilters ? 'arrival_schedule.empty.shipment_filtered' : 'arrival_schedule.empty.shipment')"
        command-bar
    />
@endif
