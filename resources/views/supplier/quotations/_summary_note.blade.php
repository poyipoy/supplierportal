{{--
    Full-width free-text row inside a summary <dl>. Long text is clamped to two
    lines with a toggle; without Alpine the full text stays visible.

    @param string $label
    @param string $text
    @param bool   $clamp
--}}
<div class="tw:col-span-full" @if($clamp) x-data="adasiSummaryClamp" data-alpine-config="{{ json_encode(['showLessLabel' => __('supplier.copy.show_less'), 'showMoreLabel' => __('supplier.copy.show_more')], JSON_UNESCAPED_UNICODE) }}" @endif>
    <dt class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:text-on-surface-variant">{{ $label }}</dt>
    <dd class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface">
        <div class="tw:whitespace-pre-line" @if($clamp) x-bind:class="clampClass" @endif>{{ $text }}</div>
        @if($clamp)
            <button type="button" class="ui-focus-ring tw:border-0 tw:bg-transparent tw:p-0 tw:text-ui-xs tw:font-semibold tw:text-primary-text tw:hover:underline tw:cursor-pointer" x-cloak x-on:click="toggle" x-bind:aria-expanded="expandedAttr"
                x-text="toggleLabel">{{ __('supplier.copy.show_more') }}</button>
        @endif
    </dd>
</div>
