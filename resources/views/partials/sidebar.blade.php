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
    x-on:click="if (!viewportIsDesktop && $event.target.closest('a[href]')) closeMobileSidebar(false)"
    aria-label="{{ __('navigation.primary') }}"
>
    {{-- Mobile Drawer Context Header --}}
    @auth
        <div class="sidebar-mobile-header tw:lg:hidden tw:flex tw:items-center tw:justify-between tw:px-3 tw:py-2.5 tw:border-b tw:border-outline-variant tw:bg-surface-low">
            <div class="tw:flex tw:items-center tw:gap-2 tw:min-w-0">
                <x-ui.avatar :name="auth()->user()->name" size="xs" class="sidebar-mobile-avatar" />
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

    <div class="sidebar-control" role="search" aria-label="{{ __('navigation.search_menu_label') }}">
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
    </div>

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

            @if($role === 'supplier')
                @php $activePortalScope = \App\Support\PortalContext::current(); @endphp
                @if($activePortalScope === \App\Support\PortalContext::SCOPE_LOCAL)
                    @php
                        $supLocInvActive = request()->routeIs('local-supplier.invoices.*');
                        $supLocInfoActive = request()->routeIs('local-supplier.purchase-orders.*', 'local-supplier.vendor-profile.*', 'local-supplier.supplier-audits.*');
                        $supAuditCount = ($supplierAuditPending ?? null) ? 1 : 0;
                        $supAuditTone = ($supplierAuditPending ?? null) && $supplierAuditPending->isLate() ? 'error' : 'primary';
                    @endphp
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('local-supplier.dashboard')" icon="gauge" :active="request()->routeIs('local-supplier.dashboard')" :label="__('navigation.dashboard')" :level="1">{{ __('navigation.dashboard') }}</x-ui.sidebar-item>
                    </li>

                    <x-ui.sidebar-group
                        id="supplier-local-invoice"
                        :label="__('navigation.local_invoice')"
                        icon="receipt-text"
                        :level="1"
                        :expanded="$supLocInvActive"
                        :has-active="$supLocInvActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('local-supplier.invoices.create')" icon="file-plus" :active="request()->routeIs('local-supplier.invoices.create')" :label="__('navigation.submit_invoice')" :disabled="(bool) ($supplierAuditInvoiceBlock ?? null)" :disabled-hint="__('supplier_audit.invoice_block.short')" :level="2">{{ __('navigation.submit_invoice') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('local-supplier.invoices.index')" icon="receipt" :active="request()->routeIs('local-supplier.invoices.index', 'local-supplier.invoices.show', 'local-supplier.invoices.revision')" :label="__('navigation.invoice_register')" :level="2">{{ __('navigation.invoice_register') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <x-ui.sidebar-group
                        id="supplier-local-info"
                        :label="__('navigation.supplier_information')"
                        icon="building-2"
                        :level="1"
                        :expanded="$supLocInfoActive"
                        :has-active="$supLocInfoActive"
                        :badge-count="$supAuditCount"
                        :badge-tone="$supAuditTone"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('local-supplier.purchase-orders.index')" icon="package-check" :active="request()->routeIs('local-supplier.purchase-orders.*')" :label="__('navigation.purchase_orders')" :level="2">{{ __('navigation.purchase_orders') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('local-supplier.vendor-profile.show')" icon="building-2" :active="request()->routeIs('local-supplier.vendor-profile.*')" :label="__('navigation.vendor_profile')" :level="2">{{ __('navigation.vendor_profile') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('local-supplier.supplier-audits.index')" icon="clipboard-check" :active="request()->routeIs('local-supplier.supplier-audits.*')" :label="($supplierAuditPending ?? null) ? __('navigation.supplier_audit').': '.__('supplier_audit.badge.pending') : __('navigation.supplier_audit')" :level="2">
                                {{ __('navigation.supplier_audit') }}
                                @if($supplierAuditPending ?? null)
                                    <x-slot:trailing>
                                        <span class="chat-badge tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:px-1.5 tw:text-ui-xs tw:font-semibold {{ $supplierAuditPending->isLate() ? 'tw:bg-error tw:text-error-foreground' : 'tw:bg-primary tw:text-primary-foreground' }}" data-supplier-audit-badge aria-hidden="true">1</span>
                                    </x-slot:trailing>
                                @endif
                            </x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('local-supplier.information')" icon="info" :active="request()->routeIs('local-supplier.information')" :label="__('navigation.adasi_information')" :level="1">{{ __('navigation.announcements') }}</x-ui.sidebar-item>
                    </li>
                @elseif($activePortalScope === \App\Support\PortalContext::SCOPE_IMPORT)
                    @php
                        $supImpOverviewActive = request()->routeIs('supplier.dashboard', 'supplier.outstanding-materials.*');
                        $supImpQuotesActive = request()->routeIs('supplier.quotations.*', 'supplier.requests.*', 'supplier.price-history.*');
                        $supImpOrdersActive = request()->routeIs('supplier.purchase-orders.*', 'supplier.shipments.*', 'supplier.claims.*');
                        $supImpBizActive = $supImpQuotesActive || $supImpOrdersActive || request()->routeIs('supplier.conversations.*', 'exports.*');
                        $supImpInfoActive = request()->routeIs('supplier.announcements.*', 'supplier.company-profile.*');
                    @endphp
                    <x-ui.sidebar-group
                        id="supplier-import-overview"
                        :label="__('navigation.overview')"
                        icon="layout-dashboard"
                        :level="1"
                        :expanded="$supImpOverviewActive"
                        :has-active="$supImpOverviewActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.dashboard')" icon="gauge" :active="request()->routeIs('supplier.dashboard')" :label="__('navigation.dashboard')" :level="2">{{ __('navigation.dashboard') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.outstanding-materials.index')" icon="package-search" :active="request()->routeIs('supplier.outstanding-materials.*')" :label="__('navigation.outstanding_materials')" :level="2">{{ __('navigation.outstanding_materials') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <x-ui.sidebar-group
                        id="supplier-import-business"
                        :label="__('navigation.business')"
                        icon="briefcase"
                        :level="1"
                        :expanded="$supImpBizActive"
                        :has-active="$supImpBizActive"
                        :badge-count="$sidebarChatCount"
                        badge-tone="error"
                    >
                        <x-ui.sidebar-group
                            id="supplier-import-quotations"
                            :label="__('navigation.sidebar_tree.quotations_requests')"
                            :level="2"
                            :expanded="$supImpQuotesActive"
                            :has-active="$supImpQuotesActive"
                        >
                            <li class="sidebar-tree__item">
                                <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.quotations.index')" icon="calendar-days" :active="request()->routeIs('supplier.quotations.*')" :label="__('navigation.quotation_period')" :level="3">{{ __('navigation.quotation_period') }}</x-ui.sidebar-item>
                            </li>
                            <li class="sidebar-tree__item">
                                <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.requests.index')" icon="clipboard-list" :active="request()->routeIs('supplier.requests.*')" :label="__('navigation.purchasing_requests')" :level="3">{{ __('navigation.purchasing_requests') }}</x-ui.sidebar-item>
                            </li>
                            <li class="sidebar-tree__item">
                                <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.price-history.index')" icon="trending-up" :active="request()->routeIs('supplier.price-history.*')" :label="__('navigation.price_history')" :level="3">{{ __('navigation.price_history') }}</x-ui.sidebar-item>
                            </li>
                        </x-ui.sidebar-group>

                        <x-ui.sidebar-group
                            id="supplier-import-orders"
                            :label="__('navigation.sidebar_tree.orders_fulfillment')"
                            :level="2"
                            :expanded="$supImpOrdersActive"
                            :has-active="$supImpOrdersActive"
                        >
                            <li class="sidebar-tree__item">
                                <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.purchase-orders.index')" icon="receipt" :active="request()->routeIs('supplier.purchase-orders.*')" :label="__('navigation.purchase_order')" :level="3">{{ __('navigation.purchase_order') }}</x-ui.sidebar-item>
                            </li>
                            <li class="sidebar-tree__item">
                                <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.shipments.index')" icon="truck" :active="request()->routeIs('supplier.shipments.*')" :label="__('navigation.shipments_deliveries')" :level="3">{{ __('navigation.shipments_deliveries_short') }}</x-ui.sidebar-item>
                            </li>
                            <li class="sidebar-tree__item">
                                <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.claims.index')" icon="shield-alert" :active="request()->routeIs('supplier.claims.*')" :label="__('navigation.material_claim')" :level="3">{{ __('navigation.material_claim') }}</x-ui.sidebar-item>
                            </li>
                        </x-ui.sidebar-group>

                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.conversations.index')" icon="message-circle-more" :active="request()->routeIs('supplier.conversations.*')" :label="__('navigation.chat_title')" :level="2">
                                {{ __('common.chat.title') }}
                                <x-slot:trailing>
                                    <span class="chat-badge tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:bg-error tw:px-1.5 tw:text-ui-xs tw:font-semibold tw:text-error-foreground {{ $sidebarChatCount > 0 ? '' : 'tw:hidden' }}" aria-label="{{ __('navigation.unread_chats', ['count' => $sidebarChatCount]) }}" data-locale-ignore>{{ $sidebarChatCount }}</span>
                                </x-slot:trailing>
                            </x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('exports.index')" icon="file-spreadsheet" :active="request()->routeIs('exports.*')" :label="__('navigation.export_history')" :level="2">{{ __('navigation.export_history') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <x-ui.sidebar-group
                        id="supplier-import-info"
                        :label="__('common.information')"
                        icon="info"
                        :level="1"
                        :expanded="$supImpInfoActive"
                        :has-active="$supImpInfoActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.announcements.index')" icon="info" :active="request()->routeIs('supplier.announcements.*')" :label="__('navigation.adasi_information')" :level="2">{{ __('navigation.adasi_information') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier.company-profile.show')" icon="building-2" :active="request()->routeIs('supplier.company-profile.*')" :label="__('navigation.company_profile')" :level="2">{{ __('navigation.company_profile') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>
                @else
                    <li class="sidebar-tree__item">
                        <div class="sidebar-heading"><span class="sidebar-heading-label sidebar-type-text" style="--sidebar-type-steps: 6;">{{ __('navigation.portal') }}</span></div>
                        <div class="sidebar-empty-scope-notice tw:px-3 tw:py-3 tw:text-ui-xs tw:text-on-surface-variant tw:flex tw:flex-col tw:items-center tw:text-center tw:gap-2">
                            <x-ui.icon name="info" size="sm" class="tw:text-on-surface-variant tw:shrink-0" />
                            <span>{{ __('navigation.choose_first') }}</span>
                        </div>
                    </li>
                @endif
            @elseif($role === 'finance')
                @php
                    $finDrpActive = request()->routeIs('finance.drp.*', 'finance.payment-vouchers.*', 'finance.ga-claims.*', 'finance.overpayments.*');
                    $finApActive = request()->routeIs('finance.invoices.*', 'supplier-registrations.*') || $finDrpActive;
                    $finMasterActive = request()->routeIs('finance.local-procurement.*', 'finance.master-invoices', 'finance.vendor-master.*', 'finance.employees.*', 'finance.departments.*');
                @endphp
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.dashboard')" icon="gauge" :active="request()->routeIs('finance.dashboard')" :label="__('navigation.dashboard')" :level="1">{{ __('navigation.dashboard') }}</x-ui.sidebar-item>
                </li>

                <x-ui.sidebar-group
                    id="finance-ap"
                    :label="__('navigation.finance')"
                    icon="wallet"
                    :level="1"
                    :expanded="$finApActive"
                    :has-active="$finApActive"
                >
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.invoices.index')" icon="receipt" :active="request()->routeIs('finance.invoices.*')" :label="__('navigation.invoice_register')" :level="2">{{ __('navigation.invoice_register') }}</x-ui.sidebar-item>
                    </li>

                    <x-ui.sidebar-group
                        id="finance-drp"
                        :label="__('navigation.sidebar_tree.drp_payments')"
                        :level="2"
                        :expanded="$finDrpActive"
                        :has-active="$finDrpActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.drp.supplier')" icon="wallet" :active="request()->routeIs('finance.drp.supplier', 'finance.drp.show')" :label="__('navigation.drp_supplier')" :level="3">{{ __('navigation.drp_supplier') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.drp.ga')" icon="credit-card" :active="request()->routeIs('finance.drp.ga')" :label="__('navigation.drp_ga')" :level="3">{{ __('navigation.drp_ga') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.drp.paid.index')" icon="badge-check" :active="request()->routeIs('finance.drp.paid.*')" :label="__('navigation.drp_paid')" :level="3">{{ __('navigation.drp_paid') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.payment-vouchers.index')" icon="receipt" :active="request()->routeIs('finance.payment-vouchers.*', 'finance.ga-claims.*')" :label="__('navigation.payment_vouchers')" :level="3">{{ __('navigation.payment_vouchers') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.overpayments.index')" icon="circle-dollar-sign" :active="request()->routeIs('finance.overpayments.*')" :label="__('navigation.supplier_overpayment')" :level="3">{{ __('navigation.supplier_overpayment') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier-registrations.index')" icon="user-plus" :active="request()->routeIs('supplier-registrations.*')" :label="__('navigation.supplier_registrations')" :level="2">{{ __('navigation.supplier_registrations') }}</x-ui.sidebar-item>
                    </li>
                </x-ui.sidebar-group>

                <x-ui.sidebar-group
                    id="finance-master"
                    :label="__('navigation.master_data')"
                    icon="database"
                    :level="1"
                    :expanded="$finMasterActive"
                    :has-active="$finMasterActive"
                >
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.local-procurement.index')" icon="package-check" :active="request()->routeIs('finance.local-procurement.*')" :label="__('navigation.sidebar_tree.master_po_gr_label')" :level="2">{{ __('navigation.sidebar_tree.master_po_gr') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.master-invoices')" icon="database" :active="request()->routeIs('finance.master-invoices')" :label="__('navigation.sidebar_tree.master_invoices')" :level="2">{{ __('navigation.sidebar_tree.master_invoices') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.vendor-master.index')" icon="building-2" :active="request()->routeIs('finance.vendor-master.*')" :label="__('navigation.sidebar_tree.master_vendor')" :level="2">{{ __('navigation.sidebar_tree.master_vendor') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.employees.index')" icon="users" :active="request()->routeIs('finance.employees.*')" :label="__('navigation.sidebar_tree.master_employees')" :level="2">{{ __('navigation.sidebar_tree.master_employees') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('finance.departments.index')" icon="network" :active="request()->routeIs('finance.departments.*')" :label="__('navigation.departments')" :level="2">{{ __('navigation.departments') }}</x-ui.sidebar-item>
                    </li>
                </x-ui.sidebar-group>

                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('exports.index')" icon="file-spreadsheet" :active="request()->routeIs('exports.*')" :label="__('navigation.export_history')" :level="1">{{ __('navigation.export_history') }}</x-ui.sidebar-item>
                </li>
            @elseif($role === 'ga')
                <li class="sidebar-tree__item" data-sidebar-flat-heading>
                    <div class="sidebar-heading"><span class="sidebar-heading-label sidebar-type-text" style="--sidebar-type-steps: 16;">{{ __('navigation.general_affairs') }}</span></div>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('ga.dashboard')" icon="gauge" :active="request()->routeIs('ga.dashboard')" :label="__('navigation.dashboard')" :level="1">{{ __('navigation.dashboard') }}</x-ui.sidebar-item>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('ga.employees.index')" icon="users" :active="request()->routeIs('ga.employees.*')" :label="__('navigation.employee_master')" :level="1">{{ __('navigation.employee_master') }}</x-ui.sidebar-item>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('ga.payment-vouchers.index')" icon="receipt" :active="request()->routeIs('ga.payment-vouchers.*')" :label="__('navigation.payment_vouchers')" :level="1">{{ __('navigation.payment_vouchers') }}</x-ui.sidebar-item>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('exports.index')" icon="file-spreadsheet" :active="request()->routeIs('exports.*')" :label="__('navigation.export_history')" :level="1">{{ __('navigation.export_history') }}</x-ui.sidebar-item>
                </li>
            @elseif(auth()->user()->isLocalOperator())
                @php
                    $acctActive = request()->routeIs('accounting.*', 'exports.*');
                @endphp
                <x-ui.sidebar-group
                    id="accounting-invoice-control"
                    :label="__('navigation.invoice_control')"
                    icon="receipt-text"
                    :level="1"
                    :expanded="true"
                    :has-active="$acctActive"
                >
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('accounting.dashboard')" icon="gauge" :active="request()->routeIs('accounting.dashboard')" :label="__('navigation.dashboard')" :level="2">{{ __('navigation.dashboard') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('accounting.invoices.index')" icon="receipt" :active="request()->routeIs('accounting.invoices.*')" :label="__('navigation.invoice_register')" :level="2">{{ __('navigation.invoice_register') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('accounting.physical-verification')" icon="clipboard-check" :active="request()->routeIs('accounting.physical-verification')" :label="__('navigation.physical_verification')" :level="2">{{ __('navigation.physical_verification') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('accounting.payment-schedule')" icon="calendar-days" :active="request()->routeIs('accounting.payment-schedule')" :label="__('navigation.payment_schedule')" :level="2">{{ __('navigation.payment_schedule') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('accounting.reports')" icon="file-chart-column" :active="request()->routeIs('accounting.reports*')" :label="__('navigation.reports')" :level="2">{{ __('navigation.reports') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('exports.index')" icon="file-spreadsheet" :active="request()->routeIs('exports.*')" :label="__('navigation.export_history')" :level="2">{{ __('navigation.export_history') }}</x-ui.sidebar-item>
                    </li>
                </x-ui.sidebar-group>
            @elseif($role === 'purchasing')
                @php
                    $purOverviewActive = request()->routeIs('purchasing.dashboard', 'purchasing.outstanding-materials.*');
                    $purSourcingActive = request()->routeIs('purchasing.periods.*', 'purchasing.requisitions.*', 'purchasing.quotations.*', 'purchasing.comparison.*');
                    $purLogisticsActive = request()->routeIs('purchasing.purchase-orders.*', 'purchasing.shipments.*');
                    $purOnboardingActive = request()->routeIs('supplier-registrations.*', 'purchasing.import-suppliers.*');
                    $purProcurementActive = $purSourcingActive || $purLogisticsActive || $purOnboardingActive;
                    $purLocalVendorsActive = request()->routeIs('purchasing.local-vendors.*', 'purchasing.supplier-audits.*', 'purchasing.local-procurement.*');
                    $purDrpActive = request()->routeIs('purchasing.drp.*', 'purchasing.payment-vouchers.*');
                    $purLocalActive = $purLocalVendorsActive || $purDrpActive;
                    $purMasterActive = request()->routeIs('purchasing.master-data.*');
                    $purCollabActive = request()->routeIs('purchasing.conversations.*', 'purchasing.claims.*');
                    $purReportActive = request()->routeIs('purchasing.reports.*', 'exports.*');
                @endphp
                <x-ui.sidebar-group
                    id="purchasing-overview"
                    :label="__('navigation.overview')"
                    icon="layout-dashboard"
                    :level="1"
                    :expanded="$purOverviewActive"
                    :has-active="$purOverviewActive"
                >
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.dashboard', \App\Support\PurchasingNavigation::listUrl('purchasing.dashboard'))" icon="gauge" :active="request()->routeIs('purchasing.dashboard')" :label="__('navigation.dashboard')" :level="2">{{ __('navigation.dashboard') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.outstanding-materials.index', \App\Support\PurchasingNavigation::listUrl('purchasing.outstanding-materials.index'))" icon="package-search" :active="request()->routeIs('purchasing.outstanding-materials.*')" :label="__('navigation.outstanding_materials')" :level="2">{{ __('navigation.outstanding_materials') }}</x-ui.sidebar-item>
                    </li>
                </x-ui.sidebar-group>

                <x-ui.sidebar-group
                    id="purchasing-procurement"
                    :label="__('navigation.procurement')"
                    icon="shopping-bag"
                    :level="1"
                    :expanded="$purProcurementActive"
                    :has-active="$purProcurementActive"
                >
                    <x-ui.sidebar-group
                        id="purchasing-sourcing"
                        :label="__('navigation.sidebar_tree.sourcing_bidding')"
                        :level="2"
                        :expanded="$purSourcingActive"
                        :has-active="$purSourcingActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.periods.index', \App\Support\PurchasingNavigation::listUrl('purchasing.periods.index'))" icon="calendar-days" :active="request()->routeIs('purchasing.periods.*')" :label="__('navigation.period_management')" :level="3">{{ __('navigation.period_management') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.requisitions.index', \App\Support\PurchasingNavigation::listUrl('purchasing.requisitions.index'))" icon="clipboard-list" :active="request()->routeIs('purchasing.requisitions.*')" :label="__('navigation.requisition')" :level="3">{{ __('navigation.requisition') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.quotations.index', \App\Support\PurchasingNavigation::listUrl('purchasing.quotations.index'))" icon="tags" :active="request()->routeIs('purchasing.quotations.*')" :label="__('navigation.quotation')" :level="3">{{ __('navigation.quotation') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.comparison.inter-supplier', \App\Support\PurchasingNavigation::listUrl('purchasing.comparison.inter-supplier'))" icon="chart-no-axes-combined" :active="request()->routeIs('purchasing.comparison.*')" :label="__('navigation.price_comparison')" :level="3">{{ __('navigation.price_comparison') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <x-ui.sidebar-group
                        id="purchasing-logistics"
                        :label="__('navigation.sidebar_tree.orders_logistics')"
                        :level="2"
                        :expanded="$purLogisticsActive"
                        :has-active="$purLogisticsActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.purchase-orders.index', \App\Support\PurchasingNavigation::listUrl('purchasing.purchase-orders.index'))" icon="receipt" :active="request()->routeIs('purchasing.purchase-orders.*')" :label="__('navigation.purchase_order')" :level="3">{{ __('navigation.purchase_order') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.shipments.index', \App\Support\PurchasingNavigation::listUrl('purchasing.shipments.index'))" icon="truck" :active="request()->routeIs('purchasing.shipments.*')" :label="__('navigation.shipment_logistics')" :level="3">{{ __('navigation.shipment_logistics_short') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <x-ui.sidebar-group
                        id="purchasing-onboarding"
                        :label="__('navigation.sidebar_tree.supplier_onboarding')"
                        :level="2"
                        :expanded="$purOnboardingActive"
                        :has-active="$purOnboardingActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier-registrations.index')" icon="user-plus" :active="request()->routeIs('supplier-registrations.*')" :label="__('navigation.supplier_registrations')" :level="3">{{ __('navigation.supplier_registrations') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.import-suppliers.index', \App\Support\PurchasingNavigation::listUrl('purchasing.import-suppliers.index'))" icon="contact-round" :active="request()->routeIs('purchasing.import-suppliers.*')" :label="__('navigation.import_suppliers')" :level="3">{{ __('navigation.import_suppliers') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>
                </x-ui.sidebar-group>

                <x-ui.sidebar-group
                    id="purchasing-local"
                    :label="__('navigation.local_invoice')"
                    icon="receipt-text"
                    :level="1"
                    :expanded="$purLocalActive"
                    :has-active="$purLocalActive"
                >
                    <x-ui.sidebar-group
                        id="purchasing-local-vendors"
                        :label="__('navigation.sidebar_tree.local_vendors_po')"
                        :level="2"
                        :expanded="$purLocalVendorsActive"
                        :has-active="$purLocalVendorsActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.local-vendors.index', \App\Support\PurchasingNavigation::listUrl('purchasing.local-vendors.index'))" icon="building-2" :active="request()->routeIs('purchasing.local-vendors.*')" :label="__('navigation.local_vendors')" :level="3">{{ __('navigation.local_vendors') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.supplier-audits.index', \App\Support\PurchasingNavigation::listUrl('purchasing.supplier-audits.index'))" icon="clipboard-check" :active="request()->routeIs('purchasing.supplier-audits.*')" :label="__('navigation.supplier_audit')" :level="3">{{ __('navigation.supplier_audit') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.local-procurement.index', \App\Support\PurchasingNavigation::listUrl('purchasing.local-procurement.index'))" icon="package-check" :active="request()->routeIs('purchasing.local-procurement.*')" :label="__('navigation.local_po_gr')" :level="3">{{ __('navigation.local_po_gr') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <x-ui.sidebar-group
                        id="purchasing-drp"
                        :label="__('navigation.sidebar_tree.drp_payments')"
                        :level="2"
                        :expanded="$purDrpActive"
                        :has-active="$purDrpActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.drp.supplier', \App\Support\PurchasingNavigation::listUrl('purchasing.drp.supplier'))" icon="wallet" :active="request()->routeIs('purchasing.drp.supplier', 'purchasing.drp.show')" :label="__('navigation.drp_supplier')" :level="3">{{ __('navigation.drp_supplier') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.drp.ga', \App\Support\PurchasingNavigation::listUrl('purchasing.drp.ga'))" icon="credit-card" :active="request()->routeIs('purchasing.drp.ga')" :label="__('navigation.drp_ga')" :level="3">{{ __('navigation.drp_ga') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.drp.paid.index', \App\Support\PurchasingNavigation::listUrl('purchasing.drp.paid.index'))" icon="badge-check" :active="request()->routeIs('purchasing.drp.paid.*')" :label="__('navigation.drp_paid')" :level="3">{{ __('navigation.drp_paid') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.payment-vouchers.index', \App\Support\PurchasingNavigation::listUrl('purchasing.payment-vouchers.index'))" icon="receipt" :active="request()->routeIs('purchasing.payment-vouchers.*')" :label="__('navigation.payment_vouchers')" :level="3">{{ __('navigation.payment_vouchers') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>
                </x-ui.sidebar-group>

                <x-ui.sidebar-group
                    id="purchasing-master"
                    :label="__('navigation.master_data')"
                    icon="database"
                    :level="1"
                    :expanded="$purMasterActive"
                    :has-active="$purMasterActive"
                >
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.master-data.material-hs-code.index')" icon="boxes" :active="request()->routeIs('purchasing.master-data.material-hs-code.*', 'purchasing.master-data.material-masters.*', 'purchasing.master-data.hs-code-rules.*', 'purchasing.master-data.master-data-quality.*')" :label="__('navigation.materials')" :level="2">{{ __('navigation.materials') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.master-data.reference-prices.index')" icon="badge-dollar-sign" :active="request()->routeIs('purchasing.master-data.reference-prices.*')" :label="__('materials.reference_prices.nav')" :level="2">{{ __('materials.reference_prices.nav') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.master-data.exchange-rates.index')" icon="badge-dollar-sign" :active="request()->routeIs('purchasing.master-data.exchange-rates.*')" :label="__('navigation.exchange_rates')" :level="2">{{ __('navigation.exchange_rates') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.master-data.departments.index')" icon="network" :active="request()->routeIs('purchasing.master-data.departments.*')" :label="__('navigation.departments')" :level="2">{{ __('navigation.departments') }}</x-ui.sidebar-item>
                    </li>
                </x-ui.sidebar-group>

                <x-ui.sidebar-group
                    id="purchasing-collaboration"
                    :label="__('navigation.collaboration')"
                    icon="messages-square"
                    :level="1"
                    :expanded="$purCollabActive"
                    :has-active="$purCollabActive"
                    :badge-count="$sidebarChatCount"
                    badge-tone="error"
                >
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.conversations.index', \App\Support\PurchasingNavigation::listUrl('purchasing.conversations.index'))" icon="message-circle-more" :active="request()->routeIs('purchasing.conversations.*')" :label="__('navigation.chat_title')" :level="2">
                            {{ __('common.chat.title') }}
                            <x-slot:trailing>
                                <span class="chat-badge tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:bg-error tw:px-1.5 tw:text-ui-xs tw:font-semibold tw:text-error-foreground {{ $sidebarChatCount > 0 ? '' : 'tw:hidden' }}" aria-label="{{ __('navigation.unread_chats', ['count' => $sidebarChatCount]) }}" data-locale-ignore>{{ $sidebarChatCount }}</span>
                            </x-slot:trailing>
                        </x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.claims.index', \App\Support\PurchasingNavigation::listUrl('purchasing.claims.index'))" icon="shield-alert" :active="request()->routeIs('purchasing.claims.*')" :label="__('navigation.material_claim')" :level="2">{{ __('navigation.material_claim') }}</x-ui.sidebar-item>
                    </li>
                </x-ui.sidebar-group>

                <x-ui.sidebar-group
                    id="purchasing-reporting"
                    :label="__('navigation.reporting')"
                    icon="file-chart-column"
                    :level="1"
                    :expanded="$purReportActive"
                    :has-active="$purReportActive"
                >
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('purchasing.reports.index', \App\Support\PurchasingNavigation::listUrl('purchasing.reports.index'))" icon="file-chart-column" :active="request()->routeIs('purchasing.reports.*')" :label="__('navigation.report')" :level="2">{{ __('navigation.report') }}</x-ui.sidebar-item>
                    </li>
                    <li class="sidebar-tree__item">
                        <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('exports.index')" icon="file-spreadsheet" :active="request()->routeIs('exports.*')" :label="__('navigation.export_history')" :level="2">{{ __('navigation.export_history') }}</x-ui.sidebar-item>
                    </li>
                </x-ui.sidebar-group>
            @elseif($role === 'qc')
                <li class="sidebar-tree__item" data-sidebar-flat-heading>
                    <div class="sidebar-heading"><span class="sidebar-heading-label sidebar-type-text" style="--sidebar-type-steps: 15;">{{ __('navigation.quality_control') }}</span></div>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('qc.dashboard')" icon="gauge" :active="request()->routeIs('qc.dashboard')" :label="__('navigation.dashboard')" :level="1">{{ __('navigation.dashboard') }}</x-ui.sidebar-item>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('qc.inspections.index')" icon="clipboard-check" :active="request()->routeIs('qc.inspections.*')" :label="__('navigation.qc_inspection')" :level="1">{{ __('navigation.qc_inspection') }}</x-ui.sidebar-item>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('qc.claims.index')" icon="receipt" :active="request()->routeIs('qc.claims.*')" :label="__('navigation.claim_vouchers')" :level="1">{{ __('navigation.claim_vouchers') }}</x-ui.sidebar-item>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('exports.index')" icon="file-spreadsheet" :active="request()->routeIs('exports.*')" :label="__('navigation.export_history')" :level="1">{{ __('navigation.export_history') }}</x-ui.sidebar-item>
                </li>
            @elseif($role === 'employee')
                <li class="sidebar-tree__item" data-sidebar-flat-heading>
                    <div class="sidebar-heading"><span class="sidebar-heading-label sidebar-type-text" style="--sidebar-type-steps: 13;">{{ __('navigation.claim_vouchers') }}</span></div>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('employee.claims.index')" icon="receipt" :active="request()->routeIs('employee.claims.index', 'employee.claims.show')" :label="__('navigation.my_claim_history')" :level="1">{{ __('navigation.my_claim_history') }}</x-ui.sidebar-item>
                </li>
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('employee.claims.create')" icon="file-plus" :active="request()->routeIs('employee.claims.create')" :label="__('navigation.submit_claim_voucher')" :level="1">{{ __('navigation.submit_claim_voucher') }}</x-ui.sidebar-item>
                </li>
            @elseif($role === 'admin')
                @php
                    $admUsersActive = request()->routeIs('admin.users.*', 'supplier-registrations.*', 'admin.auth-audit-logs.*', 'admin.maintenance.*');
                    $admMasterActive = request()->routeIs('admin.exchange-rates.*', 'admin.reference-prices.*', 'admin.material-hs-code.*', 'admin.material-masters.*', 'admin.hs-code-rules.*', 'admin.master-data-quality.*', 'admin.departments.*');
                    $admActive = $admUsersActive || $admMasterActive;
                @endphp
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.dashboard')" icon="gauge" :active="request()->routeIs('admin.dashboard')" :label="__('navigation.dashboard')" :level="1">{{ __('navigation.dashboard') }}</x-ui.sidebar-item>
                </li>

                <x-ui.sidebar-group
                    id="admin-administration"
                    :label="__('navigation.administration')"
                    icon="shield-check"
                    :level="1"
                    :expanded="$admActive"
                    :has-active="$admActive"
                >
                    <x-ui.sidebar-group
                        id="admin-users-system"
                        :label="__('navigation.sidebar_tree.users_system')"
                        :level="2"
                        :expanded="$admUsersActive"
                        :has-active="$admUsersActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.users.index')" icon="users" :active="request()->routeIs('admin.users.*')" :label="__('navigation.users')" :level="3">{{ __('navigation.users') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('supplier-registrations.index')" icon="user-plus" :active="request()->routeIs('supplier-registrations.*')" :label="__('navigation.supplier_registrations')" :level="3">{{ __('navigation.supplier_registrations') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.auth-audit-logs.index')" icon="shield-check" :active="request()->routeIs('admin.auth-audit-logs.*')" :label="__('navigation.auth_audit')" :level="3">{{ __('navigation.auth_audit') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.maintenance.index')" icon="wrench" :active="request()->routeIs('admin.maintenance.*')" :label="__('navigation.maintenance')" :level="3">{{ __('navigation.maintenance') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>

                    <x-ui.sidebar-group
                        id="admin-master-data"
                        :label="__('navigation.master_data')"
                        :level="2"
                        :expanded="$admMasterActive"
                        :has-active="$admMasterActive"
                    >
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.material-hs-code.index')" icon="boxes" :active="request()->routeIs('admin.material-hs-code.*', 'admin.material-masters.*', 'admin.hs-code-rules.*', 'admin.master-data-quality.*')" :label="__('navigation.materials')" :level="3">{{ __('navigation.materials') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.reference-prices.index')" icon="badge-dollar-sign" :active="request()->routeIs('admin.reference-prices.*')" :label="__('materials.reference_prices.nav')" :level="3">{{ __('materials.reference_prices.nav') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.exchange-rates.index')" icon="badge-dollar-sign" :active="request()->routeIs('admin.exchange-rates.*')" :label="__('navigation.exchange_rates')" :level="3">{{ __('navigation.exchange_rates') }}</x-ui.sidebar-item>
                        </li>
                        <li class="sidebar-tree__item">
                            <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.departments.index')" icon="network" :active="request()->routeIs('admin.departments.*')" :label="__('navigation.departments')" :level="3">{{ __('navigation.departments') }}</x-ui.sidebar-item>
                        </li>
                    </x-ui.sidebar-group>
                </x-ui.sidebar-group>

                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item :href="\App\Support\PageRegistry::url('admin.announcements.index')" icon="megaphone" :active="request()->routeIs('admin.announcements.*')" :label="__('navigation.announcements')" :level="1">{{ __('navigation.announcements') }}</x-ui.sidebar-item>
                </li>
            @endif

            @if(($canAccessDeptHeadApprovals ?? false) && $role !== 'supplier')
                <li class="sidebar-tree__item">
                    <x-ui.sidebar-item
                        :href="\App\Support\PageRegistry::url('dept-head.approvals.index')"
                        icon="user-check"
                        :active="request()->routeIs('dept-head.approvals.*')"
                        :label="__('navigation.dept_head_approvals')"
                        :level="1"
                    >
                        {{ __('navigation.dept_head_approvals') }}
                        @if(($deptHeadPendingCount ?? 0) > 0)
                            <x-slot:trailing>
                                <span
                                    class="tw:inline-flex tw:items-center tw:justify-center tw:min-w-5 tw:h-5 tw:px-1.5 tw:rounded-full tw:text-ui-xs tw:font-bold tw:bg-warning/20 tw:text-warning ui-tabular-nums"
                                    aria-label="{{ __('ga.dept_head.badges.pending_count', ['count' => $deptHeadPendingCount]) }}"
                                >{{ $deptHeadPendingCount }}</span>
                            </x-slot:trailing>
                        @endif
                    </x-ui.sidebar-item>
                </li>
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
</aside>
