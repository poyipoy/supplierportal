{{--
    "Comparison currency" as an Infor LN zoom field (same pattern as the vs Best period field): a read-only
    input that owns `name="currency"` plus the Browse button. A pick fills the input and submits the header
    form (`data-lookup-proxy-submit`); there is no dropdown. The value must stay a visible input: the
    comparison state sync deletes every `type="hidden"` input inside `[data-evaluation-header] form`.

    @param string $id     DOM id of the input (also the zoom target)
    @param string $value  Current analysis currency code
--}}
<div class="ui-comparison-zoom">
    <input
        type="text"
        id="{{ $id }}"
        name="currency"
        value="{{ $value }}"
        class="ui-input ui-input--sm ui-comparison-zoom__input"
        aria-label="{{ __('purchasing.comparison_analytics.currency') }}"
        autocomplete="off"
        readonly
        data-comparison-zoom-display
    >
    <x-ui.browse-proxy entity="currencies" for="#{{ $id }}" submit />
</div>
