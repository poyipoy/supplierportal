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
