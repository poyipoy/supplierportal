{{--
    Multi-row UPD Expense input partial (PERJALANAN DINAS DALAM / LUAR KOTA).
    Must live inside an Alpine component providing the updItemsEditor API (gaClaimForm).
    @param string      $idPrefix             unique prefix so multiple forms never collide on HTML ids
    @param string      $today                Y-m-d upper bound for item dates
    @param bool        $standaloneTotal      show the live total summary box inline (default true)
    @param string|null $valueName            optional hidden authoritative total field (e.g. amount)
    @param bool        $showDescriptionField render optional claim-level remarks textarea
    @param array       $prefill              optional draft or existing values
--}}
@php
    $idPrefix = $idPrefix ?? 'upd';
    $today = $today ?? \App\Support\BusinessTime::today()->toDateString();
    $standaloneTotal = $standaloneTotal ?? true;
    $valueName = $valueName ?? null;
    $showDescriptionField = $showDescriptionField ?? false;
    $prefill = $prefill ?? [];
    $descriptionValue = old('description', $prefill['description'] ?? '');
    $currentYear = (int) substr($today, 0, 4);
    $years = range($currentYear - 2, $currentYear + 1);
    $months = [
        '01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr',
        '05' => 'May', '06' => 'Jun', '07' => 'Jul', '08' => 'Aug',
        '09' => 'Sep', '10' => 'Oct', '11' => 'Nov', '12' => 'Dec',
    ];
    $suggestPopoverId = $idPrefix.'-claim-suggestions-popover';
    $suggestListId = $idPrefix.'-claim-suggestions-list';
@endphp

<div
    class="tw:grid tw:gap-4"
    data-upd-fields
    x-on:pointerdown.window="if (updSuggestOpen && !$event.target.closest('[data-upd-suggest-anchor]') && !$event.target.closest('[data-upd-suggest-popover]')) closeUpdSuggestions()"
    x-on:adasi:dismiss-overlays.window="if (updSuggestOpen) closeUpdSuggestions()"
