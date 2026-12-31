@props([
    'title',
    'description' => null,
    'eyebrow' => null,
    'breadcrumbs' => null,
    'recordNav' => null,
    'menuLabel' => null,
    'menuId' => null,
    'variant' => 'band',
])

@php
    $prevUrl = is_array($recordNav) ? ($recordNav['prev'] ?? null) : null;
    $nextUrl = is_array($recordNav) ? ($recordNav['next'] ?? null) : null;
    $navPosition = is_array($recordNav) ? ($recordNav['position'] ?? null) : null;
    $navTotal = is_array($recordNav) ? (int) ($recordNav['total'] ?? 0) : 0;
    $hasRecordNav = is_array($recordNav) && ($prevUrl !== null || $nextUrl !== null || ($navTotal > 1 && $navPosition !== null));
    $posLabel = ($navPosition !== null && $navTotal > 0)
        ? __('navigation.record_nav.position', ['position' => $navPosition, 'total' => $navTotal])
        : '';

    // `eyebrow` is the parent record of a line page (PO number, supplier name). It is not a category
    // label: the menu, the breadcrumb and the session tab already name the module.
    // Flush surface: a compact LN-style session band (one line: eyebrow, the single <h1>, status,
    // record navigation, actions; description and meta on an optional xs second line). The card
    // branch keeps today's classes. Breadcrumbs are hidden only inside the workspace shell, where
    // the session tab already names the page.
    $isSessionBand = \App\Support\Ui\Surface::flush();
    $hasMenu = isset($menu) && trim((string) $menu) !== '';
    $resolvedMenuLabel = is_string($menuLabel) && trim($menuLabel) !== ''
        ? trim($menuLabel)
        : __('table.toolbar.commands');
    $showBreadcrumbs = ($breadcrumbs || isset($breadcrumbSlot)) && ! ($isSessionBand && ($isWorkspaceEmbed ?? false));
    $rootClass = $isSessionBand
        ? 'ui-page-header ui-session-band ui-flush-edge tw:flex tw:flex-col tw:gap-x-3 tw:gap-y-1.5 tw:shell:flex-row tw:shell:items-center tw:shell:justify-between'
        : 'ui-page-header tw:flex tw:flex-col tw:gap-3 tw:shell:flex-row tw:shell:items-start tw:shell:justify-between';
    $headingClass = $isSessionBand
        ? 'tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface tw:text-balance'
        : 'tw:m-0 tw:text-xl tw:shell:text-2xl tw:font-bold tw:tracking-tight tw:text-on-surface';
    $titleRowClass = $isSessionBand
        ? 'tw:flex tw:flex-wrap tw:items-center tw:gap-x-2.5 tw:gap-y-1'
        : 'tw:flex tw:flex-wrap tw:items-center tw:gap-2.5';
    $descriptionClass = $isSessionBand
        ? 'tw:m-0 tw:mt-0.5 tw:max-w-3xl tw:text-ui-xs tw:text-on-surface-variant'
        : 'tw:m-0 tw:mt-1 tw:max-w-3xl tw:text-ui-sm tw:text-on-surface-variant';
    $metaClass = $isSessionBand
        ? 'tw:mt-1 tw:flex tw:flex-wrap tw:items-center tw:gap-2'
        : 'tw:mt-2.5 tw:flex tw:flex-wrap tw:items-center tw:gap-2';
    $actionsClass = $isSessionBand
        ? 'ui-session-band__actions tw:flex tw:shrink-0 tw:flex-wrap tw:items-center tw:gap-2'
        : 'tw:flex tw:shrink-0 tw:flex-wrap tw:items-center tw:gap-2 tw:shell:pt-0.5';
@endphp

