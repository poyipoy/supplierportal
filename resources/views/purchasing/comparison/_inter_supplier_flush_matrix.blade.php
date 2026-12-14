@php
    $formatNumber = static fn ($value, $decimals = 2) => $value !== null
        ? $interFormatter->number(\App\Support\NumberFormat::maxDecimals($value, $decimals), 'decimal')
        : '-';
    $formatPrice = static fn ($value, $decimals = 2) => $value !== null
        ? $interFormatter->groupedDecimal($value, $decimals, 'indonesian')
        : '-';
    $formatInteger = static fn ($value) => $value !== null
        ? $interFormatter->number(number_format((float) $value, 0, ',', '.'), 'indonesian')
        : '-';

    $totalMatrixItems = count($comparison['matrix']);
    $initialLockedCount = 0;
    $initialSelectedSelectableCount = 0;
    $initialUnselectedSelectableCount = 0;
    $initialHighSpreadCount = 0;
    $initialSelectedSupplierIds = [];
    $initialEstimatedTotalIdr = 0.0;

    foreach ($comparison['matrix'] as $mRow) {
        $rowLocked = false;
        $rowSelectable = false;
        $rowChecked = false;
        if (($mRow['spread_pct'] ?? 0) > 15) {
            $initialHighSpreadCount++;
        }
        foreach ($comparison['suppliers'] as $mSup) {
            $mp = $mRow['prices'][$mSup['quotation_id']] ?? null;
            if (! is_array($mp) || empty($mp['is_available']) || empty($mp['price_per_kg'])) {
                continue;
            }
            if (! empty($mp['is_selectable']) && (int) ($mp['quotation_item_id'] ?? 0) > 0) {
                $rowSelectable = true;
                if (! empty($mp['is_awarded'])) {
                    $rowChecked = true;
                    $initialSelectedSelectableCount++;
                    $initialSelectedSupplierIds[$mSup['id']] = true;
                    $initialEstimatedTotalIdr += (float) ($mp['offer_amount_idr'] ?? 0);
                }
            } elseif (! empty($mp['is_awarded'])) {
                $rowLocked = true;
            }
        }
        if ($rowLocked) {
            $initialLockedCount++;
        } elseif ($rowSelectable && ! $rowChecked) {
            $initialUnselectedSelectableCount++;
        }
    }

    $initialTotalSelectedCount = $initialLockedCount + $initialSelectedSelectableCount;
    $initialSupplierPoCount = count($initialSelectedSupplierIds);
    $interSaveDisabled = ! $interHasSelection;
    $matrixColCount = 2 + count($comparison['suppliers']);

    $matrixRailTopButtons = [
        'first' => ['arrow-up-to-line', __('table.records.first_record')],
        'prev-page' => ['chevrons-up', __('table.records.previous_records')],
        'up' => ['chevron-up', __('table.records.previous_record')],
    ];
    $matrixRailBottomButtons = [
        'down' => ['chevron-down', __('table.records.next_record')],
        'next-page' => ['chevrons-down', __('table.records.next_records')],
        'last' => ['arrow-down-to-line', __('table.records.last_record')],
    ];
@endphp

