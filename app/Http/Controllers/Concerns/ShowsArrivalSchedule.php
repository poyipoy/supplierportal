<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\PurchaseOrderStatus;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\Procurement\ArrivalScheduleService;
use App\Services\Procurement\ArrivalScheduleViewer;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use App\Support\ServerTabsResponse;
use App\Support\StatusHelper;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The arrival schedule page and server-mode grid feeds of both Import portals; each controller only decides who is looking. */
trait ShowsArrivalSchedule
{
    private const TABS = ['po', 'shipment', 'calendar'];

    private const MONTHS_BACK = 24;

    private const MONTHS_AHEAD = 12;

    private function authorizeArrivalSchedule(Request $request, ArrivalScheduleViewer $viewer): string
    {
        $portal = $viewer->isSupplier ? 'supplier' : 'purchasing';
        // This page repeats both lists, so losing the menu of either one closes it too.
        foreach (['purchase-orders', 'shipments'] as $list) {
            abort_unless(
                app(MenuAccessService::class)->canAccessRoute($request->user(), "{$portal}.{$list}.index"),
                403,
                __('menu_access.errors.route_forbidden'),
            );
        }

        return $portal;
    }

    private function arrivalSchedule(
        Request $request,
        ArrivalScheduleViewer $viewer,
        ArrivalScheduleService $schedule,
        RegionalDisplayFormatter $formatter,
        ?User $supplierFilter = null,
    ) {
        $portal = $this->authorizeArrivalSchedule($request, $viewer);

        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'po';
        $search = $this->sanitizeArrivalSearch($request->query('search'));
        $today = BusinessTime::today();
        $month = $this->arrivalMonth($request->query('month'), $today);
        $hasFilters = $search !== '' || $supplierFilter !== null;
        $keptQuery = array_filter([
            'supplier' => $supplierFilter?->hash,
            'search' => $search,
            'month' => $month->isSameMonth($today) ? null : $month->format('Y-m'),
        ], fn (?string $value) => $value !== null && $value !== '');

        $pageSize = (int) (app(UserPreferenceService::class)->for($request->user())['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $resetUrl = route($portal.'.arrival-schedule.index', array_filter([
            'tab' => $tab,
            'month' => $keptQuery['month'] ?? null,
        ]));

        $tabPayload = match ($tab) {
            'shipment' => $this->shipmentTabData($request, $viewer, $portal, $schedule, $search, $today, $supplierFilter, $pageSize),
            'calendar' => $this->calendarTabData($request, $viewer, $portal, $schedule, $search, $month, $today, $hasFilters),
            default => $this->purchaseOrderTabData($request, $viewer, $portal, $schedule, $search, $today, $supplierFilter, $pageSize),
        };

