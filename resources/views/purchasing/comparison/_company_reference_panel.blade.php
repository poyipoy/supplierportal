@props([
    'benchmarks' => [],
    'singleBenchmark' => null,
    'currency' => 'IDR',
    'regionalFormatter' => null,
    'prMode' => false,
    // Rendered inside <dialog id="historicalCompanyReferenceDialog">, opened from the grid References menu.
    'dialog' => false,
])

@php
    $itemsList = $singleBenchmark !== null
        ? [$singleBenchmark]
        : (is_array($benchmarks['items'] ?? null) ? $benchmarks['items'] : []);
    // Flush: the dialog is an Infor LN zoom session (lookup-modal chrome); the card branch keeps the Bootstrap-style modal.
    $zoomDialog = $dialog && \App\Support\Ui\Surface::flush();
@endphp

@if($zoomDialog)
<dialog
    id="historicalCompanyReferenceDialog"
    class="ui-native-dialog ui-lookup-modal ui-comparison-zoom-dialog"
    aria-labelledby="historicalCompanyRefHeading"
    aria-describedby="historicalCompanyRefDialogDesc"
    closedby="any"
>
    <div class="ui-lookup-modal__shell">
        <header class="ui-lookup-modal__header">
            <div class="tw:min-w-0">
                <h2 id="historicalCompanyRefHeading" class="ui-lookup-modal__title" tabindex="-1">{{ __('materials.reference_prices.historical.company_wide_title') }}</h2>
                <p id="historicalCompanyRefDialogDesc" class="ui-comparison-zoom-dialog__desc">
                    {{ __('materials.reference_prices.historical.company_wide_subtitle') }}
                    {{ __('purchasing.comparison_analytics.company_ref_dialog_description') }}
                </p>
            </div>
            <button type="button" class="ui-lookup-modal__close ui-focus-ring" data-ui-modal-close aria-label="{{ __('common.actions.close') }}">
                <x-ui.icon name="x" size="sm" aria-hidden="true" />
            </button>
        </header>
        <div class="ui-lookup-modal__toolbar" role="group" aria-label="{{ __('table.lookup.toolbar_label') }}">
            <div class="ui-lookup-modal__toolbar-left">
                <button type="button" class="ui-ag-command ui-motion ui-lookup-modal__cmd--strong ui-focus-ring" data-ui-modal-close>{{ __('common.actions.close') }}</button>
            </div>
            <div class="ui-lookup-modal__toolbar-right">
                <span class="ui-status-chip ui-status-chip--info">{{ __('materials.reference_prices.historical.all_suppliers_scope') }}</span>
            </div>
        </div>
        <div class="ui-comparison-zoom-dialog__body">
            <p id="historicalCompanyReferenceEmpty" class="ui-comparison-zoom-dialog__empty" @if($itemsList !== []) hidden @endif>
                {{ __('materials.reference_prices.historical.no_data') }}
            </p>
@elseif($dialog)
<dialog
    id="historicalCompanyReferenceDialog"
    class="ui-native-dialog"
    aria-labelledby="historicalCompanyRefHeading"
    aria-describedby="historicalCompanyRefDialogDesc"
    closedby="any"
>
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content tw:border-outline tw:bg-surface tw:text-on-surface">
            <div class="modal-header">
                <div class="tw:min-w-0">
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                        <h2 id="historicalCompanyRefHeading" class="modal-title tw:m-0 tw:text-ui-lg tw:font-semibold tw:text-on-surface" tabindex="-1">
                            {{ __('materials.reference_prices.historical.company_wide_title') }}
                        </h2>
                        <span class="ui-status-chip ui-status-chip--info">
                            {{ __('materials.reference_prices.historical.all_suppliers_scope') }}
                        </span>
                    </div>
                    <p id="historicalCompanyRefDialogDesc" class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('materials.reference_prices.historical.company_wide_subtitle') }}
                        {{ __('purchasing.comparison_analytics.company_ref_dialog_description') }}
                    </p>
                </div>
                <button type="button" class="btn-close" data-ui-modal-close aria-label="{{ __('common.actions.close') }}"></button>
            </div>
            <div class="modal-body tw:grid tw:gap-3">
                <p id="historicalCompanyReferenceEmpty" class="tw:m-0 tw:rounded-ui-sm tw:border tw:border-dashed tw:border-outline-variant tw:px-3 tw:py-2 tw:text-ui-sm tw:text-on-surface-variant" @if($itemsList !== []) hidden @endif>
                    {{ __('materials.reference_prices.historical.no_data') }}
                </p>
@endif
<section
    id="historicalCompanyReferencePanel"
    class="{{ $dialog ? ($zoomDialog ? 'ui-comparison-zoom-dialog__panel' : '') : 'tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:p-4' }} {{ $itemsList === [] ? 'tw:hidden' : '' }}"
    @if($dialog) aria-label="{{ __('materials.reference_prices.historical.company_wide_title') }}" @else aria-labelledby="historicalCompanyRefHeading" @endif
    data-company-reference-panel
>
    @unless($dialog)
    <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:pb-3 tw:mb-3">
        <div class="tw:min-w-0">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                <h2 id="historicalCompanyRefHeading" class="tw:m-0 tw:text-ui-base tw:font-semibold tw:text-on-surface">
                    {{ __('materials.reference_prices.historical.company_wide_title') }}
                </h2>
                <span class="ui-status-chip ui-status-chip--info">
                    {{ __('materials.reference_prices.historical.all_suppliers_scope') }}
                </span>
            </div>
            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('materials.reference_prices.historical.company_wide_subtitle') }}
            </p>
        </div>
    </div>
    @endunless

    <div id="historicalCompanyReferenceBody" class="tw:space-y-4">
        @include('purchasing.comparison._company_reference_items', [
            'itemsList' => $itemsList,
            'currency' => $currency,
            'regionalFormatter' => $regionalFormatter,
            'prMode' => $prMode,
        ])
    </div>
</section>
@if($zoomDialog)
        </div>
    </div>
</dialog>
@elseif($dialog)
            </div>
        </div>
    </div>
</dialog>
@endif
