{{-- Sealed offers (HRG-02): chosen on a draft, fixed once the requisition has been submitted. A copy starts unsealed. --}}
@php
    $storedPr = request()->routeIs('purchasing.requisitions.edit') ? $pr : null;
    $storedSeal = (bool) $storedPr?->is_sealed;
    $sealLocked = $storedPr !== null && $storedPr->pr_number !== null;
    $canChooseSeal = ! $sealLocked && ($storedSeal || \App\Support\Procurement\ProcurementFeatures::sealedBiddingEnabled());
    $sealInput = old('is_sealed', $storedSeal ? '1' : '0');
    $isInfor = (bool) ($inforLayout ?? false);
@endphp
@if($sealLocked && $storedSeal)
    @if($isInfor)
        <div class="ui-infor-form__field-row ui-infor-form__field-row--top">
            <span class="ui-infor-form__field-label tw:pt-0.5" data-pr-offers-label>{{ __('purchasing.sealed.field') }}</span>
            <p class="tw:m-0 tw:flex tw:items-start tw:gap-1.5 tw:text-ui-xs tw:leading-snug tw:text-on-surface">
                <x-ui.icon name="lock" size="xs" class="tw:mt-0.5 tw:shrink-0" aria-hidden="true" />
                <span><strong>{{ __('purchasing.sealed.status') }}.</strong> {{ __('purchasing.sealed.chosen_locked') }}</span>
            </p>
        </div>
    @else
        <p class="tw:col-span-full tw:m-0 tw:flex tw:items-start tw:gap-2 tw:text-ui-sm tw:text-on-surface">
            <x-ui.icon name="lock" size="sm" aria-hidden="true" />
            <span><strong>{{ __('purchasing.sealed.status') }}.</strong> {{ __('purchasing.sealed.chosen_locked') }}</span>
        </p>
    @endif
@elseif($canChooseSeal)
    @if($isInfor)
        <div class="ui-infor-form__field-row ui-infor-form__field-row--top">
            <span class="ui-infor-form__field-label tw:pt-0.5" data-pr-offers-label>{{ __('purchasing.sealed.field') }}</span>
            <div class="tw:grid tw:gap-0.5">
                <input type="hidden" name="is_sealed" value="0">
                <div class="tw:inline-flex tw:min-h-6 tw:pointer-coarse:min-h-11 tw:items-center tw:gap-2">
                    <input
                        type="checkbox"
                        class="ui-check tw:h-4 tw:w-4 tw:cursor-pointer"
                        name="is_sealed"
                        id="is_sealed"
                        value="1"
                        aria-describedby="is_sealed_help{{ $errors->has('is_sealed') ? ' is_sealed_error' : '' }}"
                        @error('is_sealed') aria-invalid="true" @enderror
                        @checked($sealInput === '1')
                    >
                    <label for="is_sealed" class="tw:inline-flex tw:min-h-6 tw:pointer-coarse:min-h-11 tw:cursor-pointer tw:items-center tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.sealed.choose') }}</label>
                </div>
                <p id="is_sealed_help" class="tw:m-0 tw:text-ui-xs tw:leading-snug tw:text-on-surface-variant">{{ __('purchasing.sealed.choose_help') }}</p>
                @error('is_sealed')
                    <p id="is_sealed_error" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        </div>
    @else
        <div class="tw:col-span-full tw:grid tw:gap-1">
            <input type="hidden" name="is_sealed" value="0">
            <div class="tw:inline-flex tw:min-h-6 tw:pointer-coarse:min-h-11 tw:items-center tw:gap-2">
                <input
                    type="checkbox"
                    class="ui-check tw:h-4 tw:w-4 tw:cursor-pointer"
                    name="is_sealed"
                    id="is_sealed"
                    value="1"
                    aria-describedby="is_sealed_help{{ $errors->has('is_sealed') ? ' is_sealed_error' : '' }}"
                    @error('is_sealed') aria-invalid="true" @enderror
                    @checked($sealInput === '1')
                >
                <label for="is_sealed" class="tw:inline-flex tw:min-h-6 tw:pointer-coarse:min-h-11 tw:cursor-pointer tw:items-center tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('purchasing.sealed.choose') }}</label>
            </div>
            <p id="is_sealed_help" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('purchasing.sealed.choose_help') }}</p>
            @error('is_sealed')
                <p id="is_sealed_error" class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>
            @enderror
        </div>
    @endif
@endif
