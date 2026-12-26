{{-- FIN-01: one field's value from the chosen PDF. Filled by textContent; nothing is applied without the button. --}}
<div class="tw:mt-1.5 tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1 tw:text-ui-xs" data-pdf-suggestion="{{ $field }}" hidden>
    <span class="ui-tabular-nums tw:text-on-surface-variant tw:wrap-anywhere" data-pdf-suggestion-text></span>
    @if($button ?? true)
        <x-ui.button type="button" variant="outline" size="sm" data-pdf-suggestion-use hidden>{{ __('local_invoice.pdf_reading.use') }}<span class="tw:sr-only"> {{ __('local_invoice.pdf_reading.use_for', ['field' => $label]) }}</span></x-ui.button>
    @endif
    @if($warning ?? false)
        <p class="tw:m-0 tw:flex tw:basis-full tw:items-start tw:gap-1.5 tw:text-warning" data-pdf-suggestion-warning hidden><x-ui.icon name="triangle-alert" size="sm" class="tw:shrink-0" /><span class="tw:wrap-anywhere"></span></p>
    @endif
</div>
