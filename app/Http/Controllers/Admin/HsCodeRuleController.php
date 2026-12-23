<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ResolvesMasterDataRoutes;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveHsCodeRuleRequest;
use App\Models\HsCodeRule;
use App\Models\MasterDataAuditLog;
use App\Models\MaterialMaster;
use App\Models\PrItem;
use App\Services\Materials\HsCodeRuleConflictDetector;
use App\Services\Materials\MasterDataDeletionService;
use App\Support\BusinessTime;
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
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HsCodeRuleController extends Controller
{
    use ResolvesMasterDataRoutes;

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for HS Code Rules.
     */
    public function gridData(Request $request): GridResponse
    {
        Gate::authorize('viewAny', HsCodeRule::class);

        $gridRequest = GridRequest::fromHttpRequest($request);
        $query = HsCodeRule::query();

        $statusFilter = trim((string) $request->query('status', ''));
        if ($statusFilter !== '' && in_array($statusFilter, HsCodeRule::STATUSES, true)) {
            $query->where('hs_code_rules.status', $statusFilter);
        }

        $categoryFilter = trim((string) $request->query('category', ''));
        if ($categoryFilter !== '' && in_array($categoryFilter, MaterialMaster::VALID_HS_CATEGORIES, true)) {
            $query->where('hs_code_rules.material_category', $categoryFilter);
        }

        $shapeFilter = trim((string) $request->query('shape', ''));
        if ($shapeFilter !== '' && in_array($shapeFilter, PrItem::SHAPES, true)) {
            $query->where('hs_code_rules.shape', $shapeFilter);
        }

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('hs_code_rules.priority', 'asc')->orderBy('hs_code_rules.id', 'asc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('hs_code_rules.id', 'asc');
            },
        );

        $prefix = $this->masterRoutePrefix();

        return GridResponse::fromPage(
            page: $page,
            rowMapper: fn (HsCodeRule $rule): array => $this->mapGridRow($rule, $request, $prefix),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inlineSnapshot(HsCodeRule $rule): array
    {
        return [
            'hs_code' => (string) $rule->hs_code,
            'material_category' => (string) $rule->material_category,
            'shape' => (string) $rule->shape,
            'priority' => (string) $rule->priority,
            'status' => (string) $rule->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapGridRow(HsCodeRule $rule, Request $request, string $prefix): array
    {
        $updateUrl = PortalPath::routePath($prefix.'.hs-code-rules.update', $rule, $request);
        $statusUrl = PortalPath::routePath($prefix.'.hs-code-rules.status', $rule, $request);
        $destroyUrl = PortalPath::routePath($prefix.'.hs-code-rules.destroy', $rule, $request);

        $statusTone = match ($rule->status) {
            HsCodeRule::STATUS_ACTIVE => 'success',
            HsCodeRule::STATUS_CONFLICT => 'error',
            default => 'neutral',
        };
        $statusLabel = match ($rule->status) {
            HsCodeRule::STATUS_ACTIVE => __('admin.copy.active'),
            HsCodeRule::STATUS_CONFLICT => __('admin.copy.conflict'),
            default => __('admin.copy.inactive'),
        };
        $statusIcon = match ($rule->status) {
            HsCodeRule::STATUS_ACTIVE => 'circle-check',
            HsCodeRule::STATUS_CONFLICT => 'triangle-alert',
            default => 'minus',
        };
        $sourceDisplay = collect($rule->source_refs)
            ->map(static function (mixed $ref): string {
                if (is_array($ref)) {
                    $entries = is_array($ref['entries'] ?? null) ? $ref['entries'] : [];

                    return basename((string) ($ref['file'] ?? __('admin.copy.admin'))).' #'.implode(',', $entries);
                }

                return is_scalar($ref) ? (string) $ref : '';
            })
            ->filter(static fn (string $entry): bool => $entry !== '')
            ->join(', ') ?: __('admin.copy.admin');
        $conditionsText = $this->conditionSummary($rule->conditions);

        $actions = [
            GridAction::make(
                key: 'edit_rule',
                label: __('admin.copy.edit'),
                url: $updateUrl,
                method: 'PUT',
                primary: true,
                tone: 'primary',
                icon: 'pencil',
            ),
            GridAction::make(
                key: 'toggle_rule',
                label: $rule->status === HsCodeRule::STATUS_ACTIVE ? __('admin.copy.deactivate_rule') : __('admin.copy.activate_rule'),
                url: $statusUrl,
                method: 'PATCH',
                icon: 'power',
            ),
            GridAction::make(
                key: 'delete_rule',
                label: __('materials.master_data.delete'),
                url: $destroyUrl,
                method: 'DELETE',
                tone: 'danger',
                icon: 'trash-2',
            ),
        ];

        $snapshot = $this->inlineSnapshot($rule);
        $extraOptions = [];
        if (is_string($rule->material_category) && in_array($rule->material_category, MaterialMaster::LEGACY_HS_CATEGORIES, true)) {
            $extraOptions['material_category'] = [[
                'value' => $rule->material_category,
                'label' => MaterialMaster::hsCategoryLabel($rule->material_category),
            ]];
        }
        if ($rule->status === HsCodeRule::STATUS_CONFLICT) {
            $extraOptions['status'] = [[
                'value' => HsCodeRule::STATUS_CONFLICT,
                'label' => $statusLabel,
                'tone' => 'error',
            ]];
        }

        return GridResponse::row(
            id: (string) $rule->id,
            cells: [
                'hs_code' => GridCells::text($rule->hs_code, $rule->hs_code),
                'material_category' => GridCells::text(
                    $rule->material_category,
                    MaterialMaster::hsCategoryLabel($rule->material_category)
                ),
                'shape' => GridCells::status($rule->shape, PrItem::shapeLabel($rule->shape), 'neutral'),
                'conditions' => GridCells::text($conditionsText, $conditionsText, $conditionsText !== '-' ? $conditionsText : null),
                'priority' => GridCells::number((int) $rule->priority, (string) $rule->priority, 0),
                'status' => GridCells::status($rule->status, $statusLabel, $statusTone, $statusIcon),
                'source_display' => GridCells::text($sourceDisplay, $sourceDisplay),
                'updated_at' => GridCells::date(
                    $rule->updated_at ? BusinessTime::toBusiness($rule->updated_at)->toDateString() : null,
                    $rule->updated_at ? BusinessTime::format($rule->updated_at, 'd M Y', false) : '—'
                ),
            ],
            actions: $actions,
            extraMeta: [
                'rule' => [
                    'id' => $rule->id,
                    'hs_code' => $rule->hs_code,
                    'material_category' => $rule->material_category,
                    'shape' => $rule->shape,
                    'conditions' => $rule->conditions,
                    'priority' => $rule->priority,
                    'status' => $rule->status,
                    'next_status' => $rule->status === HsCodeRule::STATUS_ACTIVE ? HsCodeRule::STATUS_INACTIVE : HsCodeRule::STATUS_ACTIVE,
                    'notes' => $rule->notes,
                    'update_url' => $updateUrl,
                    'status_url' => $statusUrl,
                    'destroy_url' => $destroyUrl,
                ],
                'inline' => [
                    'editable' => Gate::allows('update', $rule),
                    'version' => GridInlineVersion::token($rule, $snapshot),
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
        $shapeOptions = array_map(
            static fn (string $shape): array => ['value' => $shape, 'label' => PrItem::shapeLabel($shape), 'tone' => 'neutral'],
            PrItem::SHAPES,
        );
        $inlineStatusOptions = [
            ['value' => HsCodeRule::STATUS_ACTIVE, 'label' => __('admin.copy.active'), 'tone' => 'success'],
            ['value' => HsCodeRule::STATUS_INACTIVE, 'label' => __('admin.copy.inactive'), 'tone' => 'neutral'],
        ];

        return [
            [
                'field' => 'hs_code',
                'headerName' => 'HS Code',
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 150,
                'minWidth' => 125,
                'inline' => [
                    'editable' => true,
                    'editor' => 'text',
                    'required' => true,
                    'maxLength' => 16,
                ],
            ],
            [
                'field' => 'material_category',
                'headerName' => __('admin.copy.category'),
                'type' => 'text',
                'filter' => 'select',
                'filterOptions' => $categoryOptions,
                'sortable' => true,
                'width' => 225,
                'minWidth' => 165,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'searchable' => true,
                    'required' => true,
                    'options' => $categoryOptions,
                ],
            ],
            [
                'field' => 'shape',
                'headerName' => __('admin.copy.shape'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (array $opt): array => ['value' => $opt['value'], 'label' => $opt['label']],
                    $shapeOptions,
                ),
                'sortable' => true,
                'width' => 125,
                'minWidth' => 105,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $shapeOptions,
                ],
            ],
            [
                'field' => 'conditions',
                'headerName' => __('admin.copy.dimension_conditions'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 240,
                'minWidth' => 160,
            ],
            [
                'field' => 'priority',
                'headerName' => __('admin.copy.priority'),
                'type' => 'number',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'center',
                'width' => 110,
                'minWidth' => 96,
                'inline' => [
                    'editable' => true,
                    'editor' => 'number',
                    'required' => true,
                    'min' => 1,
                    'max' => 65535,
                    'step' => '1',
                ],
            ],
            [
                'field' => 'status',
                'headerName' => __('admin.copy.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => HsCodeRule::STATUS_ACTIVE, 'label' => __('admin.copy.active')],
                    ['value' => HsCodeRule::STATUS_INACTIVE, 'label' => __('admin.copy.inactive')],
                    ['value' => HsCodeRule::STATUS_CONFLICT, 'label' => __('admin.copy.conflict')],
                ],
                'sortable' => true,
                'width' => 125,
                'minWidth' => 105,
                'inline' => [
                    'editable' => true,
                    'editor' => 'select',
                    'required' => true,
                    'options' => $inlineStatusOptions,
                ],
            ],
            [
                'field' => 'source_display',
                'headerName' => __('admin.copy.source'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 160,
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
            GridColumn::text('hs_code', 'hs_code_rules.hs_code', searchable: true, filterable: true, sortable: true),
            GridColumn::enum('material_category', 'hs_code_rules.material_category', MaterialMaster::VALID_HS_CATEGORIES, searchable: true, filterable: true, sortable: true),
            GridColumn::enum('shape', 'hs_code_rules.shape', PrItem::SHAPES, searchable: true, filterable: true, sortable: true),
            GridColumn::text(
                key: 'conditions',
                dbColumn: null,
                searchable: false,
                filterable: true,
                sortable: false,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryText($q, "COALESCE(CAST(hs_code_rules.conditions AS CHAR), '')", $criterion);
                },
            ),
            GridColumn::number('priority', 'hs_code_rules.priority', searchable: false, filterable: true, sortable: true),
            GridColumn::enum('status', 'hs_code_rules.status', HsCodeRule::STATUSES, searchable: false, filterable: true, sortable: true),
            GridColumn::text(
                key: 'source_display',
                dbColumn: null,
                searchable: false,
                filterable: true,
                sortable: false,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryText($q, "COALESCE(CAST(hs_code_rules.source_refs AS CHAR), '')", $criterion);
                },
            ),
            GridColumn::datetime('updated_at', 'hs_code_rules.updated_at', filterable: true, sortable: true),
        ]);
    }

    public function store(SaveHsCodeRuleRequest $request, HsCodeRuleConflictDetector $conflicts): RedirectResponse
    {
        $rule = new HsCodeRule($this->payload($request->validated(), true));
        $this->guardActivation($rule, $conflicts);
        DB::transaction(function () use ($rule): void {
            $rule->save();
            MasterDataAuditLog::record($rule, MasterDataAuditLog::CREATED, null, $rule->getAttributes(), auth()->user());
        });

        return redirect()->to($this->masterIndexUrl('rules'))
            ->with('success', __('admin.copy.hs_code_rule_successfully_created'));
    }

    public function update(
        SaveHsCodeRuleRequest $request,
        HsCodeRule $hsCodeRule,
        HsCodeRuleConflictDetector $conflicts,
    ): RedirectResponse {
        $before = $hsCodeRule->getAttributes();
        $hsCodeRule->fill($this->payload($request->validated(), false));
        $this->guardActivation($hsCodeRule, $conflicts);
        DB::transaction(function () use ($hsCodeRule, $before): void {
            $hsCodeRule->save();
            MasterDataAuditLog::record($hsCodeRule, MasterDataAuditLog::UPDATED, $before, $hsCodeRule->getAttributes(), auth()->user());
        });

        return redirect()->to($this->masterIndexUrl('rules'))
            ->with('success', __('admin.copy.hs_code_rule_successfully_updated'));
    }

    public function status(
        Request $request,
        HsCodeRule $hsCodeRule,
        HsCodeRuleConflictDetector $conflicts,
    ): JsonResponse {
        Gate::authorize('toggleStatus', $hsCodeRule);
        $validated = $request->validate(['status' => ['required', 'in:active,inactive']]);
        $before = $hsCodeRule->getAttributes();
        $hsCodeRule->status = $validated['status'];
        $hsCodeRule->updated_by = auth()->id();
        $this->guardActivation($hsCodeRule, $conflicts);
        DB::transaction(function () use ($hsCodeRule, $before): void {
            $hsCodeRule->save();
            MasterDataAuditLog::record($hsCodeRule, MasterDataAuditLog::STATUS_CHANGED, $before, $hsCodeRule->getAttributes(), auth()->user());
        });

        return response()->json(['success' => true]);
    }

    public function inlineUpdate(Request $request, HsCodeRuleConflictDetector $conflicts): JsonResponse
    {
        Gate::authorize('viewAny', HsCodeRule::class);

        $entries = GridInlineBatch::parse(
            $request,
            ['hs_code', 'material_category', 'shape', 'priority', 'status'],
            GridInlineBatch::ID_INT,
        );
        $prefix = $this->masterRoutePrefix();

        return GridInlineBatch::execute($entries, function (array $entry) use ($request, $prefix, $conflicts): array {
            /** @var HsCodeRule $rule */
            $rule = HsCodeRule::query()
                ->whereKey($entry['modelId'])
                ->lockForUpdate()
                ->firstOrFail();

            Gate::authorize('update', $rule);
            $changes = $entry['changes'];
            if (array_key_exists('status', $changes)) {
                Gate::authorize('toggleStatus', $rule);
            }

            $snapshot = $this->inlineSnapshot($rule);
            if (! GridInlineVersion::matches($entry['version'], $rule, $snapshot)) {
                throw new GridInlineConflictException(
                    __('table.inline.conflict_message'),
                    $this->mapGridRow($rule, $request, $prefix),
                );
            }

            $rawHsCode = array_key_exists('hs_code', $changes)
                ? trim((string) ($changes['hs_code'] ?? ''))
                : (string) $rule->hs_code;
            $digits = preg_match('/^\d{8}$/', $rawHsCode)
                ? $rawHsCode
                : (preg_match('/^\d{4}\.\d{2}\.\d{2}$/', $rawHsCode)
                    ? str_replace('.', '', $rawHsCode)
                    : null);
            $canonicalHsCode = $digits !== null
                ? substr($digits, 0, 4).'.'.substr($digits, 4, 2).'.'.substr($digits, 6, 2)
                : $rawHsCode;

            $statusChanged = array_key_exists('status', $changes);
            $candidate = [
                'hs_code' => $canonicalHsCode,
                'material_category' => array_key_exists('material_category', $changes)
                    ? trim((string) ($changes['material_category'] ?? ''))
                    : (string) $rule->material_category,
                'shape' => array_key_exists('shape', $changes)
                    ? trim((string) ($changes['shape'] ?? ''))
                    : (string) $rule->shape,
                'priority' => array_key_exists('priority', $changes)
                    ? (is_string($changes['priority']) ? trim($changes['priority']) : $changes['priority'])
                    : $rule->priority,
                'status' => $statusChanged
                    ? trim((string) ($changes['status'] ?? ''))
                    : (string) $rule->status,
            ];

            $validated = Validator::make($candidate, [
                'hs_code' => ['required', 'regex:/^\d{4}\.\d{2}\.\d{2}$/'],
                'material_category' => ['required', Rule::in(MaterialMaster::VALID_HS_CATEGORIES)],
                'shape' => ['required', Rule::in(PrItem::SHAPES)],
                'priority' => ['required', 'integer', 'min:1', 'max:65535'],
                'status' => [
                    'required',
                    Rule::in($statusChanged ? [HsCodeRule::STATUS_ACTIVE, HsCodeRule::STATUS_INACTIVE] : HsCodeRule::STATUSES),
                ],
            ])->validate();

            $before = $rule->getAttributes();
            $rule->hs_code = $validated['hs_code'];
            $rule->material_category = $validated['material_category'];
            $rule->shape = $validated['shape'];
            $rule->priority = (int) $validated['priority'];
            $rule->status = $validated['status'];
            $rule->updated_by = auth()->id();

            try {
                $this->guardActivation($rule, $conflicts);
            } catch (ValidationException $e) {
                if (array_key_exists('conditions', $e->errors())) {
                    $targetCol = 'status';
                    foreach (['status', 'priority', 'hs_code', 'material_category', 'shape'] as $col) {
                        if (array_key_exists($col, $changes)) {
                            $targetCol = $col;
                            break;
                        }
                    }
                    GridInlineBatch::rethrowMappedValidation($e->errors(), ['conditions' => $targetCol]);
                }
                throw $e;
            }

            $rule->save();
            $auditAction = array_keys($changes) === ['status']
                ? MasterDataAuditLog::STATUS_CHANGED
                : MasterDataAuditLog::UPDATED;
            MasterDataAuditLog::record($rule, $auditAction, $before, $rule->getAttributes(), auth()->user());

            return $this->mapGridRow($rule->fresh(), $request, $prefix);
        });
    }

    /**
     * Q3 guarded hard delete: refused (422, audited) while referenced.
     */
    public function destroy(HsCodeRule $hsCodeRule, MasterDataDeletionService $deletion): JsonResponse
    {
        Gate::authorize('delete', $hsCodeRule);
        $outcome = $deletion->delete($hsCodeRule, auth()->user());

        if (! $outcome->deleted) {
            return response()->json(['message' => __('materials.master_data.delete_refused_rule', [
                'pr_items' => $outcome->counts['pr_items'] ?? 0,
            ]), 'counts' => $outcome->counts], 422);
        }

        return response()->json(['success' => true, 'message' => __('materials.master_data.deleted')]);
    }

    private function payload(array $validated, bool $creating): array
    {
        $payload = [
            ...collect($validated)->except(['conditions_json', 'rule_key'])->all(),
            'source_refs' => $validated['source_refs'] ?? [['source' => 'admin', 'user_id' => auth()->id()]],
            'updated_by' => auth()->id(),
        ];

        if ($creating) {
            $payload['rule_key'] = $this->newInternalRuleKey();
            $payload['created_by'] = auth()->id();
        }

        return $payload;
    }

    private function newInternalRuleKey(): string
    {
        do {
            $key = 'rule-'.strtolower((string) Str::ulid());
        } while (HsCodeRule::query()->where('rule_key', $key)->exists());

        return $key;
    }

    private function guardActivation(HsCodeRule $rule, HsCodeRuleConflictDetector $conflicts): void
    {
        if ($rule->status === HsCodeRule::STATUS_ACTIVE && $conflicts->hasBlockingConflict($rule)) {
            throw ValidationException::withMessages([
                'conditions' => __('admin.copy.this_rule_overlaps_an_active_rule_with_the_same_priority_and_a_different_hs_code'),
            ]);
        }
    }

    private function conditionSummary(?array $conditions): string
    {
        if (! is_array($conditions) || $conditions === []) {
            return '-';
        }

        $summary = collect($conditions)->map(function (mixed $bounds, string $dimension): ?string {
            if (! is_array($bounds)) {
                return null;
            }
            $parts = [];
            if (($bounds['min'] ?? null) !== null) {
                $parts[] = ($bounds['min_inclusive'] ?? true ? '≥ ' : '> ').$bounds['min'];
            }
            if (($bounds['max'] ?? null) !== null) {
                $parts[] = ($bounds['max_inclusive'] ?? true ? '≤ ' : '< ').$bounds['max'];
            }
            if ($parts === []) {
                return null;
            }

            return PrItem::dimensionLabel($dimension).' '.implode(' '.__('admin.copy.condition_and').' ', $parts);
        })->filter()->join(', ');

        return $summary !== '' ? $summary : '-';
    }
}
