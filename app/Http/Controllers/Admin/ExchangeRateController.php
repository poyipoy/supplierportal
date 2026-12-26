<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ResolvesMasterDataRoutes;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAnnualExchangeRatesRequest;
use App\Models\AnnualExchangeRate;
use App\Models\ExchangeRate;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\ServerTabsResponse;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExchangeRateController extends Controller
{
    use ResolvesMasterDataRoutes;

    /**
     * Display a listing of the exchange rates.
     */
    public function index(Request $request, UserPreferenceService $preferences)
    {
        Gate::authorize('viewAny', ExchangeRate::class);

        $request->validate([
            'currency' => ['nullable', Rule::in(ExchangeRate::CURRENCIES)],
        ]);
        $filters = $request->validateWithBag('annualFilters', [
            'tab' => ['nullable', Rule::in(['annual', 'effective'])],
            'annual_year' => ['nullable', 'integer', 'between:1000,9999'],
            'annual_edit_year' => ['nullable', 'integer', 'between:1000,9999'],
            'annual_new' => ['nullable', 'boolean'],
            'annual_new_year' => ['nullable', 'integer', 'between:1000,9999'],
            'annual_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $errors = $request->session()->get('errors', new ViewErrorBag);
        $annualHasErrors = $errors->getBag('annualRates')->any();
        $annualOldInput = $annualHasErrors ? $request->session()->getOldInput() : [];
        $activeTab = $annualHasErrors || $errors->getBag('annualFilters')->any()
            ? 'annual'
            : ($filters['tab'] ?? ($request->hasAny(['annual_year', 'annual_edit_year', 'annual_new', 'annual_new_year', 'annual_page']) ? 'annual' : 'effective'));

        if ($activeTab === 'effective') {
            $currencyCounts = ExchangeRate::selectRaw('currency, COUNT(*) as total')
                ->groupBy('currency')->pluck('total', 'currency')->toArray();
            $totalRates = ExchangeRate::count();

            $selectedCurrency = trim((string) $request->query('currency', ''));
            $initialFilters = $selectedCurrency !== ''
                ? ['currency' => ['op' => GridFilterCriterion::OP_EQ, 'val' => $selectedCurrency]]
                : [];
            $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
            $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
            $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'admin.exchange_rates', $request);
            $gridColumns = $this->gridColumns();

            return $this->indexResponse($request, compact(
                'activeTab',
                'currencyCounts',
                'totalRates',
                'selectedCurrency',
                'initialFilters',
                'pageSize',
                'tableViewPayload',
                'gridColumns',
            ));
        }

        // Restore annual input only from its own error bag; malformed flashed arrays are not display values.
        $oldYear = $annualOldInput['year'] ?? null;
        $restoredYear = is_scalar($oldYear) ? filter_var($oldYear, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1000, 'max_range' => 9999],
        ]) : false;
        $oldRevision = is_scalar($annualOldInput['expected_revision'] ?? null) ? (string) $annualOldInput['expected_revision'] : '';
        $annualNew = $annualHasErrors
            ? $restoredYear === false || $oldRevision === '0'
            : $request->boolean('annual_new');
        $annualEditYear = $annualHasErrors
            ? ($restoredYear === false ? null : (int) $restoredYear)
            : ($annualNew ? ($filters['annual_new_year'] ?? null) : ($filters['annual_edit_year'] ?? null));
        $annualEditYear = $annualEditYear === null ? null : (int) $annualEditYear;
        $annualSelectedRates = $annualEditYear === null ? collect() : AnnualExchangeRate::query()
            ->latestRevisions()->where('year', $annualEditYear)->get()->keyBy('currency');
        $annualDuplicateYear = null;
        if ($annualEditYear !== null && ! $annualHasErrors) {
            if ($annualNew && $annualSelectedRates->isNotEmpty()) {
                $annualDuplicateYear = $annualEditYear;
                $annualEditYear = null;
            } elseif (! $annualNew && $annualSelectedRates->isEmpty()) {
                abort(404);
            }
        }

        $annualPage = (int) ($filters['annual_page'] ?? 1);
        if ($annualEditYear !== null && $annualSelectedRates->isNotEmpty() && empty($filters['annual_year'])) {
            $annualPage = $this->annualPageForYear($annualEditYear);
        }
        $annualYears = AnnualExchangeRate::query()->select('year')->groupBy('year')
            ->when(! empty($filters['annual_year']), fn ($query) => $query->where('year', $filters['annual_year']))
            ->orderByDesc('year')->paginate(5, ['year'], 'annual_page', $annualPage)
            ->appends(array_filter(['tab' => 'annual', 'annual_year' => $filters['annual_year'] ?? null]));
        $annualMatrixYears = $annualYears->getCollection()->pluck('year')
            ->when($annualEditYear !== null, fn ($years) => $years->push($annualEditYear))
            ->unique()->sort()->values()->all();
        $annualRates = AnnualExchangeRate::query()->latestRevisions()
            ->whereIn('year', $annualMatrixYears)->get()->groupBy('year');
        $annualRevision = $annualHasErrors
            ? $oldRevision
            : (string) ($annualNew ? 0 : ($annualSelectedRates->first()?->revision ?? 0));
        $annualInputRates = [];
        foreach (AnnualExchangeRate::CURRENCIES as $currency) {
            $value = $annualHasErrors
                ? data_get($annualOldInput, 'rates.'.$currency, '')
                : ($annualNew ? '' : $annualSelectedRates->get($currency)?->rate_to_idr);
            $annualInputRates[$currency] = is_scalar($value) ? (string) $value : '';
        }
        $annualListQuery = array_filter([
            'tab' => 'annual', 'annual_page' => $annualYears->currentPage(),
            'annual_year' => $filters['annual_year'] ?? null,
        ]);

        return $this->indexResponse($request, compact('activeTab', 'annualYears', 'annualMatrixYears',
            'annualRates', 'annualNew', 'annualEditYear', 'annualDuplicateYear', 'annualHasErrors',
            'annualRevision', 'annualInputRates', 'annualListQuery'));
    }

    private function indexResponse(Request $request, array $data)
    {
        $data['masterRoutePrefix'] = $this->masterRoutePrefix();

        if (ServerTabsResponse::wants($request)) {
            $data['regionalFormatter'] = app(RegionalDisplayFormatter::class);

            return ServerTabsResponse::make(
                view('admin.exchange-rates._content', $data)->render(),
                $data['activeTab'], $request,
                ['nav' => view('admin.exchange-rates._tabs', $data)->render()],
            )->header('Cache-Control', 'private, no-store');
        }

        return view('admin.exchange-rates.index', $data);
    }

    public function storeAnnual(StoreAnnualExchangeRatesRequest $request)
    {
        Gate::authorize('create', ExchangeRate::class);

        $data = $request->validated();
        $conflict = fn () => ValidationException::withMessages((int) $data['expected_revision'] === 0
            ? ['year' => __('annual_rates.year_exists', ['year' => $data['year']])]
            : ['expected_revision' => __('annual_rates.conflict')])
            ->errorBag('annualRates')->redirectTo(route($this->masterRoutePrefix().'.exchange-rates.index', ['tab' => 'annual']));
        try {
            DB::transaction(function () use ($data, $request, $conflict): void {
                $latest = AnnualExchangeRate::where('year', $data['year'])->orderByDesc('revision')->lockForUpdate()->first();
                $revision = $latest?->revision ?? 0;
                if ($revision !== (int) $data['expected_revision']) {
                    throw $conflict();
                }
                foreach (AnnualExchangeRate::CURRENCIES as $currency) {
                    AnnualExchangeRate::create([
                        'year' => $data['year'], 'revision' => $revision + 1, 'currency' => $currency,
                        'rate_to_idr' => $data['rates'][$currency], 'created_by' => $request->user()->id,
                    ]);
                }
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw $conflict();
        } catch (QueryException $exception) {
            // The transaction has exhausted its retries and rolled back; do not expose SQL to the editor.
            if (($exception->errorInfo[0] ?? null) !== '40001' || (int) ($exception->errorInfo[1] ?? 0) !== 1213) {
                throw $exception;
            }

            throw ValidationException::withMessages(['expected_revision' => __('annual_rates.busy')])
                ->errorBag('annualRates')->redirectTo(route($this->masterRoutePrefix().'.exchange-rates.index', ['tab' => 'annual']));
        }

        $redirect = route($this->masterRoutePrefix().'.exchange-rates.index', ['tab' => 'annual', 'annual_page' => $this->annualPageForYear((int) $data['year'])]);
        $message = __('annual_rates.saved', ['year' => $data['year']]);
        if ($request->expectsJson()) {
            return response()->json(compact('redirect', 'message'));
        }

        return redirect()->to($redirect)->with('success', $message);
    }

    private function annualPageForYear(int $year): int
    {
        return intdiv(AnnualExchangeRate::query()->where('year', '>', $year)->distinct()->count('year'), 5) + 1;
    }

    /**
     * Store a newly created exchange rate in storage.
     */
    public function store(Request $request)
    {
        Gate::authorize('create', ExchangeRate::class);

        $validated = $request->validate([
            'currency' => ['required', Rule::in(ExchangeRate::CURRENCIES)],
            'rate_to_idr' => ['required', 'numeric', 'min:1', 'max:1000000000', 'regex:/^\d{1,10}(\.\d{1,4})?$/'],
            'valid_from' => ['required', 'date'],
        ]);

        DB::transaction(static function () use ($validated, $request): void {
            ExchangeRate::create([
                'currency' => $validated['currency'],
                'rate_to_idr' => $validated['rate_to_idr'],
                'valid_from' => $validated['valid_from'],
                'created_by' => $request->user()?->id,
            ]);
        });

        $message = __('admin.feedback.rate_added', ['currency' => $validated['currency']]);
        if ($request->expectsJson()) {
            return response()->json(['redirect' => route($this->masterRoutePrefix().'.exchange-rates.index', ['tab' => 'effective']), 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        Gate::authorize('viewAny', ExchangeRate::class);

        $validated = $request->validate([
            'currency' => ['nullable', Rule::in(ExchangeRate::CURRENCIES)],
        ]);
        $currency = trim((string) ($validated['currency'] ?? ''));

        $query = ExchangeRate::query()
            ->with('creator:id,name')
            ->when($currency !== '', fn (Builder $q) => $q->where('exchange_rates.currency', $currency));

        $page = GridQueryApplier::apply(
            query: $query,
            request: GridRequest::fromHttpRequest($request),
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('exchange_rates.valid_from')->orderByDesc('exchange_rates.id');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('exchange_rates.id');
            },
        );

        return GridResponse::fromPage($page, static function (ExchangeRate $rate) use ($regionalFormatter): array {
            $validFrom = $rate->valid_from ? Carbon::parse($rate->valid_from) : null;

            return GridResponse::row(
                id: (string) $rate->id,
                cells: [
                    'currency' => GridCells::text($rate->currency, $rate->currency),
                    'rate_to_idr' => GridCells::money(
                        raw: $rate->rate_to_idr,
                        currency: 'IDR',
                        formatted: 'Rp '.number_format((float) $rate->rate_to_idr, 2, ',', '.'),
                    ),
                    'valid_from' => GridCells::date(
                        $validFrom,
                        formatted: $validFrom ? $regionalFormatter->date($validFrom, 'human') : '—',
                    ),
                    'creator_name' => GridCells::text($rate->creator?->name, $rate->creator?->name ?? '—'),
                    'created_at' => GridCells::datetime(
                        $rate->created_at,
                        formatted: $rate->created_at ? $regionalFormatter->timestamp($rate->created_at, 'datetime_comma') : '—',
                    ),
                ],
                mmtRef: $rate->currency,
            );
        });
    }

    private function gridColumnMap(): GridColumnMap
    {
        return new GridColumnMap([
            GridColumn::enum('currency', dbColumn: 'exchange_rates.currency', allowedValues: ExchangeRate::CURRENCIES, sortable: true, filterable: true),
            GridColumn::number('rate_to_idr', dbColumn: 'exchange_rates.rate_to_idr', sortable: true, filterable: true),
            GridColumn::date('valid_from', dbColumn: 'exchange_rates.valid_from', sortable: true, filterable: true),
            GridColumn::text(
                key: 'creator_name',
                searchable: true,
                sortable: true,
                filterable: true,
                searchUsing: static function (Builder $q, string $search): void {
                    GridQueryApplier::applyLike($q, 'exchange_rates.currency', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                    $q->orWhereHas('creator', static function (Builder $u) use ($search): void {
                        GridQueryApplier::applyLike($u, 'users.name', $search, GridFilterCriterion::OP_CONTAINS);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'creator', 'users.name', $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("(SELECT u.name FROM users AS u WHERE u.id = exchange_rates.created_by LIMIT 1) {$direction}");
                },
            ),
            GridColumn::datetime('created_at', dbColumn: 'exchange_rates.created_at', sortable: true, filterable: true),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumns(): array
    {
        return [
            [
                'field' => 'currency',
                'headerName' => __('admin.copy.currency'),
                'type' => 'text',
                'width' => 130,
                'minWidth' => 110,
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => collect(ExchangeRate::CURRENCIES)->map(static fn (string $code): array => [
                    'value' => $code,
                    'label' => ExchangeRate::currencyLabel($code),
                ])->values()->all(),
                'pinned' => 'left',
                'lockPinned' => true,
                'required' => true,
            ],
            [
                'field' => 'rate_to_idr',
                'headerName' => __('admin.copy.rate_to_idr'),
                'type' => 'money',
                'minWidth' => 170,
                'flex' => 1,
                'sortable' => true,
                'filter' => 'number',
                'required' => true,
            ],
            [
                'field' => 'valid_from',
                'headerName' => __('admin.copy.effective_date'),
                'type' => 'date',
                'minWidth' => 150,
                'width' => 170,
                'sortable' => true,
                'filter' => 'date',
            ],
            [
                'field' => 'creator_name',
                'headerName' => __('admin.copy.recorded_by'),
                'type' => 'text',
                'minWidth' => 170,
                'flex' => 1,
                'sortable' => true,
                'filter' => 'text',
            ],
            [
                'field' => 'created_at',
                'headerName' => __('admin.copy.recorded_at'),
                'type' => 'datetime',
                'minWidth' => 180,
                'width' => 200,
                'sortable' => true,
                'filter' => 'date',
            ],
        ];
    }
}
