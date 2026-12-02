@props(['href', 'icon', 'active' => false, 'label' => null, 'disabled' => false, 'disabledHint' => null, 'level' => 1])

@php
    $depth = max(1, (int) $level);
    $iconSize = $depth >= 2 ? 'xs' : 'sm';
    $visibleLabel = html_entity_decode(trim(strip_tags((string) $slot)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $displayLabel = $label ?: $visibleLabel;
    // WCAG 2.5.3 Label in Name: the accessible name must contain the visible text; a longer
    // label that does not (e.g. "dan" vs "&") stays in the tooltip only.
    $accessibleName = $visibleLabel === '' || str_contains(mb_strtolower($displayLabel), mb_strtolower($visibleLabel))
        ? $displayLabel
        : $visibleLabel;
    $typingSteps = max(6, min(24, mb_strlen($visibleLabel)));
    $labelClass = $depth === 1 ? 'sidebar-link-label sidebar-type-text' : 'sidebar-link-label';
@endphp

@if($disabled)
    {{-- Menu tetap terlihat tetapi nonaktif; alasan dibacakan screen reader dan tampil sebagai tooltip. --}}
    <span
        role="link"
        aria-disabled="true"
        tabindex="0"
        aria-label="{{ $disabledHint ? $accessibleName.'. '.$disabledHint : $accessibleName }}"
        title="{{ $disabledHint ?: $displayLabel }}"
        data-sidebar-item
        data-sidebar-disabled
        data-sidebar-level="{{ $depth }}"
        data-sidebar-tooltip
        data-ui-tooltip="{{ $disabledHint ? $displayLabel.': '.$disabledHint : $displayLabel }}"
        {{ $attributes->class(['sidebar-link', 'sidebar-link--l'.$depth, 'sidebar-link--disabled', 'ui-motion', 'ui-focus-ring']) }}
    >
        <span class="sidebar-link-icon" aria-hidden="true">
            <x-ui.icon :name="$icon" :size="$iconSize" class="tw:shrink-0" />
        </span>
        <span class="{{ $labelClass }}" @if($depth === 1) style="--sidebar-type-steps: {{ $typingSteps }};" @endif>{{ $slot }}</span>
        <span class="sidebar-link-trailing" aria-hidden="true"><x-ui.icon name="lock" size="xs" /></span>
    </span>
@else
<a
    href="{{ $href }}"
    aria-label="{{ $accessibleName }}"
    data-sidebar-item
    data-sidebar-leaf="true"
    data-sidebar-level="{{ $depth }}"
    @if($depth === 1)
        data-sidebar-tooltip
        data-ui-tooltip="{{ $displayLabel }}"
    @endif
    @if($active) aria-current="page" @endif
    {{ $attributes->class(['sidebar-link', 'sidebar-link--l'.$depth, 'ui-motion', 'ui-focus-ring', 'active' => $active]) }}
>
    <span class="sidebar-link-icon" aria-hidden="true">
        <x-ui.icon :name="$icon" :size="$iconSize" class="tw:shrink-0" />
    </span>
    <span class="{{ $labelClass }}" @if($depth === 1) style="--sidebar-type-steps: {{ $typingSteps }};" @endif>{{ $slot }}</span>
    @isset($trailing)<span class="sidebar-link-trailing">{{ $trailing }}</span>@endisset
</a>
@endif