>
    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
        {{ __('ga.upd.section_help') }}
    </p>

    @if($valueName)
        <input type="hidden" name="{{ $valueName }}" :value="updTotalDecimal" data-upd-value>
    @endif

    @if($standaloneTotal)
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3.5 tw:py-2.5">
            <div class="tw:text-ui-xs tw:text-on-surface-variant">
                <span class="tw:font-semibold tw:text-on-surface">{{ __('ga.upd.total_label') }}</span>
                <span
                    class="tw:ms-1.5 ui-tabular-nums"
                    x-text="'(' + @js(__('ga.upd.line_count', ['count' => ':count'])).replace(':count', String(updItems.length)) + ')'"
                ></span>
            </div>
            <output role="status" aria-live="polite" aria-atomic="true" class="ui-tabular-nums tw:text-base tw:font-bold tw:text-primary" x-text="formattedUpdTotal">
                Rp 0,00
            </output>
        </div>
    @endif

    <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:items-start tw:gap-4">
        <div class="tw:min-w-0 tw:sm:col-span-2 tw:grid tw:content-start tw:gap-1.5">
            <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                {{ __('ga.upd.period') }} <span class="tw:text-error" aria-hidden="true">*</span>
            </span>
            <input type="hidden" name="upd_period" :value="updPeriod">
            <div class="tw:grid tw:grid-cols-2 tw:gap-2">
                <div class="tw:min-w-0">
                    <label for="{{ $idPrefix }}-period-month" class="tw:sr-only">{{ __('ga.upd.period_month') }}</label>
                    <select
                        id="{{ $idPrefix }}-period-month"
                        x-model="updPeriodMonth"
                        class="ui-select tw:min-h-[var(--ui-control-height-md)]"
                        aria-label="{{ __('ga.upd.period_month') }}"
                    >
                        @foreach($months as $num => $label)
                            <option value="{{ $num }}">{{ $num }} - {{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="tw:min-w-0">
                    <label for="{{ $idPrefix }}-period-year" class="tw:sr-only">{{ __('ga.upd.period_year') }}</label>
                    <select
                        id="{{ $idPrefix }}-period-year"
                        x-model="updPeriodYear"
                        class="ui-select tw:min-h-[var(--ui-control-height-md)]"
                        aria-label="{{ __('ga.upd.period_year') }}"
                    >
                        @foreach($years as $year)
                            <option value="{{ $year }}">{{ $year }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            @error('upd_period')
                <p class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <div class="tw:min-w-0 tw:grid tw:content-start tw:gap-1.5">
            <label for="{{ $idPrefix }}-npk" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                {{ __('ga.upd.npk') }}
            </label>
            <input
                id="{{ $idPrefix }}-npk"
                name="upd_npk"
                type="text"
                maxlength="40"
                x-model="updNpk"
                placeholder="{{ __('ga.upd.npk_placeholder') }}"
                class="ui-input tw:min-h-[var(--ui-control-height-md)] @error('upd_npk') is-invalid @enderror"
                aria-describedby="{{ $idPrefix }}-npk-help"
            >
            <p id="{{ $idPrefix }}-npk-help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('ga.upd.npk_help') }}
            </p>
            @error('upd_npk')
                <p class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="tw:grid tw:gap-3">
        @error('upd_items')
            <p class="ui-field-error tw:m-0" role="alert">{{ $message }}</p>
        @enderror

        <div
            data-upd-scroll-region
            role="region"
            aria-label="{{ __('ga.upd.lines_region_label') }}"
            x-bind:tabindex="updItems.length >= 3 ? '0' : null"
            x-on:scroll.passive="if (updSuggestOpen) closeUpdSuggestions()"
            class="ui-upd-lines-scroll ui-focus-ring"
            x-bind:class="updItems.length >= 3 ? 'ui-upd-lines-scroll--bounded tw:md:rounded-ui-md tw:md:border tw:md:border-outline-variant tw:md:bg-surface-low tw:md:p-3' : ''"
        >
            <template x-for="(row, rowIdx) in updItems" :key="row._uid">
                <section
                    class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-4 tw:grid tw:gap-3.5"
                    :data-upd-row="rowIdx"
                    x-init="$nextTick(() => initUpdRow($el, row, @js($idPrefix.'-row')))"
                >
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-outline-variant tw:pb-2.5">
                        <h3
                            class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface ui-tabular-nums"
                            x-text="@js(__('ga.upd.row_heading', ['index' => ':index'])).replace(':index', String(rowIdx + 1))"
                        ></h3>
                        <div class="tw:flex tw:items-center tw:gap-2.5">
                            <span
                                class="ui-tabular-nums tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant"
                                x-show="row.amount !== ''"
                                x-text="'Rp ' + row.amount"
                            ></span>
                            <x-ui.button
                                type="button"
                                variant="danger-outline"
                                size="sm"
                                x-show="updItems.length > 1"
                                x-on:click="removeUpdItem(rowIdx)"
                                x-bind:aria-label="(labels.updRemoveRow || 'Remove line :row').replace(':row', String(rowIdx + 1))"
                            >
                                <x-slot:leading><x-ui.icon name="trash-2" size="sm" /></x-slot:leading>
                                {{ __('common.actions.delete') }}
                            </x-ui.button>
                        </div>
                    </div>

                    {{-- Row 1: Date (TGL), Claim Description (CLAIM), Destination (TUJUAN) --}}
                    <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-12 tw:gap-3 tw:items-start">
                        <div class="tw:min-w-0 tw:sm:col-span-4 tw:lg:col-span-3">
                            <x-ui.date-picker
                                id="{{ $idPrefix }}-row-tpl-date"
                                name="_upd_date_tpl"
                                :label="__('ga.upd.col_date')"
                                :max="$today"
                                required
                                x-bind:name="`upd_items[${rowIdx}][item_date]`"
                                x-model="row.item_date"
                                x-on:change="row.item_date = $event.target.value; refresh()"
                            />
                        </div>

                        <div class="tw:min-w-0 tw:sm:col-span-8 tw:lg:col-span-5 tw:grid tw:content-start tw:gap-1.5">
                            <label :for="`{{ $idPrefix }}-claim-${row._uid}`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('ga.upd.col_claim') }} <span class="tw:text-error" aria-hidden="true">*</span>
                            </label>
                            <div
                                class="ui-upd-suggest__anchor tw:relative tw:min-w-0"
                                data-upd-suggest-anchor
                                x-bind:data-upd-suggest-open="(updSuggestOpen && updSuggestRowUid === row._uid) ? 'true' : null"
                            >
                                <input
                                    :id="`{{ $idPrefix }}-claim-${row._uid}`"
                                    :name="`upd_items[${rowIdx}][claim_description]`"
                                    type="text"
                                    maxlength="180"
                                    required
                                    autocomplete="off"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    aria-controls="{{ $suggestListId }}"
                                    x-bind:aria-expanded="(updSuggestOpen && updSuggestRowUid === row._uid) ? 'true' : 'false'"
                                    x-bind:aria-activedescendant="(updSuggestOpen && updSuggestRowUid === row._uid && updSuggestActiveIdx >= 0) ? '{{ $idPrefix }}-claim-opt-' + updSuggestActiveIdx : null"
                                    x-model="row.claim_description"
                                    x-on:focus="openUpdSuggestions(row, $el.parentElement, { showAll: true })"
                                    x-on:input="onUpdClaimInput(row, $el.parentElement)"
                                    x-on:keydown.arrow-down.prevent="navigateUpdSuggestions(row, $el.parentElement, 1)"
                                    x-on:keydown.arrow-up.prevent="navigateUpdSuggestions(row, $el.parentElement, -1)"
                                    x-on:keydown.enter="onUpdClaimEnter(row, $event)"
                                    x-on:keydown.escape="if (updSuggestOpen && updSuggestRowUid === row._uid) { $event.preventDefault(); $event.stopPropagation(); closeUpdSuggestions(); }"
                                    x-on:keydown.tab="if (updSuggestOpen) closeUpdSuggestions()"
                                    x-on:blur="if (updSuggestOpen && updSuggestRowUid === row._uid) closeUpdSuggestions()"
                                    placeholder="{{ __('ga.upd.claim_placeholder') }}"
                                    class="ui-input tw:min-h-[var(--ui-control-height-md)] tw:pe-9"
                                >
                                <button
                                    type="button"
                                    tabindex="-1"
                                    class="ui-upd-suggest__toggle"
                                    aria-label="{{ __('ga.upd.claim_suggestions_toggle') }}"
                                    x-bind:aria-expanded="(updSuggestOpen && updSuggestRowUid === row._uid) ? 'true' : 'false'"
                                    x-on:mousedown.prevent
                                    x-on:click="toggleUpdSuggestions(row, $el.previousElementSibling, $el.parentElement)"
                                >
                                    <span class="ui-custom-select__chevron" aria-hidden="true">
                                        <x-ui.icon name="chevron-down" size="xs" />
                                    </span>
                                </button>
                            </div>
                        </div>

                        <div class="tw:min-w-0 tw:sm:col-span-12 tw:lg:col-span-4 tw:grid tw:content-start tw:gap-1.5">
                            <label :for="`{{ $idPrefix }}-dest-${row._uid}`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('ga.upd.col_destination') }}
                            </label>
                            <input
                                :id="`{{ $idPrefix }}-dest-${row._uid}`"
                                :name="`upd_items[${rowIdx}][destination]`"
                                type="text"
                                maxlength="180"
                                x-model="row.destination"
                                placeholder="{{ __('ga.upd.destination_placeholder') }}"
                                class="ui-input tw:min-h-[var(--ui-control-height-md)]"
                            >
                        </div>
                    </div>

                    {{-- Row 2: Eligibility (E/NE) and Claim Amount (JML CLAIM Rp) --}}
                    <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-12 tw:gap-3 tw:items-start">
                        <div class="tw:min-w-0 tw:sm:col-span-5 tw:lg:col-span-4 tw:grid tw:content-start tw:gap-1.5">
                            <label :for="`{{ $idPrefix }}-ene-${row._uid}`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('ga.upd.col_eligibility') }} <span class="tw:text-error" aria-hidden="true">*</span>
                            </label>
                            <select
                                :id="`{{ $idPrefix }}-ene-${row._uid}`"
                                :name="`upd_items[${rowIdx}][eligibility_code]`"
                                required
                                x-model="row.eligibility_code"
                                class="ui-select tw:min-h-[var(--ui-control-height-md)]"
                            >
                                <option value="E">{{ __('ga.upd.eligibility_e') }}</option>
                                <option value="NE">{{ __('ga.upd.eligibility_ne') }}</option>
                            </select>
                        </div>

                        <div class="tw:min-w-0 tw:sm:col-span-7 tw:lg:col-span-8 tw:grid tw:content-start tw:gap-1.5">
                            <label :for="`{{ $idPrefix }}-amt-${row._uid}`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                {{ __('ga.upd.col_amount') }} <span class="tw:text-error" aria-hidden="true">*</span>
                            </label>
                            <input
                                :id="`{{ $idPrefix }}-amt-${row._uid}`"
                                :name="`upd_items[${rowIdx}][amount]`"
                                type="text"
                                inputmode="decimal"
                                required
                                data-format-number="true"
                                data-unit="IDR"
                                x-model="row.amount"
                                x-on:input="refresh()"
                                placeholder="0"
                                class="ui-input tw:min-h-[var(--ui-control-height-md)] ui-tabular-nums tw:text-end"
                            >
                        </div>
                    </div>

                    {{-- Row 3: Odometer KM readings (Before, After, Net, Computed preview) --}}
                    <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant/80 tw:bg-surface tw:p-3 tw:grid tw:gap-2.5">
                        <input type="hidden" :name="`upd_items[${rowIdx}][km_over_60]`" x-model="row.km_over_60">

                        <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-2 tw:lg:grid-cols-4 tw:gap-3 tw:items-start">
                            <div class="tw:min-w-0 tw:grid tw:content-start tw:gap-1.5">
                                <label :for="`{{ $idPrefix }}-km-before-${row._uid}`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('ga.upd.col_km_before') }}
                                </label>
                                <input
                                    :id="`{{ $idPrefix }}-km-before-${row._uid}`"
                                    :name="`upd_items[${rowIdx}][km_before]`"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    inputmode="decimal"
                                    x-model="row.km_before"
                                    x-on:input="refresh()"
                                    placeholder="{{ __('ga.upd.km_placeholder') }}"
                                    class="ui-input tw:min-h-[var(--ui-control-height-md)] ui-tabular-nums tw:text-end"
                                >
                            </div>

                            <div class="tw:min-w-0 tw:grid tw:content-start tw:gap-1.5">
                                <label :for="`{{ $idPrefix }}-km-after-${row._uid}`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('ga.upd.col_km_after') }}
                                </label>
                                <input
                                    :id="`{{ $idPrefix }}-km-after-${row._uid}`"
                                    :name="`upd_items[${rowIdx}][km_after]`"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    inputmode="decimal"
                                    x-model="row.km_after"
                                    x-on:input="refresh()"
                                    x-bind:class="isUpdKmOrderInvalid(row) ? 'is-invalid' : ''"
                                    x-bind:aria-invalid="isUpdKmOrderInvalid(row) ? 'true' : null"
                                    x-bind:aria-describedby="isUpdKmOrderInvalid(row) ? `{{ $idPrefix }}-km-order-err-${row._uid}` : null"
                                    placeholder="{{ __('ga.upd.km_placeholder') }}"
                                    class="ui-input tw:min-h-[var(--ui-control-height-md)] ui-tabular-nums tw:text-end"
                                >
                            </div>

                            <div class="tw:min-w-0 tw:grid tw:content-start tw:gap-1.5">
                                <label :for="`{{ $idPrefix }}-km-net-${row._uid}`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                                    {{ __('ga.upd.col_km_net') }}
                                </label>
                                <input
                                    :id="`{{ $idPrefix }}-km-net-${row._uid}`"
                                    :name="`upd_items[${rowIdx}][km_net]`"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    inputmode="decimal"
                                    x-model="row.km_net"
                                    x-on:input="refresh()"
                                    placeholder="{{ __('ga.upd.km_placeholder') }}"
                                    class="ui-input tw:min-h-[var(--ui-control-height-md)] ui-tabular-nums tw:text-end"
                                >
                            </div>

                            <div class="tw:min-w-0 tw:grid tw:content-start tw:gap-1.5">
                                <span
                                    :id="`{{ $idPrefix }}-km-comp-lbl-${row._uid}`"
                                    class="tw:text-ui-sm tw:font-semibold tw:text-on-surface-variant"
                                >
                                    {{ __('ga.upd.col_km_net_computed') }}
                                </span>
                                <output
                                    :aria-labelledby="`{{ $idPrefix }}-km-comp-lbl-${row._uid}`"
                                    class="tw:min-h-[var(--ui-control-height-md)] tw:flex tw:items-center tw:justify-end tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3 tw:text-ui-sm tw:font-bold ui-tabular-nums tw:text-on-surface"
                                >
                                    <span x-text="computedUpdNetKm(row) !== '' ? computedUpdNetKm(row) + ' km' : '—'"></span>
                                </output>
                            </div>
                        </div>

                        <p
                            :id="`{{ $idPrefix }}-km-order-err-${row._uid}`"
                            role="alert"
                            x-show="isUpdKmOrderInvalid(row)"
                            x-cloak
                            class="ui-field-error tw:m-0"
                        >
                            {{ __('ga.upd.validation.km_after_gte_before') }}
                        </p>

                        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:text-ui-xs tw:text-on-surface-variant">
                            <span>{{ __('ga.upd.km_computed_hint') }}</span>
                            <span x-show="row.km_over_60 !== ''" x-cloak>
                                {{ __('ga.upd.col_km60_legacy') }}: <strong class="tw:text-on-surface" x-text="row.km_over_60"></strong>
                            </span>
                        </div>
                    </div>
                </section>
            </template>
        </div>

        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
                <x-ui.button
                    type="button"
                    variant="outline-primary"
                    size="sm"
                    data-upd-row-add
                    x-on:click="addUpdItem()"
                    x-bind:disabled="updItems.length >= maxUpdItems"
                >
                    <x-slot:leading><x-ui.icon name="plus" size="sm" /></x-slot:leading>
                    {{ __('ga.upd.add_row') }}
                </x-ui.button>
                <span
                    x-show="updItems.length >= 3"
                    x-cloak
                    class="tw:hidden tw:md:inline tw:text-ui-xs tw:text-on-surface-variant"
                >
                    {{ __('ga.upd.scroll_hint') }}
                </span>
            </div>
            <span class="tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('ga.upd.total_synced_hint') }}
            </span>
        </div>

        @if($showDescriptionField)
            <x-ui.textarea
                name="description"
                :id="$idPrefix.'-description'"
                :label="__('ga.form.remarks_label')"
                :optional-label="__('ga.form.optional')"
                :placeholder="__('ga.form.description_placeholder')"
                :value="$descriptionValue"
                rows="2"
                maxlength="1000"
            />
        @endif

        <span class="tw:sr-only" aria-live="polite" x-text="announcement"></span>

        {{-- Shared Top-Layer Popover Menu styled identically to AdasiSelect --}}
        <div
            id="{{ $suggestPopoverId }}"
            popover="manual"
            data-upd-suggest-popover
            class="ui-upd-suggest__popover"
            x-on:mousedown.prevent
        >
            <div
                id="{{ $suggestListId }}"
                role="listbox"
                aria-label="{{ __('ga.upd.claim_suggestions_label') }}"
                class="ui-custom-select__list"
            >
                <template x-for="(opt, optIdx) in filteredUpdSuggestions" :key="opt">
                    <div
                        role="option"
                        :id="`{{ $idPrefix }}-claim-opt-${optIdx}`"
                        :aria-selected="(updActiveSuggestRow && String(updActiveSuggestRow.claim_description || '').trim().toUpperCase() === opt) ? 'true' : 'false'"
                        :class="{ 'ui-custom-select__option--active': updSuggestActiveIdx === optIdx }"
                        class="ui-custom-select__option"
                        x-on:mouseenter="updSuggestActiveIdx = optIdx"
                        x-on:click="selectUpdSuggestion(opt)"
                    >
                        <span class="ui-custom-select__option-label" x-text="opt"></span>
                        <span
                            class="ui-custom-select__check"
                            aria-hidden="true"
                            x-show="updActiveSuggestRow && String(updActiveSuggestRow.claim_description || '').trim().toUpperCase() === opt"
                        >
                            <x-ui.icon name="check" size="xs" />
                        </span>
                    </div>
                </template>
            </div>
        </div>
    </div>
</div>
