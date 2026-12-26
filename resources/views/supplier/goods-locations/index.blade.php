@extends('layouts.app')

@section('title', __('shipments.preshipment.locations_title').' - ADASI Portal')
@section('page-title', __('shipments.preshipment.locations_title'))

@section('content')
@php
    $atLimit = $activeCount >= $maxLocations;
    $hasFormErrors = $errors->any();
    $oldFormMode = old('_location_form_mode', 'create');
    $oldEditHash = old('_location_edit_hash', '');
    $initialCountry = \App\Support\CountryCatalog::normalizeCode(old('country', '')) ?? '';
    $countryOptions = collect($countries)->map(fn (string $label, string $code) => [
        'value' => $code,
        'label' => $label,
        'sublabel' => $code,
        'searchKeywords' => "{$label} {$code}",
    ])->values()->all();
    $goodsLocationConfig = [
        'mode' => $oldFormMode,
        'formAction' => $oldFormMode === 'edit' && $oldEditHash ? route('supplier.goods-locations.update', $oldEditHash) : route('supplier.goods-locations.store'),
        'storeUrl' => route('supplier.goods-locations.store'),
        'editHash' => $oldEditHash,
        'fields' => [
            'name' => old('name', ''),
            'contact' => old('contact', ''),
            'address' => old('address', ''),
            'city' => old('city', ''),
            'country' => $initialCountry,
            'country_unmapped' => '',
            'telephone' => old('telephone', ''),
            'mobile' => old('mobile', ''),
            'fax' => old('fax', ''),
            'email' => old('email', ''),
            'is_default' => (bool) old('is_default', false),
        ],
        'labels' => [
            'edit' => __('shipments.preshipment.locations_edit'),
            'add' => __('shipments.preshipment.locations_add'),
            'legacyCountryNotice' => __('shipments.preshipment.legacy_country_notice', ['value' => ':val']),
        ],
    ];
@endphp

<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('shipments.preshipment.locations_title')" />

    <x-ui.ag-grid
        id="goodsLocationsGrid"
        variant="index"
        table-key="supplier.goods_locations"
        :title="__('shipments.preshipment.locations_title')"
        :data-url="route('supplier.goods-locations.grid-data')"
        :inline-edit-url="\App\Support\PortalPath::routePath('supplier.goods-locations.inline-update', [], request())"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="false"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :empty-title="__('shipments.preshipment.locations_empty_title')"
        :empty-description="__('shipments.preshipment.locations_empty_description')"
        command-bar
        searchable
        :search-placeholder="__('table.search.goods_locations_placeholder')"
        :search-label="__('table.search.goods_locations_label')"
    >
        <x-slot:create>
            @unless($atLimit)
                <button
                    type="button"
                    class="ui-ag-command ui-ag-command--primary ui-motion ui-focus-ring"
                    data-adasi-grid-create
                    data-open-goods-location-create
                    aria-label="{{ __('table.toolbar.new').': '.__('shipments.preshipment.locations_add') }}"
                >
                    <x-ui.icon name="plus" size="sm" aria-hidden="true" />
                    <span>{{ __('shipments.preshipment.locations_add') }}</span>
                </button>
            @endunless
        </x-slot:create>
        <x-slot:references>
            <x-ui.grid-command-item icon="arrow-left" :href="route('supplier.shipments.index')">
                {{ __('shipments.copy.back_to_shipments') }}
            </x-ui.grid-command-item>
        </x-slot:references>
        <x-slot:help>{{ __('shipments.preshipment.locations_description') }} ({{ __('shipments.preshipment.locations_count', ['count' => $activeCount, 'max' => $maxLocations]) }})</x-slot:help>
    </x-ui.ag-grid>
</div>

{{-- Dialog rendered outside the grid section so shortcuts never fire from inside the form --}}
<div
    x-data="adasiGoodsLocationModal"
    x-on:goods-location-open-create.window="openCreate"
    x-on:goods-location-open-edit.window="handleEditEvent($event)"
    x-on:close-ui-dialog.window="handleDialogClose($event)"
