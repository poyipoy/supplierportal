@php
    $sidebarRole = auth()->check() ? auth()->user()->role : 'guest';
    $sidebarScope = auth()->check() ? (\App\Support\PortalContext::current() ?? 'default') : 'default';
    $sidebarChatCount = (int) ($initChatCount ?? 0);
@endphp
<aside
    class="sidebar"
    id="sidebar"
    data-sidebar-account="{{ auth()->id() ?? 'guest' }}"
    data-sidebar-role="{{ $sidebarRole }}"
    data-sidebar-scope="{{ $sidebarScope }}"
    data-sidebar-actions-label="{{ __('navigation.sidebar_tree.menu_item_actions') }}"
    data-sidebar-pending-template="{{ __('navigation.sidebar_tree.has_notifications') }}"
    x-bind:class="{ 'collapsed': desktopCollapsed, 'show': mobileOpen }"
    x-bind:data-state="viewportIsDesktop ? (desktopCollapsed ? 'collapsed' : 'expanded') : (mobileOpen ? 'open' : 'closed')"
    x-bind:aria-hidden="viewportIsDesktop ? 'false' : (!mobileOpen).toString()"
    x-bind:inert="!viewportIsDesktop && !mobileOpen"
    x-bind:role="(!viewportIsDesktop && mobileOpen) ? 'dialog' : null"
    x-bind:aria-modal="(!viewportIsDesktop && mobileOpen) ? 'true' : null"
    x-on:click="if (!viewportIsDesktop && $event.target.closest('a[href]')) closeMobileSidebar(false)"
    aria-label="{{ __('navigation.primary') }}"
