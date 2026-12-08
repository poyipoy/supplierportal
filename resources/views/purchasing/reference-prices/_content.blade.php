@php
    $rp = $rp ?? 'materials.reference_prices';
    $prefix = $prefix ?? (request()->user()?->role === 'admin' ? 'admin.reference-prices' : 'purchasing.master-data.reference-prices');
@endphp

<div>
    {{-- TAB 1: RULES & CATEGORIES --}}
    @if($activeTab === 'rules')
        @if($preview)
            {{-- Import Preview Card --}}
            <x-ui.card class="{{ $preview['valid'] ? 'tw:border-primary' : 'tw:border-error' }} tw:mb-4">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:mb-3">
                    <div>
                        <h3 class="tw:text-ui-base tw:font-semibold tw:m-0">{{ __($rp.'.rules.preview_title') }}</h3>
                        <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0">
                            {{ $importFilename }} (Mode: {{ strtoupper($preview['mode']) }}) &bull;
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
            mode="paginated"
            table-key="purchasing.reference_prices"
            :data-url="route($prefix.'.grid-data', ['tab' => 'rules'])"
            :columns="$rulesGridColumns ?? []"
            :initial-rows="$rulesGridInitialRows ?? []"
            :initial-pagination="$rulesGridInitialPagination ?? null"
            :initial-extra-params="['tab' => 'rules']"
            :page-size="$rulesGridPageSize ?? 25"
            :views-endpoint="$rulesTableViewPayload['views_endpoint'] ?? null"
            :initial-view="$rulesTableViewPayload['initial_view'] ?? null"
            :saved-views="$rulesTableViewPayload['saved_views'] ?? []"
            :can-share-team-views="$rulesTableViewPayload['can_share_team_views'] ?? false"
            :empty-description="__('common.states.empty')"
        />

    {{-- TAB 2: HISTORICAL BENCHMARK --}}
    @elseif($activeTab === 'benchmark' || $activeTab === 'historical')
        @php
            $historicalItems = $historicalLines ?? collect();
            $poStatusFilter = $poStatusFilter ?? ($filters['po_status'] ?? 'completed');
            $sourceFilter = $sourceFilter ?? ($filters['source'] ?? 'all');
            $targetCurrency = $targetCurrency ?? ($filters['currency'] ?? 'IDR');
            $benchmarkPreviewData = $benchmarkPreview ?? null;
            $benchmarkPreviewCounts = $benchmarkPreviewData['counts'] ?? ['new' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'warnings' => 0];
            $benchmarkResetUrl = route($prefix.'.index', ['tab' => 'benchmark']);
            $benchmarkRemoveUrl = static function (array $dropKeys) use ($prefix): string {
                $query = array_merge(request()->query(), ['tab' => 'benchmark']);
                foreach ($dropKeys as $key) {
                    unset($query[$key]);
                }

                return route($prefix.'.index', $query);
            };
            $benchmarkLinkAttrs = ['data-server-tab' => '', 'data-tab-name' => 'benchmark'];
            $benchmarkPoStatusLabels = [
                'completed' => __('purchasing.copy.completed'),
                'all' => __('common.filters.all'),
                'active' => __('purchasing.copy.active'),
                'waiting_qc' => __('purchasing.copy.waiting_qc'),
            ];
            $benchmarkSourceLabels = [
                'all' => __($rp.'.historical_import.source_all'),
                'portal_po' => __($rp.'.historical_import.source_portal_po'),
                'imported' => __($rp.'.historical_import.source_imported'),
            ];

            $benchmarkChips = [];
            if (! empty($filters['search'])) {
                $benchmarkChips[] = [
                    'key' => 'search',
                    'label' => __($rp.'.material_code'),
                    'value' => (string) $filters['search'],
                    'removeUrl' => $benchmarkRemoveUrl(['search']),
                    'removeAttrs' => $benchmarkLinkAttrs,
                ];
            }
            if (! empty($filters['shape'])) {
                $benchmarkChips[] = [
                    'key' => 'shape',
                    'label' => __($rp.'.shape'),
                    'value' => (string) $filters['shape'],
                    'removeUrl' => $benchmarkRemoveUrl(['shape']),
                    'removeAttrs' => $benchmarkLinkAttrs,
                ];
            }
            if ($sourceFilter !== 'all') {
                $benchmarkChips[] = [
                    'key' => 'source',
                    'label' => __($rp.'.historical_import.source_filter_label'),
                    'value' => $benchmarkSourceLabels[$sourceFilter] ?? (string) $sourceFilter,
                    'removeUrl' => $benchmarkRemoveUrl(['source']),
                    'removeAttrs' => $benchmarkLinkAttrs,
                ];
            }
            if ($poStatusFilter !== 'completed') {
                $benchmarkChips[] = [
                    'key' => 'po_status',
                    'label' => __('purchasing.copy.status'),
                    'value' => $benchmarkPoStatusLabels[$poStatusFilter] ?? (string) $poStatusFilter,
                    'removeUrl' => $benchmarkRemoveUrl(['po_status']),
                    'removeAttrs' => $benchmarkLinkAttrs,
                ];
            }
            if ($targetCurrency !== 'IDR') {
                $benchmarkChips[] = [
                    'key' => 'currency',
                    'label' => __($rp.'.currency'),
                    'value' => (string) $targetCurrency,
                    'removeUrl' => $benchmarkRemoveUrl(['currency']),
                    'removeAttrs' => $benchmarkLinkAttrs,
                ];
            }
        @endphp

        @if(!empty($benchmarkPreviewData))
            <x-ui.card class="{{ !empty($benchmarkPreviewData['valid']) ? 'tw:border-primary' : 'tw:border-error' }} tw:mb-4">
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:mb-3">
                    <div>
                        <h3 class="tw:text-ui-base tw:font-semibold tw:m-0">{{ __($rp.'.historical_import.preview_title') }}</h3>
                        <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0 ui-tabular-nums">
                            {{ $benchmarkImportFilename }} (Mode: {{ strtoupper((string) ($benchmarkPreviewData['mode'] ?? 'merge')) }}) &bull;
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

        <x-ui.filter-bar
            id="benchmarkRefFilterForm"
            :action="route($prefix.'.index')"
            :server-tabs="true"
            :aria-label="__($rp.'.historical.title')"
            :has-active-filters="count($benchmarkChips) > 0"
            :reset-url="$benchmarkResetUrl"
            :reset-label="__($rp.'.reset')"
            :reset-attrs="$benchmarkLinkAttrs"
            :submit-label="__($rp.'.filter')"
            class="tw:mb-4"
        >
            <x-slot:hidden>
                <input type="hidden" name="tab" value="benchmark">
            </x-slot:hidden>

            <x-slot:search>
                <label for="historicalRefSearch" class="tw:sr-only">{{ __($rp.'.material_code') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    type="search"
                    name="search"
                    id="historicalRefSearch"
                    value="{{ $filters['search'] ?? '' }}"
                    placeholder="{{ __($rp.'.search_placeholder') }}"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                    autocomplete="off"
                >
            </x-slot:search>

            <x-slot:filters>
                <label for="historicalRefSourceFilter" class="tw:sr-only">{{ __($rp.'.historical_import.source_filter_label') }}</label>
                <select name="source" id="historicalRefSourceFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44">
                    <option value="all" @selected($sourceFilter === 'all')>{{ __($rp.'.historical_import.source_all') }}</option>
                    <option value="portal_po" @selected($sourceFilter === 'portal_po')>{{ __($rp.'.historical_import.source_portal_po') }}</option>
                    <option value="imported" @selected($sourceFilter === 'imported')>{{ __($rp.'.historical_import.source_imported') }}</option>
                </select>

                <label for="historicalRefShapeFilter" class="tw:sr-only">{{ __($rp.'.shape') }}</label>
                <select name="shape" id="historicalRefShapeFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-40">
                    <option value="">{{ __($rp.'.all_shapes') }}</option>
                    @foreach($shapes as $shape)
                        <option value="{{ $shape }}" @selected(($filters['shape'] ?? '') === $shape)>{{ $shape }}</option>
                    @endforeach
                </select>

                <label for="historicalRefPoStatusFilter" class="tw:sr-only">{{ __('purchasing.copy.status') }}</label>
                <select name="po_status" id="historicalRefPoStatusFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44">
                    <option value="completed" @selected($poStatusFilter === 'completed')>{{ __('purchasing.copy.completed') }}</option>
                    <option value="all" @selected($poStatusFilter === 'all')>{{ __('common.filters.all') }}</option>
                    <option value="active" @selected($poStatusFilter === 'active')>{{ __('purchasing.copy.active') }}</option>
                    <option value="waiting_qc" @selected($poStatusFilter === 'waiting_qc')>{{ __('purchasing.copy.waiting_qc') }}</option>
                </select>

                <label for="historicalRefCurrencyFilter" class="tw:sr-only">{{ __($rp.'.currency') }}</label>
                <select name="currency" id="historicalRefCurrencyFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-32">
                    @foreach($currencies as $currency)
                        <option value="{{ $currency }}" @selected($targetCurrency === $currency)>{{ $currency }}</option>
                    @endforeach
                </select>
            </x-slot:filters>

            <x-slot:chips>
                <x-ui.filter-chips
                    :items="$benchmarkChips"
                    :clear-url="$benchmarkResetUrl"
                    :clear-attrs="$benchmarkLinkAttrs"
                    :server-tabs="true"
                />
            </x-slot:chips>
        </x-ui.filter-bar>

        @php
            $benchmarkInitialExtraParams = array_filter([
                'tab' => 'benchmark',
                'shape' => $filters['shape'] ?? null,
                'source' => $sourceFilter,
                'po_status' => $poStatusFilter,
                'currency' => $targetCurrency,
            ], static fn ($value) => $value !== null && $value !== '');
        @endphp

        <x-ui.ag-grid
            id="referencePriceBenchmarkGrid"
            :title="__($rp.'.historical.title')"
            :description="__($rp.'.historical.description')"
            variant="index"
            mode="paginated"
            table-key="purchasing.reference_prices.benchmark"
            :data-url="route($prefix.'.grid-data')"
            filter-bar-selector="#benchmarkRefFilterForm"
            :columns="$benchmarkGridColumns ?? []"
            :initial-rows="$benchmarkGridInitialRows ?? []"
            :initial-pagination="$benchmarkGridInitialPagination ?? null"
            :initial-extra-params="$benchmarkInitialExtraParams"
            :page-size="$benchmarkGridPageSize ?? 25"
            :views-endpoint="$benchmarkTableViewPayload['views_endpoint'] ?? null"
            :initial-view="$benchmarkTableViewPayload['initial_view'] ?? null"
            :saved-views="$benchmarkTableViewPayload['saved_views'] ?? []"
            :can-share-team-views="$benchmarkTableViewPayload['can_share_team_views'] ?? false"
            :empty-description="__($rp.'.historical.no_data')"
        >
            <x-slot:actions>
                <x-ui.status-chip tone="info" size="md">
                    <x-ui.icon name="globe" size="xs" class="tw:inline tw:mr-1" />
                    {{ __($rp.'.historical.company_wide_badge') }}
                </x-ui.status-chip>
            </x-slot:actions>
        </x-ui.ag-grid>

    {{-- TAB 3: LEGACY ARCHIVE --}}
    @elseif($activeTab === 'legacy')
        <div class="tw:p-3 tw:rounded-ui-md tw:bg-surface-container tw:border tw:border-outline-variant tw:flex tw:items-center tw:gap-3 tw:mb-4">
            <x-ui.icon name="info" size="sm" class="tw:text-primary tw:shrink-0" />
            <p class="tw:text-ui-xs tw:text-on-surface-variant tw:m-0">{{ __($rp.'.legacy.notice') }}</p>
        </div>

        @php
            $legacyStatus = $filters['status'] ?? 'active';
            $legacyResetUrl = route($prefix.'.index', ['tab' => 'legacy']);
            $legacyRemoveUrl = static function (array $dropKeys) use ($prefix): string {
                $query = array_merge(request()->query(), ['tab' => 'legacy']);
                foreach ($dropKeys as $key) {
                    unset($query[$key]);
                }

                return route($prefix.'.index', $query);
            };
            $legacyLinkAttrs = ['data-server-tab' => '', 'data-tab-name' => 'legacy'];
            $legacyStatusLabels = [
                'active' => __($rp.'.status_active'),
                'void' => __($rp.'.status_void'),
                'all' => __($rp.'.status_all'),
            ];

            $legacyChips = [];
            if (! empty($filters['search'])) {
                $legacyChips[] = [
                    'key' => 'search',
                    'label' => __($rp.'.material_code'),
                    'value' => (string) $filters['search'],
                    'removeUrl' => $legacyRemoveUrl(['search']),
                    'removeAttrs' => $legacyLinkAttrs,
                ];
            }
            if (! empty($filters['shape'])) {
                $legacyChips[] = [
                    'key' => 'shape',
                    'label' => __($rp.'.shape'),
                    'value' => (string) $filters['shape'],
                    'removeUrl' => $legacyRemoveUrl(['shape']),
                    'removeAttrs' => $legacyLinkAttrs,
                ];
            }
            if (! empty($filters['currency'])) {
                $legacyChips[] = [
                    'key' => 'currency',
                    'label' => __($rp.'.currency'),
                    'value' => (string) $filters['currency'],
                    'removeUrl' => $legacyRemoveUrl(['currency']),
                    'removeAttrs' => $legacyLinkAttrs,
                ];
            }
            if ($legacyStatus !== 'active') {
                $legacyChips[] = [
                    'key' => 'status',
                    'label' => __($rp.'.status'),
                    'value' => $legacyStatusLabels[$legacyStatus] ?? (string) $legacyStatus,
                    'removeUrl' => $legacyRemoveUrl(['status']),
                    'removeAttrs' => $legacyLinkAttrs,
                ];
            }
        @endphp

        <x-ui.filter-bar
            id="legacyRefFilterForm"
            :action="route($prefix.'.index')"
            :server-tabs="true"
            :aria-label="__($rp.'.legacy.title')"
            :has-active-filters="count($legacyChips) > 0"
            :reset-url="$legacyResetUrl"
            :reset-label="__($rp.'.reset')"
            :reset-attrs="$legacyLinkAttrs"
            :submit-label="__($rp.'.filter')"
            class="tw:mb-4"
        >
            <x-slot:hidden>
                <input type="hidden" name="tab" value="legacy">
            </x-slot:hidden>

            <x-slot:search>
                <label for="referencePriceSearch" class="tw:sr-only">{{ __($rp.'.material_code') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    type="search"
                    name="search"
                    id="referencePriceSearch"
                    value="{{ $filters['search'] ?? '' }}"
                    placeholder="{{ __($rp.'.search_placeholder') }}"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                    autocomplete="off"
                >
            </x-slot:search>

            <x-slot:filters>
                <label for="referencePriceShapeFilter" class="tw:sr-only">{{ __($rp.'.shape') }}</label>
                <select name="shape" id="referencePriceShapeFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-40">
                    <option value="">{{ __($rp.'.all_shapes') }}</option>
                    @foreach($shapes as $shape)
                        <option value="{{ $shape }}" @selected(($filters['shape'] ?? '') === $shape)>{{ $shape }}</option>
                    @endforeach
                </select>

                <label for="referencePriceCurrencyFilter" class="tw:sr-only">{{ __($rp.'.currency') }}</label>
                <select name="currency" id="referencePriceCurrencyFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-36">
                    <option value="">{{ __($rp.'.all_currencies') }}</option>
                    @foreach($currencies as $currency)
                        <option value="{{ $currency }}" @selected(($filters['currency'] ?? '') === $currency)>{{ $currency }}</option>
                    @endforeach
                </select>

                <label for="referencePriceStatusFilter" class="tw:sr-only">{{ __($rp.'.status') }}</label>
                <select name="status" id="referencePriceStatusFilter" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-40">
                    <option value="active" @selected($legacyStatus === 'active')>{{ __($rp.'.status_active') }}</option>
                    <option value="void" @selected($legacyStatus === 'void')>{{ __($rp.'.status_void') }}</option>
                    <option value="all" @selected($legacyStatus === 'all')>{{ __($rp.'.status_all') }}</option>
                </select>
            </x-slot:filters>

            <x-slot:chips>
                <x-ui.filter-chips
                    :items="$legacyChips"
                    :clear-url="$legacyResetUrl"
                    :clear-attrs="$legacyLinkAttrs"
                    :server-tabs="true"
                />
            </x-slot:chips>
        </x-ui.filter-bar>

        @php
            $legacyInitialExtraParams = array_filter([
                'tab' => 'legacy',
                'shape' => $filters['shape'] ?? null,
                'currency' => $filters['currency'] ?? null,
                'status' => $legacyStatus,
            ], static fn ($value) => $value !== null && $value !== '');
        @endphp

        <x-ui.ag-grid
            id="referencePriceLegacyGrid"
            :title="__($rp.'.legacy.title')"
            variant="index"
            mode="paginated"
            table-key="purchasing.reference_prices.legacy"
            :data-url="route($prefix.'.grid-data')"
            filter-bar-selector="#legacyRefFilterForm"
            :columns="$legacyGridColumns ?? []"
            :initial-rows="$legacyGridInitialRows ?? []"
            :initial-pagination="$legacyGridInitialPagination ?? null"
            :initial-extra-params="$legacyInitialExtraParams"
            :page-size="$legacyGridPageSize ?? 25"
            :views-endpoint="$legacyTableViewPayload['views_endpoint'] ?? null"
            :initial-view="$legacyTableViewPayload['initial_view'] ?? null"
            :saved-views="$legacyTableViewPayload['saved_views'] ?? []"
            :can-share-team-views="$legacyTableViewPayload['can_share_team_views'] ?? false"
            :empty-description="__($rp.'.empty')"
        />
    @endif
</div>