>
    <script type="application/json" data-alpine-config>{!! json_encode($goodsLocationConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
    <x-ui.dialog
        name="goods-location-form"
        :title="__('shipments.preshipment.locations_title')"
        max-width="2xl"
        :show="$hasFormErrors"
    >
        <x-slot:header>
            <h2
                id="goods-location-form-title"
                class="tw:m-0 tw:text-ui-xl tw:font-semibold tw:text-on-surface"
                x-text="dialogTitle"
            ></h2>
        </x-slot:header>

        <form method="POST" :action="formAction" id="goodsLocationModalForm" class="tw:grid tw:gap-3">
            @csrf
            <template x-if="isEditMode">
                <input type="hidden" name="_method" value="PUT">
            </template>
            <input type="hidden" name="_location_form_mode" :value="mode">
            <input type="hidden" name="_location_edit_hash" :value="editHash">

            <div class="tw:grid tw:gap-3 tw:sm:grid-cols-2">
                <div class="tw:sm:col-span-2">
                    <label for="loc_name" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('shipments.preshipment.name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only">{{ __('common.upload.required') }}</span>
                    </label>
                    <input type="text" name="name" id="loc_name" x-model="fields.name" maxlength="191" required aria-required="true"
                        @error('name') aria-invalid="true" aria-describedby="loc_name_error" @enderror
                        class="ui-input ui-input--sm tw:min-h-[2.5rem] @error('name') is-invalid @enderror">
                    @error('name')<div id="loc_name_error" class="ui-field-error" role="alert">{{ $message }}</div>@enderror
                </div>

                <div class="tw:sm:col-span-2">
                    <label for="loc_contact" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('shipments.preshipment.contact') }}
                    </label>
                    <input type="text" name="contact" id="loc_contact" x-model="fields.contact" maxlength="150"
                        @error('contact') aria-invalid="true" aria-describedby="loc_contact_error" @enderror
                        class="ui-input ui-input--sm tw:min-h-[2.5rem] @error('contact') is-invalid @enderror">
                    @error('contact')<div id="loc_contact_error" class="ui-field-error" role="alert">{{ $message }}</div>@enderror
                </div>

                <div class="tw:sm:col-span-2">
                    <label for="loc_address" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('shipments.preshipment.address') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only">{{ __('common.upload.required') }}</span>
                    </label>
                    <textarea name="address" id="loc_address" x-model="fields.address" rows="2" maxlength="1000" required aria-required="true"
                        @error('address') aria-invalid="true" aria-describedby="loc_address_error" @enderror
                        class="ui-textarea @error('address') is-invalid @enderror"></textarea>
                    @error('address')<div id="loc_address_error" class="ui-field-error" role="alert">{{ $message }}</div>@enderror
                </div>

                <div x-on:change="handleCountryChange($event)">
                    <x-ui.searchable-select
                        name="country"
                        id="loc_country"
                        :label="__('shipments.preshipment.country')"
                        label-class="ui-label tw:mb-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface"
                        :value="$initialCountry"
                        :options="$countryOptions"
                        :placeholder="__('shipments.preshipment.select_country')"
                        :required="true"
                        :show-sublabel-on-trigger="false"
                        :error="$errors->first('country')"
                    />
                    <p x-show="hasCountryUnmapped" x-cloak class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:text-warning"
                       x-text="countryUnmappedText"></p>
                </div>

                <div>
                    <label for="loc_city" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('shipments.preshipment.city') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only">{{ __('common.upload.required') }}</span>
                    </label>
                    <input type="text" name="city" id="loc_city" x-model="fields.city" maxlength="120" required aria-required="true"
                        @error('city') aria-invalid="true" aria-describedby="loc_city_error" @enderror
                        class="ui-input ui-input--sm tw:min-h-[2.5rem] @error('city') is-invalid @enderror">
                    @error('city')<div id="loc_city_error" class="ui-field-error" role="alert">{{ $message }}</div>@enderror
                </div>

                <div>
                    <label for="loc_telephone" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('shipments.preshipment.telephone') }}
                    </label>
                    <input type="tel" inputmode="tel" name="telephone" id="loc_telephone" x-model="fields.telephone" maxlength="30"
                        placeholder="{{ __('shipments.preshipment.phone_placeholder') }}"
                        @error('telephone') aria-invalid="true" aria-describedby="loc_telephone_error" @enderror
                        class="ui-input ui-input--sm tw:min-h-[2.5rem] @error('telephone') is-invalid @enderror">
                    @error('telephone')<div id="loc_telephone_error" class="ui-field-error" role="alert">{{ $message }}</div>@enderror
                </div>

                <div>
                    <label for="loc_mobile" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('shipments.preshipment.mobile') }}
                    </label>
                    <input type="tel" inputmode="tel" name="mobile" id="loc_mobile" x-model="fields.mobile" maxlength="30"
                        placeholder="{{ __('shipments.preshipment.phone_placeholder') }}"
                        @error('mobile') aria-invalid="true" aria-describedby="loc_mobile_error" @enderror
                        class="ui-input ui-input--sm tw:min-h-[2.5rem] @error('mobile') is-invalid @enderror">
                    @error('mobile')<div id="loc_mobile_error" class="ui-field-error" role="alert">{{ $message }}</div>@enderror
                </div>

                <div>
                    <label for="loc_fax" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('shipments.preshipment.fax') }}
                    </label>
                    <input type="tel" inputmode="tel" name="fax" id="loc_fax" x-model="fields.fax" maxlength="30"
                        placeholder="{{ __('shipments.preshipment.phone_placeholder') }}"
                        @error('fax') aria-invalid="true" aria-describedby="loc_fax_error" @enderror
                        class="ui-input ui-input--sm tw:min-h-[2.5rem] @error('fax') is-invalid @enderror">
                    @error('fax')<div id="loc_fax_error" class="ui-field-error" role="alert">{{ $message }}</div>@enderror
                </div>

                <div>
                    <label for="loc_email" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('shipments.preshipment.email') }}
                    </label>
                    <input type="email" name="email" id="loc_email" x-model="fields.email" maxlength="191"
                        @error('email') aria-invalid="true" aria-describedby="loc_email_error" @enderror
                        class="ui-input ui-input--sm tw:min-h-[2.5rem] @error('email') is-invalid @enderror">
                    @error('email')<div id="loc_email_error" class="ui-field-error" role="alert">{{ $message }}</div>@enderror
                </div>
            </div>

            <div class="ui-check-group tw:mb-0 tw:pt-2 tw:border-t tw:border-outline-variant">
                <input type="hidden" name="is_default" value="0">
                <input type="checkbox" class="ui-check" name="is_default" id="loc_is_default" value="1" x-model="fields.is_default">
                <label class="tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:cursor-pointer" for="loc_is_default">
                    {{ __('shipments.preshipment.set_location_default') }}
                </label>
            </div>
        </form>

        <x-slot:actions>
            <x-ui.button type="button" variant="outline" size="sm" data-close-ui-dialog="goods-location-form">
                {{ __('shipments.copy.cancel') }}
            </x-ui.button>
            <x-ui.button type="submit" form="goodsLocationModalForm" variant="primary" size="sm">
                <x-slot:leading><x-ui.icon name="save" size="sm" /></x-slot:leading>
                {{ __('shipments.preshipment.locations_save') }}
            </x-ui.button>
        </x-slot:actions>
    </x-ui.dialog>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const gridEl = document.getElementById('goodsLocationsGrid');
    const createBtn = document.querySelector('[data-open-goods-location-create]');
    createBtn?.addEventListener('click', () => {
        window.dispatchEvent(new CustomEvent('goods-location-open-create'));
    });

    gridEl?.addEventListener('adasi:ag-grid:action', (event) => {
        if (event.detail?.action?.key !== 'edit_location') return;
        event.preventDefault();
        const loc = event.detail?.rowData?.meta?.location;
        if (loc) {
            window.dispatchEvent(new CustomEvent('goods-location-open-edit', { detail: loc }));
        }
    });
});
</script>
@endpush
