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
use App\Support\Grid\GridInlineBatch;
use App\Support\Grid\GridInlineConflictException;
use App\Support\Grid\GridInlineVersion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PeriodController extends Controller
{
    /**
     * Display a listing of the periods.
     */
    public function index(Request $request, UserPreferenceService $preferences)
    {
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
            rowMapper: fn (Period $period): array => $this->mapGridRow($period, $request),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inlineSnapshot(Period $period): array
    {
        return [
            'name' => (string) $period->name,
            'month' => $period->month !== null ? (string) $period->month : 'annual',
            'year' => (string) $period->year,
            'status' => (string) $period->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapGridRow(Period $period, Request $request): array
    {
        $updateUrl = PortalPath::routePath('purchasing.periods.update', $period->id, $request);
        $monthLabel = $period->is_annual
            ? __('purchasing.copy.annual')
            : date('F', mktime(0, 0, 0, (int) $period->month, 1)).' ('.$period->month.')';
        $snapshot = $this->inlineSnapshot($period);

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
                'inline' => [
                    'editable' => true,
                    'version' => GridInlineVersion::token($period, $snapshot),
                    'values' => $snapshot,
                    'disabled_fields' => [],
                ],
            ],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        $monthOptions = array_merge(
            [['value' => 'annual', 'label' => __('purchasing.copy.annual')]],
            array_map(
                static fn (int $m): array => [
                    'value' => (string) $m,
                    'label' => date('F', mktime(0, 0, 0, $m, 1)).' ('.$m.')',
                ],
                range(1, 12),
            ),
        );
        $statusOptions = [
            ['value' => 'open', 'label' => __('purchasing.copy.open'), 'tone' => 'success'],
            ['value' => 'closed', 'label' => __('purchasing.copy.closed'), 'tone' => 'neutral'],
        ];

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
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'nullable' => true,
                    'maxLength' => 255,
                ],
            ],
            [
                'field' => 'month',
                'headerName' => __('purchasing.copy.scope'),
                'type' => 'text',
                'filter' => 'select',
                'filterOptions' => $monthOptions,
                'sortable' => true,
                'width' => 165,
                'minWidth' => 125,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $monthOptions,
                ],
            ],
            [
                'field' => 'year',
                'headerName' => __('purchasing.copy.year'),
                'type' => 'number',
                'filter' => 'number',
                'sortable' => true,
                'width' => 115,
                'minWidth' => 96,
                'inline' => [
                    'editable' => true,
                    'editor' => 'number',
                    'required' => true,
                    'min' => 2000,
                    'max' => 2100,
                    'step' => '1',
                ],
            ],
            [
                'field' => 'status',
                'headerName' => __('purchasing.copy.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (array $opt): array => ['value' => $opt['value'], 'label' => $opt['label']],
                    $statusOptions,
                ),
                'sortable' => true,
                'width' => 135,
                'minWidth' => 110,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $statusOptions,
                ],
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
            GridColumn::enum(
                key: 'month',
                dbColumn: 'periods.month',
                allowedValues: ['annual', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12'],
                searchable: false,
                filterable: true,
                sortable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    $expr = "CASE WHEN periods.month IS NULL THEN 'annual' ELSE CAST(periods.month AS CHAR) END";
                    GridEloquentFilters::applySubqueryEnum($q, $expr, $criterion);
                },
            ),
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

    public function inlineUpdate(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_active && $request->user()->role === 'purchasing', 403);

        $entries = GridInlineBatch::parse($request, ['name', 'month', 'year', 'status'], GridInlineBatch::ID_INT);

        return GridInlineBatch::execute($entries, function (array $entry) use ($request): array {
            /** @var Period $period */
            $period = Period::query()
                ->with('creator:id,name')
                ->whereKey($entry['modelId'])
                ->lockForUpdate()
                ->firstOrFail();

            $changes = $entry['changes'];
            $snapshot = $this->inlineSnapshot($period);
            if (! GridInlineVersion::matches($entry['version'], $period, $snapshot)) {
                throw new GridInlineConflictException(
                    __('table.inline.conflict_message'),
                    $this->mapGridRow($period, $request),
                );
            }

            $monthCandidate = array_key_exists('month', $changes)
                ? (($m = trim((string) ($changes['month'] ?? ''))) === '' ? 'annual' : $m)
                : ($period->month !== null ? (string) $period->month : 'annual');
            $yearCandidate = array_key_exists('year', $changes)
                ? (is_string($changes['year']) ? trim($changes['year']) : $changes['year'])
                : $period->year;
            $nameCandidate = array_key_exists('name', $changes)
                ? (($n = trim((string) ($changes['name'] ?? ''))) === '' ? null : $n)
                : $period->name;
            $statusCandidate = array_key_exists('status', $changes)
                ? trim((string) ($changes['status'] ?? ''))
                : (string) $period->status;

            $allowedMonths = array_merge(['annual'], array_map('strval', range(1, 12)));
            $validated = Validator::make([
                'name' => $nameCandidate,
                'month' => $monthCandidate,
                'year' => $yearCandidate,
                'status' => $statusCandidate,
            ], [
                'name' => ['nullable', 'string', 'max:255'],
                'month' => ['required', Rule::in($allowedMonths)],
                'year' => ['required', 'integer', 'min:2000', 'max:2100'],
                'status' => ['required', Rule::in(['open', 'closed'])],
            ])->validate();

            $nextMonth = $validated['month'] === 'annual' ? null : (int) $validated['month'];
            $nextYear = (int) $validated['year'];

            if ($nextMonth !== $period->month || $nextYear !== (int) $period->year) {
                $exists = Period::query()
                    ->where('year', $nextYear)
                    ->when($nextMonth !== null, fn ($q) => $q->where('month', $nextMonth), fn ($q) => $q->whereNull('month'))
                    ->where('id', '!=', $period->id)
                    ->lockForUpdate()
                    ->exists();

                if ($exists) {
                    $duplicateField = array_key_exists('month', $changes) ? 'month' : 'year';
                    throw ValidationException::withMessages([
                        $duplicateField => [
                            $nextMonth !== null
                                ? __('purchasing.copy.a_period_for_the_selected_month_and_year_already_exists')
                                : __('purchasing.copy.an_annual_period_for_the_selected_year_already_exists'),
                        ],
                    ]);
                }
            }

            $resolvedName = filled($validated['name'] ?? null)
                ? trim((string) $validated['name'])
                : 'Period '.$nextYear;

            $period->update([
                'name' => $resolvedName,
                'month' => $nextMonth,
                'year' => $nextYear,
                'status' => $validated['status'],
            ]);

            return $this->mapGridRow($period->fresh(['creator:id,name']), $request);
        });
    }
}
