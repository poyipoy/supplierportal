@php
    $isFlushRow = \App\Support\Ui\Surface::flush();
    $itemData = is_array($item) ? $item : ($item?->toArray() ?? []);
    $source = $itemData['hs_code_source'] ?? 'auto';
    $unitKg = (float) ($itemData['weight_needed'] ?? 0);
    $quantity = (int) ($itemData['quantity'] ?? 1);
    $unitValue = \App\Support\Materials\UnitCatalog::normalize($itemData['unit'] ?? null);
    $shapeValue = $itemData['shape'] ?? null;
    $fixedDimensionOrder = \App\Models\PrItem::FIXED_DIMENSION_ORDER;
    $relevantDimensions = \App\Models\PrItem::relevantDimensionFields($shapeValue);
    $rowMasterId = $itemData['material_master_id'] ?? '';
    $gradeLabel = $item instanceof \App\Models\PrItem
        ? $item->grade_label
        : ($itemData['grade_label'] ?? (
            ! empty($rowMasterId) && is_numeric($rowMasterId)
                ? \App\Models\PrItem::resolveGradeLabel(
                    ! empty($itemData['hs_code_rule_id']) ? \App\Models\HsCodeRule::find($itemData['hs_code_rule_id'])?->material_category : null,
                    \App\Models\MaterialMaster::find($rowMasterId)?->hs_category,
                )
                : null
        ));
