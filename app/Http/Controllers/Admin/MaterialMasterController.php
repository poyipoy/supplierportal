<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ResolvesMasterDataRoutes;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveMaterialMasterRequest;
use App\Models\MasterDataAuditLog;
use App\Models\MaterialAlias;
use App\Models\MaterialMaster;
use App\Services\Materials\MasterDataDeletionService;
use App\Services\Materials\MaterialCodeNormalizer;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridInlineBatch;
use App\Support\Grid\GridInlineConflictException;
use App\Support\Grid\GridInlineVersion;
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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MaterialMasterController extends Controller
{
    use ResolvesMasterDataRoutes;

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
            rowMapper: fn (MaterialMaster $material): array => $this->mapGridRow($material, $request, $prefix),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inlineSnapshot(MaterialMaster $material): array
    {
        return [
            'material_code' => (string) $material->material_code,
            'raw_category' => $material->raw_category,
            'hs_category' => $material->hs_category,
            'density_profile' => (string) $material->density_profile,
            'manufacturer_scope' => (string) $material->manufacturer_scope,
            'status' => $material->is_active ? 'active' : 'inactive',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapGridRow(MaterialMaster $material, Request $request, string $prefix): array
    {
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

        $snapshot = $this->inlineSnapshot($material);
        $extraOptions = [];
        if (is_string($material->hs_category) && in_array($material->hs_category, MaterialMaster::LEGACY_HS_CATEGORIES, true)) {
            $extraOptions['hs_category'] = [[
                'value' => $material->hs_category,
                'label' => MaterialMaster::hsCategoryLabel($material->hs_category),
            ]];
        }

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
                'inline' => [
                    'editable' => Gate::allows('update', $material),
                    'version' => GridInlineVersion::token($material, $snapshot),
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
    public static function gridColumnDefinitions(): array
    {
        $categoryOptions = array_map(
            static fn (string $cat): array => ['value' => $cat, 'label' => MaterialMaster::hsCategoryLabel($cat)],
            MaterialMaster::HS_CATEGORIES,
        );
        $densityOptions = array_map(
            static fn (string $d): array => [
                'value' => $d,
                'label' => MaterialMaster::densityProfileLabel($d),
                'tone' => $d === MaterialMaster::DENSITY_ALUMINIUM ? 'info' : 'neutral',
            ],
            MaterialMaster::DENSITY_PROFILES,
        );
        $manufacturerOptions = array_map(
            static fn (string $m): array => [
                'value' => $m,
                'label' => MaterialMaster::manufacturerScopeLabel($m),
                'tone' => $m === MaterialMaster::MANUFACTURER_DAIDO ? 'primary' : 'neutral',
            ],
            MaterialMaster::MANUFACTURER_SCOPES,
        );
        $statusOptions = [
            ['value' => 'active', 'label' => __('admin.copy.active'), 'tone' => 'success'],
            ['value' => 'inactive', 'label' => __('admin.copy.inactive'), 'tone' => 'neutral'],
        ];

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
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'required' => true,
                    'maxLength' => 100,
                ],
            ],
            [
                'field' => 'raw_category',
                'headerName' => __('admin.copy.raw_category'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'width' => 175,
                'minWidth' => 130,
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'nullable' => true,
                    'maxLength' => 100,
                ],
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
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'searchable' => true,
                    'nullable' => true,
                    'options' => $categoryOptions,
                ],
            ],
            [
                'field' => 'density_profile',
                'headerName' => __('admin.copy.density'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (array $opt): array => ['value' => $opt['value'], 'label' => $opt['label']],
                    $densityOptions,
                ),
                'sortable' => true,
                'width' => 130,
                'minWidth' => 110,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $densityOptions,
                ],
            ],
            [
                'field' => 'manufacturer_scope',
                'headerName' => __('admin.copy.manufacturer'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (array $opt): array => ['value' => $opt['value'], 'label' => $opt['label']],
                    $manufacturerOptions,
                ),
                'sortable' => true,
                'width' => 145,
                'minWidth' => 120,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $manufacturerOptions,
                ],
            ],
            [
                'field' => 'status',
                'headerName' => __('admin.copy.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (array $opt): array => ['value' => $opt['value'], 'label' => $opt['label']],
                    $statusOptions,
                ),
                'sortable' => true,
                'width' => 125,
                'minWidth' => 105,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $statusOptions,
                ],
            ],
            [
                'field' => 'source_display',
                'headerName' => __('admin.copy.source'),
                'type' => 'text',
                'filter' => 'text',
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
            GridColumn::text('source_display', 'material_masters.source_sheet', searchable: false, filterable: true, sortable: true),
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

    public function inlineUpdate(Request $request, MaterialCodeNormalizer $normalizer): JsonResponse
    {
        Gate::authorize('viewAny', MaterialMaster::class);

        $entries = GridInlineBatch::parse(
            $request,
            ['material_code', 'raw_category', 'hs_category', 'density_profile', 'manufacturer_scope', 'status'],
            GridInlineBatch::ID_INT,
        );
        $prefix = $this->masterRoutePrefix();

        return GridInlineBatch::execute($entries, function (array $entry) use ($request, $prefix, $normalizer): array {
            /** @var MaterialMaster $material */
            $material = MaterialMaster::query()
                ->whereKey($entry['modelId'])
                ->lockForUpdate()
                ->firstOrFail();

            Gate::authorize('update', $material);
            $changes = $entry['changes'];
            if (array_key_exists('status', $changes)) {
                Gate::authorize('toggleStatus', $material);
            }

            $snapshot = $this->inlineSnapshot($material);
            if (! GridInlineVersion::matches($entry['version'], $material, $snapshot)) {
                throw new GridInlineConflictException(
                    __('table.inline.conflict_message'),
                    $this->mapGridRow($material, $request, $prefix),
                );
            }

            $materialCode = array_key_exists('material_code', $changes)
                ? trim((string) ($changes['material_code'] ?? ''))
                : (string) $material->material_code;
            $rawCategory = array_key_exists('raw_category', $changes)
                ? (($rc = trim((string) ($changes['raw_category'] ?? ''))) === '' ? null : $rc)
                : $material->raw_category;
            $hsCategory = array_key_exists('hs_category', $changes)
                ? (($hc = trim((string) ($changes['hs_category'] ?? ''))) === '' ? null : $hc)
                : $material->hs_category;
            $densityProfile = array_key_exists('density_profile', $changes)
                ? trim((string) ($changes['density_profile'] ?? ''))
                : (string) $material->density_profile;
            $manufacturerScope = array_key_exists('manufacturer_scope', $changes)
                ? trim((string) ($changes['manufacturer_scope'] ?? ''))
                : (string) $material->manufacturer_scope;
            $status = array_key_exists('status', $changes)
                ? trim((string) ($changes['status'] ?? ''))
                : ($material->is_active ? 'active' : 'inactive');

            $candidate = [
                'material_code' => $materialCode,
                'normalized_code' => $normalizer->normalize($materialCode),
                'raw_category' => $rawCategory,
                'hs_category' => $hsCategory,
                'density_profile' => $densityProfile,
                'manufacturer_scope' => $manufacturerScope,
                'status' => $status,
            ];

            try {
                $validated = Validator::make($candidate, [
                    'material_code' => ['required', 'string', 'max:100'],
                    'normalized_code' => [
                        'required',
                        'string',
                        'max:100',
                        Rule::unique('material_masters', 'normalized_code')->ignore($material->id),
                    ],
                    'raw_category' => ['nullable', 'string', 'max:100'],
                    'hs_category' => ['nullable', Rule::in(MaterialMaster::VALID_HS_CATEGORIES)],
                    'density_profile' => ['required', Rule::in(MaterialMaster::DENSITY_PROFILES)],
                    'manufacturer_scope' => ['required', Rule::in(MaterialMaster::MANUFACTURER_SCOPES)],
                    'status' => ['required', Rule::in(['active', 'inactive'])],
                ])->validate();
            } catch (ValidationException $e) {
                if (array_key_exists('normalized_code', $e->errors())) {
                    GridInlineBatch::rethrowMappedValidation($e->errors(), ['normalized_code' => 'material_code']);
                }
                throw $e;
            }

            $this->guardCodeAgainstAliases($validated['normalized_code']);

            $before = $material->getAttributes();
            $material->update([
                'material_code' => $validated['material_code'],
                'normalized_code' => $validated['normalized_code'],
                'raw_category' => $validated['raw_category'],
                'hs_category' => $validated['hs_category'],
                'density_profile' => $validated['density_profile'],
                'manufacturer_scope' => $validated['manufacturer_scope'],
                'is_active' => $validated['status'] === 'active',
                'updated_by' => auth()->id(),
            ]);

            $auditAction = array_keys($changes) === ['status']
                ? MasterDataAuditLog::STATUS_CHANGED
                : MasterDataAuditLog::UPDATED;
            MasterDataAuditLog::record($material, $auditAction, $before, $material->getAttributes(), auth()->user());

            return $this->mapGridRow($material->fresh(), $request, $prefix);
        });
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
