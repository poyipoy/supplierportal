@extends('layouts.app')

@section('title', __('admin.copy.master_material_hs_code_adasi_portal'))
@section('page-title', __('admin.copy.master_material_hs_code'))

@section('content')
<div class="tw:grid tw:gap-4">
    <x-ui.grid-page-title :title="__('admin.copy.master_material_and_hs_code')" />

    <x-ui.tab-list
        :label="__('admin.copy.master_data_workspace')"
        active="materials"
        :tabs="[
            ['id' => 'materials', 'label' => __('admin.copy.materials'), 'icon' => 'boxes'],
            ['id' => 'rules', 'label' => __('admin.copy.hs_code_rules'), 'icon' => 'sliders-horizontal'],
            ['id' => 'data-quality', 'label' => __('admin.copy.data_quality'), 'icon' => 'shield-check'],
        ]"
    />

    <div id="masterTabsContent">
        <div class="active" id="materials" role="tabpanel" aria-labelledby="materials-tab" tabindex="0">
            <x-ui.ag-grid
                id="materialsTable"
                variant="index"
                table-key="admin.material_masters"
                :title="__('admin.copy.material_register')"
                :data-url="route($masterRoutePrefix.'.material-masters.grid-data')"
                :inline-edit-url="\App\Support\PortalPath::routePath($masterRoutePrefix.'.material-masters.inline-update', [], request())"
                :views-endpoint="$materialsTableViewPayload['views_endpoint']"
                :initial-view="$materialsTableViewPayload['initial_view']"
                :saved-views="$materialsTableViewPayload['saved_views']"
                :can-share-team-views="$materialsTableViewPayload['can_share_team_views']"
                :columns="$materialsGridColumns"
                :page-size="$pageSize"
                command-bar
                searchable
                search-name="search"
                :search-placeholder="__('admin.copy.search_material_code_or_category')"
                :search-label="__('admin.copy.search_materials')"
            >
                <x-slot:create>
                    <x-ui.grid-command
                        create
                        id="btnAddMaterial"
                        :aria-label="__('table.toolbar.new').': '.__('admin.copy.add_material')"
                    />
                </x-slot:create>
                <x-slot:help>{{ __('admin.copy.searchable_operational_codes_and_their_calculation_and_hs_mapping_attributes') }}</x-slot:help>
            </x-ui.ag-grid>
        </div>

        <div id="rules" role="tabpanel" aria-labelledby="rules-tab" tabindex="0" hidden>
            <x-ui.ag-grid
                id="rulesTable"
                variant="index"
                table-key="admin.hs_code_rules"
                :title="__('admin.copy.hs_code_rule_register')"
                :data-url="route($masterRoutePrefix.'.hs-code-rules.grid-data')"
                :inline-edit-url="\App\Support\PortalPath::routePath($masterRoutePrefix.'.hs-code-rules.inline-update', [], request())"
                :views-endpoint="$rulesTableViewPayload['views_endpoint']"
                :initial-view="$rulesTableViewPayload['initial_view']"
                :saved-views="$rulesTableViewPayload['saved_views']"
                :can-share-team-views="$rulesTableViewPayload['can_share_team_views']"
                :columns="$rulesGridColumns"
                :page-size="$pageSize"
                command-bar
                searchable
                search-name="search"
                :search-placeholder="__('admin.copy.search_hs_code_or_category')"
                :search-label="__('admin.copy.search_hs_code_rules')"
            >
                <x-slot:create>
                    <x-ui.grid-command
                        create
                        id="btnAddRule"
                        :aria-label="__('table.toolbar.new').': '.__('admin.copy.add_rule')"
                    />
                </x-slot:create>
                <x-slot:help>{{ __('admin.copy.prioritized_dimensional_rules_used_by_the_deterministic_hs_code_mapping_workflow') }}</x-slot:help>
            </x-ui.ag-grid>
        </div>

        <div id="data-quality" role="tabpanel" aria-labelledby="data-quality-tab" tabindex="0" hidden>
            <h2 class="tw:sr-only">{{ __('admin.copy.data_quality') }}</h2>
            <x-ui.card>
                <x-ui.inline-loader id="qualityLoading" :label="__('admin.copy.analyzing_master_data')" class="tw:py-12" />
                <div id="qualityContent" class="tw:hidden">
                    <section class="tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low" aria-labelledby="quality-summary-title">
                        <h3 id="quality-summary-title" class="tw:sr-only">{{ __('admin.copy.data_quality_summary') }}</h3>
                        <dl class="tw:m-0 tw:grid tw:grid-cols-2 tw:lg:grid-cols-5">
                            @foreach([
                                ['id' => 'qualityMaterials', 'label' => __('admin.copy.materials')],
                                ['id' => 'qualityMapped', 'label' => __('admin.copy.with_hs_mapping')],
                                ['id' => 'qualityNeedsMapping', 'label' => __('admin.copy.needs_mapping')],
                                ['id' => 'qualityActiveRules', 'label' => __('admin.copy.active_rules')],
                                ['id' => 'qualityNeedsReview', 'label' => __('admin.copy.needs_review')],
                            ] as $metric)
                                <div class="tw:border-b tw:border-r tw:border-outline-variant tw:p-3 tw:last:border-r-0 tw:lg:border-b-0">
                                    <dt class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wide tw:text-on-surface-variant">{{ $metric['label'] }}</dt>
                                    <dd id="{{ $metric['id'] }}" class="ui-tabular-nums tw:m-0 tw:mt-1 tw:text-lg tw:font-semibold">-</dd>
                                </div>
                            @endforeach
                        </dl>
                    </section>

                    <div id="qualityError" class="tw:hidden tw:mt-4 tw:border tw:border-error/40 tw:bg-error-container tw:p-3 tw:text-ui-sm tw:text-on-surface" role="alert">{{ __('admin.copy.data_quality_could_not_be_loaded_try_opening_this_tab_again') }}</div>

                    <div class="tw:mt-5 tw:grid tw:gap-5 tw:lg:grid-cols-[minmax(0,1.35fr)_minmax(18rem,0.8fr)]">
                        <section class="tw:min-w-0 tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low" aria-labelledby="quality-attention-title">
                            <header class="tw:border-b tw:border-outline-variant tw:px-4 tw:py-3">
                                <h3 id="quality-attention-title" class="tw:m-0 tw:text-ui-sm tw:font-semibold">{{ __('admin.copy.needs_attention') }}</h3>
                                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('admin.copy.records_that_can_affect_automatic_hs_code_results') }}</p>
                            </header>
                            <div class="tw:divide-y tw:divide-outline-variant tw:text-ui-sm">
                                <div class="tw:p-4"><div class="tw:font-semibold">{{ __('admin.copy.materials_without_hs_mapping') }}</div><div id="unmappedMaterials" class="tw:mt-2"></div></div>
                                <div class="tw:p-4"><div class="tw:font-semibold">{{ __('admin.copy.categories_without_active_hs_rules') }}</div><div id="categoriesWithoutRules" class="tw:mt-2"></div></div>
                                <div class="tw:p-4"><div class="tw:font-semibold">{{ __('admin.copy.rules_needing_review') }}</div><div id="rulesNeedingReview" class="tw:mt-2"></div></div>
                            </div>
                        </section>
                        <section class="tw:min-w-0 tw:overflow-hidden tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low" aria-labelledby="quality-reference-title">
                            <header class="tw:border-b tw:border-outline-variant tw:px-4 tw:py-3">
                                <h3 id="quality-reference-title" class="tw:m-0 tw:text-ui-sm tw:font-semibold">{{ __('admin.copy.reference_context') }}</h3>
                                <p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-on-surface-variant">{{ __('admin.copy.useful_context_that_does_not_require_immediate_action') }}</p>
                            </header>
                            <div class="tw:divide-y tw:divide-outline-variant tw:text-ui-sm">
                                <div class="tw:p-4"><div class="tw:font-semibold">{{ __('admin.copy.duplicate_rule_coverage') }}</div><div id="duplicateRuleCoverage" class="tw:mt-2 tw:text-on-surface-variant"></div></div>
                                <div class="tw:p-4"><div class="tw:font-semibold">{{ __('admin.copy.inactive_rules_retained_for_reference') }}</div><div id="inactiveRulesForReference" class="tw:mt-2"></div></div>
                                <div class="tw:p-4"><div class="tw:font-semibold">{{ __('admin.copy.rule_categories_not_used_by_materials') }}</div><div id="unusedRuleCategories" class="tw:mt-2"></div></div>
                                <div class="tw:p-4"><div class="tw:font-semibold">{{ __('admin.copy.reference_only_materials') }}</div><div id="referenceOnlyMaterials" class="tw:mt-2"></div></div>
                            </div>
                        </section>
                    </div>
                </div>
            </x-ui.card>
        </div>
    </div>
</div>

@include('admin.material-hs-code._material_form')
@include('admin.material-hs-code._rule_form')
@endsection

@push('scripts')
@include('admin.material-hs-code._script')
@endpush
