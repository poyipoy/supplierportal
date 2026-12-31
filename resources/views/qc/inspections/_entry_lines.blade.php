{{--
    QC-01 entry lines: one row per material, for both surfaces (create.blade.php).
    Every row is always submitted, because the server refuses an inspection that misses a line; the filters
    only hide rows. Behaviour: resources/js/qc-inspection-form.js.
--}}
@php
    $headings = [
        'thickness' => __('qc.copy.thickness_mm'),
        'd_inner' => __('qc.copy.inner_dia_mm'),
        'd_outer' => __('qc.copy.outer_dia_mm'),
        'width' => __('qc.copy.width_mm'),
        'length' => __('qc.copy.length_mm'),
        'weight' => __('qc.copy.weight_unit_kg'),
    ];
    $columns = array_intersect_key($headings, array_merge(...array_column($lines, 'measurements')));
    $actualFields = \App\Http\Requests\Qc\StoreQcInspectionRequest::ACTUAL_FIELD_BY_DIMENSION;
    $limit = ['percent' => \App\Models\QcItem::DIFFERENCE_LIMIT_PERCENT];
    $decimal = static fn (string $value): string => $regionalFormatter->number($value, 'decimal');
    $total = count($lines);
    $filters = [
        'all' => ['label' => __('qc.entry.filter_all'), 'count' => $total],
        'pending' => ['label' => __('qc.entry.filter_pending'), 'count' => $total],
        'over' => ['label' => __('qc.record.difference_over_option', $limit), 'count' => 0],
        'ng' => ['label' => \App\Support\StatusHelper::qcLabel('ng'), 'count' => 0],
    ];
    $entryConfig = [
        'limitPercent' => $limit['percent'],
        'photoLimit' => $photoLimit,
        'openDefect' => \App\Enums\QcDefectType::OTHER->value,
        'decimalMark' => substr($decimal('0.5'), 1, 1),
        'text' => [
            'measured' => __('qc.entry.measured'),
            'ngLines' => __('qc.entry.ng_lines'),
            'photoCount' => __('qc.entry.photo_count'),
            'shown' => __('qc.entry.shown'),
            'copied' => __('qc.copy.copy_from_po_done'),
            'missing' => __('qc.entry.missing'),
            'range' => __('qc.entry.out_of_range'),
            'qtyRange' => __('qc.entry.qty_out_of_range'),
            'ngQtyRequired' => __('qc.entry.ng_qty_min_one'),
            'ngQtyMustBeZero' => __('qc.entry.ng_qty_zero_for_ok'),
            'defectMissing' => __('qc.entry.defect_missing'),
            'defectNoteMissing' => __('qc.entry.defect_note_missing', ['type' => \App\Enums\QcDefectType::OTHER->label()]),
            'incomplete' => __('qc.entry.incomplete'),
            'photoNeeded' => __('qc.entry.photo_needed'),
            'tooManyPhotos' => __('qc.entry.too_many_photos'),
            'tooManyNg' => __('qc.entry.too_many_ng'),
            'confirmTitle' => __('qc.copy.save_inspection_results'),
            'confirmLines' => __('qc.entry.confirm_lines'),
            'confirmOver' => __('qc.entry.confirm_over', $limit),
            'confirmBody' => __('qc.confirmations.save_body'),
            'confirmYes' => __('qc.copy.yes_save_results'),
            'confirmNo' => __('qc.copy.cancel'),
        ],
    ];
@endphp

