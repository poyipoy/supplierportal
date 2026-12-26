{{-- Opening sealed offers cannot be undone, so the effect is stated before the post. --}}
@php
    $returnUrl = is_string(request('return_url')) ? request('return_url') : '';
@endphp
<dialog
    class="ui-native-dialog ui-density-modal"
    id="openOffersDialog"
    aria-labelledby="openOffersTitle"
    aria-describedby="openOffersEffect"
    closedby="any"
>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="POST" action="{{ route('purchasing.requisitions.open-offers', $pr) }}" class="modal-content">
            @csrf
            <input type="hidden" name="return_url" value="{{ $returnUrl }}">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 id="openOffersTitle" class="modal-title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('purchasing.sealed.open_title', ['number' => $pr->pr_number]) }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
            </div>
            <div class="modal-body">
                <p id="openOffersEffect" class="tw:m-0 tw:text-ui-sm tw:text-on-surface">{{ __('purchasing.sealed.open_effect', ['count' => $offerCount]) }}</p>
            </div>
            <div class="modal-footer tw:flex tw:flex-wrap tw:justify-end tw:gap-2">
                <x-ui.button variant="outline" size="sm" data-ui-modal-close autofocus>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                <x-ui.button type="submit" size="sm">{{ __('purchasing.sealed.open_button') }}</x-ui.button>
            </div>
        </form>
    </div>
</dialog>
