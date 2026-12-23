@if(!empty($offerBases))
    <x-ui.record-field :label="__('negotiation_flow.po_offer_basis')">
        @foreach($offerBases as $basis)
            <a href="{{ $basis['url'] }}" class="tw:text-primary tw:underline tw:underline-offset-2 tw:me-1.5"
                data-po-offer-version="{{ $basis['version'] }}"
                aria-label="{{ __('negotiation_flow.open_negotiation') }} {{ $basis['pr_number'] }} {{ __('negotiation_flow.po_based_on_offer', ['version' => $basis['version']]) }}">{{ __('negotiation_flow.po_based_on_offer', ['version' => $basis['version']]) }}</a>
        @endforeach
    </x-ui.record-field>
@endif