@if($isSessionBand && $variant === 'toolbar')
    {{-- Infor LN record toolbar (detail pages): the same command bar as the grid (.ui-ag-commands):
         Record icons | Data | Navigate (First/Previous/Next/Last) | References ▾ Actions ▾ | process buttons.
         The detail view is read-only, so Save/Revert/New/Duplicate/Delete stay aria-disabled like an
         empty grid. The session tab names the record: title, status and description are sr-only in the shell. --}}
    @php
        $toolbarEmbedded = (bool) ($isWorkspaceEmbed ?? false);
        $firstUrl = is_array($recordNav) ? ($recordNav['first'] ?? null) : null;
        $lastUrl = is_array($recordNav) ? ($recordNav['last'] ?? null) : null;
        $hasReferences = isset($references) && trim((string) $references) !== '';
        $recordIcons = [
            ['save-x', 'save_exit', 'e'], ['save', 'save', 's'], ['undo-2', 'revert', 'z'],
            ['file-plus', 'new_record', 'c'], ['copy-plus', 'duplicate', 'd'], ['trash-2', 'delete', 'Del'],
        ];
        $navItems = [
            ['first', $firstUrl, 'chevron-first', __('table.toolbar.first_records')],
            ['prev', $prevUrl, 'chevron-left', __('navigation.record_nav.previous_hint')],
            ['next', $nextUrl, 'chevron-right', __('navigation.record_nav.next_hint')],
            ['last', $lastUrl, 'chevron-last', __('table.toolbar.last_records')],
        ];
    @endphp
    <header {{ $attributes->class(['ui-page-header ui-record-toolbar ui-flush-edge']) }} data-record-toolbar>
        <div @class(['ui-record-toolbar__title', 'tw:sr-only' => $toolbarEmbedded])>
            <h1 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $title }}</h1>
            @isset($status)<span class="tw:inline-flex tw:items-center">{{ $status }}</span>@endisset
            @if($description)<p class="tw:sr-only">{{ $description }}</p>@endif
        </div>
        <div class="ui-ag-commands ui-record-toolbar__bar" role="toolbar" aria-label="{{ __('table.toolbar.commands') }}">
            <div class="ui-ag-commands__group" data-command-group="record">
                @foreach($recordIcons as [$icon, $key, $hint])
                    <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.toolbar.'.$key) }}" aria-disabled="true" data-ui-tooltip="{{ __('table.toolbar.'.$key) }} ({{ $hint }})">
                        <x-ui.icon :name="$icon" size="sm" aria-hidden="true" />
                    </button>
                @endforeach
            </div>
            <div class="ui-ag-commands__group" data-command-group="data">
                <a href="{{ request()->fullUrl() }}" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.toolbar.refresh') }}" data-ui-tooltip="{{ __('table.toolbar.refresh') }}" data-record-refresh>
                    <x-ui.icon name="refresh-cw" size="sm" aria-hidden="true" />
                </a>
            </div>
            <nav class="ui-ag-commands__group ui-record-nav" aria-label="{{ __('navigation.record_nav.label') }}" data-command-group="navigate" data-record-nav-bar>
                @foreach($navItems as [$dir, $url, $icon, $label])
                    @if($dir === 'next' && $navPosition !== null && $navTotal > 0)
                        <span class="ui-record-nav__counter ui-tabular-nums" title="{{ $posLabel }}" aria-label="{{ $posLabel }}" data-record-nav-position="{{ $navPosition }}/{{ $navTotal }}"><span class="ui-record-nav__pos">{{ $navPosition }}</span><span class="ui-record-nav__sep" aria-hidden="true">/</span><span class="ui-record-nav__total">{{ $navTotal }}</span></span>
                    @endif
                    @if($url)
                        <a href="{{ $url }}" class="ui-ag-command ui-ag-command--icon ui-record-nav__btn ui-record-nav__btn--{{ $dir }} ui-motion ui-focus-ring" data-record-nav="{{ $dir }}" data-workspace-detail-switch="true" aria-label="{{ $label }}" data-ui-tooltip="{{ $label }}"><x-ui.icon :name="$icon" size="sm" aria-hidden="true" /></a>
                    @else
                        <button type="button" class="ui-ag-command ui-ag-command--icon ui-record-nav__btn ui-record-nav__btn--{{ $dir }}" aria-disabled="true" data-record-nav-disabled="{{ $dir }}" aria-label="{{ $label }}" data-ui-tooltip="{{ $label }}"><x-ui.icon :name="$icon" size="sm" aria-hidden="true" /></button>
                    @endif
                @endforeach
            </nav>
            @if($hasReferences || $hasMenu)
                <div class="ui-ag-commands__group" data-command-group="menus">
                    @if($hasReferences)
                        <x-ui.grid-command-menu :id="($menuId ?: 'record').'-references'" :label="__('table.toolbar.references')">{{ $references }}</x-ui.grid-command-menu>
                    @endif
                    @if($hasMenu)
                        <div class="tw:inline-flex" data-page-header-menu>
                            <x-ui.grid-command-menu :id="$menuId" :label="$resolvedMenuLabel">{{ $menu }}</x-ui.grid-command-menu>
                        </div>
                    @endif
                </div>
            @endif
            @isset($actions)
                <div class="ui-ag-commands__group ui-record-toolbar__process" data-command-group="process">{{ $actions }}</div>
            @endisset
        </div>
    </header>
