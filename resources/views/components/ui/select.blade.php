@props([
    'name',
    'id' => null,
    'label' => null,
    'helper' => null,
    'error' => null,
    'value' => null,
    'options' => [],
    'placeholder' => null,
    'searchable' => null,
    'required' => false,
    'disabled' => false,
    'size' => 'md',
])

@php
    $resolvedId = $id ?: preg_replace('/[^A-Za-z0-9_-]+/', '-', $name);
    $validationKey = trim(preg_replace('/\[([^\]]*)\]/', '.$1', $name), '.');
    $message = $error ?: (isset($errors) && $errors->has($validationKey) ? $errors->first($validationKey) : null);
    $resolvedValue = old($validationKey, $value);
    $helperId = $helper ? $resolvedId . '-help' : null;
    $errorId = $message ? $resolvedId . '-error' : null;
    $describedBy = collect([$helperId, $errorId])->filter()->implode(' ');
@endphp

<div {{ $attributes->only('class')->class(['tw:grid tw:content-start tw:gap-1.5']) }}>
    @if($label)
        <label for="{{ $resolvedId }}" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
            {{ $label }}
            @if($required)<span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>@endif
        </label>
    @endif

    <select
        id="{{ $resolvedId }}"
        name="{{ $name }}"
        @required($required)
        @disabled($disabled)
        @if($describedBy) aria-describedby="{{ $describedBy }}" @endif
        @if($message) aria-invalid="true" @endif
        @if($searchable !== null) data-select-search="{{ filter_var($searchable, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false' }}" @endif
        {{ $attributes->except('class')->class([
            'ui-select ui-motion tw:cursor-pointer tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:px-3 tw:text-ui-sm tw:text-on-surface tw:shadow-none tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary tw:disabled:cursor-not-allowed tw:disabled:bg-surface-container tw:disabled:opacity-50',
            'ui-select--sm tw:min-h-[var(--ui-control-height-sm)] tw:py-1' => $size === 'sm',
            'tw:min-h-[var(--ui-control-height-md)] tw:py-2' => $size !== 'sm',
            'tw:border-error' => $message,
            'tw:border-outline-strong' => !$message,
        ]) }}
    >
        @if($placeholder !== null)
            <option value="" @selected($resolvedValue === null || $resolvedValue === '')>{{ $placeholder }}</option>
        @endif
        @foreach($options as $optionValue => $optionLabel)
            <option value="{{ $optionValue }}" @selected((string) $resolvedValue === (string) $optionValue)>{{ $optionLabel }}</option>
        @endforeach
        {{ $slot }}
    </select>

    @if($helper)<p id="{{ $helperId }}" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $helper }}</p>@endif
    @if($message)
        <p id="{{ $errorId }}" class="tw:m-0 tw:flex tw:items-start tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
            <x-ui.icon name="circle-alert" size="sm" class="tw:mt-0.5" /><span>{{ $message }}</span>
        </p>
    @endif
</div>