        $viewData = [
            'portal' => $portal,
            'viewer' => $viewer,
            'tab' => $tab,
            'search' => $search,
            'today' => $today,
            'month' => $month,
            'firstMonth' => $today->startOfMonth()->subMonthsNoOverflow(self::MONTHS_BACK),
            'lastMonth' => $today->startOfMonth()->addMonthsNoOverflow(self::MONTHS_AHEAD),
            'supplierFilter' => $supplierFilter,
            'regionalFormatter' => $formatter,
            'hasFilters' => $hasFilters,
            'resetUrl' => $resetUrl,
            'keptQuery' => $keptQuery,
            ...$tabPayload,
        ];

        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('arrival-schedule._content', $viewData)->render(),
                $tab,
                $request,
                [
                    'nav' => view('arrival-schedule._nav', $viewData)->render(),
                    'hasFilters' => $hasFilters,
                    'resetUrl' => $resetUrl,
                    'month' => $month->format('Y-m'),
                ],
            )->header('Cache-Control', 'private, no-store');
        }

        return view('arrival-schedule.index', $viewData);
    }

    private function arrivalPurchaseOrderGridData(
        Request $request,
        ArrivalScheduleViewer $viewer,
        ArrivalScheduleService $schedule,
        RegionalDisplayFormatter $formatter,
    ): GridResponse {
        $portal = $this->authorizeArrivalSchedule($request, $viewer);
        $search = $this->sanitizeArrivalSearch($request->query('arrival_search'));
        $bucket = in_array($request->query('bucket'), ArrivalScheduleService::PO_BUCKETS, true)
            ? (string) $request->query('bucket')
            : 'all_open';
        $today = BusinessTime::today();

        $page = GridQueryApplier::apply(
            query: $schedule->purchaseOrderGridQuery($viewer, $search, $bucket, $today),
            request: GridRequest::fromHttpRequest($request),
            columns: $this->poGridColumnMap($viewer, $schedule, $today),
            defaultOrder: static function (Builder $query) use ($schedule, $bucket): void {
                $schedule->applyDefaultGridOrder($query, $bucket, 'purchase_orders.estimated_arrival', 'purchase_orders.actual_arrival');
            },
            tieBreaker: static function (Builder $query): void {
                $query->orderBy('purchase_orders.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: fn (PurchaseOrder $order): array => $this->mapPurchaseOrderRow($order, $request, $portal, $viewer, $schedule, $formatter, $today),
        );
    }

    private function arrivalShipmentGridData(
        Request $request,
        ArrivalScheduleViewer $viewer,
        ArrivalScheduleService $schedule,
        RegionalDisplayFormatter $formatter,
    ): GridResponse {
        $portal = $this->authorizeArrivalSchedule($request, $viewer);
        $search = $this->sanitizeArrivalSearch($request->query('arrival_search'));
        $allowedBuckets = $viewer->isSupplier
            ? ArrivalScheduleService::SHIPMENT_BUCKETS_SUPPLIER
            : ArrivalScheduleService::SHIPMENT_BUCKETS_PURCHASING;
        $bucket = in_array($request->query('bucket'), $allowedBuckets, true)
            ? (string) $request->query('bucket')
            : 'all_open';
        $today = BusinessTime::today();

        $page = GridQueryApplier::apply(
            query: $schedule->shipmentGridQuery($viewer, $search, $bucket, $today),
            request: GridRequest::fromHttpRequest($request),
            columns: $this->shipmentGridColumnMap($viewer, $schedule, $today),
            defaultOrder: static function (Builder $query) use ($schedule, $bucket): void {
                $schedule->applyDefaultGridOrder($query, $bucket, 'shipments.estimated_arrival_date', 'shipments.actual_arrival_date');
            },
            tieBreaker: static function (Builder $query): void {
                $query->orderBy('shipments.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: fn (Shipment $shipment): array => $this->mapShipmentRow($shipment, $request, $portal, $viewer, $schedule, $formatter, $today),
        );
    }

    /** @return array<string, mixed> */
    private function purchaseOrderTabData(
        Request $request,
        ArrivalScheduleViewer $viewer,
        string $portal,
        ArrivalScheduleService $schedule,
        string $search,
        CarbonImmutable $today,
        ?User $supplierFilter,
        int $pageSize,
    ): array {
        $bucket = in_array($request->query('bucket'), ArrivalScheduleService::PO_BUCKETS, true)
            ? (string) $request->query('bucket')
            : 'all_open';
        $summary = $schedule->purchaseOrderSummary($viewer, $search, $today);
        $tableKey = $portal.'.arrival_schedule.purchase_orders';

        return [
            'bucket' => $bucket,
            'counts' => $summary['counts'],
            'completed' => $summary['completed'],
            'pageSize' => $pageSize,
            'tableKey' => $tableKey,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
            'gridColumns' => $this->poGridColumnDefinitions($viewer),
            'gridExtraParams' => array_filter([
                'bucket' => $bucket,
                'arrival_search' => $search !== '' ? $search : null,
                'supplier' => $supplierFilter?->hash,
            ], static fn (?string $value): bool => $value !== null && $value !== ''),
        ];
    }

    /** @return array<string, mixed> */
    private function shipmentTabData(
        Request $request,
        ArrivalScheduleViewer $viewer,
        string $portal,
        ArrivalScheduleService $schedule,
        string $search,
        CarbonImmutable $today,
        ?User $supplierFilter,
        int $pageSize,
    ): array {
        $allowedBuckets = $viewer->isSupplier
            ? ArrivalScheduleService::SHIPMENT_BUCKETS_SUPPLIER
            : ArrivalScheduleService::SHIPMENT_BUCKETS_PURCHASING;
        $bucket = in_array($request->query('bucket'), $allowedBuckets, true)
            ? (string) $request->query('bucket')
            : 'all_open';
        $counts = $schedule->shipmentSummary($viewer, $search, $today);
        $tableKey = $portal.'.arrival_schedule.shipments';

        return [
            'bucket' => $bucket,
            'counts' => $counts,
            'pageSize' => $pageSize,
            'tableKey' => $tableKey,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
            'gridColumns' => $this->shipmentGridColumnDefinitions($viewer),
            'gridExtraParams' => array_filter([
                'bucket' => $bucket,
                'arrival_search' => $search !== '' ? $search : null,
                'supplier' => $supplierFilter?->hash,
            ], static fn (?string $value): bool => $value !== null && $value !== ''),
        ];
    }

    /**
     * Prepare SSR calendar view data plus a compact, price-free JSON payload for instant client-side
     * day inspection and type/superseded filtering without extra database queries.
     *
     * @return array<string, mixed>
     */
    private function calendarTabData(
        Request $request,
        ArrivalScheduleViewer $viewer,
        string $portal,
        ArrivalScheduleService $schedule,
        string $search,
        CarbonImmutable $month,
        CarbonImmutable $today,
        bool $hasFilters,
    ): array {
        $calendar = $schedule->calendar($viewer, $search, $month);
        $days = $calendar['days'];
        $holidays = $calendar['holidays'];
        $locale = app()->getLocale();
        $monthName = $month->locale($locale)->isoFormat('MMMM YYYY');
        $todayIso = $today->toDateString();

        $monthCounts = [
            'total' => 0,
            'shipments' => 0,
            'pos' => 0,
            'superseded' => 0,
            'arrived' => 0,
            'estimated' => 0,
        ];

        $payloadDays = [];
        foreach ($days as $dateKey => $dayEntries) {
            $mapped = [];
            foreach ($dayEntries as $entry) {
                $record = $entry['record'];
                $kind = (string) $entry['kind'];
                $isShipment = str_starts_with($kind, 'shipment_');
                $isArrived = str_ends_with($kind, '_arrival');
                $superseded = (bool) $entry['superseded'];

                $monthCounts['total']++;
                if ($isShipment) {
                    $monthCounts['shipments']++;
                } else {
                    $monthCounts['pos']++;
                }
                if ($isArrived) {
                    $monthCounts['arrived']++;
                } else {
                    $monthCounts['estimated']++;
                }
                if ($superseded) {
                    $monthCounts['superseded']++;
                }

                $mapped[] = [
                    'kind' => $kind,
                    'category' => $isShipment ? 'shipment' : 'po',
                    'stage' => $isArrived ? 'arrived' : 'estimated',
                    'number' => $isShipment ? (string) $record->shipment_number : (string) $record->po_number,
                    'url' => PortalPath::routePath($portal.($isShipment ? '.shipments.show' : '.purchase-orders.show'), $record, $request),
                    'supplier' => $viewer->isSupplier
                        ? null
                        : ($record->supplier?->supplier?->company_name ?: ($record->supplier?->name ?: '-')),
                    'superseded' => $superseded,
                ];
            }
            $payloadDays[$dateKey] = $mapped;
        }

        $payloadHolidays = [];
        foreach ($holidays as $dateKey => $dayHolidays) {
            $payloadHolidays[$dateKey] = $dayHolidays->map(static fn ($holiday): array => [
                'name' => (string) $holiday->name,
                'isClosed' => (bool) $holiday->is_closed,
                'label' => __($holiday->is_closed ? 'arrival_schedule.calendar.closed' : 'arrival_schedule.calendar.holiday', ['name' => $holiday->name]),
            ])->values()->all();
        }

        $dayLabels = [];
        $monthStart = $month->startOfMonth();
        for ($dayOffset = 0; $dayOffset < $month->daysInMonth; $dayOffset++) {
            $date = $monthStart->addDays($dayOffset);
            $iso = $date->toDateString();
            $dayLabels[$iso] = [
                'long' => $date->locale($locale)->isoFormat('dddd, D MMMM YYYY'),
                'short' => $date->locale($locale)->isoFormat('D MMM'),
            ];
        }

        $activeDays = array_keys($payloadDays);
        if ($month->isSameMonth($today)) {
            $initialSelectedDay = $todayIso;
        } elseif ($activeDays !== []) {
            $initialSelectedDay = $activeDays[0];
        } else {
            $initialSelectedDay = $monthStart->toDateString();
        }

        $initialEntries = $payloadDays[$initialSelectedDay] ?? [];
        $initialGroups = [
            'arrived' => [],
            'shipment_estimate' => [],
            'po_estimate' => [],
        ];
        $initialCounts = ['total' => count($initialEntries), 'shipments' => 0, 'pos' => 0];
        foreach ($initialEntries as $item) {
            if ($item['category'] === 'shipment') {
                $initialCounts['shipments']++;
            } else {
                $initialCounts['pos']++;
            }
            if ($item['stage'] === 'arrived') {
                $initialGroups['arrived'][] = $item;
            } elseif ($item['kind'] === 'shipment_estimate') {
                $initialGroups['shipment_estimate'][] = $item;
            } else {
                $initialGroups['po_estimate'][] = $item;
            }
        }

        $nearestActiveDay = null;
        if ($initialEntries === [] && $activeDays !== []) {
            foreach ($activeDays as $candidate) {
                if ($candidate >= $initialSelectedDay) {
                    $nearestActiveDay = $candidate;
                    break;
                }
            }
            $nearestActiveDay ??= $activeDays[count($activeDays) - 1];
        }

        $prevActiveDay = null;
        $nextActiveDay = null;
        foreach ($activeDays as $candidate) {
            if ($candidate < $initialSelectedDay) {
                $prevActiveDay = $candidate;
            } elseif ($candidate > $initialSelectedDay && $nextActiveDay === null) {
                $nextActiveDay = $candidate;
            }
        }

        $calendarPayload = [
            'portal' => $portal,
            'isSupplier' => $viewer->isSupplier,
            'month' => $month->format('Y-m'),
            'monthName' => $monthName,
            'today' => $todayIso,
            'initialSelectedDay' => $initialSelectedDay,
            'hasFilters' => $hasFilters,
            'days' => $payloadDays,
            'holidays' => $payloadHolidays,
            'dayLabels' => $dayLabels,
            'i18n' => [
                'today' => __('arrival_schedule.calendar.today'),
                'po_estimate' => __('arrival_schedule.calendar.po_estimate'),
                'po_arrival' => __('arrival_schedule.calendar.po_arrival'),
                'shipment_estimate' => __('arrival_schedule.calendar.shipment_estimate'),
                'shipment_arrival' => __('arrival_schedule.calendar.shipment_arrival'),
                'superseded' => __('arrival_schedule.calendar.superseded'),
                'month_summary' => __('arrival_schedule.calendar.month_summary'),
                'month_summary_empty' => __('arrival_schedule.calendar.month_summary_empty'),
                'more_chip' => __('arrival_schedule.calendar.more_chip'),
                'more_aria' => __('arrival_schedule.calendar.more_aria'),
                'select_day_aria' => __('arrival_schedule.calendar.select_day_aria'),
                'select_day_empty_aria' => __('arrival_schedule.calendar.select_day_empty_aria'),
                'day_breakdown' => __('arrival_schedule.calendar.day_breakdown'),
                'day_total_zero' => __('arrival_schedule.calendar.day_total_zero'),
                'day_total_one' => __('arrival_schedule.calendar.day_total_one'),
                'day_total_other' => __('arrival_schedule.calendar.day_total_other'),
                'filtered_hidden' => __('arrival_schedule.calendar.filtered_hidden'),
                'show_all_day' => __('arrival_schedule.calendar.show_all_day'),
                'clear_search' => __('arrival_schedule.calendar.clear_search'),
                'group_arrived' => __('arrival_schedule.calendar.group_arrived'),
                'group_shipment_estimates' => __('arrival_schedule.calendar.group_shipment_estimates'),
                'group_po_estimates' => __('arrival_schedule.calendar.group_po_estimates'),
                'empty_day' => __('arrival_schedule.calendar.empty_day'),
                'empty_day_filtered' => __('arrival_schedule.calendar.empty_day_filtered'),
                'empty_day_search' => __('arrival_schedule.calendar.empty_day_search'),
                'jump_to_nearest' => __('arrival_schedule.calendar.jump_to_nearest'),
                'resize_announced' => __('arrival_schedule.calendar.resize_announced'),
                'resize_reset' => __('arrival_schedule.calendar.resize_reset'),
                'day_selected_announced' => __('arrival_schedule.calendar.day_selected_announced'),
                'filter_announced' => __('arrival_schedule.calendar.filter_announced'),
                'without_estimate_status' => __('arrival_schedule.calendar.without_estimate_status'),
            ],
        ];

        return [
            ...$calendar,
            'monthCounts' => $monthCounts,
            'dayLabels' => $dayLabels,
            'initialSelectedDay' => $initialSelectedDay,
            'initialDayGroups' => $initialGroups,
            'initialDayCounts' => $initialCounts,
            'nearestActiveDay' => $nearestActiveDay,
            'prevActiveDay' => $prevActiveDay,
            'nextActiveDay' => $nextActiveDay,
            'calendarPayload' => $calendarPayload,
        ];
    }

    /** @return array<string, mixed> */
    private function mapPurchaseOrderRow(
        PurchaseOrder $order,
        Request $request,
        string $portal,
        ArrivalScheduleViewer $viewer,
        ArrivalScheduleService $schedule,
        RegionalDisplayFormatter $formatter,
        CarbonImmutable $today,
    ): array {
        $detailUrl = PortalPath::routePath($portal.'.purchase-orders.show', $order, $request);
        $effectiveStatus = $order->is_overdue ? 'overdue' : (string) $order->status;
        $timed = in_array($effectiveStatus, ['active', 'overdue'], true) && $order->actual_arrival === null;
        $count = (int) ($order->awards_count ?? 0);

        $cells = [
            'due_days' => $schedule->dueDaysCell($order->estimated_arrival, $timed, $today),
            'po_number' => GridCells::link($order->po_number, $detailUrl),
        ];
        if (! $viewer->isSupplier) {
            $supplierName = $order->supplier?->supplier?->company_name ?: ($order->supplier?->name ?: null);
            $cells['supplier_name'] = GridCells::text($supplierName);
        }
        $cells['estimated_arrival'] = GridCells::date(
            $order->estimated_arrival,
            formatted: $order->estimated_arrival ? $formatter->date($order->estimated_arrival) : null,
        );
        $cells['actual_arrival'] = GridCells::date(
            $order->actual_arrival,
            formatted: $order->actual_arrival ? $formatter->date($order->actual_arrival) : null,
        );
        $cells['awards_count'] = GridCells::number(
            raw: $count,
            formatted: trans_choice('arrival_schedule.card.lines', $count, ['count' => $count]),
            maxDecimals: 0,
        );
        $cells['status'] = GridCells::status(
            raw: $effectiveStatus,
            label: StatusHelper::poLabel($effectiveStatus),
            tone: StatusHelper::poTone($effectiveStatus),
            icon: PurchaseOrderStatus::tryFrom($effectiveStatus)?->icon(),
        );

        return GridResponse::row(
            id: $order->getRouteKey(),
            cells: $cells,
            actions: [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.view'),
                    url: $detailUrl,
                    method: 'GET',
                    primary: true,
                    icon: 'eye',
                ),
            ],
            mmtRef: $order->po_number,
        );
    }

    /** @return array<string, mixed> */
    private function mapShipmentRow(
        Shipment $shipment,
        Request $request,
        string $portal,
        ArrivalScheduleViewer $viewer,
        ArrivalScheduleService $schedule,
        RegionalDisplayFormatter $formatter,
        CarbonImmutable $today,
    ): array {
        $detailUrl = PortalPath::routePath($portal.'.shipments.show', $shipment, $request);
        $timed = $shipment->status === Shipment::STATUS_SUBMITTED;
        $count = (int) ($shipment->items_count ?? 0);

        $cells = [
            'due_days' => $schedule->dueDaysCell($shipment->estimated_arrival_date, $timed, $today),
            'shipment_number' => GridCells::link($shipment->shipment_number, $detailUrl),
        ];
        if (! $viewer->isSupplier) {
            $supplierName = $shipment->supplier?->supplier?->company_name ?: ($shipment->supplier?->name ?: null);
            $cells['supplier_name'] = GridCells::text($supplierName);
        }
        $cells['estimated_arrival_date'] = GridCells::date(
            $shipment->estimated_arrival_date,
            formatted: $shipment->estimated_arrival_date ? $formatter->date($shipment->estimated_arrival_date) : null,
        );
        $cells['actual_arrival_date'] = GridCells::date(
            $shipment->actual_arrival_date,
            formatted: $shipment->actual_arrival_date ? $formatter->date($shipment->actual_arrival_date) : null,
        );
        $cells['items_count'] = GridCells::number(
            raw: $count,
            formatted: trans_choice('arrival_schedule.card.lines', $count, ['count' => $count]),
            maxDecimals: 0,
        );
        $cells['status'] = GridCells::status(
            raw: (string) $shipment->status,
            label: StatusHelper::shipmentLabel((string) $shipment->status),
            tone: StatusHelper::shipmentTone((string) $shipment->status),
        );

        return GridResponse::row(
            id: $shipment->getRouteKey(),
            cells: $cells,
            actions: [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.view'),
                    url: $detailUrl,
                    method: 'GET',
                    primary: true,
                    icon: 'eye',
                ),
            ],
            mmtRef: $shipment->shipment_number,
        );
    }

    /** @return list<array<string, mixed>> */
    private function poGridColumnDefinitions(ArrivalScheduleViewer $viewer): array
    {
        $statusOptions = array_map(
            static fn (string $value): array => ['value' => $value, 'label' => StatusHelper::poLabel($value)],
            ['active', 'overdue', 'waiting_qc', 'claim_needed'],
        );

        $columns = [
            [
                'field' => 'due_days',
                'headerName' => __('arrival_schedule.columns.due_days'),
                'type' => 'status',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'sortable' => true,
                'filter' => 'number',
                'width' => 155,
                'minWidth' => 130,
            ],
            [
                'field' => 'po_number',
                'headerName' => __('arrival_schedule.columns.po_number'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 170,
                'minWidth' => 145,
            ],
        ];

        if (! $viewer->isSupplier) {
            $columns[] = [
                'field' => 'supplier_name',
                'headerName' => __('arrival_schedule.columns.supplier'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.3,
                'minWidth' => 190,
            ];
        }

        return [
            ...$columns,
            [
                'field' => 'estimated_arrival',
                'headerName' => __('arrival_schedule.columns.estimated_arrival'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 155,
                'minWidth' => 135,
            ],
            [
                'field' => 'actual_arrival',
                'headerName' => __('arrival_schedule.columns.actual_arrival'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 155,
                'minWidth' => 135,
            ],
            [
                'field' => 'awards_count',
                'headerName' => __('arrival_schedule.columns.items_count'),
                'type' => 'number',
                'sortable' => true,
                'width' => 115,
                'minWidth' => 95,
            ],
            [
                'field' => 'status',
                'headerName' => __('arrival_schedule.columns.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => $statusOptions,
                'width' => 155,
                'minWidth' => 135,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'width' => 100,
                'minWidth' => 90,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function shipmentGridColumnDefinitions(ArrivalScheduleViewer $viewer): array
    {
        $statusValues = $viewer->isSupplier
            ? [Shipment::STATUS_DRAFT, Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED]
            : [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED];
        $statusOptions = array_map(
            static fn (string $value): array => ['value' => $value, 'label' => StatusHelper::shipmentLabel($value)],
            $statusValues,
        );

        $columns = [
            [
                'field' => 'due_days',
                'headerName' => __('arrival_schedule.columns.due_days'),
                'type' => 'status',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'sortable' => true,
                'filter' => 'number',
                'width' => 155,
                'minWidth' => 130,
            ],
            [
                'field' => 'shipment_number',
                'headerName' => __('arrival_schedule.columns.shipment_number'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 185,
                'minWidth' => 155,
            ],
        ];

        if (! $viewer->isSupplier) {
            $columns[] = [
                'field' => 'supplier_name',
                'headerName' => __('arrival_schedule.columns.supplier'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.3,
                'minWidth' => 190,
            ];
        }

        return [
            ...$columns,
            [
                'field' => 'estimated_arrival_date',
                'headerName' => __('arrival_schedule.columns.estimated_arrival'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 155,
                'minWidth' => 135,
            ],
            [
                'field' => 'actual_arrival_date',
                'headerName' => __('arrival_schedule.columns.actual_arrival'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 155,
                'minWidth' => 135,
            ],
            [
                'field' => 'items_count',
                'headerName' => __('arrival_schedule.columns.items_count'),
                'type' => 'number',
                'sortable' => true,
                'width' => 115,
                'minWidth' => 95,
            ],
            [
                'field' => 'status',
                'headerName' => __('arrival_schedule.columns.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => $statusOptions,
                'width' => 150,
                'minWidth' => 130,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'width' => 100,
                'minWidth' => 90,
            ],
        ];
    }

    private function poGridColumnMap(ArrivalScheduleViewer $viewer, ArrivalScheduleService $schedule, CarbonImmutable $today): GridColumnMap
    {
        $columns = [
            GridColumn::number(
                key: 'due_days',
                dbColumn: null,
                sortable: true,
                sortUsing: static function (Builder $query, string $direction) use ($schedule, $today): void {
                    $schedule->applyDueDaysSort($query, 'purchase_orders.estimated_arrival', $direction, $today);
                },
                filterable: true,
                filterUsing: static function (Builder $query, GridFilterCriterion $criterion) use ($schedule, $today): void {
                    $schedule->applyDueDaysFilter($query, 'purchase_orders.estimated_arrival', $criterion, $today);
                },
            ),
            GridColumn::text('po_number', 'purchase_orders.po_number', sortable: true, filterable: true, searchable: true),
            GridColumn::date('estimated_arrival', 'purchase_orders.estimated_arrival', sortable: true, filterable: true),
            GridColumn::date('actual_arrival', 'purchase_orders.actual_arrival', sortable: true, filterable: true),
            GridColumn::number(
                key: 'awards_count',
                dbColumn: null,
                sortable: true,
                sortUsing: static function (Builder $query, string $direction): void {
                    $query->orderBy('awards_count', strtolower($direction) === 'desc' ? 'desc' : 'asc');
                },
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'purchase_orders.status',
                allowedValues: ['active', 'overdue', 'waiting_qc', 'claim_needed'],
                sortable: true,
                filterable: true,
                allowedOps: [GridFilterCriterion::OP_EQ, GridFilterCriterion::OP_IN],
                filterUsing: static function (Builder $query, GridFilterCriterion $criterion): void {
                    $values = $criterion->op === GridFilterCriterion::OP_IN ? $criterion->values : [$criterion->val];
                    $allowed = array_values(array_intersect($values, ['active', 'overdue', 'waiting_qc', 'claim_needed']));
                    if ($allowed === []) {
                        return;
                    }
                    $query->where(static function (Builder $group) use ($allowed): void {
                        foreach ($allowed as $status) {
                            if ($status === 'overdue') {
                                $group->orWhere(static fn (Builder $o) => PurchaseOrder::whereOverdue($o));
                            } elseif ($status === 'active') {
                                $group->orWhere(static fn (Builder $a) => $a->where('purchase_orders.status', 'active')
                                    ->whereNot(static fn (Builder $o) => PurchaseOrder::whereOverdue($o)));
                            } else {
                                $group->orWhere('purchase_orders.status', $status);
                            }
                        }
                    });
                },
            ),
        ];

        if (! $viewer->isSupplier) {
            $columns[] = $this->supplierNameGridColumn('purchase_orders');
        }

        return GridColumnMap::make($columns);
    }

    private function shipmentGridColumnMap(ArrivalScheduleViewer $viewer, ArrivalScheduleService $schedule, CarbonImmutable $today): GridColumnMap
    {
        $allowedStatuses = $viewer->isSupplier
            ? [Shipment::STATUS_DRAFT, Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED]
            : [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED];

        $columns = [
            GridColumn::number(
                key: 'due_days',
                dbColumn: null,
                sortable: true,
                sortUsing: static function (Builder $query, string $direction) use ($schedule, $today): void {
                    $schedule->applyDueDaysSort($query, 'shipments.estimated_arrival_date', $direction, $today);
                },
                filterable: true,
                filterUsing: static function (Builder $query, GridFilterCriterion $criterion) use ($schedule, $today): void {
                    $schedule->applyDueDaysFilter($query, 'shipments.estimated_arrival_date', $criterion, $today);
                },
            ),
            GridColumn::text('shipment_number', 'shipments.shipment_number', sortable: true, filterable: true, searchable: true),
            GridColumn::date('estimated_arrival_date', 'shipments.estimated_arrival_date', sortable: true, filterable: true),
            GridColumn::date('actual_arrival_date', 'shipments.actual_arrival_date', sortable: true, filterable: true),
            GridColumn::number(
                key: 'items_count',
                dbColumn: null,
                sortable: true,
                sortUsing: static function (Builder $query, string $direction): void {
                    $query->orderBy('items_count', strtolower($direction) === 'desc' ? 'desc' : 'asc');
                },
            ),
            GridColumn::enum('status', 'shipments.status', $allowedStatuses, sortable: true, filterable: true),
        ];

        if (! $viewer->isSupplier) {
            $columns[] = $this->supplierNameGridColumn('shipments');
        }

        return GridColumnMap::make($columns);
    }

    private function supplierNameGridColumn(string $table): GridColumn
    {
        return GridColumn::text(
            key: 'supplier_name',
            dbColumn: null,
            sortable: true,
            sortUsing: static function (Builder $query, string $direction) use ($table): void {
                $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
                $query->orderBy(
                    DB::table('users')
                        ->leftJoin('suppliers', 'suppliers.user_id', '=', 'users.id')
                        ->whereColumn('users.id', "{$table}.supplier_id")
                        ->selectRaw('COALESCE(NULLIF(suppliers.company_name, ""), users.name)')
                        ->limit(1),
                    $dir,
                );
            },
            filterable: true,
            filterUsing: static function (Builder $query, GridFilterCriterion $criterion) use ($table): void {
                $subSql = "SELECT COALESCE(NULLIF(s.company_name, ''), u.name) FROM users AS u LEFT JOIN suppliers AS s ON s.user_id = u.id WHERE u.id = {$table}.supplier_id LIMIT 1";
                GridEloquentFilters::applySubqueryText($query, $subSql, $criterion);
            },
        );
    }

    private function sanitizeArrivalSearch(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }

    /** `?month=YYYY-MM` within the offered range; anything else is the current month. */
    private function arrivalMonth(mixed $value, CarbonImmutable $today): CarbonImmutable
    {
        $current = $today->startOfMonth();
        if (! is_string($value) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $value) !== 1) {
            return $current;
        }
        $month = BusinessTime::parseDate($value.'-01');
        $outside = $month->lt($current->subMonthsNoOverflow(self::MONTHS_BACK))
            || $month->gt($current->addMonthsNoOverflow(self::MONTHS_AHEAD));

        return $outside ? $current : $month;
    }
}
