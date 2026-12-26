<?php

namespace App\Http\Controllers\Purchasing;

use App\Data\Scorecard\ScorecardPeriod;
use App\Exceptions\BusinessRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\StoreImportSupplierRequest;
use App\Http\Requests\SupplierContact\UpdateImportSupplierContactRequest;
use App\Models\Supplier;
use App\Models\SupplierChangeRequest;
use App\Models\User;
use App\Services\Scorecard\ImportSupplierScorecardService;
use App\Services\UserPreferenceService;
use App\Services\VendorMaster\ImportSupplierLegalDocumentService;
use App\Services\VendorMaster\VendorChangeRequestService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class ImportSupplierController extends Controller
{
    /** Work queue first: the review decision is what Purchasing opens this page for. */
    public const QUEUES = ['pending', 'missing', 'all'];

    public function index(Request $request, UserPreferenceService $preferences)
    {
        Gate::authorize('viewImportDirectory', Supplier::class);

        $filters = $request->validate([
            'contact' => ['nullable', 'string', 'in:'.implode(',', self::QUEUES)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $queue = $filters['contact'] ?? 'pending';
        $search = trim((string) ($filters['q'] ?? ''));

        $scoped = fn () => User::importEligible()->when($search !== '', function (Builder $query) use ($search) {
            $query->where(fn (Builder $inner) => $this->applySearchTerm($inner, $search));
        });

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $viewData = [
            'search' => $search,
            'queue' => $queue,
            'queueCounts' => collect(self::QUEUES)->mapWithKeys(fn (string $key) => [$key => $this->applyQueue($scoped(), $key)->count()])->all(),
            'pageSize' => (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE),
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'purchasing.import_suppliers', $request),
            'gridColumns' => $this->gridColumns(),
        ];

        // Tabs swap without a full reload; the nav is re-rendered so counts and hrefs stay fresh.
        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('purchasing.import-suppliers._queue_content', $viewData)->render(),
                $queue,
                $request,
                ['nav' => view('purchasing.import-suppliers._queue_nav', $viewData)->render()],
            );
        }

        return view('purchasing.import-suppliers.index', $viewData);
    }

    public function gridData(Request $request): GridResponse
    {
        Gate::authorize('viewImportDirectory', Supplier::class);

        $validated = $request->validate([
            'contact' => ['nullable', 'string', 'in:'.implode(',', self::QUEUES)],
        ]);
        $queue = (string) ($validated['contact'] ?? 'pending');

        $query = $this->applyQueue(User::importEligible(), $queue)
            ->with('supplier')
            ->withExists(['supplierChangeRequests as has_pending_contact' => fn (Builder $q) => $q->contact()->pending()]);

        $gridRequest = GridRequest::fromHttpRequest($request);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('has_pending_contact')->orderBy('users.name');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('users.id');
            },
        );

        $response = GridResponse::fromPage($page, function (User $vendorUser) use ($request): array {
            $profile = $vendorUser->supplier;
            $companyName = $profile?->company_name ?: $vendorUser->name;
            $showUrl = PortalPath::routePath('purchasing.import-suppliers.show', $vendorUser, $request);
            $hasPending = (bool) ($vendorUser->has_pending_contact ?? false);

            $picSubtitle = $profile !== null
                ? collect([$profile->pic_email, $profile->pic_phone])->filter()->implode(' · ')
                : '';

            $picCell = filled($profile?->pic_name)
                ? GridCells::text($profile->pic_name, subtitle: $picSubtitle !== '' ? $picSubtitle : null)
                : GridCells::text(null, formatted: __('supplier_contact.common.not_set'));

            $statusCell = $hasPending
                ? GridCells::status(
                    'pending',
                    StatusHelper::contactRequestLabel('PENDING'),
                    StatusHelper::contactRequestTone('PENDING'),
                )
                : GridCells::text('clear', formatted: '—');

            return GridResponse::row(
                id: $vendorUser->getRouteKey(),
                cells: [
                    'company_name' => GridCells::link(
                        $companyName,
                        $showUrl,
                        subtitle: $vendorUser->email,
                    ),
                    'pic_contact' => $picCell,
                    'contact_status' => $statusCell,
                ],
                actions: [
                    GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: $showUrl,
                        primary: true,
                    ),
                ],
                mmtRef: $companyName,
            );
        });

        PurchasingNavigation::rememberRowWindow('purchasing.import-suppliers.index', $response->rows);

        return $response;
    }

    public function create()
    {
        Gate::authorize('manageImportContact', Supplier::class);

        return view('purchasing.import-suppliers.create');
    }

    public function store(StoreImportSupplierRequest $request, VendorChangeRequestService $service)
    {
        $vendor = $service->registerImportSupplier($request->user(), $request->validated());

        return redirect()->route('purchasing.import-suppliers.show', $vendor)
            ->with('success', __('supplier_contact.register.created'));
    }

    public function show(
        Request $request,
        User $vendor,
        ImportSupplierLegalDocumentService $legalDocuments,
        ImportSupplierScorecardService $scorecardService,
    ) {
        Gate::authorize('viewImportDirectory', Supplier::class);
        abort_unless($vendor->isImportEligible(), 404);

        $vendor->load('supplier');
        $contactRequests = $vendor->supplierChangeRequests()
            ->contact()
            ->with(['reviewer:id,name'])
            ->latest('id')
            ->limit(20)
            ->get();

        $period = ScorecardPeriod::fromInput($request->query('period'));

        return view('purchasing.import-suppliers.show', [
            'vendor' => $vendor,
            'profile' => $vendor->supplier,
            'contactRequests' => $contactRequests,
            'pendingRequest' => $contactRequests->first(fn (SupplierChangeRequest $item) => $item->isPending()),
            'legalSummary' => $legalDocuments->summaryForSupplier($vendor, $period->evaluationDateString()),
            'scorecard' => $scorecardService->evaluate($vendor, $period),
            'recordNav' => PurchasingNavigation::recordWindowNavigation('purchasing.import-suppliers.index', 'purchasing.import-suppliers.show', $vendor->getRouteKey()),
        ]);
    }

    public function updateContact(UpdateImportSupplierContactRequest $request, User $vendor, VendorChangeRequestService $service)
    {
        Gate::authorize('manageImportContact', Supplier::class);
        abort_unless($vendor->isImportEligible(), 404);

        try {
            $service->updateContact($vendor, $request->validated(), $request->user(), $request->validated('reason'));
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('purchasing.import-suppliers.show', $vendor)
            ->with('success', __('supplier_contact.directory.updated'));
    }

    public function approve(Request $request, SupplierChangeRequest $changeRequest, VendorChangeRequestService $service)
    {
        Gate::authorize('manageImportContact', Supplier::class);
        abort_unless($changeRequest->isContactChange(), 404);

        try {
            $service->approve($changeRequest, $request->user());
        } catch (InvalidArgumentException|\DomainException|BusinessRuleViolation $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('purchasing.import-suppliers.show', $changeRequest->supplier)
            ->with('success', __('supplier_contact.directory.approved'));
    }

    public function reject(Request $request, SupplierChangeRequest $changeRequest, VendorChangeRequestService $service)
    {
        Gate::authorize('manageImportContact', Supplier::class);
        abort_unless($changeRequest->isContactChange(), 404);
        $validated = $request->validate(['notes' => ['required', 'string', 'max:1000']], [], [
            'notes' => __('supplier_contact.fields.reject_notes'),
        ]);

        try {
            $service->reject($changeRequest, $request->user(), $validated['notes']);
        } catch (InvalidArgumentException|\DomainException|BusinessRuleViolation $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('purchasing.import-suppliers.show', $changeRequest->supplier)
            ->with('success', __('supplier_contact.directory.rejected'));
    }

    private function applyQueue(Builder $query, string $queue): Builder
    {
        return match ($queue) {
            'pending' => $query->whereHas('supplierChangeRequests', fn (Builder $requests) => $requests->contact()->pending()),
            'missing' => $this->withoutContact($query),
            default => $query,
        };
    }

    private function withoutContact(Builder $query): Builder
    {
        return $query->where(fn (Builder $inner) => $inner
            ->whereDoesntHave('supplier')
            ->orWhereHas('supplier', fn (Builder $profile) => $profile->whereNull('pic_name')->orWhere('pic_name', '')));
    }

    private function applySearchTerm(Builder $query, string $search): void
    {
        GridQueryApplier::applyLike($query, 'users.name', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
        GridQueryApplier::applyLike($query, 'users.email', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
        $query->orWhereHas('supplier', static function (Builder $profile) use ($search): void {
            $profile->where(static function (Builder $fields) use ($search): void {
                GridQueryApplier::applyLike($fields, 'suppliers.company_name', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                GridQueryApplier::applyLike($fields, 'suppliers.pic_name', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
                GridQueryApplier::applyLike($fields, 'suppliers.pic_email', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
                GridQueryApplier::applyLike($fields, 'suppliers.pic_phone', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
            });
        });
    }

    private function gridColumnMap(): GridColumnMap
    {
        $companyDisplaySql = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = users.id LIMIT 1), ''), users.name)";

        return new GridColumnMap([
            GridColumn::text(
                key: 'company_name',
                dbColumn: 'users.name',
                searchable: true,
                sortable: true,
                filterable: true,
                searchUsing: static function (Builder $q, string $search): void {
                    GridQueryApplier::applyLike($q, 'users.name', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                    GridQueryApplier::applyLike($q, 'users.email', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    $q->orWhereHas('supplier', static function (Builder $profile) use ($search): void {
                        GridQueryApplier::applyLike($profile, 'suppliers.company_name', $search, GridFilterCriterion::OP_CONTAINS);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($companyDisplaySql): void {
                    $op = $criterion->op;
                    if ($op === GridFilterCriterion::OP_EMPTY) {
                        $q->whereRaw("TRIM({$companyDisplaySql}) = ''");

                        return;
                    }
                    if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
                        $q->whereRaw("TRIM({$companyDisplaySql}) != ''");

                        return;
                    }
                    $val = $criterion->val;
                    if ($val === null || $val === '') {
                        return;
                    }
                    if ($op === GridFilterCriterion::OP_EQ) {
                        $q->where(static function (Builder $sub) use ($companyDisplaySql, $val): void {
                            $sub->whereRaw("{$companyDisplaySql} = ?", [$val])
                                ->orWhere('users.email', '=', $val);
                        });

                        return;
                    }
                    if ($op === GridFilterCriterion::OP_NEQ) {
                        $q->whereRaw("{$companyDisplaySql} != ?", [$val])
                            ->where('users.email', '!=', $val);

                        return;
                    }
                    $escaped = GridQueryApplier::escapeLike($val, '!');
                    $pattern = match ($op) {
                        GridFilterCriterion::OP_STARTS => $escaped.'%',
                        GridFilterCriterion::OP_ENDS => '%'.$escaped,
                        default => '%'.$escaped.'%',
                    };
                    if ($op === GridFilterCriterion::OP_NOT_CONTAINS) {
                        $q->whereRaw("{$companyDisplaySql} NOT LIKE ? ESCAPE '!'", [$pattern])
                            ->whereRaw("COALESCE(users.email, '') NOT LIKE ? ESCAPE '!'", [$pattern]);

                        return;
                    }
                    $q->where(static function (Builder $sub) use ($companyDisplaySql, $pattern): void {
                        $sub->whereRaw("{$companyDisplaySql} LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("COALESCE(users.email, '') LIKE ? ESCAPE '!'", [$pattern]);
                    });
                },
                sortUsing: static function (Builder $q, string $dir) use ($companyDisplaySql): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("{$companyDisplaySql} {$direction}");
                },
            ),
            GridColumn::text(
                key: 'pic_contact',
                searchable: true,
                sortable: false,
                filterable: true,
                searchUsing: static function (Builder $q, string $search): void {
                    $q->whereHas('supplier', static function (Builder $profile) use ($search): void {
                        $profile->where(static function (Builder $fields) use ($search): void {
                            GridQueryApplier::applyLike($fields, 'suppliers.pic_name', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                            GridQueryApplier::applyLike($fields, 'suppliers.pic_email', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            GridQueryApplier::applyLike($fields, 'suppliers.pic_phone', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        });
                    });
                },
                filterUsing: function (Builder $q, GridFilterCriterion $criterion): void {
                    $op = $criterion->op;
                    if ($op === GridFilterCriterion::OP_EMPTY) {
                        $this->withoutContact($q);

                        return;
                    }
                    if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
                        $q->whereHas('supplier', static fn (Builder $p) => $p->whereNotNull('pic_name')->where('pic_name', '!=', ''));

                        return;
                    }
                    $val = $criterion->val;
                    if ($val === null || $val === '') {
                        return;
                    }
                    $match = static function (Builder $profile) use ($op, $val): void {
                        $profile->where(static function (Builder $fields) use ($op, $val): void {
                            if ($op === GridFilterCriterion::OP_EQ || $op === GridFilterCriterion::OP_NEQ) {
                                $fields->where('suppliers.pic_name', '=', $val)
                                    ->orWhere('suppliers.pic_email', '=', $val)
                                    ->orWhere('suppliers.pic_phone', '=', $val);

                                return;
                            }
                            $mode = in_array($op, [GridFilterCriterion::OP_STARTS, GridFilterCriterion::OP_ENDS], true)
                                ? $op
                                : GridFilterCriterion::OP_CONTAINS;
                            GridQueryApplier::applyLike($fields, 'suppliers.pic_name', $val, $mode, false, 'and');
                            GridQueryApplier::applyLike($fields, 'suppliers.pic_email', $val, $mode, false, 'or');
                            GridQueryApplier::applyLike($fields, 'suppliers.pic_phone', $val, $mode, false, 'or');
                        });
                    };
                    if ($op === GridFilterCriterion::OP_NOT_CONTAINS || $op === GridFilterCriterion::OP_NEQ) {
                        $q->whereDoesntHave('supplier', $match);
                    } else {
                        $q->whereHas('supplier', $match);
                    }
                },
            ),
            GridColumn::enum(
                key: 'contact_status',
                allowedValues: ['pending', 'clear'],
                sortable: true,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    $pending = static fn (Builder $r) => $r->contact()->pending();
                    if ($criterion->op === GridFilterCriterion::OP_IN) {
                        $vals = array_values(array_intersect($criterion->values, ['pending', 'clear']));
                        if ($vals === []) {
                            $q->whereRaw('1 = 0');
                        } elseif (count($vals) === 1) {
                            if ($vals[0] === 'pending') {
                                $q->whereHas('supplierChangeRequests', $pending);
                            } else {
                                $q->whereDoesntHave('supplierChangeRequests', $pending);
                            }
                        }

                        return;
                    }
                    $val = $criterion->val;
                    if (! in_array($val, ['pending', 'clear'], true)) {
                        return;
                    }
                    $wantsPending = ($val === 'pending') === ($criterion->op === GridFilterCriterion::OP_EQ);
                    if ($wantsPending) {
                        $q->whereHas('supplierChangeRequests', $pending);
                    } else {
                        $q->whereDoesntHave('supplierChangeRequests', $pending);
                    }
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $q->orderBy('has_pending_contact', strtolower($dir) === 'asc' ? 'asc' : 'desc');
                },
            ),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumns(): array
    {
        return [
            [
                'field' => 'company_name',
                'headerName' => __('supplier_contact.directory.col_supplier'),
                'type' => 'link',
                'minWidth' => 240,
                'flex' => 1.5,
                'sortable' => true,
                'filter' => 'text',
                'pinned' => 'left',
                'lockPinned' => true,
                'required' => true,
            ],
            [
                'field' => 'pic_contact',
                'headerName' => __('supplier_contact.directory.col_contact'),
                'type' => 'text',
                'minWidth' => 220,
                'flex' => 1.3,
                'sortable' => false,
                'filter' => 'text',
            ],
            [
                'field' => 'contact_status',
                'headerName' => __('supplier_contact.directory.col_status'),
                'type' => 'status',
                'minWidth' => 150,
                'width' => 165,
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'pending', 'label' => StatusHelper::contactRequestLabel('PENDING')],
                    ['value' => 'clear', 'label' => '—'],
                ],
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'width' => 110,
                'minWidth' => 96,
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
            ],
        ];
    }
}