@endphp
<tr class="item-row">
    @if($isFlushRow)
        <td class="pr-sticky-select tw:text-center" data-matrix-sticky="start" data-matrix-col="select">
            <input
                type="checkbox"
                class="ui-check pr-line-check"
                aria-label="{{ __('purchasing.infor.select_line') }}"
            >
        </td>
        <td class="pr-sticky-drill tw:text-center" data-matrix-sticky="start" data-matrix-col="drill">
            <button type="button" class="pr-line-drill ui-focus-ring" data-pr-line-detail-open aria-label="{{ __('purchasing.infor.line_details_open') }}" data-ui-tooltip="{{ __('purchasing.infor.line_details_open') }}">
                <x-ui.icon name="arrow-right" size="sm" aria-hidden="true" />
            </button>
        </td>
    @endif
    <td class="pr-sticky-number tw:text-center tw:text-on-surface-variant ui-tabular-nums" data-pr-row-number @unless($isFlushRow) data-matrix-sticky="start" @endunless data-matrix-col="number">
        {{ is_numeric($index) ? ((int) $index + 1) : '' }}
    </td>
    @php
        $materialsLookupUrl = \App\Support\PortalPath::routePath('ui.lookups.index', ['entity' => 'materials']);
        $hsLookupUrl = \App\Support\PortalPath::routePath('ui.lookups.index', ['entity' => 'hs_code_rules']);
        $unitsLookupUrl = \App\Support\PortalPath::routePath('ui.lookups.index', ['entity' => 'units']);
        $materialsBrowseLabel = __('table.lookup.browse_action', ['entity' => __('table.lookup.titles.materials')]);
        $hsBrowseLabel = __('table.lookup.browse_action', ['entity' => __('table.lookup.titles.hs_code_rules')]);
        $unitsBrowseLabel = __('table.lookup.browse_action', ['entity' => __('table.lookup.titles.units')]);
    @endphp
    <td class="pr-sticky-material" @unless($isFlushRow) data-matrix-sticky="start" @endunless data-matrix-col="material">
        @if(!empty($itemData['id']))
            <input type="hidden" name="items[{{ $index }}][id]" value="{{ $itemData['id'] }}">
        @endif
        <input type="hidden" name="items[{{ $index }}][material_master_id]" class="material-master-id" value="{{ $rowMasterId }}">
        <div class="tw:relative">
            <div
                class="ui-browse-field ui-browse-field--text"
                data-ui-browse-field
                data-lookup-entity="materials"
                data-lookup-url="{{ $materialsLookupUrl }}"
                data-lookup-mode="text"
                data-lookup-value-key="code"
                data-lookup-extra-target=".material-master-id"
                data-lookup-extra-meta-key="material_master_id"
            >
                <input
                    type="text"
                    name="items[{{ $index }}][material_name]"
                    class="ui-input ui-input--sm ui-browse-field__input material-master-search"
                    data-ui-browse-value
                    data-ui-browse-display
                    required
                    autocomplete="off"
                    aria-label="{{ __('purchasing.copy.material_name') }}"
                    placeholder="{{ __('purchasing.copy.search_grade_or_name_e_g_skd11_dc53_s50c') }}"
                    value="{{ $itemData['material_name'] ?? '' }}"
                >
                <div class="ui-browse-field__controls">
                    <button
                        type="button"
                        class="ui-browse-field__btn ui-browse-field__btn--zoom ui-focus-ring"
                        data-ui-browse-trigger
                        aria-label="{{ $materialsBrowseLabel }}"
                        data-ui-tooltip="{{ $materialsBrowseLabel }} (Ctrl+B)"
                    >
                        <x-ui.icon name="text-search" size="xs" aria-hidden="true" />
                    </button>
                </div>
            </div>
            <div
                class="material-search-results tw:list-none tw:m-0 tw:p-0 tw:border tw:border-outline-variant tw:rounded-ui-sm tw:shadow-ui-2 tw:hidden tw:absolute tw:left-0 tw:top-full tw:mt-1 tw:w-full tw:bg-surface tw:z-[1000] tw:max-h-[220px] tw:overflow-y-auto tw:rounded-md tw:border tw:border-outline-variant"
                role="listbox"
            ></div>
        </div>
        @error("items.{$index}.material_master_id")
            <div class="tw:text-error tw:text-ui-xs" data-matrix-cell-error>{{ $message }}</div>
        @enderror

    </td>
    <td>
        <div class="pr-hs-control">
            <div
                class="ui-browse-field ui-browse-field--text"
                data-ui-browse-field
                data-lookup-entity="hs_code_rules"
                data-lookup-url="{{ $hsLookupUrl }}"
                data-lookup-mode="text"
                data-lookup-value-key="code"
            >
                <input
                    type="text"
                    name="items[{{ $index }}][hs_code]"
                    class="ui-input ui-input--sm ui-browse-field__input hs-code-display"
                    data-ui-browse-value
                    data-ui-browse-display
                    maxlength="20"
                    value="{{ $itemData['hs_code'] ?? '' }}"
                    placeholder="{{ __('purchasing.copy.e_g_7228_30_90') }}"
                    aria-label="{{ __('common.fields.hs_code') }}"
                >
                <div class="ui-browse-field__controls">
                    <button
                        type="button"
                        class="ui-browse-field__btn ui-browse-field__btn--zoom ui-focus-ring"
                        data-ui-browse-trigger
                        aria-label="{{ $hsBrowseLabel }}"
                        data-ui-tooltip="{{ $hsBrowseLabel }} (Ctrl+B)"
                    >
                        <x-ui.icon name="text-search" size="xs" aria-hidden="true" />
                    </button>
                </div>
            </div>
        </div>
        <input type="hidden" name="items[{{ $index }}][hs_code_manual_override]" class="hs-code-manual-override" value="{{ $source === 'manual' ? '1' : '0' }}">
        @error("items.{$index}.hs_code")
            <div class="tw:text-error tw:text-ui-xs" data-matrix-cell-error>{{ $message }}</div>
        @enderror
    </td>
    <td>
        <input
            type="text"
            class="ui-input ui-input--sm material-grade-display"
            value="{{ $gradeLabel ?? '' }}"
            placeholder="—"
            readonly
            aria-readonly="true"
            aria-label="{{ __('purchasing.copy.material_grade') }}"
            title="{{ $gradeLabel ?? '' }}"
        >
    </td>
    <td>
        <select name="items[{{ $index }}][shape]" class="ui-select ui-select--sm material-shape-select" aria-label="{{ __('purchasing.copy.material_shape') }}">
            <option value="">{{ __('purchasing.copy.select') }}</option>
            @foreach(\App\Models\PrItem::SHAPES as $shape)
                <option value="{{ $shape }}" {{ ($itemData['shape'] ?? '') === $shape ? 'selected' : '' }}>{{ $shape }}</option>
            @endforeach
        </select>
            @error("items.{$index}.shape") <div class="tw:text-error tw:text-ui-xs" data-matrix-cell-error>{{ $message }}</div> @enderror
    </td>
    <td class="pr-qty-cell">
        <input type="number" step="1" min="1" name="items[{{ $index }}][quantity]" class="ui-input ui-input--sm {{ $isFlushRow ? 'tw:text-end' : 'tw:text-center' }} material-quantity" required value="{{ $quantity }}" aria-label="{{ __('purchasing.copy.order_quantity') }}">
        @error("items.{$index}.quantity") <div class="tw:text-error tw:text-ui-xs" data-matrix-cell-error>{{ $message }}</div> @enderror
    </td>
    <td class="pr-unit-cell" data-pr-detail-fixed-label="{{ __('purchasing.copy.unit') }}">
        <div
            class="ui-browse-field ui-browse-field--text pr-unit-browse"
            data-ui-browse-field
            data-lookup-entity="units"
            data-lookup-url="{{ $unitsLookupUrl }}"
            data-lookup-mode="text"
            data-lookup-value-key="code"
            data-lookup-title="{{ __('table.lookup.titles.units') }}"
        >
            <input
                type="text"
                name="items[{{ $index }}][unit]"
                class="ui-input ui-input--sm ui-browse-field__input material-unit-input"
                data-ui-browse-value
                data-ui-browse-display
                value="{{ $unitValue }}"
                readonly
                maxlength="10"
                autocomplete="off"
                aria-label="{{ __('purchasing.copy.unit') }}"
            >
            <div class="ui-browse-field__controls">
                <button
                    type="button"
                    class="ui-browse-field__btn ui-browse-field__btn--zoom ui-focus-ring"
                    data-ui-browse-trigger
                    aria-label="{{ $unitsBrowseLabel }}"
                    data-ui-tooltip="{{ $unitsBrowseLabel }} (Ctrl+B)"
                >
                    <x-ui.icon name="text-search" size="xs" aria-hidden="true" />
                </button>
            </div>
        </div>
        @error("items.{$index}.unit") <div class="tw:text-error tw:text-ui-xs" data-matrix-cell-error>{{ $message }}</div> @enderror
    </td>
    @foreach($fixedDimensionOrder as $dimensionField)
        @php
            $isRelevant = in_array($dimensionField, $relevantDimensions, true);
            $dimensionLabel = \App\Models\PrItem::dimensionLabel($dimensionField)
                ?? ucfirst(str_replace('_', ' ', $dimensionField));
        @endphp
        <td
            class="pr-dimension-cell {{ $isRelevant ? '' : 'is-disabled' }}"
            data-dimension-field-cell="{{ $dimensionField }}"
        >
            <div class="pr-dimension-control">
                <input
                    id="item-{{ $index }}-dimension-{{ $dimensionField }}"
                    type="number"
                    step="0.0001"
                    min="0.0001"
                    name="items[{{ $index }}][{{ $dimensionField }}]"
                    class="ui-input ui-input--sm tw:text-end dimension-input"
                    data-dimension-field="{{ $dimensionField }}"
                    aria-label="{{ __('materials.a11y.dimension_unit', ['dimension' => $dimensionLabel]) }}"
                    value="{{ $itemData[$dimensionField] ?? '' }}"
                    {{ $isRelevant ? '' : 'disabled' }}
                    {{ $isRelevant ? '' : 'hidden' }}
                >

                <span
                    class="pr-dimension-na {{ $isRelevant ? 'tw:hidden' : '' }}"
                    data-dimension-na="{{ $dimensionField }}"
                    aria-hidden="{{ $isRelevant ? 'true' : 'false' }}"
                >&mdash;</span>
            </div>

            @error("items.{$index}.{$dimensionField}")
                <div class="tw:text-error tw:text-ui-xs tw:mt-1" data-matrix-cell-error>{{ $message }}</div>
            @enderror
        </td>
    @endforeach
    <td>
        <input type="number" step="0.0001" name="items[{{ $index }}][weight_needed]" class="ui-input ui-input--sm tw:text-end weight-unit-display" value="{{ number_format($unitKg, 4, '.', '') }}" aria-label="{{ __('purchasing.copy.unit_weight_in_kilograms') }}">
        <input type="hidden" name="items[{{ $index }}][weight_manual_override]" class="weight-manual-override" value="{{ ($itemData['weight_calculation_status'] ?? '') === 'manual' ? '1' : '0' }}">
        @error("items.{$index}.weight_needed") <div class="tw:text-error tw:text-ui-xs" data-matrix-cell-error>{{ $message }}</div> @enderror
    </td>
    {{-- PUR-02: KG/Unit × Qty, calculated by the server without saving. --}}
    @php
        $initialRowTotalKgDisplay = ($unitKg > 0 && $quantity >= 1)
            ? app(\App\Services\RegionalDisplayFormatter::class)->money(\App\Support\Money::multiply($unitKg, $quantity, 4), 4, 'international')
            : '—';
    @endphp
    <td class="tw:text-end tw:font-semibold ui-tabular-nums tw:whitespace-nowrap" data-pr-row-total-kg>{{ $initialRowTotalKgDisplay }}</td>
    <td class="pr-remark-cell">
        @php $currentRemark = $itemData['remark'] ?? ''; @endphp
        @if($isFlushRow)
            {{-- Infor LN "long description" pattern: the submitted remark is a plain multi-line field, one line in the
                 grid and a full text box in the line detail Remark tab (workbench.css). No popover. --}}
            <textarea
                name="items[{{ $index }}][remark]"
                class="ui-textarea pr-item-remark pr-remark-field @error("items.{$index}.remark") is-invalid @enderror"
                rows="1"
                maxlength="2000"
                aria-label="{{ __('purchasing.copy.material_remark') }}"
            >{{ $currentRemark }}</textarea>
            @error("items.{$index}.remark")<div class="ui-field-error tw:block" data-matrix-cell-error>{{ $message }}</div>@enderror
        @else
            <textarea
                name="items[{{ $index }}][remark]"
                class="pr-item-remark tw:sr-only @error("items.{$index}.remark") is-invalid @enderror"
                data-matrix-note-field
                aria-label="{{ __('purchasing.copy.material_remark') }}"
                tabindex="-1"
            >{{ $currentRemark }}</textarea>

            <button
                type="button"
                class="pr-remark-trigger ui-motion ui-focus-ring @error("items.{$index}.remark") is-invalid @enderror {{ !empty($currentRemark) ? 'has-remark' : '' }}"
                data-remark-trigger
                data-matrix-note-trigger
                data-matrix-cell
                aria-haspopup="dialog"
                aria-expanded="false"
                aria-label="{{ __('purchasing.copy.edit_remark') }}"
                title="{{ $currentRemark ?: __('purchasing.copy.click_to_add_remark') }}"
            >
                <x-ui.icon name="file-text" size="sm" class="pr-remark-trigger__icon" aria-hidden="true" />
                <span class="pr-remark-trigger__text tw:truncate">{{ $currentRemark ?: __('purchasing.copy.add_remark') }}</span>
                @if(!empty($currentRemark))
                    <span class="pr-remark-trigger__badge" title="{{ __('purchasing.copy.remark_entered') }}" aria-hidden="true"></span>
                @endif
            </button>
            @error("items.{$index}.remark")<div class="ui-field-error tw:block" data-matrix-cell-error>{{ $message }}</div>@enderror

            <div class="pr-remark-popover" data-remark-popover data-matrix-note-popover hidden role="dialog" aria-modal="false" aria-label="{{ __('purchasing.copy.material_remark') }}">
                <div class="pr-remark-popover__header">
                    <div>
                        <span class="pr-remark-popover__title">{{ __('purchasing.copy.material_remark_a0f2a7') }}</span>
                        <span class="pr-remark-popover__subtitle tw:truncate pr-remark-material-name">{{ $itemData['material_name'] ?? __('purchasing.copy.material') }}</span>
                    </div>
                    <button type="button" class="pr-remark-popover__close ui-focus-ring" data-remark-cancel data-matrix-note-cancel aria-label="{{ __('purchasing.copy.close_remark_popover') }}">
                        <x-ui.icon name="x" size="sm" />
                    </button>
                </div>
                <div class="pr-remark-popover__body">
                    <textarea
                        class="ui-textarea tw:text-ui-xs tw:px-2 tw:py-1 pr-remark-draft"
                        data-matrix-note-draft
                        rows="4"
                        maxlength="2000"
                        placeholder="{{ __('purchasing.copy.e_g_prime_grade_ultrasonic_test_e_e_mtc_required') }}"
                        aria-label="{{ __('purchasing.copy.material_remark_draft') }}"
                    >{{ $currentRemark }}</textarea>
                    <div class="pr-remark-popover__hint">{{ __('purchasing.copy.specify_technical_specifications_certifications_or_tolerances') }}</div>
                </div>
                <div class="pr-remark-popover__footer">
                    <x-ui.button type="button" variant="ghost" size="sm" class="pr-remark-btn-cancel" data-remark-cancel data-matrix-note-cancel>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                    <x-ui.button type="button" variant="primary" size="sm" class="pr-remark-btn-save" data-remark-save data-matrix-note-save>
                        <x-ui.icon name="check" size="sm" /> {{ __('purchasing.copy.save') }}
                    </x-ui.button>
                </div>
            </div>
        @endif
    </td>
    @if(! $isFlushRow)
        <td class="tw:text-center pr-sticky-action" data-matrix-sticky="end" data-matrix-col="action">
            <div class="pr-row-actions">
                <x-ui.icon-button icon="copy" :label="__('purchasing.copy.duplicate_material_row')" variant="outline" size="sm" class="pr-duplicate-button" data-pr-row-action="duplicate" />
                <x-ui.icon-button icon="trash" :label="__('purchasing.copy.delete_material_row')" variant="danger-outline" size="sm" class="pr-delete-button" data-pr-row-action="remove" />
            </div>
        </td>
    @endif
</tr>
