@props([
    'name',
    'id' => null,
    'label' => null,
    'value' => null,
    'helper' => null,
    'helperWhen' => null,
    'helperVisible' => null,
    'error' => null,
    'rows' => 4,
    'required' => false,
    'requiredWhen' => null,
    'optionalLabel' => null,
    'disabled' => false,
    'readonly' => false,
])

@php
    $resolvedId = $id ?: preg_replace('/[^A-Za-z0-9_-]+/', '-', $name);
    $validationKey = trim(preg_replace('/\[([^\]]*)\]/', '.$1', $name), '.');
    $message = $error ?: (isset($errors) && $errors->has($validationKey) ? $errors->first($validationKey) : null);
    $resolvedValue = old($validationKey, $value);
    $helperId = $helper ? $resolvedId . '-help' : null;
    $isHelperInitiallyVisible = $helperWhen === null ? true : (bool) ($helperVisible ?? $required);
    $errorId = $message ? $resolvedId . '-error' : null;
    $describedBy = collect([$helperId && $isHelperInitiallyVisible ? $helperId : null, $errorId])->filter()->implode(' ');
@endphp

<div {{ $attributes->only('class')->class(['tw:grid tw:content-start tw:gap-1.5']) }}>
    @if($label)
        <label for="{{ $resolvedId }}" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
            {{ $label }}
            @if($requiredWhen !== null)
                @if($optionalLabel)
                    <span
                        x-show="!({{ $requiredWhen }})"
                        @if($required) style="display: none" aria-hidden="true" @endif
                        :aria-hidden="({{ $requiredWhen }}) ? 'true' : null"
                    >{{ $optionalLabel }}</span>
                @endif
                <span
                    x-show="{{ $requiredWhen }}"
                    @if(!$required) style="display: none" aria-hidden="true" @endif
                    :aria-hidden="({{ $requiredWhen }}) ? null : 'true'"
                ><span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span></span>
            @else
                @if($optionalLabel && !$required)<span>{{ $optionalLabel }}</span>@endif
                @if($required)<span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>@endif
            @endif
        </label>
    @endif

    <textarea
        id="{{ $resolvedId }}"
        name="{{ $name }}"
        rows="{{ $rows }}"
        @if($requiredWhen !== null)
            @required($required)
            aria-required="{{ $required ? 'true' : 'false' }}"
            :required="Boolean({{ $requiredWhen }})"
            :aria-required="Boolean({{ $requiredWhen }}) ? 'true' : 'false'"
        @else
            @required($required)
        @endif
        @disabled($disabled)
        @readonly($readonly)
        @if($describedBy) aria-describedby="{{ $describedBy }}" @endif
        @if($helperId && $helperWhen !== null)
            x-effect="const ids = ($el.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean).filter((id) => id !== @js($helperId)); if ({{ $helperWhen }}) { ids.push(@js($helperId)); } if (ids.length) { $el.setAttribute('aria-describedby', ids.join(' ')); } else { $el.removeAttribute('aria-describedby'); }"
        @endif
        @if($message) aria-invalid="true" @endif
        {{ $attributes->except('class')->class([
            'ui-motion tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:py-2 tw:text-ui-sm tw:text-on-surface tw:shadow-none tw:placeholder:text-on-surface-variant tw:aria-[invalid=true]:border-error tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary tw:disabled:cursor-not-allowed tw:disabled:bg-surface-container tw:disabled:opacity-50',
            'tw:border-error' => $message,
            'tw:border-outline-strong' => !$message,
        ]) }}
    >{{ $resolvedValue }}</textarea>

    @if($helper)<p id="{{ $helperId }}" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant" @if($helperWhen !== null) x-show="{{ $helperWhen }}" @if(!$isHelperInitiallyVisible) style="display: none" @endif @endif>{{ $helper }}</p>@endif
    @if($message)
        <p id="{{ $errorId }}" class="tw:m-0 tw:flex tw:items-start tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
            <x-ui.icon name="circle-alert" size="sm" class="tw:mt-0.5" /><span>{{ $message }}</span>
        </p>
    @endif
</div>
