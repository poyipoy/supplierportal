<?php

namespace App\Http\Controllers\Supplier;

use App\Exceptions\BusinessRuleArgumentException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Supplier\StoreGoodsLocationRequest;
use App\Models\SupplierGoodsLocation;
use App\Models\User;
use App\Services\Procurement\PreshipmentInspectionService;
use App\Services\UserPreferenceService;
use App\Support\CountryCatalog;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridInlineBatch;
use App\Support\Grid\GridInlineConflictException;
use App\Support\Grid\GridInlineVersion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use App\Support\Procurement\PreshipmentValidation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class GoodsLocationController extends Controller
{
    public function __construct(
        protected PreshipmentInspectionService $preshipmentService
    ) {}

    public function index(Request $request, UserPreferenceService $preferences): View
    {
        Gate::authorize('viewAny', SupplierGoodsLocation::class);
        $supplierId = (int) auth()->id();

        $search = trim((string) $request->query('search', ''));
        $activeCount = SupplierGoodsLocation::query()->forSupplier($supplierId)->count();
        $countries = CountryCatalog::options();
        $maxLocations = SupplierGoodsLocation::MAX_ACTIVE_PER_SUPPLIER;

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        return view('supplier.goods-locations.index', [
            'activeCount' => $activeCount,
            'countries' => $countries,
            'maxLocations' => $maxLocations,
            'initialSearch' => $search,
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'supplier.goods_locations', $request),
            'gridColumns' => $this->gridColumnDefinitions(),
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Supplier Goods Locations.
     * STRICT ISOLATION: scoped to `supplier_goods_locations.supplier_id = auth()->id()`.
     */
    public function gridData(Request $request): GridResponse
    {
        Gate::authorize('viewAny', SupplierGoodsLocation::class);
        $supplierId = (int) auth()->id();
        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = SupplierGoodsLocation::query()->forSupplier($supplierId);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('supplier_goods_locations.is_default')
                    ->orderBy('supplier_goods_locations.name');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('supplier_goods_locations.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: fn (SupplierGoodsLocation $loc): array => $this->mapGridRow($loc, $request),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inlineSnapshot(SupplierGoodsLocation $loc): array
    {
        $normalizedCountry = CountryCatalog::normalizeCode($loc->country);

        return [
            'name' => (string) $loc->name,
            'address' => (string) $loc->address,
            'city' => (string) $loc->city,
            'country' => $normalizedCountry ?? (string) ($loc->country ?? ''),
            'contact' => $loc->contact !== null && trim((string) $loc->contact) !== '' ? (string) $loc->contact : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapGridRow(SupplierGoodsLocation $loc, Request $request): array
    {
        $normalizedCountry = CountryCatalog::normalizeCode($loc->country);
        $updateUrl = PortalPath::routePath('supplier.goods-locations.update', $loc, $request);
        $defaultUrl = PortalPath::routePath('supplier.goods-locations.default', $loc, $request);
        $destroyUrl = PortalPath::routePath('supplier.goods-locations.destroy', $loc, $request);

        $contactMeta = implode(' · ', array_filter([$loc->telephone, $loc->email]));

        $actions = [
            GridAction::make(
                key: 'edit_location',
                label: __('shipments.preshipment.locations_edit'),
                url: $updateUrl,
                method: 'PUT',
                primary: true,
                tone: 'primary',
                icon: 'pencil',
            ),
        ];
        if (! $loc->is_default) {
            $actions[] = GridAction::make(
                key: 'set_default',
                label: __('shipments.preshipment.locations_set_default'),
                url: $defaultUrl,
                method: 'POST',
                tone: 'default',
                icon: 'star',
            );
        }
        $actions[] = GridAction::make(
            key: 'delete_location',
            label: __('shipments.mtc.remove'),
            url: $destroyUrl,
            method: 'DELETE',
            tone: 'danger',
            confirm: true,
            confirmTitle: __('shipments.preshipment.locations_delete_confirm_title'),
            confirmMessage: __('shipments.preshipment.locations_delete_confirm_body'),
            icon: 'trash-2',
        );

        $snapshot = $this->inlineSnapshot($loc);
        $extraOptions = [];
        if ($loc->country && $normalizedCountry === null) {
            $extraOptions['country'] = [[
                'value' => (string) $loc->country,
                'label' => (string) $loc->country,
            ]];
        }

        return GridResponse::row(
            id: $loc->getRouteKey(),
            cells: [
                'name' => GridCells::text(
                    raw: $loc->name,
                    formatted: $loc->name,
                    subtitle: $loc->is_default ? __('shipments.preshipment.location_default_tag') : null,
                    subtitleTone: $loc->is_default ? 'info' : null,
                ),
                'address' => GridCells::text($loc->address, $loc->address ?: '—', $loc->address),
                'city' => GridCells::text($loc->city, $loc->city ?: '—'),
                'country' => GridCells::text($loc->country, CountryCatalog::label($loc->country)),
                'contact' => GridCells::text(
                    raw: $loc->contact,
                    formatted: $loc->contact ?: '—',
                    subtitle: $contactMeta !== '' ? $contactMeta : null,
                ),
            ],
            actions: $actions,
            mmtRef: $loc->name,
            extraMeta: [
                'location' => [
                    'hash' => $loc->getRouteKey(),
                    'update_url' => $updateUrl,
                    'name' => $loc->name,
                    'contact' => $loc->contact,
                    'address' => $loc->address,
                    'city' => $loc->city,
                    'country' => $normalizedCountry ?? '',
                    'country_unmapped' => $loc->country && $normalizedCountry === null ? $loc->country : '',
                    'telephone' => $loc->telephone,
                    'mobile' => $loc->mobile,
                    'fax' => $loc->fax,
                    'email' => $loc->email,
                    'is_default' => (bool) $loc->is_default,
                ],
                'inline' => [
                    'editable' => Gate::allows('update', $loc),
                    'version' => GridInlineVersion::token($loc, $snapshot),
                    'values' => $snapshot,
                    'disabled_fields' => [],
                    ...($extraOptions !== [] ? ['extra_options' => $extraOptions] : []),
                ],
            ],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        $countryOptions = collect(CountryCatalog::options())
            ->map(static fn (string $label, string $code): array => [
                'value' => $code,
                'label' => $label,
                'sublabel' => $code,
            ])
            ->values()
            ->all();

        return [
            [
                'field' => 'name',
                'headerName' => __('shipments.preshipment.name'),
                'type' => 'text',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 210,
                'minWidth' => 165,
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'required' => true,
                    'maxLength' => 191,
                ],
            ],
            [
                'field' => 'address',
                'headerName' => __('shipments.preshipment.address'),
                'type' => 'text',
                'sortable' => false,
                'filter' => 'text',
                'flex' => 1.5,
                'minWidth' => 200,
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'required' => true,
                    'maxLength' => 1000,
                ],
            ],
            [
                'field' => 'city',
                'headerName' => __('shipments.preshipment.city'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'width' => 150,
                'minWidth' => 120,
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'required' => true,
                    'maxLength' => 120,
                ],
            ],
            [
                'field' => 'country',
                'headerName' => __('shipments.preshipment.country'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'width' => 155,
                'minWidth' => 120,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'searchable' => true,
                    'required' => true,
                    'options' => $countryOptions,
                ],
            ],
            [
                'field' => 'contact',
                'headerName' => __('shipments.preshipment.contact'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.1,
                'minWidth' => 170,
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'nullable' => true,
                    'maxLength' => 150,
                ],
            ],
            [
                'field' => 'actions',
                'headerName' => __('shipments.copy.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 176,
                'minWidth' => 150,
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text('name', 'supplier_goods_locations.name', searchable: true, filterable: true, sortable: true),
            GridColumn::text('address', 'supplier_goods_locations.address', searchable: true, filterable: true, sortable: false),
            GridColumn::text('city', 'supplier_goods_locations.city', searchable: true, filterable: true, sortable: true),
            GridColumn::text('country', 'supplier_goods_locations.country', searchable: true, filterable: true, sortable: true),
            GridColumn::text('contact', 'supplier_goods_locations.contact', searchable: true, filterable: true, sortable: true),
        ]);
    }

    public function options(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SupplierGoodsLocation::class);

        return response()->json($this->preshipmentService->locationOptionsFor($request->user()));
    }

    public function store(StoreGoodsLocationRequest $request): RedirectResponse|JsonResponse
    {
        Gate::authorize('create', SupplierGoodsLocation::class);

        try {
            $location = $this->preshipmentService->createLocation($request->user(), $request->validated());
            $message = __('shipments.preshipment.location_created');

            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => true,
                    'message' => $message,
                    'created_hash' => $location->getRouteKey(),
                    ...$this->preshipmentService->locationOptionsFor($request->user()),
                ], 201);
            }

            return redirect()->route('supplier.goods-locations.index')
                ->with('success', $message);
        } catch (BusinessRuleArgumentException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'errors' => [
                        'limit' => [$exception->getMessage()],
                    ],
                ], 422);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        }
    }

    public function update(StoreGoodsLocationRequest $request, SupplierGoodsLocation $goodsLocation): RedirectResponse|JsonResponse
    {
        Gate::authorize('update', $goodsLocation);

        $updated = $this->preshipmentService->updateLocation($goodsLocation, $request->user(), $request->validated());
        $message = __('shipments.preshipment.location_updated');

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'updated_hash' => $updated->getRouteKey(),
                ...$this->preshipmentService->locationOptionsFor($request->user()),
            ]);
        }

        return redirect()->route('supplier.goods-locations.index')
            ->with('success', $message);
    }

    public function inlineUpdate(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SupplierGoodsLocation::class);
        $supplierId = (int) auth()->id();

        $entries = GridInlineBatch::parse(
            $request,
            ['name', 'address', 'city', 'country', 'contact'],
            GridInlineBatch::ID_HASHID,
        );

        return GridInlineBatch::execute($entries, function (array $entry) use ($request, $supplierId): array {
            User::query()->whereKey($supplierId)->lockForUpdate()->firstOrFail();

            $location = SupplierGoodsLocation::query()
                ->whereKey($entry['modelId'])
                ->where('supplier_id', $supplierId)
                ->first();

            if (! $location instanceof SupplierGoodsLocation) {
                throw new ModelNotFoundException;
            }

            Gate::authorize('update', $location);

            $snapshot = $this->inlineSnapshot($location);
            if (! GridInlineVersion::matches($entry['version'], $location, $snapshot)) {
                throw new GridInlineConflictException(
                    __('table.inline.conflict_message'),
                    $this->mapGridRow($location, $request),
                );
            }

            $changes = $entry['changes'];
            $countryChanged = array_key_exists('country', $changes);
            $countryVal = $countryChanged
                ? (($c = trim((string) ($changes['country'] ?? ''))) === '' ? null : strtoupper($c))
                : ($snapshot['country'] !== '' ? $snapshot['country'] : null);

            $contactVal = array_key_exists('contact', $changes)
                ? (($ct = trim((string) ($changes['contact'] ?? ''))) === '' ? null : $ct)
                : $location->contact;

            $candidate = [
                'name' => array_key_exists('name', $changes)
                    ? trim((string) ($changes['name'] ?? ''))
                    : (string) $location->name,
                'address' => array_key_exists('address', $changes)
                    ? trim((string) ($changes['address'] ?? ''))
                    : (string) $location->address,
                'city' => array_key_exists('city', $changes)
                    ? trim((string) ($changes['city'] ?? ''))
                    : (string) $location->city,
                'country' => $countryVal,
                'contact' => $contactVal,
            ];

            $allRules = PreshipmentValidation::locationRules();
            $rules = [
                'name' => $allRules['name'],
                'address' => $allRules['address'],
                'city' => $allRules['city'],
                'country' => (! $countryChanged && CountryCatalog::normalizeCode($location->country) === null && filled($location->country))
                    ? ['required', 'string', 'max:100']
                    : $allRules['country'],
                'contact' => $allRules['contact'],
            ];

            $validated = Validator::make($candidate, $rules)->validate();

            $updated = $this->preshipmentService->updateLocation($location, $request->user(), [
                ...$validated,
                'telephone' => $location->telephone,
                'mobile' => $location->mobile,
                'fax' => $location->fax,
                'email' => $location->email,
            ]);

            return $this->mapGridRow($updated, $request);
        });
    }

    public function setDefault(Request $request, SupplierGoodsLocation $goodsLocation): RedirectResponse|JsonResponse
    {
        Gate::authorize('setDefault', $goodsLocation);

        $updated = $this->preshipmentService->setDefaultLocation($goodsLocation, $request->user());
        $message = __('shipments.preshipment.location_default_updated');

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'default_hash' => $updated->getRouteKey(),
                ...$this->preshipmentService->locationOptionsFor($request->user()),
            ]);
        }

        return redirect()->route('supplier.goods-locations.index')
            ->with('success', $message);
    }

    public function destroy(Request $request, SupplierGoodsLocation $goodsLocation): RedirectResponse|JsonResponse
    {
        Gate::authorize('delete', $goodsLocation);

        $deletedHash = $goodsLocation->getRouteKey();
        $this->preshipmentService->deleteLocation($goodsLocation, $request->user());
        $message = __('shipments.preshipment.location_deleted');

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'deleted_hash' => $deletedHash,
                ...$this->preshipmentService->locationOptionsFor($request->user()),
            ]);
        }

        return redirect()->route('supplier.goods-locations.index')
            ->with('success', $message);
    }
}
