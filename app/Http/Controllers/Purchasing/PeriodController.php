<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Period;
use App\Services\UserPreferenceService;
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
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class PeriodController extends Controller
{
    /**
     * Display a listing of the periods.
     */
    public function index(Request $request, UserPreferenceService $preferences)
    {
        if ($request->ajax()) {
            $query = Period::with('creator:id,name');

            return DataTables::eloquent($query)
                ->defaultOrder(fn ($query) => $query
                    ->orderByDesc('year')
                    ->orderByRaw('month IS NULL DESC')
                    ->orderByDesc('month'))
                ->addColumn('name_display', fn ($p) => $p->name)
                ->addColumn('month_display', fn ($p) => $p->is_annual ? __('purchasing.copy.annual') : date('F', mktime(0, 0, 0, $p->month, 1)).' ('.$p->month.')')
                ->addColumn('year_display', fn ($p) => $p->year)
                ->addColumn('status_badge', fn ($p) => $p->status === 'open'
                    ? '<span class="ui-status-chip ui-status-chip--success">'.e(__('purchasing.copy.open')).'</span>'
                    : '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('purchasing.copy.closed')).'</span>')
                ->addColumn('creator_name', fn ($p) => $p->creator->name ?? '-')
                ->addColumn('action', function ($p) {
                    return '<button type="button" class="ui-data-action ui-data-action--primary ui-focus-ring btn-edit"
                        data-id="'.$p->id.'"
                        data-name="'.e($p->name).'"
                        data-month="'.($p->month ?? '').'"
                        data-year="'.$p->year.'"
                        data-status="'.$p->status.'" aria-label="'.e(__('purchasing.action_names.edit_period', ['name' => $p->name])).'">'.e(__('purchasing.copy.edit')).'</button>';
                })
                ->rawColumns(['status_badge', 'action'])
                ->only(['name_display', 'month_display', 'year_display', 'status_badge', 'creator_name', 'action'])
                ->make(true);
        }

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'purchasing.periods', $request);
        $gridColumns = $this->gridColumnDefinitions();

        return view('purchasing.periods.index', compact('pageSize', 'tableViewPayload', 'gridColumns'));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Periods.
     */
    public function gridData(Request $request): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);
        $query = Period::query()->with('creator:id,name');

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('periods.year')
                    ->orderByRaw('periods.month IS NULL DESC')
                    ->orderByDesc('periods.month');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('periods.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (Period $period) use ($request): array {
                $updateUrl = PortalPath::routePath('purchasing.periods.update', $period->id, $request);
                $monthLabel = $period->is_annual
                    ? __('purchasing.copy.annual')
                    : date('F', mktime(0, 0, 0, (int) $period->month, 1)).' ('.$period->month.')';

                return GridResponse::row(
                    id: (string) $period->id,
                    cells: [
                        'name' => GridCells::text($period->name, $period->name),
                        'month' => GridCells::text($period->month !== null ? (string) $period->month : null, $monthLabel),
                        'year' => GridCells::number((int) $period->year, (string) $period->year, 0),
                        'status' => GridCells::status(
                            (string) $period->status,
                            $period->status === 'open' ? __('purchasing.copy.open') : __('purchasing.copy.closed'),
                            $period->status === 'open' ? 'success' : 'neutral',
                            $period->status === 'open' ? 'circle-check' : 'minus',
                        ),
                        'creator_name' => GridCells::text($period->creator?->name, $period->creator?->name ?? '—'),
                    ],
                    actions: [
                        GridAction::make(
                            key: 'edit_period',
                            label: __('purchasing.copy.edit'),
                            url: $updateUrl,
                            method: 'PUT',
                            primary: true,
                            tone: 'primary',
                            icon: 'pencil',
                        ),
                    ],
                    extraMeta: [
                        'period' => [
                            'id' => $period->id,
                            'name' => $period->name,
                            'month' => $period->month !== null ? (string) $period->month : '',
                            'year' => (string) $period->year,
                            'status' => (string) $period->status,
                            'update_url' => $updateUrl,
                        ],
                    ],
                );
            },
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'name',
                'headerName' => __('purchasing.copy.period_name'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 220,
                'minWidth' => 165,
            ],
            [
                'field' => 'month',
                'headerName' => __('purchasing.copy.scope'),
                'type' => 'text',
                'filter' => false,
                'sortable' => true,
                'width' => 165,
                'minWidth' => 125,
            ],
            [
                'field' => 'year',
                'headerName' => __('purchasing.copy.year'),
                'type' => 'number',
                'filter' => 'number',
                'sortable' => true,
                'width' => 115,
                'minWidth' => 96,
            ],
            [
                'field' => 'status',
                'headerName' => __('purchasing.copy.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'open', 'label' => __('purchasing.copy.open')],
                    ['value' => 'closed', 'label' => __('purchasing.copy.closed')],
                ],
                'sortable' => true,
                'width' => 135,
                'minWidth' => 110,
            ],
            [
                'field' => 'creator_name',
                'headerName' => __('purchasing.copy.created_by'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 195,
                'minWidth' => 145,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 125,
                'minWidth' => 105,
                'align' => 'right',
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text('name', 'periods.name', searchable: true, filterable: true, sortable: true),
            GridColumn::number('month', 'periods.month', searchable: false, filterable: false, sortable: true),
            GridColumn::number('year', 'periods.year', searchable: true, filterable: true, sortable: true),
            GridColumn::enum('status', 'periods.status', ['open', 'closed'], searchable: false, filterable: true, sortable: true),
            GridColumn::text(
                key: 'creator_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('creator', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'users.name', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'creator', 'users.name', $criterion);
                },
            ),
        ]);
    }

    /**
     * Store a newly created period in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'nullable|string|max:255',
            'month' => 'nullable|integer|min:1|max:12',
            'year' => 'required|integer|min:2000',
            'status' => 'required|in:open,closed',
        ]);

        $exists = Period::where('year', $request->year)
            ->when($request->filled('month'), fn ($query) => $query->where('month', $request->month), fn ($query) => $query->whereNull('month'))
            ->exists();

        if ($exists) {
            return back()->with('error', $request->filled('month')
                ? __('purchasing.copy.a_period_for_the_selected_month_and_year_already_exists')
                : __('purchasing.copy.an_annual_period_for_the_selected_year_already_exists'));
        }

        Period::create([
            'name' => $request->filled('name') ? trim($request->name) : 'Period '.$request->year,
            'month' => $request->filled('month') ? (int) $request->month : null,
            'year' => $request->year,
            'status' => $request->status,
            'created_by' => auth()->id(),
        ]);

        return back()->with('success', __('purchasing.copy.period_successfully_added'));
    }

    /**
     * Update the specified period in storage.
     */
    public function update(Request $request, string $id)
    {
        $period = Period::findOrFail($id);

        $request->validate([
            'name' => 'nullable|string|max:255',
            'month' => 'nullable|integer|min:1|max:12',
            'year' => 'required|integer|min:2000',
            'status' => 'required|in:open,closed',
        ]);

        // Check uniqueness if changed
        if ($request->month != $period->month || $request->year != $period->year) {
            $exists = Period::where('year', $request->year)
                ->when($request->filled('month'), fn ($query) => $query->where('month', $request->month), fn ($query) => $query->whereNull('month'))
                ->where('id', '!=', $period->id)
                ->exists();

            if ($exists) {
                return back()->with('error', $request->filled('month')
                    ? __('purchasing.copy.a_period_for_the_selected_month_and_year_already_exists')
                    : __('purchasing.copy.an_annual_period_for_the_selected_year_already_exists'));
            }
        }

        $period->update([
            'name' => $request->filled('name') ? trim($request->name) : ($period->name ?: 'Period '.$request->year),
            'month' => $request->filled('month') ? (int) $request->month : null,
            'year' => $request->year,
            'status' => $request->status,
        ]);

        return back()->with('success', __('purchasing.copy.period_successfully_updated'));
    }
}