>
    {{-- Mobile Drawer Context Header --}}
    @auth
        <div class="sidebar-mobile-header tw:lg:hidden tw:flex tw:items-center tw:justify-between tw:px-3 tw:py-2.5 tw:border-b tw:border-outline-variant tw:bg-surface-low">
            <div class="tw:flex tw:items-center tw:gap-2 tw:min-w-0">
                <x-ui.avatar :name="auth()->user()->name" :src="auth()->user()->avatarUrlForSelf()" size="xs" class="sidebar-mobile-avatar" data-ui-self-avatar />
                <div class="tw:min-w-0">
                    <span class="sidebar-mobile-user-name tw:block tw:truncate tw:text-ui-xs tw:font-bold tw:text-on-surface">{{ auth()->user()->name }}</span>
                    <span class="role-badge role-badge-{{ auth()->user()->role }} tw:text-ui-xs tw:mt-0.5">
                        {{ __('navigation.roles.'.auth()->user()->role) }}
                    </span>
                </div>
            </div>
            {{-- Language switcher inside mobile drawer --}}
            <form action="{{ route('locale.switch') }}" method="POST" data-locale-switcher data-managed-submit data-track-unsaved="false" class="lang-toggle-track tw:inline-flex tw:items-center tw:gap-0.5 tw:p-0.5 tw:rounded-ui-sm tw:bg-surface tw:border tw:border-outline tw:m-0" role="group" aria-label="{{ __('customization.language.label') }}">
                @csrf
                <input type="hidden" name="return_to" value="{{ request()->getRequestUri() }}">
                <button
                    type="submit"
                    name="locale"
                    value="id"
                    data-locale-option="id"
                    class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0.5 tw:min-h-6 tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'id' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold' }}"
                    aria-pressed="{{ app()->getLocale() === 'id' ? 'true' : 'false' }}"
                    aria-disabled="{{ app()->getLocale() === 'id' ? 'true' : 'false' }}"
                >
                    <span class="tw:tracking-wider">ID</span>
                    <span class="tw:sr-only"> (Bahasa Indonesia)</span>
                </button>
                <button
                    type="submit"
                    name="locale"
                    value="en"
                    data-locale-option="en"
                    class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0.5 tw:min-h-6 tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'en' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold' }}"
                    aria-pressed="{{ app()->getLocale() === 'en' ? 'true' : 'false' }}"
                    aria-disabled="{{ app()->getLocale() === 'en' ? 'true' : 'false' }}"
                >
                    <span class="tw:tracking-wider">EN</span>
                    <span class="tw:sr-only"> (English)</span>
                </button>
            </form>
        </div>
    @endauth

    <div class="sidebar-brand">
        @php
            $brandDashboardHref = str_contains((string) $dashboardUrl, '/supplier-context')
                ? $dashboardUrl
                : \App\Support\PageRegistry::url('dashboard', $dashboardUrl);
        @endphp
        <a href="{{ $brandDashboardHref }}" class="sidebar-brand-link" aria-label="{{ __('navigation.portal_dashboard') }}">
            <img src="{{ asset('assets/images/logo-adasi.png') }}" alt="" width="320" height="297" loading="eager" class="sidebar-brand-logo" draggable="false">
            <span class="brand-text sidebar-type-text" style="--sidebar-type-steps: 15;">
                <strong>ADASI</strong>
                <small>{{ __('common.review.supplier_portal') }}</small>
            </span>
        </a>
    </div>

    <search class="sidebar-control" aria-label="{{ __('navigation.search_menu_label') }}">
        <div class="sidebar-search">
            <button
                type="button"
                class="sidebar-search__icon-btn ui-focus-ring"
                x-on:click="activateSidebarSearch()"
                aria-label="{{ __('navigation.search_menu_label') }}"
                title="{{ __('navigation.search_menu_label') }}"
                data-sidebar-search-trigger
                data-sidebar-tooltip
                data-ui-tooltip="{{ __('navigation.search_menu_label') }}"
            >
                <x-ui.icon name="search" size="sm" />
            </button>
            <label for="sidebarMenuSearch" class="tw:sr-only">{{ __('navigation.search_menu_label') }}</label>
            <input
                type="search"
                id="sidebarMenuSearch"
                class="sidebar-search__input"
                placeholder="{{ __('navigation.search_menu') }}"
                autocomplete="off"
                x-model="menuSearchQuery"
                x-on:input="filterSidebarMenu()"
                x-on:keydown.escape="clearMenuSearch($event)"
                x-bind:tabindex="(viewportIsDesktop && desktopCollapsed) ? '-1' : '0'"
                data-sidebar-search-input
            />
            <button
                type="button"
                class="sidebar-search__clear ui-focus-ring"
                x-show="menuSearchQuery.trim().length > 0"
                x-cloak
                x-on:click="clearMenuSearch()"
                aria-label="{{ __('navigation.clear_menu_search') }}"
                title="{{ __('navigation.clear_menu_search') }}"
                data-sidebar-search-clear
            >
                <x-ui.icon name="x" size="xs" />
            </button>
        </div>
    </search>

    @if(\App\Support\PortalContext::isDualScope())
        @php
            $currentScope = \App\Support\PortalContext::current();
            $currentLabel = \App\Support\PortalContext::label($currentScope);
            $currentIcon = $currentScope === 'local' ? 'receipt-text' : 'globe';
            $typingSteps = max(6, min(24, mb_strlen((string) ($currentLabel ?: __('navigation.portal')))));
        @endphp
        <div class="sidebar-portal-switcher dropdown">
            <button
                class="sidebar-portal-switcher-btn dropdown-toggle ui-focus-ring"
                type="button"
                id="portalContextSwitcherDropdown"
                data-ui-dropdown-trigger
                popovertarget="sidebarPortalSwitcherPopover"
                aria-controls="sidebarPortalSwitcherPopover"
                aria-haspopup="menu"
                aria-expanded="false"
                data-sidebar-tooltip
                data-ui-tooltip="{{ $currentLabel ?: __('navigation.switch_portal') }}"
                title="{{ $currentLabel ?: __('navigation.switch_portal') }}"
                aria-label="{{ __('navigation.current_portal', ['portal' => $currentLabel ?: __('navigation.portal')]) }}"
            >
                <span class="sidebar-portal-switcher-icon" aria-hidden="true">
                    <span class="sidebar-portal-switcher-icon-badge tw:w-6 tw:h-6 tw:rounded-sm tw:bg-primary/10 tw:text-primary tw:flex tw:items-center tw:justify-center tw:shrink-0">
                        <x-ui.icon :name="$currentIcon" size="sm" />
                    </span>
                </span>
                <span class="sidebar-portal-switcher-label sidebar-type-text" style="--sidebar-type-steps: {{ $typingSteps }};">{{ $currentLabel ?: __('navigation.portal') }}</span>
                <span class="sidebar-portal-switcher-chevron" aria-hidden="true">
                    <x-ui.icon name="chevron-down" size="xs" />
                </span>
            </button>
            <div id="sidebarPortalSwitcherPopover" popover="auto" data-ui-dropdown-menu class="dropdown-menu dropdown-menu-start tw:shadow-xl tw:border tw:border-outline-variant tw:rounded-xl tw:p-1.5 tw:min-w-[min(270px,calc(100vw-1rem))] tw:max-w-[calc(100vw-1rem)] tw:bg-surface" aria-labelledby="portalContextSwitcherDropdown">
                <div class="tw:px-2.5 tw:pt-1.5 tw:pb-2 tw:flex tw:items-center tw:justify-between">
                    <span class="tw:text-ui-xs tw:font-bold tw:text-on-surface-variant tw:uppercase tw:tracking-wider">{{ __('navigation.choose_portal') }}</span>
                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('navigation.dual_scope') }}</span>
                </div>
                <div class="tw:space-y-1">
                    {{-- Local Supplier Option --}}
                    <form method="POST" action="{{ route('supplier-context.store') }}" class="tw:m-0">
                        @csrf
                        <input type="hidden" name="context" value="local">
                        <button
                            type="submit"
                            class="dropdown-item tw:w-full tw:flex tw:items-center tw:justify-between tw:gap-3 tw:p-2.5 tw:rounded-lg tw:transition-colors tw:text-start {{ $currentScope === 'local' ? 'tw:bg-primary/10 tw:border tw:border-primary/20' : 'tw:bg-transparent tw:hover:bg-surface-container tw:border tw:border-transparent' }}"
                        >
                            <div class="tw:flex tw:items-center tw:gap-3">
                                <span class="tw:w-8 tw:h-8 tw:rounded-lg tw:flex tw:items-center tw:justify-center tw:shrink-0 {{ $currentScope === 'local' ? 'tw:bg-primary tw:text-on-primary tw:shadow-xs' : 'tw:bg-surface-container-high tw:text-on-surface-variant' }}">
                                    <x-ui.icon name="receipt-text" size="sm" />
                                </span>
                                <div class="tw:flex tw:flex-col">
                                    <span class="tw:font-semibold tw:text-ui-sm {{ $currentScope === 'local' ? 'tw:text-primary' : 'tw:text-on-surface' }}">{{ __('navigation.local_supplier') }}</span>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('navigation.local_summary') }}</span>
                                </div>
                            </div>
                            @if($currentScope === 'local')
                                <span class="tw:w-5 tw:h-5 tw:rounded-full tw:bg-primary tw:text-on-primary tw:flex tw:items-center tw:justify-center tw:shrink-0 tw:shadow-ui-1">
                                    <x-ui.icon name="check" size="xs" />
                                </span>
                            @endif
                        </button>
                    </form>

                    {{-- Material Procurement Option --}}
                    <form method="POST" action="{{ route('supplier-context.store') }}" class="tw:m-0">
                        @csrf
                        <input type="hidden" name="context" value="import">
                        <button
                            type="submit"
                            class="dropdown-item tw:w-full tw:flex tw:items-center tw:justify-between tw:gap-3 tw:p-2.5 tw:rounded-lg tw:transition-colors tw:text-start {{ $currentScope === 'import' ? 'tw:bg-primary/10 tw:border tw:border-primary/20' : 'tw:bg-transparent tw:hover:bg-surface-container tw:border tw:border-transparent' }}"
                        >
                            <div class="tw:flex tw:items-center tw:gap-3">
                                <span class="tw:w-8 tw:h-8 tw:rounded-lg tw:flex tw:items-center tw:justify-center tw:shrink-0 {{ $currentScope === 'import' ? 'tw:bg-primary tw:text-on-primary tw:shadow-xs' : 'tw:bg-surface-container-high tw:text-on-surface-variant' }}">
                                    <x-ui.icon name="globe" size="sm" />
                                </span>
                                <div class="tw:flex tw:flex-col">
                                    <span class="tw:font-semibold tw:text-ui-sm {{ $currentScope === 'import' ? 'tw:text-primary' : 'tw:text-on-surface' }}">{{ __('navigation.material_procurement') }}</span>
                                    <span class="tw:text-ui-xs tw:text-on-surface-variant">{{ __('navigation.import_summary') }}</span>
                                </div>
                            </div>
                            @if($currentScope === 'import')
                                <span class="tw:w-5 tw:h-5 tw:rounded-full tw:bg-primary tw:text-on-primary tw:flex tw:items-center tw:justify-center tw:shrink-0 tw:shadow-ui-1">
                                    <x-ui.icon name="check" size="xs" />
                                </span>
                            @endif
                        </button>
                    </form>
                </div>
            </div>
        </div>
    @endif

    <nav class="sidebar-menu" aria-label="{{ __('navigation.role_navigation', ['role' => __('navigation.roles.'.auth()->user()->role)]) }}">
        @php $role = auth()->user()->role; @endphp

        <ul class="sidebar-tree" role="list" data-sidebar-tree>
            @if(!empty($quickAccessItems))
                @php
                    $quickAccessHasActive = collect($quickAccessItems)->contains(fn ($item) => !empty($item['active']));
                @endphp
                <x-ui.sidebar-group
                    id="quick-access"
                    :label="__('navigation.quick_access')"
                    icon="zap"
                    :level="1"
                    :expanded="true"
                    :has-active="$quickAccessHasActive"
                >
                    @foreach($quickAccessItems as $quickAccessItem)
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item
                                :href="$quickAccessItem['url']"
                                :icon="$quickAccessItem['icon']"
                                :active="$quickAccessItem['active']"
                                :label="$quickAccessItem['label']"
                                :level="2"
                                data-quick-access
                            >{{ $quickAccessItem['label'] }}</x-ui.sidebar-item>
                        </li>
                    @endforeach
                </x-ui.sidebar-group>
            @endif

            @if($role === 'supplier' && \App\Support\PortalContext::current() === null)
                <li class="sidebar-tree__item">
                    <div class="sidebar-heading"><span class="sidebar-heading-label sidebar-type-text" style="--sidebar-type-steps: 6;">{{ __('navigation.portal') }}</span></div>
                    <div class="sidebar-empty-scope-notice tw:px-3 tw:py-3 tw:text-ui-xs tw:text-on-surface-variant tw:flex tw:flex-col tw:items-center tw:text-center tw:gap-2">
                        <x-ui.icon name="info" size="sm" class="tw:text-on-surface-variant tw:shrink-0" />
                        <span>{{ __('navigation.choose_first') }}</span>
                    </div>
                </li>
            @else
                @if(!empty($sidebarFlatHeading) && !empty($sidebarNodes))
                    <li class="sidebar-tree__item" data-sidebar-flat-heading>
                        <div class="sidebar-heading"><span class="sidebar-heading-label sidebar-type-text" style="--sidebar-type-steps: {{ max(6, min(24, mb_strlen($sidebarFlatHeading))) }};">{{ $sidebarFlatHeading }}</span></div>
                    </li>
                @endif

                @foreach(($sidebarNodes ?? []) as $sidebarNode)
                    @include('partials._sidebar_node', [
                        'node' => $sidebarNode,
                        'level' => 1,
                        'sidebarChatCount' => $sidebarChatCount,
                        'supplierAuditPending' => $supplierAuditPending ?? null,
                        'supplierAuditInvoiceBlock' => $supplierAuditInvoiceBlock ?? null,
                        'deptHeadPendingCount' => $deptHeadPendingCount ?? 0,
                        'gaApprovalPendingCount' => $gaApprovalPendingCount ?? 0,
                    ])
                @endforeach
            @endif
        </ul>

        <div
            class="sidebar-search-empty"
            x-show="menuSearchQuery.trim().length > 0 && menuSearchMatchCount === 0"
            x-cloak
            data-sidebar-search-empty
        >
            <p class="sidebar-search-empty__text">{{ __('navigation.no_menu_match') }}</p>
            <button
                type="button"
                class="sidebar-search-empty__reset ui-focus-ring"
                x-on:click="clearMenuSearch()"
            >
                {{ __('navigation.clear_menu_search') }}
            </button>
        </div>
        <span
            class="tw:sr-only"
            role="status"
            aria-live="polite"
            aria-atomic="true"
            x-text="menuSearchStatusText"
            data-sidebar-search-live
            data-results-template="{{ __('navigation.menu_search_results') }}"
            data-empty-text="{{ __('navigation.no_menu_match') }}"
        ></span>
        <span
            class="tw:sr-only"
            role="status"
            aria-live="polite"
            aria-atomic="true"
            data-sidebar-resize-live
            data-value-template="{{ __('navigation.sidebar_width_value') }}"
            data-announcement-template="{{ __('navigation.sidebar_width_announced') }}"
            data-reset-text="{{ __('navigation.sidebar_width_reset') }}"
            data-collapsed-text="{{ __('navigation.sidebar_width_collapsed') }}"
        ></span>
    </nav>

    <div
        id="sidebarRailFlyoutHost"
        class="sidebar-flyout-host"
        popover="manual"
        hidden
        data-sidebar-flyout-host
        data-submenu-label="{{ __('navigation.sidebar_tree.submenu_label') }}"
    ></div>
    <template data-sidebar-flyout-arrow>
        <x-ui.icon name="chevron-right" size="xs" />
    </template>
</aside>

<x-ui.splitter
    class="sidebar-splitter"
    controls="sidebar"
    :min="64"
    :max="3840"
    :value="256"
    :valuetext="__('navigation.sidebar_width_value', ['width' => 256])"
    :label="__('navigation.resize_sidebar')"
    data-sidebar-splitter
    x-bind:hidden="!viewportIsDesktop"
    x-bind:aria-disabled="!viewportIsDesktop ? 'true' : 'false'"
    x-bind:tabindex="viewportIsDesktop ? '0' : '-1'"
/>
