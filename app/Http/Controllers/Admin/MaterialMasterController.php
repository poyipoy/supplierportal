<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ResolvesMasterDataRoutes;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveMaterialMasterRequest;
use App\Models\MasterDataAuditLog;
use App\Models\MaterialAlias;
use App\Models\MaterialMaster;
use App\Services\Materials\MasterDataDeletionService;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;

class MaterialMasterController extends Controller
{
    use ResolvesMasterDataRoutes;

    public function data(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', MaterialMaster::class);
        $query = MaterialMaster::query();
        $query->when($request->filled('status'), fn ($q) => $q->where('is_active', $request->string('status')->toString() === 'active'));
        $query->when($request->filled('category'), fn ($q) => $q->where('hs_category', $request->string('category')->toString()));
        $query->when($request->filled('density'), fn ($q) => $q->where('density_profile', $request->string('density')->toString()));
        $query->when($request->filled('manufacturer'), fn ($q) => $q->where('manufacturer_scope', $request->string('manufacturer')->toString()));

        return DataTables::eloquent($query)
            ->defaultOrder(fn ($q) => $q->orderBy('material_code'))
            ->addIndexColumn()
            ->addColumn('hs_category_label', fn (MaterialMaster $material) => $material->hs_category
                ? MaterialMaster::hsCategoryLabel($material->hs_category)
                : '-')
            ->addColumn('density_profile_label', fn (MaterialMaster $material) => MaterialMaster::densityProfileLabel($material->density_profile))
            ->addColumn('manufacturer_scope_label', fn (MaterialMaster $material) => MaterialMaster::manufacturerScopeLabel($material->manufacturer_scope))
            ->addColumn('status_badge', fn (MaterialMaster $material) => $material->is_active
                ? '<span class="ui-status-chip ui-status-chip--success">'.e(__('admin.copy.active')).'</span>'
                : '<span class="ui-status-chip ui-status-chip--neutral">'.e(__('admin.copy.inactive')).'</span>')
            ->addColumn('source_display', fn (MaterialMaster $material) => e(__('admin.copy.source_sheet_row', [
                'sheet' => $material->source_sheet ?? __('admin.copy.admin'),
                'row' => $material->source_row ?? '-',
            ])))
            ->addColumn('updated_date', fn (MaterialMaster $material) => $material->updated_at ? BusinessTime::format($material->updated_at, 'd M Y', false) : '-')
            ->addColumn('action', function (MaterialMaster $material) {
                $payload = e(json_encode([
                    'id' => $material->id,
                    'material_code' => $material->material_code,
                    'raw_category' => $material->raw_category,
                    'hs_category' => $material->hs_category,
                    'density_profile' => $material->density_profile,
                    'manufacturer_scope' => $material->manufacturer_scope,
                    'is_active' => $material->is_active,
                ], JSON_THROW_ON_ERROR));

                $stateLabel = $material->is_active ? __('admin.copy.deactivate_material') : __('admin.copy.activate_material');

                return '<div class="tw:inline-flex tw:items-center tw:gap-1">'
                    .'<button type="button" class="ui-data-action ui-data-action--primary ui-focus-ring btn-edit-material" data-material="'.$payload.'" aria-label="'.e(__('purchasing.action_names.edit_material', ['name' => $material->material_code])).'">'.e(__('admin.copy.edit')).'</button>'
                    .'<div class="dropdown"><button type="button" class="ui-data-action ui-focus-ring dropdown-toggle" data-ui-dropdown-trigger popovertarget="dd-mat-'.$material->id.'" aria-controls="dd-mat-'.$material->id.'" aria-haspopup="menu" aria-expanded="false" aria-label="'.e(__('purchasing.action_names.more_actions_for', ['name' => $material->material_code])).'">'.e(__('admin.copy.more')).'</button>'
                    .'<ul id="dd-mat-'.$material->id.'" popover="auto" data-ui-dropdown-menu class="dropdown-menu dropdown-menu-end"><li><button type="button" class="dropdown-item btn-toggle-material" data-id="'.$material->id.'" data-active="'.($material->is_active ? '0' : '1').'">'.$stateLabel.'</button></li>'
                    .'<li><button type="button" class="dropdown-item tw:text-error btn-delete-material" data-id="'.$material->id.'" data-name="'.e($material->material_code).'">'.e(__('materials.master_data.delete')).'</button></li></ul></div>'
                    .'</div>';
            })
            ->rawColumns(['status_badge', 'action'])
            ->only(['DT_RowIndex', 'material_code', 'raw_category', 'hs_category', 'hs_category_label', 'density_profile', 'density_profile_label', 'manufacturer_scope', 'manufacturer_scope_label', 'status_badge', 'source_display', 'updated_date', 'action'])
            ->toJson();
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Material Masters.
     */
    public function gridData(Request $request): GridResponse
    {
        Gate::authorize('viewAny', MaterialMaster::class);

        $gridRequest = GridRequest::fromHttpRequest($request);
        $query = MaterialMaster::query();

        $statusFilter = trim((string) $request->query('status', ''));
        if (in_array($statusFilter, ['active', 'inactive'], true)) {
            $query->where('material_masters.is_active', $statusFilter === 'active');
        }

        $categoryFilter = trim((string) $request->query('category', ''));
        if ($categoryFilter !== '' && in_array($categoryFilter, MaterialMaster::VALID_HS_CATEGORIES, true)) {
            $query->where('material_masters.hs_category', $categoryFilter);
        }

        $densityFilter = trim((string) $request->query('density', ''));
        if ($densityFilter !== '' && in_array($densityFilter, MaterialMaster::DENSITY_PROFILES, true)) {
            $query->where('material_masters.density_profile', $densityFilter);
        }

        $manufacturerFilter = trim((string) $request->query('manufacturer', ''));
        if ($manufacturerFilter !== '' && in_array($manufacturerFilter, MaterialMaster::MANUFACTURER_SCOPES, true)) {
            $query->where('material_masters.manufacturer_scope', $manufacturerFilter);
        }

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('material_masters.material_code', 'asc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('material_masters.id', 'asc');
            },
        );

        $prefix = $this->masterRoutePrefix();

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (MaterialMaster $material) use ($request, $prefix): array {
                $updateUrl = PortalPath::routePath($prefix.'.material-masters.update', $material, $request);
                $statusUrl = PortalPath::routePath($prefix.'.material-masters.status', $material, $request);
                $destroyUrl = PortalPath::routePath($prefix.'.material-masters.destroy', $material, $request);

                $actions = [
                    GridAction::make(
                        key: 'edit_material',
                        label: __('admin.copy.edit'),
                        url: $updateUrl,
                        method: 'PUT',
                        primary: true,
                        tone: 'primary',
                        icon: 'pencil',
                    ),
                    GridAction::make(
                        key: 'toggle_material',
                        label: $material->is_active ? __('admin.copy.deactivate_material') : __('admin.copy.activate_material'),
                        url: $statusUrl,
                        method: 'PATCH',
                        icon: 'power',
                    ),
                    GridAction::make(
                        key: 'delete_material',
                        label: __('materials.master_data.delete'),
                        url: $destroyUrl,
                        method: 'DELETE',
                        tone: 'danger',
                        icon: 'trash-2',
                    ),
                ];

                return GridResponse::row(
                    id: (string) $material->id,
                    cells: [
                        'material_code' => GridCells::text($material->material_code, $material->material_code),
                        'raw_category' => GridCells::text($material->raw_category, $material->raw_category ?: '—'),
                        'hs_category' => GridCells::text(
                            $material->hs_category,
                            $material->hs_category ? MaterialMaster::hsCategoryLabel($material->hs_category) : '—'
                        ),
                        'density_profile' => GridCells::status(
                            $material->density_profile,
                            MaterialMaster::densityProfileLabel($material->density_profile),
                            $material->density_profile === MaterialMaster::DENSITY_ALUMINIUM ? 'info' : 'neutral'
                        ),
                        'manufacturer_scope' => GridCells::status(
                            $material->manufacturer_scope,
                            MaterialMaster::manufacturerScopeLabel($material->manufacturer_scope),
                            $material->manufacturer_scope === MaterialMaster::MANUFACTURER_DAIDO ? 'primary' : 'neutral'
                        ),
                        'status' => GridCells::status(
                            $material->is_active ? 'active' : 'inactive',
                            $material->is_active ? __('admin.copy.active') : __('admin.copy.inactive'),
                            $material->is_active ? 'success' : 'neutral',
                            $material->is_active ? 'circle-check' : 'minus'
                        ),
                        'source_display' => GridCells::text(
                            $material->source_sheet,
                            __('admin.copy.source_sheet_row', [
                                'sheet' => $material->source_sheet ?? __('admin.copy.admin'),
                                'row' => $material->source_row ?? '-',
                            ])
                        ),
                        'updated_at' => GridCells::date(
                            $material->updated_at ? BusinessTime::toBusiness($material->updated_at)->toDateString() : null,
                            $material->updated_at ? BusinessTime::format($material->updated_at, 'd M Y', false) : '—'
                        ),
                    ],
                    actions: $actions,
                    extraMeta: [
                        'material' => [
                            'id' => $material->id,
                            'material_code' => $material->material_code,
                            'raw_category' => $material->raw_category,
                            'hs_category' => $material->hs_category,
                            'density_profile' => $material->density_profile,
                            'manufacturer_scope' => $material->manufacturer_scope,
                            'is_active' => (bool) $material->is_active,
                            'next_active' => $material->is_active ? 0 : 1,
                            'update_url' => $updateUrl,
                            'status_url' => $statusUrl,
                            'destroy_url' => $destroyUrl,
                        ],
                    ],
                );
            },
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function gridColumnDefinitions(): array
    {
        $categoryOptions = array_map(
            static fn (string $cat): array => ['value' => $cat, 'label' => MaterialMaster::hsCategoryLabel($cat)],
            MaterialMaster::HS_CATEGORIES,
        );
        $densityOptions = array_map(
            static fn (string $d): array => ['value' => $d, 'label' => MaterialMaster::densityProfileLabel($d)],
            MaterialMaster::DENSITY_PROFILES,
        );
        $manufacturerOptions = array_map(
            static fn (string $m): array => ['value' => $m, 'label' => MaterialMaster::manufacturerScopeLabel($m)],
            MaterialMaster::MANUFACTURER_SCOPES,
        );

        return [
            [
                'field' => 'material_code',
                'headerName' => __('admin.copy.material_code'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 170,
                'minWidth' => 140,
            ],
            [
                'field' => 'raw_category',
                'headerName' => __('admin.copy.raw_category'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'width' => 175,
                'minWidth' => 130,
            ],
            [
                'field' => 'hs_category',
                'headerName' => __('admin.copy.hs_category'),
                'type' => 'text',
                'filter' => 'select',
                'filterOptions' => $categoryOptions,
                'sortable' => true,
                'width' => 230,
                'minWidth' => 170,
            ],
            [
                'field' => 'density_profile',
                'headerName' => __('admin.copy.density'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => $densityOptions,
                'sortable' => true,
                'width' => 130,
                'minWidth' => 110,
            ],
            [
                'field' => 'manufacturer_scope',
                'headerName' => __('admin.copy.manufacturer'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => $manufacturerOptions,
                'sortable' => true,
                'width' => 145,
                'minWidth' => 120,
            ],
            [
                'field' => 'status',
                'headerName' => __('admin.copy.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'active', 'label' => __('admin.copy.active')],
                    ['value' => 'inactive', 'label' => __('admin.copy.inactive')],
                ],
                'sortable' => true,
                'width' => 125,
                'minWidth' => 105,
            ],
            [
                'field' => 'source_display',
                'headerName' => __('admin.copy.source'),
                'type' => 'text',
                'filter' => false,
                'sortable' => true,
                'width' => 155,
                'minWidth' => 120,
            ],
            [
                'field' => 'updated_at',
                'headerName' => __('admin.copy.updated'),
                'type' => 'date',
                'filter' => 'date',
                'sortable' => true,
                'width' => 130,
                'minWidth' => 115,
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
                'width' => 155,
                'minWidth' => 135,
                'align' => 'right',
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text(
                key: 'material_code',
                dbColumn: 'material_masters.material_code',
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->where(static function (Builder $sub) use ($term): void {
                        GridQueryApplier::applyLike($sub, 'material_masters.material_code', $term);
                        $sub->orWhereHas('aliases', static function (Builder $rel) use ($term): void {
                            $rel->where(static function (Builder $aliasSub) use ($term): void {
                                GridQueryApplier::applyLike($aliasSub, 'material_aliases.alias', $term);
                                GridQueryApplier::applyLike($aliasSub, 'material_aliases.normalized_alias', $term, boolean: 'or');
                            });
                        });
                    });
                },
            ),
            GridColumn::text('raw_category', 'material_masters.raw_category', searchable: true, filterable: true, sortable: true),
            GridColumn::enum('hs_category', 'material_masters.hs_category', MaterialMaster::VALID_HS_CATEGORIES, searchable: true, filterable: true, sortable: true),
            GridColumn::enum('density_profile', 'material_masters.density_profile', MaterialMaster::DENSITY_PROFILES, searchable: false, filterable: true, sortable: true),
            GridColumn::enum('manufacturer_scope', 'material_masters.manufacturer_scope', MaterialMaster::MANUFACTURER_SCOPES, searchable: false, filterable: true, sortable: true),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'material_masters.is_active',
                allowedValues: ['active', 'inactive'],
                searchable: false,
                filterable: true,
                sortable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    if ($criterion->op === GridFilterCriterion::OP_IN) {
                        $bools = array_map(static fn (string $v): bool => $v === 'active', $criterion->values);
                        if ($bools !== []) {
                            $q->whereIn('material_masters.is_active', $bools);
                        }

                        return;
                    }
                    if ($criterion->val === null) {
                        return;
                    }
                    $active = $criterion->val === 'active';
                    $q->where('material_masters.is_active', $criterion->op === GridFilterCriterion::OP_NEQ ? '!=' : '=', $active);
                },
            ),
            GridColumn::text('source_display', 'material_masters.source_sheet', searchable: false, filterable: false, sortable: true),
            GridColumn::datetime('updated_at', 'material_masters.updated_at', filterable: true, sortable: true),
        ]);
    }

    public function store(SaveMaterialMasterRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $this->guardCodeAgainstAliases($validated['normalized_code']);

        DB::transaction(function () use ($validated): void {
            $material = MaterialMaster::create([
                ...$validated,
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]);
            MasterDataAuditLog::record($material, MasterDataAuditLog::CREATED, null, $material->getAttributes(), auth()->user());
        });

        return redirect()->to($this->masterIndexUrl('materials'))
            ->with('success', __('admin.copy.material_master_successfully_created'));
    }

    public function update(
        SaveMaterialMasterRequest $request,
        MaterialMaster $materialMaster,
    ): RedirectResponse {
        $validated = $request->validated();
        $this->guardCodeAgainstAliases($validated['normalized_code']);

        DB::transaction(function () use ($validated, $materialMaster): void {
            $before = $materialMaster->getAttributes();
            $materialMaster->update([
                ...$validated,
                'updated_by' => auth()->id(),
            ]);
            MasterDataAuditLog::record($materialMaster, MasterDataAuditLog::UPDATED, $before, $materialMaster->getAttributes(), auth()->user());
        });

        return redirect()->to($this->masterIndexUrl('materials'))
            ->with('success', __('admin.copy.material_master_successfully_updated'));
    }

    public function status(Request $request, MaterialMaster $materialMaster): JsonResponse
    {
        Gate::authorize('toggleStatus', $materialMaster);
        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        DB::transaction(function () use ($validated, $materialMaster): void {
            $before = $materialMaster->getAttributes();
            $materialMaster->update([
                'is_active' => $validated['is_active'],
                'updated_by' => auth()->id(),
            ]);
            MasterDataAuditLog::record($materialMaster, MasterDataAuditLog::STATUS_CHANGED, $before, $materialMaster->getAttributes(), auth()->user());
        });

        return response()->json(['success' => true]);
    }

    /**
     * Q3 guarded hard delete: refused (422, audited) while referenced.
     */
    public function destroy(MaterialMaster $materialMaster, MasterDataDeletionService $deletion): JsonResponse
    {
        Gate::authorize('delete', $materialMaster);
        $outcome = $deletion->delete($materialMaster, auth()->user());

        if (! $outcome->deleted) {
            return response()->json(['message' => __('materials.master_data.delete_refused_material', [
                'pr_items' => $outcome->counts['pr_items'] ?? 0,
                'aliases' => $outcome->counts['aliases'] ?? 0,
                'reference_prices' => $outcome->counts['reference_prices'] ?? 0,
            ]), 'counts' => $outcome->counts], 422);
        }

        return response()->json(['success' => true, 'message' => __('materials.master_data.deleted')]);
    }

    private function guardCodeAgainstAliases(string $normalizedCode): void
    {
        if (MaterialAlias::where('normalized_alias', $normalizedCode)->exists()) {
            throw ValidationException::withMessages([
                'material_code' => __('admin.copy.this_material_code_is_already_used_as_an_alias'),
            ]);
        }
    }
}
