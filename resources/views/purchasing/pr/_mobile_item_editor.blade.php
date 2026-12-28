{{-- Mobile Material Item Editor & Adaptive Cards View for PR Create & Edit --}}
<div class="tw:md:hidden tw:mb-4" id="prMobileItemSection">
    {{-- Header: Counter & Mode Switcher --}}
    <div class="tw:flex tw:items-center tw:justify-between tw:mb-2.5 tw:px-1">
        <div class="tw:flex tw:items-center tw:gap-2">
            <span class="tw:text-ui-xs tw:font-bold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">
                {{ __('purchasing.copy.material_requirements') }}
            </span>
            <span class="tw:inline-flex tw:items-center tw:justify-center tw:rounded-full tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:bg-primary-container tw:text-primary ui-tabular-nums" id="prMobileItemCount">
                0
            </span>
        </div>
        <x-ui.button
            type="button"
            variant="outline"
            size="sm"
            id="btnTogglePrTableView"
            aria-expanded="false"
        >
            <x-ui.icon name="table" size="xs" class="tw:me-1" />
            <span id="btnTogglePrTableLabel">{{ __('purchasing.mobile_editor.view_full_table') }}</span>
        </x-ui.button>
    </div>

    {{-- Cards List Container --}}
    <div id="prMobileCardsList" class="tw:flex tw:flex-col tw:gap-3 tw:mb-3"></div>

    {{-- Empty State (Shown when no items exist) --}}
    <div id="prMobileEmptyState" class="tw:p-6 tw:text-center tw:rounded-ui-md tw:border tw:border-dashed tw:border-outline tw:bg-surface-container-low tw:mb-3">
        <div class="tw:w-10 tw:h-10 tw:rounded-full tw:bg-surface-container tw:text-on-surface-variant tw:flex tw:items-center tw:justify-center tw:mx-auto tw:mb-2">
            <x-ui.icon name="package-search" size="md" />
        </div>
        <div class="tw:text-on-surface tw:text-ui-sm tw:font-bold">{{ __('purchasing.mobile_editor.empty_title') }}</div>
        <div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-1 tw:max-w-xs tw:mx-auto">
            {{ __('purchasing.mobile_editor.empty_help') }}
        </div>
    </div>

    {{-- Prominent Add Button --}}
    <x-ui.button
        type="button"
        size="md"
        id="btnOpenMobileMaterialModal"
        class="tw:w-full tw:justify-center tw:min-h-12 tw:gap-2 tw:text-ui-sm tw:font-bold"
    >
        <x-ui.icon name="plus-circle" size="md" />
        <span>{{ __('purchasing.copy.add_material') }}</span>
    </x-ui.button>
</div>

