@php
    $rp = $rp ?? 'materials.reference_prices';
    $prefix = $prefix ?? (request()->user()?->role === 'admin' ? 'admin.reference-prices' : 'purchasing.master-data.reference-prices');
@endphp

<div>
    {{-- TAB 1: RULES & CATEGORIES --}}
    @if($activeTab === 'rules')
        @if($preview)
            @php
                $rulesModeLabel = ($preview['mode'] ?? '') === \App\Models\ReferencePriceImport::MODE_REPLACE
                    ? __($rp.'.rules.mode_replace_short')
                    : __($rp.'.rules.mode_merge_short');
            @endphp
            {{-- Import Preview Card --}}
            <x-ui.card class="{{ $preview['valid'] ? 'tw:border-primary' : 'tw:border-error' }} tw:mb-4">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:mb-3">
                    <div>
                        <h2 class="tw:text-ui-base tw:font-semibold tw:m-0">{{ __($rp.'.rules.preview_title') }}</h2>
                        <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0">
                            {{ $importFilename }} ({{ __($rp.'.rules.mode_label', ['mode' => $rulesModeLabel]) }}) &bull;
                            {{ __($rp.'.rules.preview_summary', [
                                'new' => count($preview['new']),
                                'updated' => count($preview['updated']),
                                'unchanged' => count($preview['unchanged']),
                                'removed' => count($preview['removed']),
                            ]) }}
                        </p>
                    </div>
                    <div class="tw:flex tw:items-center tw:gap-2">
                        <form method="GET" action="{{ route($prefix.'.index') }}">
                            <input type="hidden" name="tab" value="rules">
                            <x-ui.button type="submit" variant="outline" size="sm">{{ __($rp.'.rules.cancel_button') }}</x-ui.button>
                        </form>
                        @if($preview['valid'])
                            <form method="POST" action="{{ route($prefix.'.rules.import-confirm') }}">
                                @csrf
                                <input type="hidden" name="import_id" value="{{ $importId }}">
                                <x-ui.button type="submit" variant="primary" size="sm">
                                    <x-ui.icon name="check" size="sm" />
                                    <span>{{ __($rp.'.rules.apply_button') }}</span>
                                </x-ui.button>
                            </form>
                        @endif
                    </div>
                </div>

                @if(!empty($preview['conflicts']))
                    <x-ui.alert tone="error" :title="__($rp.'.rules.conflicts_title')" class="tw:mb-3">
                        <ul class="tw:m-0 tw:ps-4 tw:text-ui-xs">
                            @foreach($preview['conflicts'] as $conflict)
                                <li>{{ $conflict }}</li>
                            @endforeach
                        </ul>
                    </x-ui.alert>
                @endif

                <div class="tw:overflow-x-auto">
                    <table class="ui-table ui-table--sm ui-table--bordered tw:align-middle tw:mb-0 tw:text-ui-xs">
                        <thead>
                            <tr>
                                <th style="width: 48px;">#</th>
                                <th>{{ __($rp.'.rules.category_key') }}</th>
                                <th>{{ __($rp.'.rules.dimension_min') }}</th>
                                <th>{{ __($rp.'.rules.dimension_max') }}</th>
                                <th>{{ __($rp.'.rules.status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($preview['candidate_rules'] as $idx => $cand)
                                <tr>
                                    <td class="ui-tabular-nums tw:text-on-surface-variant">{{ $idx + 1 }}</td>
                                    <td class="tw:font-semibold ui-tabular-nums">{{ $cand['category_key'] }}</td>
                                    <td class="ui-tabular-nums">{{ $cand['dimension_min'] }} mm</td>
                                    <td class="ui-tabular-nums">{{ $cand['dimension_max'] }} mm</td>
                                    <td>
                                        <x-ui.status-chip tone="success" size="sm">{{ $cand['status'] ?? 'active' }}</x-ui.status-chip>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.card>
        @endif

        {{-- Rules Categories AG Grid --}}
        <x-ui.ag-grid
            id="referencePriceRulesGrid"
            :title="__($rp.'.rules.title')"
            variant="index"
            table-key="purchasing.reference_prices"
            :data-url="route($prefix.'.grid-data')"
            :columns="$rulesGridColumns ?? []"
            :initial-rows="$rulesGridInitialRows ?? []"
            :initial-pagination="$rulesGridInitialPagination ?? null"
            :initial-search="$filters['search'] ?? ''"
            :page-size="$rulesGridPageSize ?? 25"
            :views-endpoint="$rulesTableViewPayload['views_endpoint'] ?? null"
            :initial-view="$rulesTableViewPayload['initial_view'] ?? null"
            :saved-views="$rulesTableViewPayload['saved_views'] ?? []"
            :can-share-team-views="$rulesTableViewPayload['can_share_team_views'] ?? false"
            :empty-description="__('common.states.empty')"
            command-bar
            searchable
            search-name="search"
            :search-placeholder="__('table.search.reference_rules_placeholder')"
            :search-label="__('table.search.reference_rules_label')"
        >
            <x-slot:create>
                <x-ui.grid-command
                    create
                    modal="#referencePriceAddCategoryModal"
                    :aria-label="__($rp.'.rules.new_category_command')"
                />
            </x-slot:create>
            <x-slot:commands>
                <x-ui.grid-command-item icon="upload" modal="#referencePriceImportDialog">
                    {{ __($rp.'.rules.import_excel_command') }}
                </x-ui.grid-command-item>
            </x-slot:commands>
            <x-slot:scope>
                <input type="hidden" name="tab" value="rules" data-filter-bar-preserve="true">
            </x-slot:scope>
            <x-slot:help>{{ __($rp.'.rules.description') }}</x-slot:help>
        </x-ui.ag-grid>

    {{-- TAB 2: HISTORICAL BENCHMARK --}}
    @elseif($activeTab === 'benchmark' || $activeTab === 'historical')
        @php
            $poStatusFilter = $poStatusFilter ?? ($filters['po_status'] ?? 'completed');
            $sourceFilter = $sourceFilter ?? ($filters['source'] ?? 'all');
            $targetCurrency = $targetCurrency ?? ($filters['currency'] ?? 'IDR');
            $benchmarkPreviewData = $benchmarkPreview ?? null;
            $benchmarkPreviewCounts = $benchmarkPreviewData['counts'] ?? ['new' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'warnings' => 0];
            $benchmarkSourceLabels = [
                'all' => __($rp.'.historical_import.source_all'),
                'portal_po' => __($rp.'.historical_import.source_portal_po'),
                'imported' => __($rp.'.historical_import.source_imported'),
            ];

            $benchmarkInitialFilters = [];
            if ($poStatusFilter === 'completed') {
                $benchmarkInitialFilters['po_status'] = [
                    'op' => 'in',
                    'values' => ['completed', 'imported'],
                ];
            } elseif ($poStatusFilter !== 'all') {
                $benchmarkInitialFilters['po_status'] = [
                    'op' => 'eq',
                    'val' => (string) $poStatusFilter,
                ];
            }

            $benchmarkScopeChips = [];
            if ($sourceFilter !== 'all') {
                $benchmarkScopeChips[] = [
                    'name' => 'source',
                    'value' => (string) $sourceFilter,
                    'label' => __($rp.'.historical_import.source_filter_label'),
                    'valueLabel' => $benchmarkSourceLabels[$sourceFilter] ?? (string) $sourceFilter,
                ];
            }
            if (! empty($filters['shape'])) {
                $benchmarkScopeChips[] = [
                    'name' => 'shape',
                    'value' => (string) $filters['shape'],
                    'label' => __($rp.'.shape'),
                    'valueLabel' => (string) $filters['shape'],
                ];
            }
            if ($targetCurrency !== 'IDR') {
                $benchmarkScopeChips[] = [
                    'name' => 'currency',
                    'value' => (string) $targetCurrency,
                    'label' => __($rp.'.currency'),
                    'valueLabel' => (string) $targetCurrency,
                ];
            }
        @endphp

        @if(!empty($benchmarkPreviewData))
            @php
                $benchmarkModeLabel = ((string) ($benchmarkPreviewData['mode'] ?? 'merge')) === \App\Models\ReferencePriceImport::MODE_REPLACE
                    ? __($rp.'.rules.mode_replace_short')
                    : __($rp.'.rules.mode_merge_short');
            @endphp
            <x-ui.card class="{{ !empty($benchmarkPreviewData['valid']) ? 'tw:border-primary' : 'tw:border-error' }} tw:mb-4">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:mb-3">
                    <div>
                        <h2 class="tw:text-ui-base tw:font-semibold tw:m-0">{{ __($rp.'.historical_import.preview_title') }}</h2>
                        <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0 ui-tabular-nums">
                            {{ $benchmarkImportFilename }} ({{ __($rp.'.rules.mode_label', ['mode' => $benchmarkModeLabel]) }}) &bull;
                            {{ __($rp.'.historical_import.preview_summary', [
                                'new' => (int) ($benchmarkPreviewCounts['new'] ?? 0),
                                'updated' => (int) ($benchmarkPreviewCounts['updated'] ?? 0),
                                'unchanged' => (int) ($benchmarkPreviewCounts['unchanged'] ?? 0),
                                'removed' => (int) ($benchmarkPreviewCounts['removed'] ?? 0),
                            ]) }}
                        </p>
                    </div>
                    <div class="tw:flex tw:items-center tw:gap-2">
                        <form method="POST" action="{{ route($prefix.'.benchmark.import-cancel') }}">
                            @csrf
                            <input type="hidden" name="import_id" value="{{ $benchmarkImportId }}">
                            <x-ui.button type="submit" variant="outline" size="sm">{{ __($rp.'.historical_import.cancel_button') }}</x-ui.button>
                        </form>
                        @if(!empty($benchmarkPreviewData['valid']))
                            <form method="POST" action="{{ route($prefix.'.benchmark.import-confirm') }}">
                                @csrf
                                <input type="hidden" name="import_id" value="{{ $benchmarkImportId }}">
                                <x-ui.button type="submit" variant="primary" size="sm">
                                    <x-ui.icon name="check" size="sm" />
                                    <span>{{ __($rp.'.historical_import.apply_button') }}</span>
                                </x-ui.button>
                            </form>
                        @endif
                    </div>
                </div>

                @if(!empty($benchmarkPreviewData['conflicts']))
                    <x-ui.alert tone="error" :title="__($rp.'.historical_import.conflicts_title')" class="tw:mb-3">
                        <ul class="tw:m-0 tw:ps-4 tw:text-ui-xs">
                            @foreach($benchmarkPreviewData['conflicts'] as $conflict)
                                <li>{{ $conflict }}</li>
                            @endforeach
                        </ul>
                        @if(!empty($benchmarkPreviewData['conflicts_truncated']))
                            <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:font-semibold">
                                {{ __($rp.'.historical_import.conflicts_more', ['count' => (int) $benchmarkPreviewData['conflicts_truncated']]) }}
                            </p>
                        @endif
                    </x-ui.alert>
                @endif

                @if(!empty($benchmarkPreviewData['warnings']))
                    <x-ui.alert tone="warning" :title="__($rp.'.historical_import.warnings_title')" class="tw:mb-3">
                        <ul class="tw:m-0 tw:ps-4 tw:text-ui-xs">
                            @foreach($benchmarkPreviewData['warnings'] as $warning)
                                <li>{{ $warning }}</li>
                            @endforeach
                        </ul>
                        @if(!empty($benchmarkPreviewData['warnings_truncated']))
                            <p class="tw:m-0 tw:mt-1.5 tw:text-ui-xs tw:font-semibold">
                                {{ __($rp.'.historical_import.warnings_more', ['count' => (int) $benchmarkPreviewData['warnings_truncated']]) }}
                            </p>
                        @endif
                    </x-ui.alert>
                @endif

                @if(!empty($benchmarkPreviewData['sample_rows']))
                    @if(!empty($benchmarkPreviewData['sample_truncated']))
                        <p class="tw:m-0 tw:mb-2 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">
                            {{ __($rp.'.historical_import.sample_note', [
                                'shown' => count($benchmarkPreviewData['sample_rows']),
                                'total' => (int) ($benchmarkPreviewData['valid_rows'] ?? count($benchmarkPreviewData['sample_rows'])),
                            ]) }}
                        </p>
                    @endif
                    <div class="tw:overflow-x-auto">
                        <table class="ui-table ui-table--sm ui-table--bordered tw:align-middle tw:mb-0 tw:text-ui-xs" aria-label="{{ __($rp.'.historical_import.preview_title') }}">
                            <thead>
                                <tr>
                                    <th scope="col">{{ __($rp.'.historical_import.change_type') }}</th>
                                    <th scope="col">{{ __('purchasing.copy.po_number') }}</th>
                                    <th scope="col">{{ __('purchasing.copy.po_date') }}</th>
                                    <th scope="col">{{ __('purchasing.copy.supplier') }}</th>
                                    <th scope="col">{{ __('purchasing.copy.material') }}</th>
                                    <th scope="col">{{ __('purchasing.copy.dimensions') }}</th>
                                    <th scope="col">{{ __($rp.'.rules.category_name') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __($rp.'.historical.ordered_kg') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('purchasing.copy.price_kg') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($benchmarkPreviewData['sample_rows'] as $cand)
                                    <tr>
                                        <td>
                                            @if(($cand['change_type'] ?? 'new') === 'new')
                                                <x-ui.status-chip tone="success" size="sm">{{ __($rp.'.historical_import.change_new') }}</x-ui.status-chip>
                                            @elseif(($cand['change_type'] ?? '') === 'updated')
                                                <x-ui.status-chip tone="info" size="sm">{{ __($rp.'.historical_import.change_updated') }}</x-ui.status-chip>
                                            @else
                                                <x-ui.status-chip tone="neutral" size="sm">{{ __($rp.'.historical_import.change_unchanged') }}</x-ui.status-chip>
                                            @endif
                                        </td>
                                        <td class="tw:font-semibold ui-tabular-nums">
                                            {{ $cand['po_number'] }}
                                            @if(((int) ($cand['line_no'] ?? 1)) > 1)
                                                <span class="tw:text-on-surface-variant">#{{ (int) $cand['line_no'] }}</span>
                                            @endif
                                        </td>
                                        <td class="ui-tabular-nums">{{ $cand['po_date'] }}</td>
                                        <td>
                                            <span>{{ $cand['supplier_name'] }}</span>
                                            @if(!empty($cand['supplier_linked']))
                                                <x-ui.status-chip tone="success" size="sm" class="tw:ms-1">{{ __($rp.'.historical_import.badge_linked_supplier') }}</x-ui.status-chip>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="tw:font-semibold">{{ $cand['material_code'] }}</span>
                                            <span class="ui-status-chip ui-status-chip--neutral tw:ms-1">{{ $cand['shape'] }}</span>
                                        </td>
                                        <td class="ui-tabular-nums">{{ $cand['key_dimension'] }} mm (&lceil;{{ $cand['rounded_dimension'] }}&rceil;)</td>
                                        <td class="ui-tabular-nums">{{ $cand['category_name'] }}</td>
                                        <td class="tw:text-end ui-tabular-nums">{{ $regionalFormatter->groupedDecimal((float) $cand['ordered_weight_kg'], 4) }}</td>
                                        <td class="tw:text-end ui-tabular-nums">
                                            {{ $regionalFormatter->groupedDecimal((float) $cand['price_per_kg'], 4) }}
                                            <span class="tw:text-on-surface-variant">{{ $cand['currency'] }}</span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-ui.card>
        @endif

        <div class="tw:p-3 tw:rounded-ui-md tw:bg-surface-container tw:border tw:border-outline-variant tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:mb-3">
            <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0">{{ __($rp.'.historical.description') }}</p>
            <x-ui.status-chip tone="info" size="md">
                <x-ui.icon name="globe" size="xs" class="tw:inline tw:mr-1" aria-hidden="true" />
                {{ __($rp.'.historical.company_wide_badge') }}
            </x-ui.status-chip>
        </div>

        <x-ui.ag-grid
            id="referencePriceBenchmarkGrid"
            drill-action="detail"
            :title="__($rp.'.historical.title')"
            variant="index"
            table-key="purchasing.reference_prices.benchmark"
            :data-url="route($prefix.'.grid-data')"
            :columns="$benchmarkGridColumns ?? []"
            :initial-rows="$benchmarkGridInitialRows ?? []"
            :initial-pagination="$benchmarkGridInitialPagination ?? null"
            :initial-search="$filters['search'] ?? ''"
            :initial-filters="$benchmarkInitialFilters"
            :scope-chips="$benchmarkScopeChips"
            :page-size="$benchmarkGridPageSize ?? 25"
            :views-endpoint="$benchmarkTableViewPayload['views_endpoint'] ?? null"
            :initial-view="$benchmarkTableViewPayload['initial_view'] ?? null"
            :saved-views="$benchmarkTableViewPayload['saved_views'] ?? []"
            :can-share-team-views="$benchmarkTableViewPayload['can_share_team_views'] ?? false"
            :empty-description="__($rp.'.historical.no_data')"
            command-bar
            searchable
            search-name="search"
            :search-placeholder="__('table.search.reference_benchmark_placeholder')"
            :search-label="__('table.search.reference_benchmark_label')"
        >
            <x-slot:commands>
                <x-ui.grid-command-item icon="upload" modal="#benchmarkImportModal">
                    {{ __($rp.'.historical_import.import_command') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item icon="download" :href="route($prefix.'.benchmark.template')" download data-no-loader>
                    {{ __($rp.'.historical_import.download_template') }}
                </x-ui.grid-command-item>
            </x-slot:commands>
            <x-slot:scope>
                <input type="hidden" name="tab" value="benchmark" data-filter-bar-preserve="true">
            </x-slot:scope>
            <x-slot:help>{{ __($rp.'.historical.description') }}</x-slot:help>
        </x-ui.ag-grid>

    {{-- TAB 3: LEGACY ARCHIVE --}}
    @elseif($activeTab === 'legacy')
        <div class="tw:p-3 tw:rounded-ui-md tw:bg-surface-container tw:border tw:border-outline-variant tw:flex tw:items-center tw:gap-3 tw:mb-3">
            <x-ui.icon name="info" size="sm" class="tw:text-primary tw:shrink-0" aria-hidden="true" />
            <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0">{{ __($rp.'.legacy.notice') }}</p>
        </div>

        @php
            $legacyStatus = $filters['status'] ?? 'active';
            $legacyInitialFilters = [];
            if (! empty($filters['shape'])) {
                $legacyInitialFilters['shape'] = [
                    'op' => 'eq',
                    'val' => (string) $filters['shape'],
                ];
            }
            if ($legacyStatus !== 'all') {
                $legacyInitialFilters['status'] = [
                    'op' => 'eq',
                    'val' => (string) $legacyStatus,
                ];
            }

            $legacyScopeChips = [];
            if (! empty($filters['currency'])) {
                $legacyScopeChips[] = [
                    'name' => 'currency',
                    'value' => (string) $filters['currency'],
                    'label' => __($rp.'.currency'),
                    'valueLabel' => (string) $filters['currency'],
                ];
            }
        @endphp

        <x-ui.ag-grid
            id="referencePriceLegacyGrid"
            :title="__($rp.'.legacy.title')"
            variant="index"
            table-key="purchasing.reference_prices.legacy"
            :data-url="route($prefix.'.grid-data')"
            :columns="$legacyGridColumns ?? []"
            :initial-rows="$legacyGridInitialRows ?? []"
            :initial-pagination="$legacyGridInitialPagination ?? null"
            :initial-search="$filters['search'] ?? ''"
            :initial-filters="$legacyInitialFilters"
            :scope-chips="$legacyScopeChips"
            :page-size="$legacyGridPageSize ?? 25"
            :views-endpoint="$legacyTableViewPayload['views_endpoint'] ?? null"
            :initial-view="$legacyTableViewPayload['initial_view'] ?? null"
            :saved-views="$legacyTableViewPayload['saved_views'] ?? []"
            :can-share-team-views="$legacyTableViewPayload['can_share_team_views'] ?? false"
            :empty-description="__($rp.'.empty')"
            command-bar
            searchable
            search-name="search"
            :search-placeholder="__($rp.'.search_placeholder')"
            :search-label="__('table.search.reference_legacy_label')"
        >
        @if(\App\Support\Procurement\ProcurementFeatures::legacyReferencePriceWritesEnabled())
            <x-slot:create>
                <x-ui.grid-command
                    create
                    modal="#referencePriceCreateModal"
                    :aria-label="__($rp.'.new_command')"
                />
            </x-slot:create>
        @endif
            <x-slot:scope>
                <input type="hidden" name="tab" value="legacy" data-filter-bar-preserve="true">
            </x-slot:scope>
            <x-slot:help>{{ __($rp.'.legacy.notice') }}</x-slot:help>
        </x-ui.ag-grid>
    @endif
</div>

