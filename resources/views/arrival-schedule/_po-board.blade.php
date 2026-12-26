@php
    $bucketUrl = static fn (string $key): string => route($portal.'.arrival-schedule.index', array_filter([
        ...$keptQuery,
        'tab' => 'po',
        'bucket' => $key === 'all_open' ? null : $key,
    ]));
    $completedListUrl = $search !== '' ? null : route($portal.'.purchase-orders.index', array_filter([
        'status' => 'completed',
        'supplier_id' => $supplierFilter?->hash,
    ]));

    $tiles = [
        ['key' => 'all_open', 'label' => __('arrival_schedule.kpi.all_open'), 'icon' => 'layers', 'danger' => false],
        ['key' => 'overdue', 'label' => \App\Enums\PurchaseOrderStatus::OVERDUE->label(), 'icon' => \App\Enums\PurchaseOrderStatus::OVERDUE->icon(), 'danger' => true],
        ['key' => 'due_7_days', 'label' => __('arrival_schedule.kpi.due_7_days'), 'icon' => 'clock', 'danger' => false],
        ['key' => 'active', 'label' => \App\Enums\PurchaseOrderStatus::ACTIVE->label(), 'icon' => \App\Enums\PurchaseOrderStatus::ACTIVE->icon(), 'danger' => false],
        ['key' => 'waiting_qc', 'label' => \App\Enums\PurchaseOrderStatus::WAITING_QC->label(), 'icon' => \App\Enums\PurchaseOrderStatus::WAITING_QC->icon(), 'danger' => false],
        ['key' => 'claim_needed', 'label' => \App\Enums\PurchaseOrderStatus::CLAIM_NEEDED->label(), 'icon' => \App\Enums\PurchaseOrderStatus::CLAIM_NEEDED->icon(), 'danger' => false],
    ];
    $totalVisible = ($counts['all_open'] ?? 0) + $completed;
@endphp

@if($totalVisible === 0)
    <x-ui.empty-state icon="receipt" :description="__($hasFilters ? 'arrival_schedule.empty.po_filtered' : 'arrival_schedule.empty.po')" />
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
        id="arrivalSchedulePoGrid"
        drill-action="detail"
        variant="index"
        :table-key="$tableKey"
        :title="__('arrival_schedule.tabs.po')"
        :data-url="route($portal.'.arrival-schedule.po.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-extra-params="$gridExtraParams"
        :empty-description="__($hasFilters ? 'arrival_schedule.empty.po_filtered' : 'arrival_schedule.empty.po')"
        command-bar
    />

    <p class="ui-arrival__completed" data-completed-total="{{ $completed }}">
        <x-ui.icon name="circle-check" size="sm" aria-hidden="true" />
        <span>{{ __('arrival_schedule.board.completed', ['count' => $completed]) }}</span>
        @if($completed > 0 && $completedListUrl)
            <a href="{{ $completedListUrl }}" class="ui-arrival__link ui-focus-ring">{{ __('arrival_schedule.board.open_completed') }}</a>
        @endif
    </p>
@endif
