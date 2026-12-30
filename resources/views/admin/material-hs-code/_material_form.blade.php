<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="materialModal" aria-labelledby="materialModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <form id="materialForm" method="POST" action="{{ route($masterRoutePrefix.'.material-masters.store') }}" class="modal-content">
            @csrf
            <input type="hidden" id="materialFormMethod">
            <input type="hidden" name="form_context" value="material">
            <input type="hidden" name="record_id" id="materialRecordId" value="{{ old('form_context') === 'material' ? old('record_id') : '' }}">

            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="materialModalTitle">{{ __('admin.copy.add_material_master') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('admin.copy.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" id="btnSaveMaterial" class="ui-ag-command ui-motion ui-focus-ring">
                        <span class="ui-spinner tw:hidden" id="spinnerSaveMaterial" aria-hidden="true"></span>
                        <x-ui.icon name="check" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('admin.copy.save_material') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('admin.copy.cancel') }}</span>
                    </button>
                </div>
            </div>
            <p class="ui-infor-dialog__help">{{ __('admin.copy.configure_material_identity_hs_classification_category_density_profile_and_manufacturer_scope') }}</p>

            <div class="modal-body tw:grid tw:gap-4">
                <div class="tw:grid tw:gap-4 tw:sm:grid-cols-2">
                    <div>
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="materialCode">
                            {{ __('admin.copy.material_code') }} <span class="tw:text-error">*</span>
                        </label>
                        <input
                            type="text"
                            name="material_code"
                            id="materialCode"
                            class="ui-input"
                            maxlength="100"
                            placeholder="{{ __('admin.copy.e_g_dc11_skd11_ss400') }}"
                            required
                            value="{{ old('form_context') === 'material' ? old('material_code') : '' }}"
                        >
                    </div>

                    <div>
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="materialRawCategory">
                            {{ __('admin.copy.raw_material_category') }} <span class="tw:text-on-surface-variant tw:font-normal">{{ __('admin.copy.optional') }}</span>
                        </label>
                        <input
                            type="text"
                            name="raw_category"
                            id="materialRawCategory"
                            class="ui-input"
                            maxlength="100"
                            placeholder="{{ __('admin.copy.e_g_cold_work_die_steel') }}"
                            value="{{ old('form_context') === 'material' ? old('raw_category') : '' }}"
                        >
                    </div>

                    <div>
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="materialHsCategory">
                            {{ __('admin.copy.hs_code_category') }} <span class="tw:text-on-surface-variant tw:font-normal">{{ __('admin.copy.optional') }}</span>
                        </label>
                        <select name="hs_category" id="materialHsCategory" class="ui-select">
                            <option value="">{{ __('admin.copy.unmapped_generic') }}</option>
                            @foreach($hsCategories as $category)
                                <option value="{{ $category }}">{{ \App\Models\MaterialMaster::hsCategoryLabel($category) }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="materialDensity">
                            {{ __('admin.copy.density_profile') }} <span class="tw:text-error">*</span>
                        </label>
                        <select name="density_profile" id="materialDensity" class="ui-select" required>
                            @foreach($densityProfiles as $density)
                                <option value="{{ $density }}">{{ \App\Models\MaterialMaster::densityProfileLabel($density) }} ({{ $density === 'steel' ? '7.85 g/cm³' : __('admin.copy.standard') }})</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="tw:sm:col-span-2">
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="materialManufacturer">
                            {{ __('admin.copy.manufacturer_scope') }} <span class="tw:text-error">*</span>
                        </label>
                        <select name="manufacturer_scope" id="materialManufacturer" class="ui-select" required>
                            @foreach($manufacturerScopes as $scope)
                                <option value="{{ $scope }}">{{ \App\Models\MaterialMaster::manufacturerScopeLabel($scope) }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="tw:sm:col-span-2 tw:pt-2">
                        <input type="hidden" name="is_active" value="0">
                        <div class="ui-check-group">
                            <input class="ui-switch" type="checkbox" name="is_active" value="1" id="materialActive" checked>
                            <label class="tw:cursor-pointer tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="materialActive">
                                {{ __('admin.copy.active_selectable_in_requisition_items') }}
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('admin.copy.material_code') }}</span>
                <span>{{ __('navigation.master_data') }}</span>
            </div>
        </form>
    </div>
</dialog>
