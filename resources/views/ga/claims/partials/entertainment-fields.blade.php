{{--
    Daftar nominatif fields shared by the Entertainment Sales claim form, the ENTERTAINMENT
    advance settlement form and the payment voucher form (employee payee).
    Parent Alpine component: gaClaimForm or gaSettlementForm (relations editor + refresh()).

    @param array  $prefill            draft payload or stored values (entertainment.*, relations)
    @param string $idPrefix           unique id prefix
    @param string $valueName          input name of the value: amount | realization_amount
    @param string|null $valueModel    Alpine model for the value (settlement form)
    @param string $relationSearchUrl  own-history suggestions endpoint
    @param string $today              Y-m-d (business date)
--}}
@php
    $ent = (array) (old('entertainment') ?? ($prefill['entertainment'] ?? []));
    $types = (array) config('ga_claims.entertainment_types', []);
    $otherType = (string) config('ga_claims.entertainment_other_type', 'other');
    $id = $idPrefix ?? 'ent';
    $valueName = $valueName ?? 'amount';
    $valueModel = $valueModel ?? null;
    $value = old($valueName, $prefill[$valueName] ?? '');
@endphp

<div class="tw:grid tw:gap-4" x-data="{ entType: @js((string) ($ent['type'] ?? '')) }">
    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.intro') }}</p>

    <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:items-start tw:gap-4">
        <x-ui.date-picker
            name="entertainment[given_on]"
            :id="$id.'-given-on'"
            :label="__('ga.entertainment.given_on')"
            :value="$ent['given_on'] ?? ''"
            :max="$today"
            required
        />

        <div class="tw:grid tw:content-start tw:gap-1.5">
            <label for="{{ $id }}-type" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                {{ __('ga.entertainment.type') }} <span class="tw:text-error" aria-hidden="true">*</span>
            </label>
            <select id="{{ $id }}-type" name="entertainment[type]" class="ui-select tw:min-h-[var(--ui-control-height-md)]" required x-model="entType">
                <option value="">{{ __('ga.form.type_option') }}</option>
                @foreach($types as $type)
                    <option value="{{ $type }}" @selected(($ent['type'] ?? '') === $type)>{{ \App\Models\GaEntertainmentDetail::typeLabel($type) }}</option>
                @endforeach
            </select>
        </div>

        <x-ui.input
            name="entertainment[venue_name]"
            :id="$id.'-venue-name'"
            :label="__('ga.entertainment.venue_name')"
            :value="$ent['venue_name'] ?? ''"
            maxlength="200"
            autocomplete="off"
            required
        />
    </div>

    <div x-show="entType === @js($otherType)" x-cloak>
        <x-ui.input
            name="entertainment[type_note]"
            :id="$id.'-type-note'"
            :label="__('ga.entertainment.type_note')"
            :value="$ent['type_note'] ?? ''"
            maxlength="150"
            x-bind:required="entType === @js($otherType)"
            x-bind:disabled="entType !== @js($otherType)"
        />
    </div>

    @if($showValue ?? true)
    <div class="tw:grid tw:grid-cols-1 tw:sm:grid-cols-3 tw:gap-4">
        @if($valueModel)
            <x-ui.input
                :name="$valueName"
                :id="$id.'-value'"
                type="text"
                inputmode="decimal"
                :label="__('ga.entertainment.value')"
                :value="$value"
                :placeholder="__('ga.form.example_amount')"
                class="ui-tabular-nums"
                data-entertainment-value
                x-model="{{ $valueModel }}"
                required
            />
        @else
            <x-ui.input
                :name="$valueName"
                :id="$id.'-value'"
                type="text"
                inputmode="decimal"
                :label="__('ga.entertainment.value')"
                :value="$value"
                :placeholder="__('ga.form.example_amount')"
                class="ui-tabular-nums"
                data-entertainment-value
                required
            />
        @endif
    </div>
    @endif

    <x-ui.textarea
        name="entertainment[venue_address]"
        :id="$id.'-venue-address'"
        :label="__('ga.entertainment.venue_address')"
        :value="$ent['venue_address'] ?? ''"
        rows="2"
        maxlength="500"
        autocomplete="off"
        required
    />

    <x-ui.textarea
        name="entertainment[business_purpose]"
        :id="$id.'-purpose'"
        :label="__('ga.entertainment.business_purpose')"
        :value="$ent['business_purpose'] ?? ''"
        rows="2"
        maxlength="1000"
        required
    />

    <fieldset class="tw:m-0 tw:p-0 tw:border-0 tw:min-w-0 tw:grid tw:gap-3">
        <legend class="tw:mb-2 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('ga.entertainment.section_relations') }}</legend>

        <x-ui.searchable-select
            name="relation_lookup"
            :id="$id.'-relation-lookup'"
            :label="__('ga.entertainment.relation_search')"
            :placeholder="__('ga.entertainment.relation_search_placeholder')"
            :options="[]"
            :remote="true"
            :suggestions-url="$relationSearchUrl"
            :allowCustom="$relationAllowCustom ?? false"
            :preloadOnOpen="$relationAllowCustom ?? false"
            :customOptionLabel="__('ga.entertainment.relation_add_custom')"
            :helper="($relationAllowCustom ?? false) ? __('ga.entertainment.relation_search_custom_help') : null"
        />

        <div class="tw:overflow-x-auto tw:rounded-ui-sm tw:border tw:border-outline-variant">
            <table class="tw:w-full tw:border-collapse tw:text-ui-xs ga-relations-table">
                <thead class="tw:bg-[var(--ui-table-header-bg)] tw:border-b tw:border-outline">
                    <tr class="tw:text-left tw:text-on-surface">
                        <th scope="col" class="tw:px-2.5 tw:py-2 tw:font-bold tw:uppercase tw:tracking-wider" id="{{ $id }}-col-name">{{ __('ga.entertainment.relation_name') }}</th>
                        <th scope="col" class="tw:px-2.5 tw:py-2 tw:font-bold tw:uppercase tw:tracking-wider" id="{{ $id }}-col-position">{{ __('ga.entertainment.position') }}</th>
                        <th scope="col" class="tw:px-2.5 tw:py-2 tw:font-bold tw:uppercase tw:tracking-wider" id="{{ $id }}-col-company">{{ __('ga.entertainment.company') }}</th>
                        <th scope="col" class="tw:px-2.5 tw:py-2 tw:font-bold tw:uppercase tw:tracking-wider" id="{{ $id }}-col-type">{{ __('ga.entertainment.business_type') }}</th>
                        <th scope="col" class="tw:px-2.5 tw:py-2"><span class="tw:sr-only">{{ __('ga.entertainment.actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(row, index) in relations" :key="index">
                        <tr class="tw:border-t tw:border-outline-variant" :data-relation-row="index">
                            @foreach(['name' => 150, 'position' => 150, 'company' => 200, 'business_type' => 150] as $field => $max)
                                <td class="tw:px-2 tw:py-1.5">
                                    <input
                                        type="text"
                                        class="ui-input ui-input--sm tw:w-full tw:min-w-32"
                                        maxlength="{{ $max }}"
                                        autocomplete="off"
                                        required
                                        x-model="row.{{ $field }}"
                                        :name="`relations[${index}][{{ $field }}]`"
                                        :aria-label="labels.rowLabel.replace(':field', @js(__('ga.entertainment.'.($field === 'name' ? 'relation_name' : $field)))).replace(':row', index + 1)"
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
                                    x-on:click="removeRelation(index)"
                                    x-bind:aria-label="labels.removeRelation.replace(':row', index + 1)"
                                    x-bind:title="labels.removeRelation.replace(':row', index + 1)"
                                />
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
            <x-ui.button type="button" variant="outline" size="sm" data-relation-add x-on:click="addRelation()" x-bind:disabled="relations.length >= maxRelations">
                <x-slot:leading><x-ui.icon name="plus" size="sm" /></x-slot:leading>
                {{ __('ga.entertainment.add_relation') }}
            </x-ui.button>
            <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('ga.entertainment.relations_limit', ['max' => (int) config('ga_claims.max_relations', 20)]) }}</span>
        </div>
        <p class="tw:sr-only" role="status" aria-live="polite" x-text="announcement"></p>
    </fieldset>

    <x-ui.input
        name="entertainment[internal_participants]"
        :id="$id.'-participants'"
        :label="__('ga.entertainment.internal_participants')"
        :helper="__('ga.entertainment.internal_participants_help')"
        :value="$ent['internal_participants'] ?? ''"
        maxlength="500"
        autocomplete="off"
    />
</div>