@else
<header {{ $attributes->class([$rootClass]) }}>
    <div class="tw:min-w-0 tw:flex-1">
        @if($showBreadcrumbs)
            <div class="{{ $isSessionBand ? 'tw:mb-1' : 'tw:mb-2' }}">
                @if(isset($breadcrumbSlot))
                    {{ $breadcrumbSlot }}
                @elseif(is_array($breadcrumbs))
                    <x-ui.breadcrumb :items="$breadcrumbs" />
                @endif
            </div>
        @endif

        @if($eyebrow && ! $isSessionBand)
            <p class="tw:m-0 tw:mb-1 tw:text-ui-sm tw:text-on-surface-variant">{{ $eyebrow }}</p>
        @endif

        <div class="{{ $titleRowClass }}">
            @if($eyebrow && $isSessionBand)
                <span class="ui-session-band__eyebrow tw:text-ui-sm tw:text-on-surface-variant">{{ $eyebrow }}</span>
            @endif
            <h1 class="{{ $headingClass }}">{{ $title }}</h1>
            @isset($status)
                <div class="tw:inline-flex tw:items-center">{{ $status }}</div>
            @endisset
        </div>

        @if($description)
            <p class="{{ $descriptionClass }}">{{ $description }}</p>
        @endif

        @isset($meta)
            <div class="{{ $metaClass }}">{{ $meta }}</div>
        @endisset
    </div>

    @if($hasRecordNav || isset($actions) || $hasMenu)
        <div class="{{ $actionsClass }}">
            @if($hasRecordNav)
                <nav aria-label="{{ __('navigation.record_nav.label') }}" class="ui-record-nav" data-record-nav-bar>
                    @if($prevUrl)
                        <a
                            href="{{ $prevUrl }}"
                            class="ui-record-nav__btn ui-record-nav__btn--prev ui-focus-ring"
                            data-record-nav="prev"
                            data-workspace-detail-switch="true"
                            title="{{ __('navigation.record_nav.previous_hint') }}"
                            aria-label="{{ __('navigation.record_nav.previous_hint') }}"
                        >
                            <x-ui.icon name="chevron-left" size="xs" aria-hidden="true" />
                            <span class="ui-record-nav__label">{{ __('navigation.record_nav.previous') }}</span>
                        </a>
                    @else
                        <button
                            type="button"
                            class="ui-record-nav__btn ui-record-nav__btn--prev"
                            disabled
                            data-record-nav-disabled="prev"
                            title="{{ __('navigation.record_nav.previous') }}"
                            aria-label="{{ __('navigation.record_nav.previous') }}"
                        >
                            <x-ui.icon name="chevron-left" size="xs" aria-hidden="true" />
                            <span class="ui-record-nav__label">{{ __('navigation.record_nav.previous') }}</span>
                        </button>
                    @endif

                    @if($navPosition !== null && $navTotal > 0)
                        <span
                            class="ui-record-nav__counter ui-tabular-nums"
                            title="{{ $posLabel }}"
                            aria-label="{{ $posLabel }}"
                            data-record-nav-position="{{ $navPosition }}/{{ $navTotal }}"
                        >
                            <span class="ui-record-nav__pos">{{ $navPosition }}</span><span class="ui-record-nav__sep" aria-hidden="true">/</span><span class="ui-record-nav__total">{{ $navTotal }}</span>
                        </span>
                    @endif

                    @if($nextUrl)
                        <a
                            href="{{ $nextUrl }}"
                            class="ui-record-nav__btn ui-record-nav__btn--next ui-focus-ring"
                            data-record-nav="next"
                            data-workspace-detail-switch="true"
                            title="{{ __('navigation.record_nav.next_hint') }}"
                            aria-label="{{ __('navigation.record_nav.next_hint') }}"
                        >
                            <span class="ui-record-nav__label">{{ __('navigation.record_nav.next') }}</span>
                            <x-ui.icon name="chevron-right" size="xs" aria-hidden="true" />
                        </a>
                    @else
                        <button
                            type="button"
                            class="ui-record-nav__btn ui-record-nav__btn--next"
                            disabled
                            data-record-nav-disabled="next"
                            title="{{ __('navigation.record_nav.next') }}"
                            aria-label="{{ __('navigation.record_nav.next') }}"
                        >
                            <span class="ui-record-nav__label">{{ __('navigation.record_nav.next') }}</span>
                            <x-ui.icon name="chevron-right" size="xs" aria-hidden="true" />
                        </button>
                    @endif
                </nav>
            @endif

            @isset($actions){{ $actions }}@endisset

            @if($hasMenu)
                <div class="ui-session-band__menu" data-page-header-menu>
                    <x-ui.grid-command-menu
                        :id="$menuId"
                        :label="$resolvedMenuLabel"
                        align="end"
                        class="ui-session-band__menu-trigger"
                    >{{ $menu }}</x-ui.grid-command-menu>
                </div>
            @endif
        </div>
    @endif
</header>
@endif
