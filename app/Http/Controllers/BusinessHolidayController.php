<?php

namespace App\Http\Controllers;

use App\Http\Requests\BusinessHoliday\StoreBusinessHolidayRequest;
use App\Http\Requests\BusinessHoliday\UpdateBusinessHolidayRequest;
use App\Models\BusinessHoliday;
use App\Services\Calendar\BusinessHolidayService;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class BusinessHolidayController extends Controller
{
    private const OFFICE_CLOSED = 'closed';

    private const OFFICE_OPEN = 'open';

    public function __construct(
        private readonly BusinessHolidayService $holidays,
    ) {}

    public function index(Request $request, UserPreferenceService $preferences): View
    {
        Gate::authorize('viewAny', BusinessHoliday::class);

        return view('business-holidays.index', [
            'routePrefix' => $this->routePrefix($request),
            'pageSize' => (int) ($preferences->for($request->user())['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE),
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'business_holidays.index', $request),
            'gridColumns' => $this->gridColumnDefinitions(),
        ]);
    }

    public function gridData(Request $request, RegionalDisplayFormatter $formatter): GridResponse
    {
        Gate::authorize('viewAny', BusinessHoliday::class);

        $routePrefix = $this->routePrefix($request);
        $today = BusinessTime::today()->toDateString();

        $page = GridQueryApplier::apply(
            query: BusinessHoliday::query()->with('editor:id,name'),
            request: GridRequest::fromHttpRequest($request),
            columns: $this->gridColumnMap(),
            // Coming holidays first, nearest on top, then past ones newest first: page one always
            // holds what can still be changed in time, and nothing is hidden behind a filter.
            defaultOrder: static function (Builder $query) use ($today): void {
                $query->orderByRaw('CASE WHEN business_holidays.date >= ? THEN 0 ELSE 1 END', [$today])
                    ->orderByRaw('CASE WHEN business_holidays.date >= ? THEN business_holidays.date END', [$today])
                    ->orderByDesc('business_holidays.date');
            },
            tieBreaker: static function (Builder $query): void {
                $query->orderBy('business_holidays.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: fn (BusinessHoliday $holiday): array => $this->mapGridRow($holiday, $request, $routePrefix, $formatter),
        );
    }

    public function store(StoreBusinessHolidayRequest $request): RedirectResponse|JsonResponse
    {
        $result = $this->holidays->create($request->validated(), $request->user());

        return $this->respond($request, $this->savedMessage($result['impact']), $result, 201);
    }

    public function update(UpdateBusinessHolidayRequest $request, BusinessHoliday $businessHoliday): RedirectResponse|JsonResponse
    {
        $result = $this->holidays->update($businessHoliday, $request->validated(), $request->user());

        return $this->respond($request, $this->savedMessage($result['impact']), $result);
    }

    public function destroy(Request $request, BusinessHoliday $businessHoliday): RedirectResponse|JsonResponse
    {
        Gate::authorize('delete', $businessHoliday);

        $this->holidays->delete($businessHoliday, $request->user());

        return $this->respond($request, __('business_holidays.feedback.deleted'));
    }

    /** @param  ?array{invoices: int, suppliers: int}  $impact */
    private function savedMessage(?array $impact): string
    {
        return $impact === null
            ? __('business_holidays.feedback.saved')
            : __('business_holidays.feedback.saved_with_impact', $impact);
    }

    /** @param  array{holiday: BusinessHoliday, impact: ?array{invoices: int, suppliers: int}}|null  $result */
    private function respond(Request $request, string $message, ?array $result = null, int $status = 200): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                ...($result === null ? [] : ['hash' => $result['holiday']->hash, 'impact' => $result['impact']]),
            ], $status);
        }

        return redirect()->route($this->routePrefix($request).'.index')->with('success', $message);
    }

    private function routePrefix(Request $request): string
    {
        return str_starts_with((string) $request->route()?->getName(), 'finance.')
            ? 'finance.business-holidays'
            : 'admin.business-holidays';
    }

    /** @return array<string, mixed> */
    private function mapGridRow(BusinessHoliday $holiday, Request $request, string $routePrefix, RegionalDisplayFormatter $formatter): array
    {
        $weekday = $holiday->date->locale(app()->getLocale())->isoFormat('dddd');
        $type = __('business_holidays.types.'.$holiday->type);
        $office = $holiday->is_closed ? self::OFFICE_CLOSED : self::OFFICE_OPEN;
        $date = $formatter->date($holiday->date);

        $canUpdate = Gate::allows('update', $holiday);
        $canDelete = Gate::allows('delete', $holiday);
        $actions = [];
        if ($canUpdate) {
            $actions[] = GridAction::make(
                key: 'edit_holiday',
                label: __('business_holidays.actions.edit'),
                url: PortalPath::routePath($routePrefix.'.update', $holiday, $request),
                method: 'PUT',
                primary: true,
                icon: 'pencil',
            );
        }
        if ($canDelete) {
            $actions[] = GridAction::make(
                key: 'delete_holiday',
                label: __('business_holidays.actions.delete'),
                url: PortalPath::routePath($routePrefix.'.destroy', $holiday, $request),
                method: 'DELETE',
                tone: 'danger',
                confirm: true,
                confirmTitle: __('business_holidays.confirm.delete_title'),
                confirmMessage: __('business_holidays.confirm.delete_text', ['name' => $holiday->name, 'date' => $date]),
                icon: 'trash-2',
            );
        }

        return GridResponse::row(
            id: $holiday->getRouteKey(),
            cells: [
                'date' => GridCells::date($holiday->date, formatted: $date),
                'weekday' => GridCells::text($weekday, $weekday),
                'name' => GridCells::text($holiday->name),
                'type' => GridCells::text($holiday->type, $type),
                'office' => GridCells::status(
                    raw: $office,
                    label: __('business_holidays.office.'.$office),
                    tone: $holiday->is_closed ? 'warning' : 'neutral',
                ),
                'updated_at' => GridCells::datetime($holiday->updated_at),
                'updated_by' => GridCells::text($holiday->editor?->name),
            ],
            actions: $actions,
            mmtRef: $holiday->name,
            extraMeta: $canUpdate ? [
                'holiday' => [
                    'hash' => $holiday->hash,
                    'date' => $holiday->date->toDateString(),
                    'name' => $holiday->name,
                    'type' => $holiday->type,
                    'is_closed' => $holiday->is_closed,
                    'update_url' => PortalPath::routePath($routePrefix.'.update', $holiday, $request),
                ],
            ] : [],
        );
    }

    /** @return list<array<string, mixed>> */
    private function gridColumnDefinitions(): array
    {
        $typeOptions = array_map(
            static fn (string $type): array => ['value' => $type, 'label' => __('business_holidays.types.'.$type)],
            BusinessHoliday::TYPES,
        );
        $officeOptions = array_map(
            static fn (string $office): array => ['value' => $office, 'label' => __('business_holidays.office.'.$office)],
            [self::OFFICE_CLOSED, self::OFFICE_OPEN],
        );

        return [
            [
                'field' => 'date',
                'headerName' => __('business_holidays.fields.date'),
                'type' => 'date',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'date',
                'width' => 150,
                'minWidth' => 130,
            ],
            [
                'field' => 'weekday',
                'headerName' => __('business_holidays.fields.weekday'),
                'type' => 'text',
                'sortable' => false,
                'width' => 130,
                'minWidth' => 110,
            ],
            [
                'field' => 'name',
                'headerName' => __('business_holidays.fields.name'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.4,
                'minWidth' => 220,
            ],
            [
                'field' => 'type',
                'headerName' => __('business_holidays.fields.type'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => $typeOptions,
                'width' => 165,
                'minWidth' => 135,
            ],
            [
                'field' => 'office',
                'headerName' => __('business_holidays.fields.office'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => $officeOptions,
                'width' => 140,
                'minWidth' => 120,
            ],
            [
                'field' => 'updated_at',
                'headerName' => __('business_holidays.fields.updated_at'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 185,
                'minWidth' => 160,
            ],
            [
                'field' => 'updated_by',
                'headerName' => __('business_holidays.fields.updated_by'),
                'type' => 'text',
                'sortable' => false,
                'filter' => 'text',
                'flex' => 1,
                'minWidth' => 160,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'width' => 110,
                'minWidth' => 100,
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::date('date', 'business_holidays.date', sortable: true, filterable: true),
            GridColumn::text('name', 'business_holidays.name', sortable: true, filterable: true, searchable: true),
            GridColumn::enum('type', 'business_holidays.type', BusinessHoliday::TYPES, sortable: true, filterable: true),
            GridColumn::enum(
                key: 'office',
                dbColumn: 'business_holidays.is_closed',
                allowedValues: [self::OFFICE_CLOSED, self::OFFICE_OPEN],
                sortable: true,
                filterable: true,
                allowedOps: [GridFilterCriterion::OP_EQ, GridFilterCriterion::OP_IN],
                filterUsing: static function (Builder $query, GridFilterCriterion $criterion): void {
                    $values = $criterion->op === GridFilterCriterion::OP_IN ? $criterion->values : [$criterion->val];
                    $flags = array_map(
                        static fn (string $value): bool => $value === self::OFFICE_CLOSED,
                        array_values(array_intersect($values, [self::OFFICE_CLOSED, self::OFFICE_OPEN])),
                    );

                    $query->whereIn('business_holidays.is_closed', $flags);
                },
            ),
            GridColumn::datetime('updated_at', 'business_holidays.updated_at', sortable: true, filterable: true),
            GridColumn::text(
                key: 'updated_by',
                dbColumn: null,
                filterable: true,
                filterUsing: static function (Builder $query, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($query, 'editor', 'users.name', $criterion);
                },
            ),
        ]);
    }
}