{{-- Mobile Material Modal Editor (Bottom Sheet / Fullscreen Dialog) --}}
<dialog class="ui-native-dialog" id="mobileMaterialModal" aria-labelledby="mobileMaterialModalTitle" closedby="none">
    <div class="modal-dialog modal-dialog-scrollable modal-fullscreen-sm-down modal-lg">
        <div class="modal-content tw:bg-surface tw:border tw:border-outline tw:rounded-ui-lg">
            {{-- Modal Header --}}
            <div class="modal-header tw:bg-surface-container tw:border-b tw:border-outline-variant tw:py-3 tw:px-4">
                <div class="tw:flex tw:items-center tw:gap-2">
                    <div class="tw:w-8 tw:h-8 tw:rounded-ui-sm tw:bg-primary-container tw:text-primary tw:flex tw:items-center tw:justify-center">
                        <x-ui.icon name="package" size="sm" />
                    </div>
                    <h2 class="modal-title tw:text-ui-base tw:font-bold tw:text-on-surface tw:m-0" id="mobileMaterialModalTitle">
                        {{ __('purchasing.mobile_editor.add_title') }}
                    </h2>
                </div>
                <button type="button" class="btn-close ui-focus-ring" data-ui-modal-close aria-label="{{ __('purchasing.mobile_editor.close') }}"></button>
            </div>

            {{-- Modal Body --}}
            <div class="modal-body tw:p-4 tw:space-y-4">
                <input type="hidden" id="mmEditingIndex" value="-1">
                <input type="hidden" id="mmMaterialMasterId" value="">
                <input type="hidden" id="mmHsCodeManualOverride" value="0">
                <input type="hidden" id="mmWeightManualOverride" value="0">

                {{-- Step 1: Material Master Search --}}
                <div class="tw:space-y-1.5">
                    <label for="mmMaterialSearch" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('purchasing.copy.material') }} <span class="tw:text-error">*</span>
                    </label>
                    <div class="tw:relative">
                        <div class="ui-input-group">
                            <span class="ui-input-group-text tw:bg-surface-container tw:border-outline">
                                <x-ui.icon name="search" size="xs" />
                            </span>
                            <input
                                type="text"
                                id="mmMaterialSearch"
                                class="ui-input ui-input--sm"
                                placeholder="{{ __('purchasing.copy.search_grade_or_name_e_g_skd11_dc53_s50c') }}"
                                autocomplete="off"
                            >
                            <x-ui.button
                                type="button"
                                variant="outline"
                                size="sm"
                                icon-only
                                :label="__('purchasing.mobile_editor.clear_selection')"
                                id="mmBtnClearMaterial"
                                class="tw:hidden tw:shrink-0"
                                :title="__('purchasing.mobile_editor.clear_selection')"
                            >
                                <x-ui.icon name="x" size="xs" />
                            </x-ui.button>
                        </div>

                        {{-- Autocomplete Results List --}}
                        <div
                            id="mmMaterialResults"
                            class="tw:list-none tw:m-0 tw:p-0 tw:border tw:border-outline-variant tw:rounded-ui-sm tw:shadow-ui-2 tw:hidden tw:absolute tw:left-0 tw:right-0 tw:top-full tw:mt-1 tw:bg-surface tw:z-[1070] tw:max-h-56 tw:overflow-y-auto tw:rounded-ui-sm tw:border tw:border-outline"
                            role="listbox"
                        ></div>
                    </div>

                    {{-- Selected Material Feedback Box --}}
                    <div id="mmSelectedFeedback" class="tw:hidden tw:mt-2 tw:p-2.5 tw:rounded-ui-sm tw:bg-surface-container-low tw:border tw:border-outline-variant tw:flex tw:items-center tw:justify-between">
                        <div class="tw:min-w-0">
                            <div class="tw:text-ui-xs tw:font-bold tw:text-on-surface" id="mmSelectedName"></div>
                            <div class="tw:text-ui-xs tw:text-on-surface-variant" id="mmSelectedGrade"></div>
                        </div>
                        <span class="tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold tw:text-success tw:bg-success-container tw:px-2 tw:py-0.5 tw:rounded-ui-xs">
                            <x-ui.icon name="check-circle" size="xs" /> {{ __('purchasing.mobile_editor.selected') }}
                        </span>
                    </div>
                </div>

                {{-- Step 2: Shape, Order Quantity & Unit --}}
                <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-3">
                    <div>
                        <label for="mmShape" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('purchasing.copy.shape') }} <span class="tw:text-error">*</span>
                        </label>
                        <select id="mmShape" class="ui-select ui-select--sm tw:mt-1">
                            <option value="">{{ __('purchasing.copy.select') }}</option>
                            @foreach(\App\Models\PrItem::SHAPES as $shape)
                                <option value="{{ $shape }}">{{ $shape }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="mmQuantity" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('purchasing.copy.order_quantity') }} <span class="tw:text-error">*</span>
                        </label>
                        <input type="number" id="mmQuantity" min="1" step="1" value="1" class="ui-input ui-input--sm tw:text-end tw:mt-1" required>
                    </div>

                    @php
                        $mmUnitsLookupUrl = \App\Support\PortalPath::routePath('ui.lookups.index', ['entity' => 'units']);
                        $mmUnitsBrowseLabel = __('table.lookup.browse_action', ['entity' => __('table.lookup.titles.units')]);
                    @endphp
                    <div>
                        <label for="mmUnit" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('purchasing.copy.unit') }}
                        </label>
                        <div
                            class="ui-browse-field ui-browse-field--text tw:mt-1"
                            data-ui-browse-field
                            data-lookup-entity="units"
                            data-lookup-url="{{ $mmUnitsLookupUrl }}"
                            data-lookup-mode="text"
                            data-lookup-value-key="code"
                            data-lookup-title="{{ __('table.lookup.titles.units') }}"
                        >
                            <input
                                type="text"
                                id="mmUnit"
                                class="ui-input ui-input--sm ui-browse-field__input"
                                data-ui-browse-value
                                data-ui-browse-display
                                value="pcs"
                                readonly
                                maxlength="10"
                                autocomplete="off"
                            >
                            <div class="ui-browse-field__controls">
                                <button
                                    type="button"
                                    class="ui-browse-field__btn ui-browse-field__btn--zoom ui-focus-ring"
                                    data-ui-browse-trigger
                                    aria-label="{{ $mmUnitsBrowseLabel }}"
                                    data-ui-tooltip="{{ $mmUnitsBrowseLabel }} (Ctrl+B)"
                                >
                                    <x-ui.icon name="text-search" size="xs" aria-hidden="true" />
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Step 3: Dimensions Specification (Dynamic Grid) --}}
                <div class="tw:p-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container-low">
                    <div class="tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-2.5">
                        {{ __('purchasing.mobile_editor.dimensions_mm') }}
                    </div>
                    <div class="tw:grid tw:grid-cols-2 tw:sm:grid-cols-3 tw:gap-2.5" id="mmDimensionsGrid">
                        @foreach(\App\Models\PrItem::FIXED_DIMENSION_ORDER as $dim)
                            <div class="mm-dim-container" data-dim-field="{{ $dim }}">
                                <label for="mm_dim_{{ $dim }}" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:mb-1 tw:block">
                                    {{ \App\Models\PrItem::dimensionLabel($dim) }} (mm)
                                </label>
                                <input
                                    type="number"
                                    step="0.0001"
                                    min="0.0001"
                                    id="mm_dim_{{ $dim }}"
                                    data-dim-name="{{ $dim }}"
                                    class="ui-input ui-input--sm tw:text-end mm-dim-input"
                                    placeholder="0.0"
                                >
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- Step 4: Weight & HS Code Preview --}}
                <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:gap-3">
                    {{-- Weight --}}
                    <div>
                        <label for="mmWeightNeeded" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('purchasing.copy.weight_unit_kg_e8ab70') }}
                        </label>
                        <input type="number" step="0.0001" id="mmWeightNeeded" class="ui-input ui-input--sm tw:text-end ui-tabular-nums tw:mt-1" value="0.0000">
                        <div class="tw:text-ui-xs tw:text-on-surface-variant tw:mt-1">
                            {{ __('purchasing.mobile_editor.total') }}: <strong id="mmTotalWeightDisplay" class="ui-tabular-nums tw:text-on-surface">0.0000 kg</strong>
                        </div>
                    </div>

                    {{-- HS Code --}}
                    <div>
                        <label for="mmHsCode" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('common.fields.hs_code') }}
                        </label>
                        <input type="text" id="mmHsCode" class="ui-input ui-input--sm tw:mt-1" placeholder="7228.xx.xx">
                    </div>
                </div>

                {{-- Step 5: Remarks / Notes --}}
                <div>
                    <label for="mmRemark" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('purchasing.mobile_editor.remark_optional') }}
                    </label>
                    <textarea id="mmRemark" rows="2" class="ui-textarea tw:mt-1" placeholder="{{ __('purchasing.mobile_editor.remark_placeholder') }}"></textarea>
                </div>
            </div>

            {{-- Modal Footer --}}
            <div class="modal-footer tw:flex tw:flex-col-reverse tw:sm:flex-row tw:gap-2 tw:border-t tw:border-outline-variant tw:bg-surface-container tw:p-3">
                <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-close class="tw:w-full tw:sm:w-auto tw:justify-center">
                    {{ __('purchasing.copy.cancel') }}
                </x-ui.button>
                <x-ui.button type="button" size="md" id="btnSaveMobileMaterialItem" class="tw:w-full tw:sm:w-auto tw:justify-center tw:min-h-11 tw:font-bold">
                    <x-ui.icon name="check" size="sm" />
                    <span>{{ __('purchasing.mobile_editor.save_to_pr') }}</span>
                </x-ui.button>
            </div>
        </div>
    </div>
</dialog>