<div class="ui-qc-entry__lines">
    <div class="ui-qc-entry__toolbar">
        <div class="ui-qc-entry__filters" role="group" aria-label="{{ __('qc.entry.filter_label') }}">
            @foreach($filters as $key => $filter)
                <button type="button" class="ui-qc-entry__filter ui-focus-ring" data-qc-filter="{{ $key }}" aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}">
                    <span>{{ $filter['label'] }}</span>
                    <span class="ui-qc-entry__filter-count ui-tabular-nums" data-qc-count="{{ $key }}">{{ $filter['count'] }}</span>
                </button>
            @endforeach
        </div>
        <div class="ui-qc-entry__find">
            <label for="qcFindMaterial">{{ __('qc.entry.find') }}</label>
            <input type="search" id="qcFindMaterial" class="ui-input ui-input--sm" placeholder="{{ __('qc.entry.find_placeholder') }}" autocomplete="off" data-qc-find>
        </div>
    </div>

    <div class="ui-qc-entry__errors"><div data-async-error-summary hidden></div></div>

    <div class="ui-qc-entry__scroll ui-table-sticky" role="region" tabindex="0" aria-label="{{ __('qc.entry.region_label') }}">
        <table class="ui-table ui-qc-lines" data-adasi-matrix>
            <caption class="tw:sr-only">{{ __('qc.entry.caption') }}</caption>
            <thead>
                <tr>
                    <th scope="col" class="ui-sticky-col ui-qc-lines__no">{{ __('qc.entry.line_no') }}</th>
                    <th scope="col" class="ui-sticky-col ui-qc-lines__material">{{ __('qc.copy.material') }}</th>
                    <th scope="col" class="ui-qc-lines__copy"><span class="tw:sr-only">{{ __('qc.copy.copy_from_po') }}</span></th>
                    @foreach($columns as $dimension => $heading)
                        <th scope="col" class="ui-qc-lines__measure">@if($dimension !== 'weight')<span class="ui-qc-lines__required" aria-hidden="true">*</span>@endif{{ $heading }}</th>
                    @endforeach
                    <th scope="col" class="ui-qc-lines__result"><span class="ui-qc-lines__required" aria-hidden="true">*</span>{{ __('qc.entry.result') }}</th>
                    <th scope="col" class="ui-qc-lines__qty"><span class="ui-qc-lines__required" aria-hidden="true">*</span>{{ __('qc.entry.good_qty') }}</th>
                    <th scope="col" class="ui-qc-lines__qty"><span class="ui-qc-lines__required" aria-hidden="true">*</span>{{ __('qc.entry.ng_qty') }}</th>
                    <th scope="col" class="ui-qc-lines__notes">{{ __('qc.entry.notes') }}</th>
                </tr>
            </thead>
            @foreach($lines as $index => $line)
                @php
                    $named = static fn (string $name): string => __('qc.entry.line_label', ['name' => $name, 'line' => $index + 1, 'material' => $line['material']]);
                    $isNg = old("items.{$index}.status") === 'ng';
                    $ordered = array_diff_key($line['measurements'], ['weight' => true]);
                    $copyValues = array_filter(array_map(static fn (array $spec): ?string => $spec['value'], $ordered), static fn (?string $value): bool => $value !== null);
                    $meta = array_filter([
                        $line['shape'],
                        $regionalFormatter->number(number_format($line['quantity']), 'international').' pcs',
                        $line['consignment_weight'] === null ? null : $decimal(\App\Support\NumberFormat::maxDecimals($line['consignment_weight'], 4)).' Kg',
                    ]);
                    $sizes = array_column($ordered, 'display');
                    $search = mb_strtolower(implode(' ', [$index + 1, $line['material'], $line['shape'], ...$sizes, ...array_map($decimal, $sizes)]));
                    $defaultGoodQty = old("items.{$index}.good_qty", $isNg ? max(0, (int) $line['quantity'] - 1) : (int) $line['quantity']);
                    $defaultNgQty = old("items.{$index}.ng_qty", $isNg ? 1 : 0);
                    $chosenDefect = old("items.{$index}.defect_code");
                @endphp
                {{-- data-defect puts the chosen type back when the NG row of this line is opened again. --}}
                <tbody class="ui-qc-lines__line" data-qc-line data-index="{{ $index }}" data-shipped-qty="{{ (int) $line['quantity'] }}" data-search="{{ $search }}" data-defect="{{ is_string($chosenDefect) ? $chosenDefect : '' }}">
                    <tr>
                        <td class="ui-sticky-col ui-qc-lines__no ui-tabular-nums">{{ $index + 1 }}<input type="hidden" name="items[{{ $index }}][pr_item_id]" value="{{ $line['pr_item_id'] }}"></td>
                        <th scope="row" class="ui-sticky-col ui-qc-lines__material">
                            <span class="ui-qc-lines__name" data-line="{{ $index + 1 }}">{{ $line['material'] }}</span>
                            <span class="ui-qc-lines__meta ui-tabular-nums">{{ implode(' · ', $meta) }}</span>
                            @unless($line['shape_known'])
                                <span class="ui-qc-lines__meta">{{ __('qc.copy.shape_not_set_notice') }}</span>
                            @endunless
                        </th>
                        <td class="ui-qc-lines__copy">
                            {{-- Fills the ordered dimensions of this line only; never changes OK/NG and never submits. --}}
                            @if($copyValues !== [])
                                <button type="button" class="qc-copy-spec ui-qc-lines__copy-button ui-focus-ring" data-matrix-cell data-spec="{{ json_encode($copyValues) }}" aria-label="{{ $named(__('qc.copy.copy_from_po')) }}" data-ui-tooltip="{{ __('qc.copy.copy_from_po') }}">
                                    <x-ui.icon name="copy" size="sm" aria-hidden="true" />
                                    <span class="ui-qc-lines__copy-text">{{ __('qc.copy.copy_from_po') }}</span>
                                </button>
                            @endif
                        </td>
                        @foreach($columns as $dimension => $heading)
                            @php $spec = $line['measurements'][$dimension] ?? null; @endphp
                            @if($spec === null)
                                <td class="ui-qc-lines__measure ui-qc-lines__measure--none"><span aria-hidden="true">-</span><span class="tw:sr-only">{{ __('qc.entry.not_applicable') }}</span></td>
                            @else
                                {{-- data-min-threshold: the floating number reader would cover the line above on every length in mm. --}}
                                <td class="ui-qc-lines__measure" data-label="{{ $heading }}">
                                    <input
                                        type="number"
                                        step="any"
                                        min="0.0001"
                                        max="999999.9999"
                                        data-min-threshold="100000"
                                        id="actual-{{ $index }}-{{ $dimension }}"
                                        name="items[{{ $index }}][{{ $actualFields[$dimension] }}]"
                                        class="ui-input ui-input--sm actual-input ui-tabular-nums"
                                        value="{{ old("items.{$index}.{$actualFields[$dimension]}") }}"
                                        autocomplete="off"
                                        aria-label="{{ $named($heading) }}"
                                        aria-describedby="ordered-{{ $index }}-{{ $dimension }}"
                                        @if($dimension !== 'weight') required @endif
                                    >
                                    <span class="ui-qc-lines__ordered ui-tabular-nums" id="ordered-{{ $index }}-{{ $dimension }}"><span class="spec-val" data-spec-type="{{ $dimension }}" data-val="{{ $spec['value'] }}">{{ __('qc.entry.ordered', ['value' => $decimal($spec['display'])]) }}</span><span data-qc-difference></span></span>
                                    @if($spec['source'] !== 'requested' && $spec['requested'] !== null && $spec['requested'] !== $spec['value'])
                                        <span class="ui-qc-lines__ordered ui-tabular-nums">{{ __('qc.copy.requested_value', ['value' => $decimal($spec['requested'])]) }}</span>
                                    @endif
                                </td>
                            @endif
                        @endforeach
                        <td class="ui-qc-lines__result" data-label="{{ __('qc.entry.result') }}">
                            <div class="ui-segmented" role="radiogroup" aria-label="{{ $named(__('qc.entry.result')) }}">
                                @foreach(['ok', 'ng'] as $status)
                                    <label class="ui-segmented__option" data-result="{{ $status }}">
                                        <input type="radio" name="items[{{ $index }}][status]" value="{{ $status }}" data-matrix-cell @checked($isNg === ($status === 'ng'))>
                                        <span>{{ \App\Support\StatusHelper::qcLabel($status) }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </td>
                        <td class="ui-qc-lines__qty" data-label="{{ __('qc.entry.good_qty') }}">
                            <input
                                type="number"
                                step="1"
                                min="0"
                                max="999999"
                                id="good-qty-{{ $index }}"
                                name="items[{{ $index }}][good_qty]"
                                class="ui-input ui-input--sm ui-tabular-nums"
                                value="{{ $defaultGoodQty }}"
                                autocomplete="off"
                                required
                                data-qc-good-qty
                                aria-label="{{ $named(__('qc.entry.good_qty')) }}"
                            >
                        </td>
                        <td class="ui-qc-lines__qty" data-label="{{ __('qc.entry.ng_qty') }}">
                            <input
                                type="number"
                                step="1"
                                min="0"
                                max="999999"
                                id="ng-qty-{{ $index }}"
                                name="items[{{ $index }}][ng_qty]"
                                class="ui-input ui-input--sm ui-tabular-nums"
                                value="{{ $defaultNgQty }}"
                                autocomplete="off"
                                required
                                data-qc-ng-qty
                                aria-label="{{ $named(__('qc.entry.ng_qty')) }}"
                            >
                        </td>
                        <td class="ui-qc-lines__notes" data-label="{{ __('qc.entry.notes') }}">
                            <textarea name="items[{{ $index }}][notes]" rows="2" class="ui-textarea" aria-label="{{ $named(__('qc.entry.notes')) }}" data-qc-notes data-error="notes-error-{{ $index }}">{{ old("items.{$index}.notes") }}</textarea>
                            <p id="notes-error-{{ $index }}" class="ui-field-error ui-qc-lines__error" hidden></p>
                        </td>
                    </tr>
                </tbody>
            @endforeach
        </table>
        <div class="ui-qc-entry__empty" data-qc-no-match hidden>
            <p>{{ __('qc.entry.no_match') }}</p>
            <x-ui.button type="button" variant="outline" size="sm" data-qc-show-all>{{ __('qc.entry.show_all') }}</x-ui.button>
        </div>
    </div>

    <div class="ui-qc-entry__status ui-tabular-nums">
        <span class="ui-qc-entry__overall">
            <span>{{ __('qc.entry.overall_result') }}:</span>
            <strong data-qc-overall="none">{{ __('qc.entry.not_started') }}</strong>
            @foreach(['ok' => 'success', 'ng' => 'error'] as $status => $tone)
                <span data-qc-overall="{{ $status }}" hidden><x-ui.status-chip :tone="$tone">{{ \App\Support\StatusHelper::qcLabel($status) }}</x-ui.status-chip></span>
            @endforeach
        </span>
        <span data-qc-status="measured">{{ __('qc.entry.measured', ['count' => 0, 'total' => $total]) }}</span>
        <span data-qc-status="ng" hidden></span>
        <span data-qc-status="photos" hidden></span>
    </div>
</div>

{{-- Cloned under a line when it is marked NG, so a long form does not carry a list and a file picker per material. --}}
<template data-qc-evidence-template>
    <tr class="ui-qc-lines__evidence" data-qc-evidence>
        <td colspan="{{ count($columns) + 7 }}">
            <div class="ui-qc-lines__evidence-body">
                <div class="ui-qc-lines__evidence-field">
                    <label for="defect-__INDEX__" class="ui-qc-lines__evidence-label"><span class="ui-qc-lines__required" aria-hidden="true">*</span>{{ __('qc.entry.defect_type') }}<span class="tw:sr-only">, {{ __('qc.entry.defect_line', ['line' => '__LINE__']) }}</span></label>
                    <div class="ui-qc-lines__defect">
                        <select id="defect-__INDEX__" name="items[__INDEX__][defect_code]" class="ui-select ui-select--sm" required data-qc-defect data-error="defect-error-__INDEX__">
                            <option value="" disabled hidden selected>{{ __('qc.entry.defect_select') }}</option>
                            @foreach(\App\Enums\QcDefectType::cases() as $type)
                                <option value="{{ $type->value }}">{{ $type === \App\Enums\QcDefectType::OTHER ? __('qc.entry.defect_other', ['type' => $type->label()]) : $type->label() }}</option>
                            @endforeach
                        </select>
                        <p id="defect-error-__INDEX__" class="ui-field-error ui-qc-lines__error" hidden></p>
                    </div>
                </div>
                <div class="ui-qc-lines__evidence-field ui-qc-lines__evidence-field--photos">
                    <p class="ui-qc-lines__evidence-label"><span class="ui-qc-lines__required" aria-hidden="true">*</span>{{ __('qc.copy.ng_photographic_evidence') }}</p>
                    <x-ui.file-upload
                        variant="infor"
                        multiple
                        id="photo-input-__INDEX__"
                        name="attachments[__INDEX__][]"
                        :label="__('qc.entry.photos', ['line' => '__LINE__'])"
                        :max-files="$photoLimit"
                        :max-size-mb="10"
                        accept=".jpg,.jpeg,.png"
                        :allowed-extensions="['jpg', 'jpeg', 'png']"
                        class="ui-qc-lines__evidence-files"
                    />
                </div>
            </div>
        </td>
    </tr>
</template>

<script type="application/json" data-qc-inspection-config>@json($entryConfig)</script>
