@props([
    'id',
    'label',
    'icon' => null,
    'level' => 1,
    'expanded' => false,
    'hasActive' => false,
    'badgeCount' => 0,
    'badgeTone' => 'error',
])

@php
    $depth = max(1, (int) $level);
    $isExpanded = (bool) $expanded;
    $isActiveBranch = (bool) $hasActive;
    $pendingCount = max(0, (int) $badgeCount);
    $visibleLabel = html_entity_decode(trim((string) $label), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $typingSteps = max(6, min(24, mb_strlen($visibleLabel)));
    $accessibleLabel = $pendingCount > 0
        ? __('navigation.sidebar_tree.has_notifications', ['label' => $visibleLabel, 'count' => $pendingCount])
        : $visibleLabel;
@endphp

<li
    class="sidebar-tree__item sidebar-tree__item--group"
    data-sidebar-group="{{ $id }}"
    data-sidebar-level="{{ $depth }}"
    data-sidebar-group-label="{{ $visibleLabel }}"
>
    <button
        type="button"
        class="sidebar-tree__trigger sidebar-tree__trigger--l{{ $depth }} ui-motion ui-focus-ring{{ $isActiveBranch ? ' has-active-child' : '' }}"
        aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
        aria-controls="sidebar-panel-{{ $id }}"
        aria-label="{{ $accessibleLabel }}"
        data-sidebar-group-trigger="{{ $id }}"
        data-sidebar-group-level="{{ $depth }}"
        data-sidebar-base-label="{{ $visibleLabel }}"
        @if($depth === 1)
            {{-- aria-haspopup="menu" hanya dipasang JS saat rail diciutkan (flyout role=menu); terbuka = disclosure biasa. --}}
            data-sidebar-rail-trigger="{{ $id }}"
            {{-- Collapsed-rail only (AdasiTooltip gates data-sidebar-tooltip on data-sidebar-collapsed). --}}
            data-sidebar-tooltip
            data-ui-tooltip="{{ $visibleLabel }}"
        @endif
    >
        @if($depth === 1)
            <span class="sidebar-link-icon" aria-hidden="true">
                <x-ui.icon :name="$icon ?: 'folder'" size="sm" class="tw:shrink-0" />
            </span>
            <span class="sidebar-tree__label sidebar-type-text" style="--sidebar-type-steps: {{ $typingSteps }};">{{ $visibleLabel }}</span>
            <span
                class="sidebar-tree__group-badge tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:px-1.5 tw:text-ui-xs tw:font-semibold {{ $badgeTone === 'primary' ? 'tw:bg-button-primary tw:text-button-primary-foreground' : 'tw:bg-badge-danger tw:text-badge-danger-foreground' }} {{ $pendingCount > 0 ? '' : 'tw:hidden' }}"
                data-sidebar-group-badge="{{ $id }}"
                aria-hidden="true"
                data-locale-ignore
            >{{ $pendingCount }}</span>
            <span class="sidebar-tree__chevron" aria-hidden="true">
                <x-ui.icon name="chevron-down" size="xs" />
            </span>
        @else
            <span class="sidebar-tree__glyph" aria-hidden="true">
                <x-ui.icon name="plus" size="xs" class="sidebar-tree__glyph-plus" />
                <x-ui.icon name="minus" size="xs" class="sidebar-tree__glyph-minus" />
            </span>
            <span class="sidebar-tree__label">{{ $visibleLabel }}</span>
        @endif
    </button>

    <div
        id="sidebar-panel-{{ $id }}"
        class="sidebar-tree__panel"
        data-sidebar-group-panel="{{ $id }}"
        data-expanded="{{ $isExpanded ? 'true' : 'false' }}"
        @if(! $isExpanded) hidden inert @endif
    >
        <div class="sidebar-tree__panel-inner">
            <ul class="sidebar-tree__children" role="list">
                {{ $slot }}
            </ul>
        </div>
    </div>
</li>
