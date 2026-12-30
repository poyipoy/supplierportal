{{--
    Company-Wide Reference Price items, summarised like an Infor LN "References" zoom: per material one
    compact local AG Grid (rule category × business year → weighted average, lowest, last purchase, basis).
    The individual PO lines behind each figure stay on the Historical Benchmark page, linked per material.
    Rendered by _company_reference_panel and, for client refreshes, returned as `companyReferenceHtml`.
--}}
@php
    $itemsList = is_array($itemsList ?? null) ? $itemsList : [];
    $currency = (string) ($currency ?? 'IDR');
    $prMode = (bool) ($prMode ?? false);
    $gridFormatter = $regionalFormatter ?? app(\App\Services\RegionalDisplayFormatter::class);
    $gridIdPrefix = $prMode ? 'historicalPrCompanyRef' : 'historicalCompanyRef';
    $canOpenBenchmark = \Illuminate\Support\Facades\Route::has('purchasing.master-data.reference-prices.index')
        && (auth()->user()?->can('viewAny', \App\Models\MaterialReferencePrice::class) ?? false);
    // Flush zoom dialog: one flat section per material divided by rules (no card inside the dialog).
    $refItemClass = \App\Support\Ui\Surface::flush()
        ? 'ui-comparison-ref-item'
        : 'tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:p-3 tw:space-y-3 tw:min-w-0';
@endphp
@foreach($itemsList as $itemIdx => $refItem)
    @php
        $categories = is_array($refItem['categories'] ?? null) ? $refItem['categories'] : [];
        $materialLabel = (string) ($refItem['material_label'] ?? '-');
        $materialName = (string) ($refItem['material_name'] ?? '');
        $categoryGrid = \App\Support\Grid\PriceComparisonLocalGrids::referenceCategories($categories, $currency, $gridFormatter);
        $headingId = $gridIdPrefix.'Heading_'.$itemIdx;
    @endphp
    <article class="{{ $refItemClass }}" aria-labelledby="{{ $headingId }}" data-company-ref-item>
        <div class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-3 tw:gap-y-1">
            <h3 id="{{ $headingId }}" class="tw:m-0 tw:min-w-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $materialLabel }}</h3>
            @if($canOpenBenchmark && $materialName !== '')
                <a
                    href="{{ route('purchasing.master-data.reference-prices.index', ['tab' => 'benchmark', 'search' => $materialName]) }}"
                    class="tw:inline-flex tw:items-center tw:gap-1 tw:text-ui-xs tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline ui-focus-ring"
                    data-company-ref-benchmark-link
                >
                    {{ __('purchasing.comparison_analytics.company_ref_open_benchmark') }}
                    <x-ui.icon name="external-link" size="xs" aria-hidden="true" />
                </a>
            @endif
        </div>

        @if($categories !== [])
            <x-ui.ag-grid
                id="{{ $gridIdPrefix }}Categories_{{ $itemIdx }}"
                variant="detail"
                mode="local"
                record-dialog
                :title="__('purchasing.comparison_analytics.company_ref_categories_caption', ['material' => $materialLabel])"
                :columns="$categoryGrid['columns']"
                :initial-rows="$categoryGrid['rows']"
                :local-total="$categoryGrid['total']"
                :local-truncated="$categoryGrid['truncated']"
                :selectable="false"
                :qbe-open="false"
                height="{{ $categoryGrid['total'] > 8 ? 'clamp(14rem, 40dvh, 24rem)' : 'auto' }}"
            />
        @else
            <p class="tw:m-0 tw:border tw:border-dashed tw:border-outline-variant tw:px-3 tw:py-2 tw:text-ui-xs tw:text-on-surface-variant">
                @if(in_array($refItem['reason'] ?? null, ['no_rule', 'missing_dimension'], true))
                    {{ __('materials.reference_prices.reasons.'.$refItem['reason']) }}
                @else
                    {{ __('materials.reference_prices.historical.no_data') }}
                @endif
            </p>
        @endif
    </article>
@endforeach