<div class="ui-comparison-matrix-shell" data-inter-matrix-shell>
    <div
        class="ui-ag-commands ui-comparison-matrix__toolbar"
        role="toolbar"
        focusgroup="toolbar wrap"
        aria-label="{{ __($pca.'.matrix_toolbar_label') }}"
        aria-controls="interSupplierComparisonMatrix"
        data-matrix-toolbar
    >
        <div class="ui-ag-commands__group" role="group" aria-label="{{ __($pca.'.filter_heading') }}">
            <button
                type="button"
                class="ui-ag-command ui-motion ui-focus-ring"
                aria-haspopup="dialog"
                aria-pressed="false"
                aria-controls="interMatrixSearchDialog"
                data-matrix-find-toggle
                data-ui-tooltip="{{ __($pca.'.matrix_find') }} (f)"
            >
                <x-ui.icon name="search" size="sm" aria-hidden="true" />
                <span class="ui-ag-command__label">{{ __($pca.'.matrix_find') }}</span>
            </button>
            <x-ui.grid-command-menu id="interMatrixViewsMenu" :label="__('table.toolbar.views')">
                <x-ui.grid-command-item :checked="true" data-matrix-view="all">
                    {{ __($pca.'.matrix_view_all') }}
                    <x-slot:trailing><span class="ui-tabular-nums" data-matrix-view-count="all">{{ $totalMatrixItems }}</span></x-slot:trailing>
                </x-ui.grid-command-item>
                <x-ui.grid-command-item :checked="false" data-matrix-view="unselected">
                    {{ __($pca.'.matrix_view_unselected') }}
                    <x-slot:trailing><span class="ui-tabular-nums" data-matrix-view-count="unselected">{{ $initialUnselectedSelectableCount }}</span></x-slot:trailing>
                </x-ui.grid-command-item>
                <x-ui.grid-command-item :checked="false" data-matrix-view="high_spread">
                    {{ __($pca.'.matrix_view_high_spread') }}
                    <x-slot:trailing><span class="ui-tabular-nums" data-matrix-view-count="high_spread">{{ $initialHighSpreadCount }}</span></x-slot:trailing>
                </x-ui.grid-command-item>
                <x-ui.grid-command-item :checked="false" data-matrix-view="selected">
                    {{ __($pca.'.matrix_view_selected') }}
                    <x-slot:trailing><span class="ui-tabular-nums" data-matrix-view-count="selected">{{ $initialTotalSelectedCount }}</span></x-slot:trailing>
                </x-ui.grid-command-item>
            </x-ui.grid-command-menu>
        </div>

        @if($interPurchaseOrderLinks->isNotEmpty() || $interCanAward)
            <span class="ui-comparison-matrix__sep" role="separator" aria-orientation="vertical"></span>
            <div class="ui-ag-commands__group" role="group" aria-label="{{ __('table.toolbar.commands') }}">
                @if($interPurchaseOrderLinks->isNotEmpty())
                    <x-ui.grid-command-menu id="interMatrixReferencesMenu" :label="__('table.toolbar.references')">
                        @foreach($interPurchaseOrderLinks as $poLink)
                            <x-ui.grid-command-item icon="receipt" :href="$poLink['url']">{{ $poLink['number'] }}</x-ui.grid-command-item>
                        @endforeach
                    </x-ui.grid-command-menu>
                @endif
                @if($interCanAward)
                    <x-ui.grid-command-menu id="interMatrixActionsMenu" :label="__('table.toolbar.commands')">
                        <x-ui.grid-command-item icon="trending-down" data-matrix-action="select-lowest-unselected">
                            {{ __($pca.'.matrix_action_select_lowest_unselected') }}
                        </x-ui.grid-command-item>
                        <x-ui.grid-command-item icon="list-checks" data-matrix-action="select-lowest-all">
                            {{ __($pca.'.matrix_action_select_lowest_all') }}
                        </x-ui.grid-command-item>
                        @if(count($comparison['suppliers']) > 0)
                            <x-ui.grid-command-item separator />
                            @foreach($comparison['suppliers'] as $actionSup)
                                <x-ui.grid-command-item
                                    icon="award"
                                    data-matrix-action="select-supplier"
                                    data-supplier-id="{{ $actionSup['id'] }}"
                                >
                                    {{ __($pca.'.matrix_action_award_supplier', ['supplier' => $actionSup['name']]) }}
                                </x-ui.grid-command-item>
                            @endforeach
                        @endif
                        <x-ui.grid-command-item separator />
                        <x-ui.grid-command-item icon="list-x" data-matrix-action="clear-all">
                            {{ __($pca.'.matrix_action_clear_all') }}
                        </x-ui.grid-command-item>
                    </x-ui.grid-command-menu>
                @endif
            </div>
        @endif

        @if($interCanAward)
            <span class="ui-comparison-matrix__sep" role="separator" aria-orientation="vertical"></span>
            <div class="ui-ag-commands__group" role="group" aria-label="{{ __('table.toolbar.commands') }}" data-command-group="award">
                <button
                    type="submit"
                    form="itemAwardForm"
                    name="action"
                    value="save"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-inter-award-save
                    data-hint-empty="{{ __($pca.'.matrix_save_select_first') }}"
                    @if($interSaveDisabled)
                        aria-disabled="true"
                        data-ui-tooltip="{{ __($pca.'.matrix_save_select_first') }}"
                    @endif
                >
                    <x-ui.icon name="save" size="sm" aria-hidden="true" />
                    <span class="ui-ag-command__label">{{ __('purchasing.copy.save_selected_offers') }}</span>
                </button>
                <button
                    type="button"
                    class="ui-ag-command ui-ag-command--create ui-motion ui-focus-ring"
                    data-ui-modal-open="#interSupplierPoDialog"
                    aria-haspopup="dialog"
                    aria-controls="interSupplierPoDialog"
                    data-inter-po-open
                    data-hint-empty="{{ __($pca.'.po_dialog_select_first') }}"
                    @unless($poGenerationEnabled) data-hint-disabled="{{ __('procurement.po_generation.disabled_notice') }}" @endunless
                    @if($interPoCommandDisabled)
                        aria-disabled="true"
                        data-ui-tooltip="{{ $poGenerationEnabled ? __($pca.'.po_dialog_select_first') : __('procurement.po_generation.disabled_notice') }}"
                    @endif
                    @unless($poGenerationEnabled) data-po-generation-off @endunless
                >
                    <x-ui.icon name="receipt" size="sm" aria-hidden="true" />
                    <span class="ui-ag-command__label">{{ __($pca.'.confirm_generate_po_command') }}</span>
                </button>
            </div>
        @endif
    </div>

    <div class="ui-filter-chips ui-comparison-matrix__chips" data-matrix-search-chips hidden></div>

    <div class="ui-comparison-matrix__viewport" data-matrix-rail-wrap>
        <div class="ui-comparison-matrix__clip">
            <div
                id="interMatrixScroll"
                tabindex="0"
                role="region"
                aria-labelledby="interSupplierMatrixPane-tab"
                class="ui-table-sticky ui-comparison-matrix__scroll"
                data-matrix-scroll
            >
                <table
                    id="interSupplierComparisonMatrix"
                    class="ui-table ui-table--bordered ui-table--hover ui-comparison-matrix"
                    data-adasi-matrix
                    data-inter-comparison-matrix
                >
                    <thead>
                        <tr>
                            <th
                                scope="col"
                                class="ui-sticky-col ui-table-sticky-col ui-comparison-matrix__col-material"
                                data-matrix-sticky="start"
                                data-matrix-col="material"
                            >{{ __('purchasing.copy.material') }}</th>
                            <th
                                scope="col"
                                class="ui-sticky-col ui-comparison-matrix__col-qty"
                                data-matrix-sticky="start"
                                data-matrix-col="qty"
                                data-sticky-edge="left"
                            >{{ __($pca.'.matrix_col_qty_weight') }}</th>
                            @foreach($comparison['suppliers'] as $sup)
                                @php
                                    $supWinCount = (int) ($supplierWins[$sup['quotation_id']] ?? 0);
                                    $supQuotedCount = (int) ($supplierTotals[$sup['quotation_id']]['quoted_items_count'] ?? 0);
                                    $isBestTotalSup = $recommendedSupId !== null && $sup['quotation_id'] === $recommendedSupId;
                                @endphp
                                <th scope="col" class="ui-comparison-matrix__col-supplier {{ $isBestTotalSup ? 'ui-comparison-matrix__col-supplier--best' : '' }}">
                                    <div class="ui-comparison-matrix__sup-head">
                                        <div class="ui-comparison-matrix__sup-title">
                                            <span class="ui-comparison-matrix__sup-name">{{ $sup['name'] }}</span>
                                            @if($isBestTotalSup)
                                                <span class="ui-status-chip ui-status-chip--success">{{ __('purchasing.copy.best_total') }}</span>
                                            @endif
                                        </div>
                                        <div class="ui-comparison-matrix__sup-meta">
                                            <x-ui.status-chip :tone="$sup['status'] === 'accepted' ? 'success' : ($sup['status'] === 'rejected' ? 'error' : 'info')" size="sm">
                                                {{ \App\Support\StatusHelper::quotationLabel($sup['status']) }}
                                            </x-ui.status-chip>
                                            @if(! in_array($sup['estimated_delivery_formatted'] ?? null, [null, '', '-'], true))
                                                <span class="ui-comparison-matrix__sup-eta" title="{{ __('purchasing.copy.supplier_estimate_delivery') }}: {{ $sup['estimated_delivery_formatted'] }}">
                                                    {{ __($pca.'.matrix_est_delivery_short', ['date' => $sup['estimated_delivery_formatted']]) }}
                                                </span>
                                            @endif
                                            @if($supQuotedCount > 0)
                                                <span class="ui-comparison-matrix__sup-wins ui-tabular-nums">
                                                    {{ __($pca.'.matrix_lowest_wins', ['wins' => $supWinCount, 'total' => $supQuotedCount]) }}
                                                </span>
                                            @endif
                                        </div>
                                    </div>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                <tbody>
                    @foreach($comparison['matrix'] as $row)
                        @php
                            $idrPrices = collect($row['prices'])
                                ->filter(fn ($entry) => is_array($entry) && ! empty($entry['is_available']) && is_numeric($entry['price_idr'] ?? null) && (float) $entry['price_idr'] > 0)
                                ->pluck('price_idr')
                                ->map(fn ($v) => (float) $v)
                                ->values();
                            $minIdr = $idrPrices->count() > 0 ? $idrPrices->min() : null;
                            $rowSpreadHigh = ($row['spread_pct'] ?? 0) > 15;
                            $rowPoLocked = false;
                            $rowHasSelectable = false;
                            $rowAwardedSupplier = null;
                            foreach ($comparison['suppliers'] as $checkSup) {
                                $cp = $row['prices'][$checkSup['quotation_id']] ?? null;
                                if (! is_array($cp) || empty($cp['is_available']) || empty($cp['price_per_kg'])) {
                                    continue;
                                }
                                if (! empty($cp['is_selectable']) && (int) ($cp['quotation_item_id'] ?? 0) > 0) {
                                    $rowHasSelectable = true;
                                    if (! empty($cp['is_awarded'])) {
                                        $rowAwardedSupplier = $checkSup['name'];
                                    }
                                } elseif (! empty($cp['is_awarded'])) {
                                    $rowPoLocked = true;
                                    $rowAwardedSupplier = $checkSup['name'];
                                }
                            }
                            $rowSearchText = \Illuminate\Support\Str::lower(trim($row['item']->material_name.' '.($row['dimension_display'] ?? '')));
                            $rowRequestedDim = trim((string) ($row['dimension_display'] ?? ''));
                        @endphp
                        <tr
                            data-comparison-row
                            data-material-id="{{ $row['item']->id }}"
                            data-material-name="{{ $row['item']->material_name }}"
                            data-dimensions="{{ $rowRequestedDim }}"
                            data-spread-high="{{ $rowSpreadHigh ? '1' : '0' }}"
                            data-po-locked="{{ $rowPoLocked ? '1' : '0' }}"
                            data-selectable-row="{{ $rowHasSelectable ? '1' : '0' }}"
                            data-search-text="{{ $rowSearchText }}"
                            class="{{ $rowSpreadHigh ? 'ui-comparison-matrix__row--spread' : '' }}"
                        >
                            <td
                                class="ui-sticky-col ui-table-sticky-col ui-col-data-name ui-comparison-matrix__col-material"
                                data-matrix-col="material"
                            >
                                <div class="ui-comparison-matrix__material">
                                    <div class="ui-comparison-matrix__material-name">{{ $row['item']->material_name }}</div>
                                    <div class="ui-comparison-matrix__material-dim" data-requested-dimensions>{{ $row['dimension_display'] }}</div>
                                    <div class="ui-comparison-matrix__material-meta">
                                        @if($rowSpreadHigh)
                                            <button
                                                type="button"
                                                class="ui-comparison-matrix__spread-flag ui-focus-ring"
                                                data-ui-tooltip="{{ __('purchasing.copy.high_price_spread_15') }}"
                                            >
                                                <x-ui.icon name="triangle-alert" size="xs" aria-hidden="true" />
                                                <span class="ui-tabular-nums">{{ $interFormatter->number(number_format($row['spread_pct'], 1, ',', '.'), 'indonesian') }}%</span>
                                            </button>
                                        @endif
                                        @if($rowPoLocked)
                                            <span class="ui-comparison-matrix__row-status ui-comparison-matrix__row-status--po" data-row-selection-status>
                                                {{ __('purchasing.copy.po_created') }}
                                            </span>
                                        @elseif($rowAwardedSupplier !== null)
                                            <span class="ui-comparison-matrix__row-status ui-comparison-matrix__row-status--selected" data-row-selection-status>
                                                {{ __($pca.'.matrix_selected_supplier', ['supplier' => $rowAwardedSupplier]) }}
                                            </span>
                                        @elseif($rowHasSelectable)
                                            <span class="ui-comparison-matrix__row-status ui-comparison-matrix__row-status--empty" data-row-selection-status>
                                                {{ __($pca.'.matrix_unselected') }}
                                            </span>
                                        @endif
                                    </div>
                                </div>
                            </td>

                            <td
                                class="ui-sticky-col ui-comparison-matrix__col-qty ui-tabular-nums"
                                data-matrix-col="qty"
                                data-sticky-edge="left"
                                title="{{ __('purchasing.comparison_analytics.kg_per_unit') }}: {{ $formatNumber($row['item']->weight_needed) }}"
                            >
                                <div class="ui-comparison-matrix__qty-stack">
                                    <span class="ui-comparison-matrix__qty-pcs">{{ $formatInteger($row['item']->quantity_value) }}</span>
                                    <span class="ui-comparison-matrix__qty-kg">{{ $formatNumber($row['item']->total_weight) }} kg</span>
                                </div>
                            </td>

                            @foreach($comparison['suppliers'] as $sup)
                                @php $p = $row['prices'][$sup['quotation_id']] ?? null; @endphp
                                @if($p && ! $p['is_available'])
                                    <td class="ui-comparison-matrix__cell ui-comparison-matrix__cell--muted">
                                        <div class="ui-comparison-matrix__muted-wrap">
                                            <span class="ui-status-chip ui-status-chip--error">{{ __('purchasing.copy.not_available') }}</span>
                                            @if(! empty($p['detail_url']))
                                                <a
                                                    href="{{ $p['detail_url'] }}"
                                                    class="ui-comparison-matrix__quote-link ui-focus-ring"
                                                    aria-label="{{ __('purchasing.copy.open_quotation_details') }}"
                                                    data-ui-tooltip="{{ __('purchasing.copy.open_quotation_details') }}"
                                                    data-offer-ignore-click
                                                >
                                                    <x-ui.icon name="external-link" size="xs" aria-hidden="true" />
                                                </a>
                                            @endif
                                        </div>
                                    </td>
                                @elseif($p && ! empty($p['price_per_kg']))
                                    @php
                                        $priceIdrVal = is_numeric($p['price_idr'] ?? null) ? (float) $p['price_idr'] : null;
                                        $isLowest = $priceIdrVal !== null && $minIdr !== null && $priceIdrVal <= $minIdr;
                                        $pctAboveLowest = (! $isLowest && $priceIdrVal !== null && $minIdr !== null && $minIdr > 0)
                                            ? (($priceIdrVal - $minIdr) / $minIdr) * 100
                                            : null;
                                        $isSelectable = ! empty($p['is_selectable']) && (int) ($p['quotation_item_id'] ?? 0) > 0;
                                        $isAwarded = ! empty($p['is_awarded']);
                                        $offeredDim = trim((string) ($p['dimension_display'] ?? ''));
                                        $hasDimDiff = (($p['spec_code'] ?? null) === 'different')
                                            || ($offeredDim !== '' && $rowRequestedDim !== '' && $offeredDim !== $rowRequestedDim);
                                        $offerCurrency = (string) ($p['currency'] ?? $sup['currency'] ?? 'IDR');
                                        $offerCellClasses = array_filter([
                                            'ui-comparison-matrix__cell',
                                            $isSelectable ? 'ui-comparison-matrix__cell--selectable' : '',
                                            $isLowest ? 'ui-comparison-matrix__cell--lowest' : '',
                                            $isAwarded ? 'ui-comparison-matrix__cell--selected' : '',
                                        ]);
                                    @endphp
                                    <td
                                        class="{{ implode(' ', $offerCellClasses) }}"
                                        data-offer-cell
                                        data-offer-selectable="{{ $isSelectable ? '1' : '0' }}"
                                        data-offer-lowest="{{ $isLowest ? '1' : '0' }}"
                                        data-offer-supplier-id="{{ $sup['id'] }}"
                                        data-offer-supplier-name="{{ $sup['name'] }}"
                                        data-offer-quotation-item-id="{{ $p['quotation_item_id'] ?? '' }}"
                                        data-offer-amount-idr="{{ is_numeric($p['offer_amount_idr'] ?? null) ? (string) $p['offer_amount_idr'] : '0' }}"
                                        data-offer-price-idr="{{ $priceIdrVal !== null ? (string) $priceIdrVal : '' }}"
                                    >
                                        <div class="ui-comparison-matrix__offer">
                                            <div class="ui-comparison-matrix__offer-head">
                                                @if($isSelectable)
                                                    <input
                                                        type="radio"
                                                        name="awards[{{ $row['item']->id }}]"
                                                        value="{{ $p['quotation_item_id'] }}"
                                                        @checked($isAwarded)
                                                        class="ui-check award-radio ui-comparison-matrix__radio"
                                                        aria-label="{{ $row['item']->material_name }} - {{ $sup['name'] }}"
                                                        data-matrix-cell
                                                        data-pr-item-id="{{ $row['item']->id }}"
                                                        data-pr-item-name="{{ $row['item']->material_name }}"
                                                        data-supplier-id="{{ $sup['id'] }}"
                                                        data-supplier-name="{{ $sup['name'] }}"
                                                        data-supplier-estimated-ready="{{ $sup['estimated_delivery'] ?? '' }}"
                                                        data-price="Rp {{ \App\Support\NumberFormat::maxDecimals($p['price_idr'] ?? 0) }}"
                                                        data-price-display="Rp {{ $formatPrice($p['price_idr'] ?? 0) }}"
                                                    >
                                                @endif
                                                <span class="ui-comparison-matrix__price ui-tabular-nums">Rp {{ $formatPrice($p['price_idr']) }}</span>
                                                @if($isLowest)
                                                    <span class="ui-comparison-matrix__lowest-badge">
                                                        <x-ui.icon name="circle-check" size="xs" aria-hidden="true" />
                                                        <span>{{ __($pca.'.chart_lowest') }}</span>
                                                    </span>
                                                @elseif($pctAboveLowest !== null)
                                                    <span class="ui-comparison-matrix__delta-badge ui-tabular-nums">
                                                        +{{ $interFormatter->number(number_format($pctAboveLowest, 1, ',', '.'), 'indonesian') }}%
                                                    </span>
                                                @endif
                                                @if(! empty($p['detail_url']))
                                                    <a
                                                        href="{{ $p['detail_url'] }}"
                                                        class="ui-comparison-matrix__quote-link ui-focus-ring"
                                                        aria-label="{{ __('purchasing.copy.open_quotation_details') }}"
                                                        data-ui-tooltip="{{ __('purchasing.copy.open_quotation_details') }}"
                                                        data-offer-ignore-click
                                                    >
                                                        <x-ui.icon name="external-link" size="xs" aria-hidden="true" />
                                                    </a>
                                                @endif
                                            </div>

                                            <div class="ui-comparison-matrix__offer-sub ui-tabular-nums">
                                                @if($offerCurrency !== 'IDR')
                                                    <span>{{ $formatPrice($p['price_per_kg'], 4) }} {{ $offerCurrency }}/kg</span>
                                                    <span aria-hidden="true">·</span>
                                                @endif
                                                <span>Rp {{ $formatPrice($p['offer_amount_idr']) }}</span>
                                                @if(($p['ref_delta'] ?? null) !== null)
                                                    @php
                                                        $offerDeltaPositive = bccomp((string) $p['ref_delta'], '0', 4) > 0;
                                                        $offerDeltaTone = $offerDeltaPositive ? 'tw:text-warning' : 'tw:text-success';
                                                        $offerDeltaSign = $offerDeltaPositive ? '+' : '';
                                                        $offerDeltaFull = __('materials.reference_prices.historical.vs_ref_short').' '
                                                            .$offerDeltaSign.$currency.' '.$formatPrice($p['ref_delta'], $currency === 'IDR' ? 2 : 4)
                                                            .(($p['ref_delta_percent'] ?? null) !== null
                                                                ? ' ('.(bccomp((string) $p['ref_delta_percent'], '0', 2) > 0 ? '+' : '').$formatNumber($p['ref_delta_percent']).'%)'
                                                                : '');
                                                        $offerDeltaCompact = ($p['ref_delta_percent'] ?? null) !== null
                                                            ? __($pca.'.matrix_ref_short').' '.(bccomp((string) $p['ref_delta_percent'], '0', 2) > 0 ? '+' : '').$interFormatter->number(number_format((float) $p['ref_delta_percent'], 1, ',', '.'), 'indonesian').'%'
                                                            : __($pca.'.matrix_ref_short').' '.$offerDeltaSign.$formatPrice($p['ref_delta'], $currency === 'IDR' ? 0 : 2);
                                                    @endphp
                                                    <span aria-hidden="true">·</span>
                                                    <span
                                                        class="{{ $offerDeltaTone }} ui-comparison-matrix__ref-inline ui-tabular-nums"
                                                        data-offer-ref-delta
                                                        data-ui-tooltip="{{ $offerDeltaFull }}"
                                                        title="{{ $offerDeltaFull }}"
                                                    >
                                                        <span class="tw:sr-only">{{ __('materials.reference_prices.reference_delta') }}: {{ $offerDeltaFull }}</span>
                                                        <span aria-hidden="true">{{ $offerDeltaCompact }}</span>
                                                    </span>
                                                @endif
                                            </div>

                                            @if($hasDimDiff)
                                                <div class="ui-comparison-matrix__spec-diff">
                                                    <span class="ui-status-chip ui-status-chip--warning">{{ __($pca.'.matrix_spec_diff') }}</span>
                                                    @if($offeredDim !== '')
                                                        <span class="ui-comparison-matrix__spec-text" data-offered-dimensions>{{ $offeredDim }}</span>
                                                    @endif
                                                </div>
                                            @endif

                                            @if(! empty($p['ref_alternative']))
                                                @php $offerAlt = $p['ref_alternative']; @endphp
                                                <div class="ui-comparison-matrix__alt" data-offer-ref-alternative>
                                                    <span class="ui-status-chip ui-status-chip--warning">{{ __('materials.reference_prices.historical.supplier_alternative_badge') }}</span>
                                                    @if(! empty($offerAlt['matched']))
                                                        <span class="ui-tabular-nums tw:font-semibold tw:text-on-surface">{{ $currency }} {{ $formatPrice($offerAlt['average_converted'], $currency === 'IDR' ? 2 : 4) }}</span>
                                                        @if(($offerAlt['delta'] ?? null) !== null)
                                                            @php $altDeltaTone = bccomp((string) $offerAlt['delta'], '0', 4) > 0 ? 'tw:text-warning' : 'tw:text-success'; @endphp
                                                            <span class="{{ $altDeltaTone }} ui-tabular-nums">({{ bccomp((string) $offerAlt['delta'], '0', 4) > 0 ? '+' : '' }}{{ $currency }} {{ $formatPrice($offerAlt['delta'], $currency === 'IDR' ? 2 : 4) }})</span>
                                                        @endif
                                                    @else
                                                        <span class="ui-status-chip ui-status-chip--neutral">{{ __('materials.reference_prices.reasons.'.($offerAlt['reason'] ?? 'no_historical_po')) }}</span>
                                                    @endif
                                                </div>
                                            @endif

                                            @if($isSelectable && $interOrderQtyEnabled)
                                                @include('procurement._order_qty_control', [
                                                    'prItemId' => $row['item']->id,
                                                    'material' => $row['item']->material_name,
                                                    'requested' => $row['item']->quantity_value,
                                                    'offered' => (int) ($p['available_qty'] ?? $row['item']->quantity_value),
                                                    'value' => $p['ordered_qty'] ?? null,
                                                    'disabled' => ! $isAwarded,
                                                    'specDifferent' => ($p['spec_code'] ?? null) === 'different',
                                                    'specAccepted' => ! empty($p['spec_accepted']),
                                                    'requestedSpec' => $p['requested_spec'] ?? null,
                                                    'offeredSpec' => $p['offered_spec'] ?? null,
                                                    'idSuffix' => $row['item']->id.'_'.$p['quotation_item_id'],
                                                ])
                                            @elseif(! $isSelectable && $isAwarded)
                                                <div class="ui-comparison-matrix__po-badge">
                                                    <span class="ui-status-chip ui-status-chip--success">
                                                        <x-ui.icon name="check" size="xs" aria-hidden="true" /> {{ __('purchasing.copy.po_created') }}
                                                    </span>
                                                    @if(! empty($p['purchase_order_url']))
                                                        <a href="{{ $p['purchase_order_url'] }}" class="ui-comparison-matrix__po-link ui-focus-ring" data-offer-ignore-click>
                                                            {{ $p['purchase_order_number'] ?? __('purchasing.copy.view_purchase_order') }}
                                                        </a>
                                                    @endif
                                                </div>
                                            @endif
                                        </div>
                                    </td>
                                @else
                                    <td class="ui-comparison-matrix__cell ui-comparison-matrix__cell--muted">
                                        <span class="ui-comparison-matrix__no-quote">{{ __('purchasing.copy.no_quotation') }}</span>
                                    </td>
                                @endif
                            @endforeach
                        </tr>
                    @endforeach
                    <tr data-matrix-empty-row hidden>
                        <td colspan="{{ $matrixColCount }}" class="ui-comparison-matrix__empty-cell">
                            <div class="ui-comparison-matrix__empty-inner">
                                <span>{{ __($pca.'.matrix_empty_filtered') }}</span>
                                <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-matrix-reset-filter>
                                    <x-ui.icon name="rotate-ccw" size="xs" aria-hidden="true" />
                                    <span class="ui-ag-command__label">{{ __($pca.'.matrix_reset_filter') }}</span>
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        </div>

        <div class="ui-comparison-matrix__rail-corner" aria-hidden="true"></div>
        <div class="ui-ag-records-scroll ui-comparison-matrix__rail" data-matrix-scroll-rail hidden>
            @foreach($matrixRailTopButtons as $kind => [$icon, $label])
                <button
                    type="button"
                    tabindex="-1"
                    class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--{{ $kind }}"
                    data-matrix-scroll-btn="{{ $kind }}"
                    aria-controls="interMatrixScroll"
                    aria-label="{{ $label }}"
                    aria-disabled="true"
                    data-ui-tooltip="{{ $label }}"
                    data-ui-tooltip-placement="left"
                >
                    <x-ui.icon :name="$icon" aria-hidden="true" />
                </button>
            @endforeach
            <div
                class="ui-ag-records-scroll__track"
                data-matrix-scroll-track
                role="scrollbar"
                aria-orientation="vertical"
                aria-controls="interMatrixScroll"
                aria-label="{{ __('table.records.position_label') }}"
                aria-valuemin="0"
                aria-valuemax="100"
                aria-valuenow="0"
            >
                <div class="ui-ag-records-scroll__thumb" data-matrix-scroll-thumb></div>
            </div>
            @foreach($matrixRailBottomButtons as $kind => [$icon, $label])
                <button
                    type="button"
                    tabindex="-1"
                    class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--{{ $kind }}"
                    data-matrix-scroll-btn="{{ $kind }}"
                    aria-controls="interMatrixScroll"
                    aria-label="{{ $label }}"
                    aria-disabled="true"
                    data-ui-tooltip="{{ $label }}"
                    data-ui-tooltip-placement="left"
                >
                    <x-ui.icon :name="$icon" aria-hidden="true" />
                </button>
            @endforeach
        </div>
        <div class="ui-comparison-matrix__rail-foot" aria-hidden="true"></div>
    </div>

    <div class="ui-comparison-matrix__statusbar" data-matrix-statusbar>
        <div class="ui-comparison-matrix__statusbar-start">
            <span class="ui-tabular-nums" data-matrix-visible-count>
                {{ __($pca.'.matrix_showing_items', ['visible' => $totalMatrixItems, 'total' => $totalMatrixItems]) }}
            </span>
            @if($interCanAward)
                <button
                    type="button"
                    class="ui-comparison-matrix__jump-btn ui-focus-ring"
                    data-matrix-next-unselected
                    @if($initialUnselectedSelectableCount === 0) hidden @endif
                >
                    <x-ui.icon name="corner-down-right" size="xs" aria-hidden="true" />
                    <span>{{ __($pca.'.matrix_next_unselected') }}</span>
                </button>
            @endif
        </div>
        <div class="ui-comparison-matrix__statusbar-end">
            @if($interCanAward)
                <span class="ui-status-chip ui-status-chip--warning ui-comparison-matrix__dirty" data-matrix-dirty hidden>
                    {{ __($pca.'.matrix_unsaved_changes') }}
                </span>
            @endif
            <span class="ui-comparison-matrix__summary ui-tabular-nums" data-matrix-status-summary>
                @if($initialTotalSelectedCount > 0)
                    {{ __($pca.'.matrix_status_summary', [
                        'selected' => $initialTotalSelectedCount,
                        'total' => $totalMatrixItems,
                        'pos' => $initialSupplierPoCount,
                        'amount' => $formatPrice($initialEstimatedTotalIdr),
                    ]) }}
                @else
                    {{ __($pca.'.matrix_status_summary_empty', ['total' => $totalMatrixItems]) }}
                @endif
            </span>
        </div>
    </div>

    <span id="interMatrixLiveStatus" class="tw:sr-only" role="status" aria-live="polite" data-matrix-live></span>
    <x-ui.infor-search-dialog
        id="interMatrixSearchDialog"
        :title="__($pca.'.matrix_tab')"
        :placeholder="__($pca.'.matrix_find_placeholder')"
    />
</div>
