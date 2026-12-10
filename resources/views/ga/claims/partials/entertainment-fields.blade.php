{{--
    Multi-event Daftar Nominatif Biaya Entertainment (Lampiran SE-27/PJ.22/1986) editor.
    Shared by Employee Claim Create, Payment Voucher Create (Employee Entertainment), and
    Advance Entertainment Settlement forms.

    Parent Alpine component: gaClaimForm or gaSettlementForm (manages `items[]`, totals,
    relation suggestions, and live completeness).

    @param array       $prefill              draft payload or stored values
    @param string      $idPrefix             unique id prefix
    @param string|null $valueName            hidden authoritative total field: amount | realization_amount | null
    @param bool        $showDescriptionField whether to render the claim-level Tujuan Bisnis textarea (true on Employee Claim form)
    @param string      $relationSearchUrl    own-history (and local supplier on PV) suggestions endpoint
    @param bool        $relationAllowCustom  allow custom entry in quick search
    @param string      $today                Y-m-d business date
--}}
@php
    use App\Models\GaEntertainmentDetail;

    $formTypes = (array) config('ga_claims.entertainment_form_types', config('ga_claims.entertainment_types', []));
    $otherType = (string) config('ga_claims.entertainment_other_type', 'other');
    $id = $idPrefix ?? 'ent';
    $valueName = $valueName ?? null;
    $showDescriptionField = $showDescriptionField ?? false;
    $descriptionValue = old('description', $prefill['description'] ?? ($prefill['entertainment']['business_purpose'] ?? ''));
    $maxItems = (int) config('ga_claims.max_entertainment_items', 25);
    $maxRelations = (int) config('ga_claims.max_relations', 20);
@endphp

