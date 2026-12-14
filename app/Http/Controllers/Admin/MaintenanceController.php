<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MaintenanceRecordRequest;
use App\Models\MaintenanceRecord;
use App\Services\Maintenance\MaintenanceResolver;
use App\Services\Maintenance\MaintenanceService;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\Maintenance\MaintenanceModuleRegistry;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MaintenanceController extends Controller
{
    public function __construct(
        private readonly MaintenanceService $service,
        private readonly MaintenanceModuleRegistry $registry,
    ) {}

    public function index(Request $request, UserPreferenceService $preferences): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'search' => ['nullable', 'string', 'max:150'],
            'type' => ['nullable', 'string', Rule::in(MaintenanceRecord::TYPES)],
            'status' => ['nullable', 'string', Rule::in(MaintenanceRecord::DISPLAY_STATUSES)],
            'module' => ['nullable', 'string', Rule::in($this->registry->keys())],
        ]);
        $now = BusinessTime::now();
        $resolver = new MaintenanceResolver($now);

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        $initialSearch = trim((string) ($filters['q'] ?? $filters['search'] ?? ''));
        $initialFilters = [];
        if (! empty($filters['type'])) {
            $initialFilters['type'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => (string) $filters['type'],
            ];
        }
        if (! empty($filters['status'])) {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => (string) $filters['status'],
            ];
        }

        $scopeChips = [];
        if (! empty($filters['module'])) {
            $scopeChips[] = [
                'name' => 'module',
                'value' => (string) $filters['module'],
                'label' => __('maintenance.filters.module'),
                'valueLabel' => $this->registry->label((string) $filters['module']),
            ];
        }

        return view('admin.maintenance.index', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'admin.maintenance', $request),
            'gridColumns' => $this->gridColumnDefinitions(),
            'initialSearch' => $initialSearch,
            'initialFilters' => $initialFilters,
            'scopeChips' => $scopeChips,
            'now' => $now,
            'registry' => $this->registry,
            'globalRecords' => $resolver->globalRecords(),
            'blockedModules' => $resolver->blockedModuleCounts(),
            'counts' => [
                MaintenanceRecord::STATUS_SCHEDULED => MaintenanceRecord::query()->upcoming($now)->count(),
                MaintenanceRecord::DISPLAY_OVERDUE => MaintenanceRecord::query()->overdue($now)->count(),
                MaintenanceRecord::STATUS_DRAFT => MaintenanceRecord::query()->where('status', MaintenanceRecord::STATUS_DRAFT)->count(),
            ],
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Admin Maintenance Records.
     */
    public function gridData(Request $request): GridResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'type' => ['nullable', 'string', Rule::in(MaintenanceRecord::TYPES)],
            'status' => ['nullable', 'string', Rule::in(MaintenanceRecord::DISPLAY_STATUSES)],
            'module' => ['nullable', 'string', Rule::in($this->registry->keys())],
        ]);

        $now = BusinessTime::now();
        $gridRequest = GridRequest::fromHttpRequest($request);

        $statusCriterion = $gridRequest->filters['status'] ?? null;
        $needsTrashed = ($filters['status'] ?? null) === MaintenanceRecord::DISPLAY_DELETED
            || $this->statusCriterionMayIncludeDeleted($statusCriterion);

        $query = $needsTrashed
            ? MaintenanceRecord::withTrashed()->with(['modules', 'creator:id,name'])
            : MaintenanceRecord::query()->with(['modules', 'creator:id,name']);

        if (! empty($filters['status'])) {
            $this->applyDisplayStatusFilter($query, (string) $filters['status'], $now);
        }
        if (! empty($filters['q'])) {
            GridQueryApplier::applyLike($query, 'maintenance_records.title', trim((string) $filters['q']));
        }
        if (! empty($filters['type'])) {
            $query->where('maintenance_records.type', (string) $filters['type']);
        }
        if (! empty($filters['module'])) {
            $module = (string) $filters['module'];
            $query->where('maintenance_records.type', MaintenanceRecord::TYPE_MODULE)
                ->whereHas('modules', static fn (Builder $modules) => $modules->where('module_key', $module));
        }

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap($now),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('maintenance_records.id');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('maintenance_records.id');
            },
        );

        $response = GridResponse::fromPage(
            page: $page,
            rowMapper: function (MaintenanceRecord $record) use ($request, $now): array {
                $displayStatus = $record->displayStatus($now);
                $showUrl = PortalPath::routePath('admin.maintenance.show', $record, $request);

                if ($record->isGlobal()) {
                    $coverageText = __('maintenance.table.all_portal_modules');
                } else {
                    $moduleLabels = $record->modules->map(function ($moduleRow): string {
                        $label = $this->registry->label($moduleRow->module_key);

                        return $moduleRow->deactivated_at
                            ? $label.' ('.__('maintenance.table.released').')'
                            : $label;
                    })->all();
                    $coverageText = $moduleLabels !== [] ? implode(', ', $moduleLabels) : '—';
                }

                $actions = [
                    GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: $showUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                ];
                if (! $record->trashed()) {
                    $actions[] = GridAction::make(
                        key: 'edit',
                        label: __('maintenance.actions.edit'),
                        url: PortalPath::routePath('admin.maintenance.edit', $record, $request),
                        tone: 'neutral',
                        icon: 'pencil',
                    );
                }

                return GridResponse::row(
                    id: $record->getRouteKey(),
                    cells: [
                        'title' => GridCells::link(
                            raw: $record->title,
                            href: $showUrl,
                            formatted: $record->title,
                            subtitle: $record->creator
                                ? __('maintenance.table.created_by', ['name' => $record->creator->name])
                                : null,
                        ),
                        'type' => GridCells::status(
                            raw: (string) $record->type,
                            label: __('maintenance.types.'.$record->type),
                            tone: $record->isGlobal() ? 'warning' : 'info',
                        ),
                        'coverage' => GridCells::text($coverageText, $coverageText, $coverageText),
                        'starts_at' => GridCells::datetime(
                            raw: $record->starts_at,
                            formatted: $record->starts_at ? BusinessTime::format($record->starts_at) : __('maintenance.table.not_set'),
                        ),
                        'estimated_end_at' => GridCells::datetime(
                            raw: $record->estimated_end_at,
                            formatted: $record->estimated_end_at ? BusinessTime::format($record->estimated_end_at) : __('maintenance.table.not_set'),
                        ),
                        'status' => GridCells::status(
                            raw: $displayStatus,
                            label: StatusHelper::maintenanceLabel($displayStatus),
                            tone: StatusHelper::maintenanceTone($displayStatus),
                        ),
                    ],
                    actions: $actions,
                    mmtRef: $record->title,
                );
            },
        );

        PurchasingNavigation::rememberRowWindow('admin.maintenance.index', $response->rows);

        return $response;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'title',
                'headerName' => __('maintenance.table.record'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.4,
                'minWidth' => 210,
            ],
            [
                'field' => 'type',
                'headerName' => __('maintenance.filters.type'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (string $type): array => ['value' => $type, 'label' => __('maintenance.types.'.$type)],
                    MaintenanceRecord::TYPES,
                ),
                'width' => 145,
                'minWidth' => 120,
            ],
            [
                'field' => 'coverage',
                'headerName' => __('maintenance.table.coverage'),
                'type' => 'text',
                'sortable' => false,
                'filter' => 'text',
                'flex' => 1.3,
                'minWidth' => 185,
            ],
            [
                'field' => 'starts_at',
                'headerName' => __('maintenance.fields.start'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 180,
                'minWidth' => 152,
            ],
            [
                'field' => 'estimated_end_at',
                'headerName' => __('maintenance.fields.estimated_end'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 180,
                'minWidth' => 152,
            ],
            [
                'field' => 'status',
                'headerName' => __('maintenance.table.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (string $status): array => ['value' => $status, 'label' => StatusHelper::maintenanceLabel($status)],
                    MaintenanceRecord::DISPLAY_STATUSES,
                ),
                'width' => 150,
                'minWidth' => 124,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 144,
                'minWidth' => 120,
            ],
        ];
    }

    private function gridColumnMap(CarbonInterface $now): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text('title', 'maintenance_records.title', searchable: true, filterable: true, sortable: true),
            GridColumn::enum('type', 'maintenance_records.type', MaintenanceRecord::TYPES, searchable: false, filterable: true, sortable: true),
            GridColumn::text(
                key: 'coverage',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: function (Builder $q, string $term): void {
                    $matchingKeys = $this->matchingModuleKeys($term);
                    $q->where(function (Builder $group) use ($term, $matchingKeys): void {
                        $group->whereHas('modules', static function (Builder $rel) use ($term, $matchingKeys): void {
                            $rel->where(static function (Builder $sub) use ($term, $matchingKeys): void {
                                GridQueryApplier::applyLike($sub, 'maintenance_record_modules.module_key', $term);
                                if ($matchingKeys !== []) {
                                    $sub->orWhereIn('maintenance_record_modules.module_key', $matchingKeys);
                                }
                            });
                        });
                    });
                },
                filterUsing: function (Builder $q, GridFilterCriterion $criterion): void {
                    $val = trim((string) ($criterion->val ?? ''));
                    if ($val === '') {
                        return;
                    }
                    $matchingKeys = $this->matchingModuleKeys($val);
                    $q->whereHas('modules', static function (Builder $rel) use ($val, $matchingKeys): void {
                        $rel->where(static function (Builder $sub) use ($val, $matchingKeys): void {
                            GridQueryApplier::applyLike($sub, 'maintenance_record_modules.module_key', $val);
                            if ($matchingKeys !== []) {
                                $sub->orWhereIn('maintenance_record_modules.module_key', $matchingKeys);
                            }
                        });
                    });
                },
            ),
            GridColumn::datetime('starts_at', 'maintenance_records.starts_at', filterable: true, sortable: true),
            GridColumn::datetime('estimated_end_at', 'maintenance_records.estimated_end_at', filterable: true, sortable: true),
            GridColumn::enum(
                key: 'status',
                allowedValues: MaintenanceRecord::DISPLAY_STATUSES,
                searchable: false,
                filterable: true,
                sortable: true,
                filterUsing: function (Builder $q, GridFilterCriterion $criterion) use ($now): void {
                    $this->applyDisplayStatusCriterion($q, $criterion, $now);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderBy('maintenance_records.status', $direction);
                },
            ),
        ]);
    }

    private function statusCriterionMayIncludeDeleted(?GridFilterCriterion $criterion): bool
    {
        if (! $criterion instanceof GridFilterCriterion) {
            return false;
        }

        if ($criterion->op === GridFilterCriterion::OP_EQ) {
            return $criterion->val === MaintenanceRecord::DISPLAY_DELETED;
        }

        if ($criterion->op === GridFilterCriterion::OP_IN) {
            return in_array(MaintenanceRecord::DISPLAY_DELETED, $criterion->values, true);
        }

        return false;
    }

    private function applyDisplayStatusFilter(Builder $query, string $status, CarbonInterface $now): void
    {
        match ($status) {
            MaintenanceRecord::DISPLAY_DELETED => $query->whereNotNull('maintenance_records.deleted_at'),
            MaintenanceRecord::STATUS_DRAFT => $query->whereNull('maintenance_records.deleted_at')->where('maintenance_records.status', MaintenanceRecord::STATUS_DRAFT),
            MaintenanceRecord::STATUS_SCHEDULED => $query->whereNull('maintenance_records.deleted_at')->upcoming($now),
            MaintenanceRecord::STATUS_ACTIVE => $query->whereNull('maintenance_records.deleted_at')->runningOnTime($now),
            MaintenanceRecord::DISPLAY_OVERDUE => $query->whereNull('maintenance_records.deleted_at')->overdue($now),
            MaintenanceRecord::STATUS_COMPLETED => $query->whereNull('maintenance_records.deleted_at')->where('maintenance_records.status', MaintenanceRecord::STATUS_COMPLETED),
            default => null,
        };
    }

    private function applyDisplayStatusCriterion(Builder $query, GridFilterCriterion $criterion, CarbonInterface $now): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw('1 = 0');

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $valid = array_values(array_intersect($criterion->values, MaintenanceRecord::DISPLAY_STATUSES));
            if ($valid === []) {
                return;
            }
            $query->where(function (Builder $group) use ($valid, $now): void {
                foreach ($valid as $idx => $status) {
                    $method = $idx === 0 ? 'where' : 'orWhere';
                    $group->{$method}(function (Builder $branch) use ($status, $now): void {
                        $this->applyDisplayStatusFilter($branch, $status, $now);
                    });
                }
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || ! in_array($val, MaintenanceRecord::DISPLAY_STATUSES, true)) {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            $this->applyDisplayStatusFilter($query, $val, $now);

            return;
        }

        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereNot(function (Builder $branch) use ($val, $now): void {
                $this->applyDisplayStatusFilter($branch, $val, $now);
            });
        }
    }

    /**
     * @return list<string>
     */
    private function matchingModuleKeys(string $term): array
    {
        $needle = mb_strtolower(trim($term));
        if ($needle === '') {
            return [];
        }

        $matched = [];
        foreach ($this->registry->keys() as $key) {
            if (str_contains(mb_strtolower($this->registry->label($key)), $needle) || str_contains(mb_strtolower($key), $needle)) {
                $matched[] = $key;
            }
        }

        return $matched;
    }

    public function create(): View
    {
        return view('admin.maintenance.create', [
            'record' => null,
            'stage' => MaintenanceRecordRequest::STAGE_PLAN,
            'registry' => $this->registry,
        ]);
    }

    public function store(MaintenanceRecordRequest $request): RedirectResponse
    {
        $record = $this->service->create($request->user(), $request->payload(), $request->action());

        return redirect()
            ->route('admin.maintenance.show', $record)
            ->with('success', __('maintenance.flash.saved_'.$request->action()));
    }

    public function show(MaintenanceRecord $maintenance): View
    {
        $maintenance->load(['modules', 'creator:id,name', 'updater:id,name']);
        $now = BusinessTime::now();
        $resolver = new MaintenanceResolver($now);

        $otherBlockers = [];
        foreach ($maintenance->modules as $module) {
            $otherBlockers[$module->module_key] = $resolver->otherBlockersFor($maintenance, $module->module_key);
        }

        return view('admin.maintenance.show', [
            'record' => $maintenance,
            'now' => $now,
            'registry' => $this->registry,
            'otherBlockers' => $otherBlockers,
            'stage' => MaintenanceRecordRequest::stageOf($maintenance->trashed() ? null : $maintenance),
            'recordNav' => PurchasingNavigation::recordWindowNavigation('admin.maintenance.index', 'admin.maintenance.show', $maintenance->getRouteKey()),
        ]);
    }

    public function edit(MaintenanceRecord $maintenance): View
    {
        return view('admin.maintenance.edit', [
            'record' => $maintenance->load('modules'),
            'stage' => MaintenanceRecordRequest::stageOf($maintenance),
            'registry' => $this->registry,
        ]);
    }

    public function update(MaintenanceRecordRequest $request, MaintenanceRecord $maintenance): RedirectResponse
    {
        $this->service->update($request->user(), $maintenance, $request->payload(), $request->action());

        return redirect()
            ->route('admin.maintenance.show', $maintenance)
            ->with('success', __('maintenance.flash.saved_'.$request->action()));
    }

    public function activate(Request $request, MaintenanceRecord $maintenance): RedirectResponse
    {
        $this->service->activate($request->user(), $maintenance);

        return redirect()->route('admin.maintenance.show', $maintenance)->with('success', __('maintenance.flash.activated'));
    }

    public function deactivate(Request $request, MaintenanceRecord $maintenance): RedirectResponse
    {
        $this->service->deactivate($request->user(), $maintenance);

        return redirect()->route('admin.maintenance.show', $maintenance)->with('success', __('maintenance.flash.deactivated'));
    }

    public function deactivateModule(Request $request, MaintenanceRecord $maintenance, string $module): RedirectResponse
    {
        abort_unless($this->registry->has($module), 404);
        $this->service->deactivateModule($request->user(), $maintenance, $module);

        return redirect()
            ->route('admin.maintenance.show', $maintenance)
            ->with('success', __('maintenance.flash.module_deactivated', ['module' => $this->registry->label($module)]));
    }

    public function destroy(Request $request, MaintenanceRecord $maintenance): RedirectResponse
    {
        $this->service->delete($request->user(), $maintenance);

        return redirect()->route('admin.maintenance.index')->with('success', __('maintenance.flash.deleted'));
    }
}