<div class="tw:grid tw:gap-4">
    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.intro') }}</p>

    @if($valueName)
        <input type="hidden" name="{{ $valueName }}" :value="totalAmountDecimal" data-entertainment-value>
    @endif

    {{-- Live Multi-Event Total Summary Bar --}}
    <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-low tw:px-3.5 tw:py-2.5">
        <div class="tw:text-ui-xs tw:text-on-surface-variant">
            <span class="tw:font-semibold tw:text-on-surface">{{ __('ga.entertainment.total_summary_label') }}</span>
            <span class="tw:ms-1.5 ui-tabular-nums" x-text="`(${items.length} ${@js(__('ga.entertainment.events_unit'))} · ${totalRelationsCount} ${@js(__('ga.entertainment.relations_unit'))})`"></span>
        </div>
        <output role="status" aria-live="polite" aria-atomic="true" class="ui-tabular-nums tw:text-base tw:font-bold tw:text-primary" x-text="formattedTotalAmount">
            Rp 0,00
        </output>
    </div>

    {{-- Repeating Event Cards (Kegiatan #1 .. #N) --}}
    <div class="tw:grid tw:gap-4">
        <template x-for="(item, itemIdx) in items" :key="item._uid">
            <section
                class="tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface tw:p-4 tw:grid tw:gap-4"
                :data-entertainment-item="itemIdx"
                x-init="$nextTick(() => initEventCard($el, item, @js($id)))"
            >
                <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-outline-variant tw:pb-2.5">
                    <h3 class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface" x-text="labels.eventHeading ? labels.eventHeading.replace(':index', itemIdx + 1) : `Kegiatan #${itemIdx + 1}`"></h3>
                    <div class="tw:flex tw:items-center tw:gap-2">
                        <span class="ui-tabular-nums tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant" x-show="item.amount !== ''" x-text="`Rp ${item.amount}`"></span>
                        <x-ui.button
                            type="button"
                            variant="danger-outline"
                            size="sm"
                            x-show="items.length > 1"
                            x-on:click="removeItem(itemIdx)"
                            x-bind:aria-label="(labels.removeEvent || 'Hapus kegiatan #:index').replace(':index', itemIdx + 1)"
                        >
                            <x-slot:leading><x-ui.icon name="trash-2" size="sm" /></x-slot:leading>
                            {{ __('ga.entertainment.remove_event') }}
                        </x-ui.button>
                    </div>
                </div>

                <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:items-start tw:gap-4">
                    <x-ui.date-picker
                        name="entertainment_items[__tpl__][given_on]"
                        :id="$id.'-tpl-given-on'"
                        :label="__('ga.entertainment.given_on')"
                        :value="''"
                        :max="$today"
                        required
                        x-model="item.given_on"
                        x-bind:name="`entertainment_items[${itemIdx}][given_on]`"
                    />

                    <div class="tw:grid tw:content-start tw:gap-1.5">
                        <label :for="`{{ $id }}-${item._uid}-type`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('ga.entertainment.type') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <select
                            :id="`{{ $id }}-${item._uid}-type`"
                            :name="`entertainment_items[${itemIdx}][type]`"
                            class="ui-select tw:min-h-[var(--ui-control-height-md)]"
                            required
                            x-model="item.type"
                            x-on:change="refresh()"
                        >
                            <option value="">{{ __('ga.form.type_option') }}</option>
                            @foreach($formTypes as $type)
                                @if($type === $otherType)
                                    <option value="meal" x-show="item.type === 'meal'">{{ GaEntertainmentDetail::typeLabel('meal') }}</option>
                                @endif
                                <option value="{{ $type }}">{{ GaEntertainmentDetail::typeLabel($type) }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="tw:grid tw:content-start tw:gap-1.5">
                        <label :for="`{{ $id }}-${item._uid}-venue-name`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('ga.entertainment.venue_name') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <input
                            type="text"
                            :id="`{{ $id }}-${item._uid}-venue-name`"
                            :name="`entertainment_items[${itemIdx}][venue_name]`"
                            x-model="item.venue_name"
                            maxlength="200"
                            autocomplete="off"
                            required
                            class="ui-input tw:min-h-[var(--ui-control-height-md)]"
                            placeholder="{{ __('ga.entertainment.venue_name_placeholder') }}"
                        >
                    </div>
                </div>

                <div x-show="item.type === @js($otherType)" x-cloak class="tw:grid tw:content-start tw:gap-1.5">
                    <label :for="`{{ $id }}-${item._uid}-type-note`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('ga.entertainment.type_note') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                    </label>
                    <input
                        type="text"
                        :id="`{{ $id }}-${item._uid}-type-note`"
                        :name="`entertainment_items[${itemIdx}][type_note]`"
                        x-model="item.type_note"
                        maxlength="150"
                        autocomplete="off"
                        x-bind:required="item.type === @js($otherType)"
                        x-bind:disabled="item.type !== @js($otherType)"
                        class="ui-input tw:min-h-[var(--ui-control-height-md)]"
                    >
                </div>

                <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-12 tw:items-start tw:gap-4">
                    <div class="tw:min-w-0 tw:sm:col-span-6 tw:grid tw:content-start tw:gap-1.5">
                        <label :for="`{{ $id }}-${item._uid}-venue-address`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('ga.entertainment.venue_address') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <input
                            type="text"
                            :id="`{{ $id }}-${item._uid}-venue-address`"
                            :name="`entertainment_items[${itemIdx}][venue_address]`"
                            x-model="item.venue_address"
                            maxlength="500"
                            autocomplete="off"
                            required
                            class="ui-input tw:min-h-[var(--ui-control-height-md)]"
                            placeholder="{{ __('ga.entertainment.venue_address_placeholder') }}"
                        >
                    </div>

                    <div class="tw:min-w-0 tw:sm:col-span-4 tw:grid tw:content-start tw:gap-1.5">
                        <label :for="`{{ $id }}-${item._uid}-amount`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('ga.entertainment.value') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <input
                            type="text"
                            inputmode="decimal"
                            :id="`{{ $id }}-${item._uid}-amount`"
                            :name="`entertainment_items[${itemIdx}][amount]`"
                            x-model="item.amount"
                            x-on:input="refresh()"
                            placeholder="{{ __('ga.form.example_amount') }}"
                            required
                            data-format-number="true"
                            data-min-threshold="1000"
                            data-unit="IDR"
                            class="ui-input ui-tabular-nums tw:min-h-[var(--ui-control-height-md)]"
                        >
                    </div>

                    <div class="tw:min-w-0 tw:sm:col-span-2 tw:grid tw:content-start tw:gap-1.5">
                        <label :for="`{{ $id }}-${item._uid}-total-person`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('ga.entertainment.total_person') }} <span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <input
                            type="number"
                            inputmode="numeric"
                            min="1"
                            max="999"
                            step="1"
                            :id="`{{ $id }}-${item._uid}-total-person`"
                            :name="`entertainment_items[${itemIdx}][total_person]`"
                            :aria-describedby="`{{ $id }}-${item._uid}-total-person-help`"
                            x-model="item.total_person"
                            x-bind:min="Math.max(1, item.relations.length)"
                            x-on:input="refresh()"
                            required
                            class="ui-input ui-tabular-nums tw:min-h-[var(--ui-control-height-md)]"
                        >
                        <p :id="`{{ $id }}-${item._uid}-total-person-help`" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.total_person_help') }}</p>
                    </div>
                </div>

                {{-- Business Relations for this Event --}}
                <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0 tw:grid tw:gap-3">
                    <legend class="tw:mb-1 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.entertainment.section_relations') }}</legend>

                    {{-- Per-Event Remote Relation Lookup Combobox --}}
                    <div class="tw:relative tw:grid tw:gap-1.5" @click.outside="closeRelationSearch(itemIdx)">
                        <label :for="`{{ $id }}-${item._uid}-rel-search`" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                            {{ __('ga.entertainment.relation_search') }}
                        </label>
                        <div class="tw:relative">
                            <input
                                type="text"
                                :id="`{{ $id }}-${item._uid}-rel-search`"
                                x-model="item._searchQuery"
                                x-on:focus="openRelationSearch(itemIdx)"
                                x-on:input="scheduleRelationSearch(itemIdx)"
                                x-on:keydown.arrow-down.prevent="navigateRelationSearch(itemIdx, 1)"
                                x-on:keydown.arrow-up.prevent="navigateRelationSearch(itemIdx, -1)"
                                x-on:keydown.enter="confirmRelationSearch(itemIdx, $event)"
                                x-on:keydown.escape.prevent="closeRelationSearch(itemIdx)"
                                role="combobox"
                                aria-autocomplete="list"
                                :aria-expanded="item._searchOpen ? 'true' : 'false'"
                                :aria-controls="`{{ $id }}-${item._uid}-rel-listbox`"
                                :aria-activedescendant="item._searchOpen && item._searchHighlighted >= 0 ? `{{ $id }}-${item._uid}-rel-opt-${item._searchHighlighted}` : null"
                                data-ignore-dirty="true"
                                autocomplete="off"
                                autocorrect="off"
                                spellcheck="false"
                                maxlength="120"
                                placeholder="{{ __('ga.entertainment.relation_search_placeholder') }}"
                                class="ui-input ui-input--sm tw:w-full"
                            >
                        </div>

                        <div
                            x-show="item._searchOpen && (item._searchLoading || item._searchResults.length > 0 || (relationAllowCustom && item._searchQuery.trim().length > 0))"
                            x-cloak
                            :id="`{{ $id }}-${item._uid}-rel-listbox`"
                            role="listbox"
                            class="tw:absolute tw:left-0 tw:right-0 tw:top-full tw:z-20 tw:mt-1 tw:max-h-52 tw:overflow-y-auto tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:p-1 tw:shadow-ui-2 tw:grid tw:gap-0.5"
                        >
                            <div x-show="item._searchLoading" class="tw:px-2.5 tw:py-2 tw:text-ui-xs tw:text-on-surface-variant">
                                {{ __('common.select.loading') }}
                            </div>
                            <template x-for="(opt, optIdx) in item._searchResults" :key="opt.value || optIdx">
                                <button
                                    type="button"
                                    role="option"
                                    :id="`{{ $id }}-${item._uid}-rel-opt-${optIdx}`"
                                    :aria-selected="item._searchHighlighted === optIdx ? 'true' : 'false'"
                                    x-on:mousedown.prevent
                                    x-on:click="selectRelationOption(itemIdx, opt)"
                                    class="tw:w-full tw:border-0 tw:text-left tw:rounded-ui-sm tw:px-2.5 tw:py-2 tw:cursor-pointer tw:grid tw:gap-0.5 ui-motion"
                                    :class="item._searchHighlighted === optIdx ? 'tw:bg-primary-container tw:text-on-primary-container' : 'tw:bg-transparent tw:text-on-surface tw:hover:bg-surface-container-high'"
                                >
                                    <span class="tw:text-ui-xs tw:font-semibold" x-text="opt.label"></span>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant" x-show="opt.sublabel" x-text="opt.sublabel"></span>
                                </button>
                            </template>
                            <button
                                type="button"
                                role="option"
                                aria-selected="false"
                                x-show="relationAllowCustom && item._searchQuery.trim().length > 0"
                                x-on:mousedown.prevent
                                x-on:click="useCustomRelationSearch(itemIdx)"
                                class="tw:w-full tw:border tw:border-dashed tw:border-primary/40 tw:bg-primary/5 tw:text-left tw:rounded-ui-sm tw:px-2.5 tw:py-2 tw:text-ui-xs tw:text-primary tw:font-semibold tw:cursor-pointer"
                            >
                                <span>{{ __('ga.entertainment.relation_add_custom') }}: </span>
                                <span x-text="item._searchQuery.trim()"></span>
                            </button>
                        </div>
                    </div>

                    <div
                        tabindex="0"
                        role="region"
                        :aria-labelledby="`{{ $id }}-${item._uid}-relations-caption`"
                        class="ui-focus-ring tw:overflow-x-auto tw:rounded-ui-sm tw:border tw:border-outline-variant"
                    >
                        <table data-adasi-matrix class="ui-table ui-table--sm tw:w-full tw:border-collapse tw:text-ui-xs ga-relations-table">
                            <caption :id="`{{ $id }}-${item._uid}-relations-caption`" class="tw:sr-only">{{ __('ga.entertainment.section_relations') }}</caption>
                            <thead class="tw:bg-[var(--ui-table-header-bg)] tw:border-b tw:border-outline">
                                <tr class="tw:text-left tw:text-on-surface">
                                    <th scope="col" class="tw:px-2.5 tw:py-2 tw:font-bold tw:uppercase tw:tracking-wider">{{ __('ga.entertainment.relation_name') }}</th>
                                    <th scope="col" class="tw:px-2.5 tw:py-2 tw:font-bold tw:uppercase tw:tracking-wider">{{ __('ga.entertainment.position') }}</th>
                                    <th scope="col" class="tw:px-2.5 tw:py-2 tw:font-bold tw:uppercase tw:tracking-wider">{{ __('ga.entertainment.company') }}</th>
                                    <th scope="col" class="tw:px-2.5 tw:py-2 tw:font-bold tw:uppercase tw:tracking-wider">{{ __('ga.entertainment.business_type') }}</th>
                                    <th scope="col" class="tw:px-2.5 tw:py-2"><span class="tw:sr-only">{{ __('ga.entertainment.actions') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="(row, relIdx) in item.relations" :key="relIdx">
                                    <tr class="tw:border-t tw:border-outline-variant" :data-relation-row="relIdx">
                                        @foreach(['name' => 150, 'position' => 150, 'company' => 200, 'business_type' => 150] as $field => $max)
                                            <td class="tw:px-2 tw:py-1.5">
                                                <input
                                                    type="text"
                                                    class="ui-input ui-input--sm tw:w-full tw:min-w-32"
                                                    maxlength="{{ $max }}"
                                                    autocomplete="off"
                                                    required
                                                    x-model="row.{{ $field }}"
                                                    :name="`entertainment_items[${itemIdx}][relations][${relIdx}][{{ $field }}]`"
                                                    :aria-label="(labels.rowLabel || ':field (baris :row)').replace(':field', @js(__('ga.entertainment.'.($field === 'name' ? 'relation_name' : $field)))).replace(':row', relIdx + 1)"
                                                >
                                            </td>
                                        @endforeach
                                        <td class="tw:px-2 tw:py-1.5 tw:text-right">
                                            <x-ui.icon-button
                                                type="button"
                                                icon="trash-2"
                                                variant="danger-outline"
                                                size="md"
                                                :label="__('ga.entertainment.actions')"
                                                x-on:click="removeRelation(itemIdx, relIdx)"
                                                x-bind:aria-label="(labels.removeRelation || 'Hapus baris :row').replace(':row', relIdx + 1)"
                                                x-bind:title="(labels.removeRelation || 'Hapus baris :row').replace(':row', relIdx + 1)"
                                            />
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>

                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
                        <x-ui.button type="button" variant="outline" size="sm" data-relation-add x-on:click="addRelation(itemIdx)" x-bind:disabled="item.relations.length >= maxRelations">
                            <x-slot:leading><x-ui.icon name="plus" size="sm" /></x-slot:leading>
                            {{ __('ga.entertainment.add_relation') }}
                        </x-ui.button>
                        <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.relations_limit', ['max' => $maxRelations]) }}</span>
                    </div>
                </fieldset>
            </section>
        </template>
    </div>

    <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3">
        <x-ui.button type="button" variant="outline-primary" size="sm" data-entertainment-item-add x-on:click="addItem()" x-bind:disabled="items.length >= maxItems">
            <x-slot:leading><x-ui.icon name="plus" size="sm" /></x-slot:leading>
            {{ __('ga.entertainment.add_event') }}
        </x-ui.button>
        <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.events_limit', ['max' => $maxItems]) }}</span>
    </div>

    @if($showDescriptionField)
        <x-ui.textarea
            name="description"
            :id="$id.'-claim-description'"
            :label="__('ga.entertainment.business_purpose')"
            :helper="__('ga.entertainment.business_purpose_claim_help')"
            :value="$descriptionValue"
            rows="2"
            maxlength="1000"
        />
    @endif

    <p class="tw:sr-only" role="status" aria-live="polite" x-text="announcement"></p>
</div>
