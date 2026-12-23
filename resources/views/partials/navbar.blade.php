<nav class="top-navbar tw:flex tw:items-center tw:justify-between tw:gap-2">
    {{-- Left: Mobile drawer toggle + Page title --}}
    <div class="topbar-leading tw:flex tw:items-center tw:gap-2.5 tw:min-w-0 tw:flex-1">
        <x-ui.icon-button
            icon="panel-left"
            :label="__('navigation.toggle_sidebar')"
            size="lg"
            :class="'sidebar-toggle sidebar-toggle--mobile tw:text-on-surface'.(!($isWorkspaceShell ?? false) ? ' sidebar-toggle--desktop-fallback' : '')"
            x-on:click="$dispatch('ui-sidebar-toggle', { trigger: $el })"
            x-bind:aria-label="sidebarToggleLabel"
            x-bind:title="sidebarToggleLabel"
            x-bind:aria-expanded="viewportIsDesktop ? (!desktopCollapsed).toString() : mobileOpen.toString()"
            aria-controls="sidebar"
        >
            <x-slot:visual>
                <span class="sidebar-toggle-icons" x-bind:class="sidebarIsExpanded ? 'is-expanded' : 'is-collapsed'" aria-hidden="true">
                    <span class="sidebar-toggle-icon sidebar-toggle-icon--collapse">
                        <x-ui.icon name="panel-left-close" size="md" />
                    </span>
                    <span class="sidebar-toggle-icon sidebar-toggle-icon--expand">
                        <x-ui.icon name="panel-left-open" size="md" />
                    </span>
                </span>
            </x-slot:visual>
        </x-ui.icon-button>
        <div class="topbar-divider tw:mx-1 tw:my-2 tw:h-[18px] tw:w-px tw:bg-outline-variant tw:hidden tw:sm:block tw:lg:hidden" aria-hidden="true"></div>
        <p class="topbar-page-title tw:truncate tw:min-w-0">@yield('page-title', __('navigation.dashboard'))</p>
    </div>

    {{-- Right: Global Utility + Activity Alerts + User Identity --}}
    <div class="topbar-actions tw:flex tw:items-center tw:gap-1.5 tw:sm:gap-2 tw:min-w-0 tw:shrink-0">
        <x-ui.environment-tag placement="navbar" />

        {{-- 1. Global System Utility: Language Switcher (Desktop only in topbar; mobile/compact accessed via sidebar drawer / user menu) --}}
        <form action="{{ route('locale.switch') }}" method="POST" data-locale-switcher data-managed-submit data-track-unsaved="false" class="lang-toggle-track topbar-lang-track tw:items-center tw:gap-0.5 tw:p-0.5 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline tw:m-0" role="group" aria-label="{{ __('customization.language.label') }}">
            @csrf
            <input type="hidden" name="return_to" value="{{ request()->getRequestUri() }}">
            <button
                type="submit"
                name="locale"
                value="id"
                data-locale-option="id"
                class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0 tw:min-h-[1.625rem] tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'id' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface' }}"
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
                class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0 tw:min-h-[1.625rem] tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'en' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface' }}"
                aria-pressed="{{ app()->getLocale() === 'en' ? 'true' : 'false' }}"
                aria-disabled="{{ app()->getLocale() === 'en' ? 'true' : 'false' }}"
            >
                <span class="tw:tracking-wider">EN</span>
                <span class="tw:sr-only"> (English)</span>
            </button>
        </form>

        <div class="topbar-divider topbar-divider--desktop tw:h-4 tw:w-px tw:bg-outline-variant tw:shrink-0" aria-hidden="true"></div>

        {{-- 2. Operational Activity & Alerts: Chat + Notifications --}}
        <div class="tw:inline-flex tw:items-center tw:gap-1">
            {{-- Chat Icon (Only for Purchasing and Supplier in Material Procurement context when Chat menu is allowed) --}}
            @if((auth()->user()->isPurchasing() || \App\Support\PortalContext::isImport(auth()->user())) && app(\App\Services\MenuAccess\MenuAccessService::class)->canAccessRoute(auth()->user(), auth()->user()->role . '.conversations.index'))
                <x-ui.icon-button
                    :href="route(auth()->user()->role . '.conversations.index')"
                    icon="message-circle-more"
                    :label="__('navigation.chat')"
                    size="sm"
                    class="topbar-icon-btn"
                    data-chat-drawer
                >
                    <x-slot:badge>
                        <span class="chat-badge topbar-counter {{ $initChatCount > 0 ? '' : 'tw:hidden' }}" data-locale-ignore>{{ $initChatCount }}</span>
                    </x-slot:badge>
                </x-ui.icon-button>
            @endif

            {{-- Notification Icon --}}
            <div
                class="dropdown"
                data-notification-dropdown
                data-notification-summary-url="{{ route('notifications.summary') }}"
            >
                <x-ui.icon-button
                    icon="bell"
                    :label="$initNotifCount === 1 ? __('js.notification.unread_one', ['count' => $initNotifCount]) : ($initNotifCount > 1 ? __('js.notification.unread_many', ['count' => $initNotifCount]) : __('js.notification.button_label'))"
                    size="sm"
                    class="topbar-icon-btn"
                    data-ui-dropdown-trigger
                    popovertarget="topbarNotificationPopover"
                    aria-controls="topbarNotificationPopover"
                    aria-haspopup="dialog"
                    aria-expanded="false"
                >
                    <x-slot:badge>
                        <span class="notif-badge topbar-counter ui-tabular-nums {{ $initNotifCount > 0 ? '' : 'tw:hidden' }}" aria-hidden="true" data-locale-ignore>{{ $initNotifCount }}</span>
                    </x-slot:badge>
                </x-ui.icon-button>
                <div
                    id="topbarNotificationPopover"
                    popover="auto"
                    role="dialog"
                    aria-label="{{ __('common.notification.title') }}"
                    data-ui-dropdown-menu
                    data-ui-auto-close="outside"
                    class="dropdown-menu dropdown-menu-end notification-dropdown"
                >
                    <div
                        data-notification-summary-container
                        data-notification-summary-state="idle"
                        aria-live="polite"
                    ></div>
                    <template data-notification-skeleton-template>
                        <div class="notification-skeleton" aria-busy="true">
                            <span class="tw:sr-only" role="status">{{ __('js.notification.loading') }}</span>
                            <div class="notification-skeleton__menu" aria-hidden="true">
                                <span class="ui-skeleton notification-skeleton__heading"></span>
                                <span class="ui-skeleton notification-skeleton__tab"></span>
                                <span class="ui-skeleton notification-skeleton__tab"></span>
                                <span class="ui-skeleton notification-skeleton__tab"></span>
                                <span class="ui-skeleton notification-skeleton__tab"></span>
                            </div>
                            <div class="notification-skeleton__pane" aria-hidden="true">
                                <div class="notification-skeleton__header">
                                    <div class="tw:grid tw:gap-1.5">
                                        <span class="ui-skeleton notification-skeleton__title"></span>
                                        <span class="ui-skeleton notification-skeleton__subtitle"></span>
                                    </div>
                                    <span class="ui-skeleton notification-skeleton__pill"></span>
                                </div>
                                <div class="notification-skeleton__list">
                                    @for($i = 0; $i < 4; $i++)
                                        <div class="notification-skeleton__row">
                                            <span class="ui-skeleton notification-skeleton__icon"></span>
                                            <div class="notification-skeleton__lines">
                                                <span class="ui-skeleton notification-skeleton__line notification-skeleton__line--title"></span>
                                                <span class="ui-skeleton notification-skeleton__line notification-skeleton__line--body"></span>
                                                <span class="ui-skeleton notification-skeleton__line notification-skeleton__line--meta"></span>
                                            </div>
                                        </div>
                                    @endfor
                                </div>
                                <div class="notification-skeleton__footer">
                                    <span class="ui-skeleton notification-skeleton__button"></span>
                                </div>
                            </div>
                        </div>
                    </template>
                    <template data-notification-error-template>
                        <div class="notification-error-state" role="alert">
                            <x-ui.icon name="alert-circle" size="lg" class="tw:text-error" />
                            <p class="notification-error-state__message">{{ __('js.notification.failed') }}</p>
                            <x-ui.button type="button" variant="outline" size="sm" data-notification-retry>{{ __('common.actions.retry') }}</x-ui.button>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <div class="topbar-divider topbar-divider--desktop tw:h-4 tw:w-px tw:bg-outline-variant tw:shrink-0" aria-hidden="true"></div>

        {{-- 3. User Identity & Role Cluster --}}
        <div class="tw:inline-flex tw:items-center tw:gap-1.5 tw:min-w-0">
            {{-- Role Badge (Desktop inline; on mobile or compact topbar rendered inside user dropdown & drawer header) --}}
            <span class="role-badge role-badge-{{ auth()->user()->role }} topbar-role-badge">
                {{ __('navigation.roles.'.auth()->user()->role) }}
            </span>

            {{-- User Dropdown --}}
            @php
                $authUser = auth()->user();
                $accountNavItems = \App\Support\Ui\AccountNavigation::items($authUser);
                $activeSupplierScope = $authUser->isSupplier() ? \App\Support\PortalContext::current($authUser) : null;
                $isDualScopeSupplier = $authUser->isSupplier() && \App\Support\PortalContext::isDualScope($authUser);
                $otherSupplierScope = $activeSupplierScope === \App\Support\PortalContext::SCOPE_IMPORT
                    ? \App\Support\PortalContext::SCOPE_LOCAL
                    : ($activeSupplierScope === \App\Support\PortalContext::SCOPE_LOCAL ? \App\Support\PortalContext::SCOPE_IMPORT : null);
                $activeThemeChoice = is_array($userPreferences ?? null)
                    ? (string) ($userPreferences['theme'] ?? 'system')
                    : 'system';
            @endphp
            <div class="dropdown">
                <button class="topbar-user-trigger dropdown-toggle" type="button"
                    data-ui-dropdown-trigger data-ui-popover-disclosure="true" popovertarget="topbarUserMenuPopover" aria-controls="topbarUserMenuPopover" aria-expanded="false">
                    <x-ui.user-chip :name="$authUser->name" :src="$authUser->avatarUrlForSelf()" class="topbar-user-chip" data-ui-self-avatar-chip />
                    <span class="tw:sr-only">{{ __('navigation.open_user') }}</span>
                </button>
                <ul id="topbarUserMenuPopover" popover="auto" data-ui-dropdown-menu @if(config('portal_session.logout_all_devices')) data-ui-auto-close="outside" @endif class="dropdown-menu dropdown-menu-end ui-user-menu">
                    <li class="ui-user-menu__header">
                        <div class="tw:min-w-0 tw:flex-1">
                            <span class="ui-user-menu__name" data-ui-user-display-name data-ui-tooltip="{{ $authUser->name }}" data-ui-tooltip-when="overflow">{{ $authUser->name }}</span>
                            <span class="ui-user-menu__email" data-ui-tooltip="{{ $authUser->email }}" data-ui-tooltip-when="overflow">{{ $authUser->email }}</span>
                            <div class="ui-user-menu__meta">
                                <span class="role-badge role-badge-{{ $authUser->role }} topbar-menu-role-badge tw:text-ui-xs">
                                    {{ __('navigation.roles.'.$authUser->role) }}
                                </span>
                                @if($activeSupplierScope)
                                    <span class="ui-user-menu__scope">
                                        {{ \App\Support\PortalContext::label($activeSupplierScope) }}
                                    </span>
                                @endif
                            </div>
                        </div>
                    </li>
                    <li class="ui-user-menu__quick-row">
                        <div class="ui-user-menu__quick-bar">
                            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('navigation.quick_theme') }}</span>
                            <form
                                action="{{ route('profile.theme.update') }}"
                                method="POST"
                                data-quick-theme-form
                                data-managed-submit
                                data-track-unsaved="false"
                                data-error-message="{{ __('navigation.theme_update_failed') }}"
                                class="ui-user-menu__theme-group"
                                role="group"
                                aria-label="{{ __('navigation.quick_theme') }}"
                            >
                                @csrf
                                @method('PATCH')
                                @foreach([
                                    'light' => ['icon' => 'sun', 'label' => __('customization.choices.light')],
                                    'system' => ['icon' => 'monitor', 'label' => __('navigation.theme_auto')],
                                    'dark' => ['icon' => 'moon', 'label' => __('customization.choices.dark')],
                                ] as $themeVal => $themeMeta)
                                    <button
                                        type="submit"
                                        name="theme"
                                        value="{{ $themeVal }}"
                                        data-theme-option="{{ $themeVal }}"
                                        class="ui-user-menu__theme-btn ui-focus-ring {{ $activeThemeChoice === $themeVal ? 'is-active' : '' }}"
                                        aria-pressed="{{ $activeThemeChoice === $themeVal ? 'true' : 'false' }}"
                                    >
                                        <x-ui.icon :name="$themeMeta['icon']" size="xs" class="tw:shrink-0" />
                                        <span>{{ $themeMeta['label'] }}</span>
                                    </button>
                                @endforeach
                            </form>
                        </div>
                    </li>
                    @if($isDualScopeSupplier)
                        <li class="ui-user-menu__quick-row">
                            @if($otherSupplierScope)
                                <form action="{{ route('supplier-context.store') }}" method="POST" data-portal-switch-form data-track-unsaved="false" class="tw:m-0">
                                    @csrf
                                    <input type="hidden" name="context" value="{{ $otherSupplierScope }}">
                                    <button type="submit" class="ui-user-menu__portal-btn ui-focus-ring">
                                        <x-ui.icon name="arrow-left-right" size="xs" class="tw:shrink-0" />
                                        <span class="tw:truncate">{{ __('navigation.switch_to_portal', ['portal' => \App\Support\PortalContext::label($otherSupplierScope)]) }}</span>
                                    </button>
                                </form>
                            @else
                                <a href="{{ route('supplier-context.index') }}" data-portal-switch-link class="ui-user-menu__portal-btn ui-focus-ring">
                                    <x-ui.icon name="arrow-left-right" size="xs" class="tw:shrink-0" />
                                    <span class="tw:truncate">{{ __('navigation.switch_portal') }}</span>
                                </a>
                            @endif
                        </li>
                    @endif
                    <li class="topbar-menu-lang-row">
                        <div class="dropdown-item-text tw:px-3.5 tw:py-1.5 tw:flex tw:items-center tw:justify-between tw:gap-2 tw:bg-surface-low tw:rounded-ui-xs tw:mx-1 tw:my-1">
                            <span class="tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant">{{ __('customization.language.label') }}</span>
                            <form action="{{ route('locale.switch') }}" method="POST" data-locale-switcher data-managed-submit data-track-unsaved="false" class="lang-toggle-track tw:inline-flex tw:items-center tw:gap-0.5 tw:p-0.5 tw:rounded-ui-sm tw:bg-surface tw:border tw:border-outline tw:m-0" role="group" aria-label="{{ __('customization.language.label') }}">
                                @csrf
                                <input type="hidden" name="return_to" value="{{ request()->getRequestUri() }}">
                                <button
                                    type="submit"
                                    name="locale"
                                    value="id"
                                    data-locale-option="id"
                                    class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0.5 tw:min-h-7 tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'id' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface' }}"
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
                                    class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0.5 tw:min-h-7 tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'en' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface' }}"
                                    aria-pressed="{{ app()->getLocale() === 'en' ? 'true' : 'false' }}"
                                    aria-disabled="{{ app()->getLocale() === 'en' ? 'true' : 'false' }}"
                                >
                                    <span class="tw:tracking-wider">EN</span>
                                    <span class="tw:sr-only"> (English)</span>
                                </button>
                            </form>
                        </div>
                    </li>
                <li>
                    <hr class="dropdown-divider tw:my-1">
                </li>
                @foreach($accountNavItems as $item)
                    <li>
                        <a
                            href="{{ route($item['route']) }}"
                            class="dropdown-item ui-user-menu__item {{ $item['active'] ? 'is-active' : '' }}"
                            @if($item['active']) aria-current="page" @endif
                            @if($item['top_level']) data-account-top-level="true" @endif
                            @if($item['top_level'] && ! $item['active']) data-ui-tooltip="{{ __('navigation.account_nav.opens_full_page') }}" @endif
                        >
                            <x-ui.icon :name="$item['icon']" size="sm" @class(['tw:shrink-0', 'tw:text-warning' => $item['attention']]) />
                            <span class="tw:min-w-0 tw:flex-1 tw:truncate">{{ $item['label'] }}</span>
                            @if($item['attention'])
                                <span class="tw:ms-auto tw:inline-flex tw:shrink-0 tw:items-center tw:rounded-ui-xs tw:bg-warning-container tw:px-1.5 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-warning-container-foreground">{{ __('navigation.account_nav.password_action_required') }}</span>
                            @elseif($item['top_level'] && ! $item['active'])
                                <x-ui.icon name="arrow-up-right" size="xs" class="tw:ms-auto tw:shrink-0 tw:text-on-surface-variant" />
                            @endif
                        </a>
                    </li>
                @endforeach
                <li>
                    <hr class="dropdown-divider tw:my-1">
                </li>
                <li>
                    <form action="{{ route('logout') }}" method="POST" data-logout-form>
                        @csrf
                        @if(config('portal_session.logout_all_devices'))
                            <label class="ui-user-menu__option" for="logout-all-devices">
                                <input id="logout-all-devices" type="checkbox" name="logout_all" value="1" class="ui-check tw:m-0" aria-describedby="logout-all-devices-hint">
                                <span class="tw:min-w-0">
                                    <span class="ui-user-menu__option-label">{{ __('navigation.logout_all_devices') }}</span>
                                    <span id="logout-all-devices-hint" class="ui-user-menu__option-hint">{{ __('navigation.logout_all_devices_hint') }}</span>
                                </span>
                            </label>
                        @endif
                        <button type="submit"
                            class="dropdown-item ui-user-menu__item ui-user-menu__item--danger ui-focus-ring @if(config('portal_session.logout_all_devices')) tw:mt-1 @endif"
                            data-loading-text="{{ __('navigation.logging_out') }}">
                            <x-ui.icon name="log-out" size="sm" class="tw:shrink-0" />
                            <span>{{ __('navigation.logout') }}</span>
                        </button>
                    </form>
                </li>
            </ul>
        </div>
        </div>
    </div>
</nav>

@once
    @push('scripts')
        <script>
            const notificationOrientationObservers = new WeakMap();
            let notificationReturnFocusOnHidden = false;

            function notificationCountsSignature(categoryCounts) {
                if (!categoryCounts || typeof categoryCounts !== 'object') {
                    return '';
                }

                return Object.keys(categoryCounts)
                    .sort()
                    .map((key) => `${key}:${Number(categoryCounts[key]?.unread || 0)}/${Number(categoryCounts[key]?.total || 0)}`)
                    .join('|');
            }

            function readPanelSignature(dropdown) {
                const badges = dropdown?.querySelectorAll?.('[data-notification-category-count]');
                if (!badges?.length) {
                    return '';
                }

                return [...badges]
                    .map((badge) => `${badge.dataset.notificationCategoryCount}:${Number(badge.dataset.notificationUnreadCount || 0)}/${Number(badge.dataset.notificationTotal || 0)}`)
                    .sort()
                    .join('|');
            }

            function renderNotificationTemplate(dropdown, selector, fallbackText) {
                const container = dropdown?.querySelector?.('[data-notification-summary-container]');
                if (!container) {
                    return;
                }

                const template = dropdown.querySelector(selector);
                if (template?.content?.firstElementChild) {
                    container.className = '';
                    container.replaceChildren(template.content.cloneNode(true));
                    return;
                }

                container.textContent = fallbackText;
            }

            function syncNotificationHeader(dropdown) {
                if (!dropdown) {
                    return;
                }

                const activeTab = dropdown.querySelector('[data-notification-category][aria-selected="true"], [data-notification-category].active');
                const titleEl = dropdown.querySelector('[data-notification-active-title]');
                const summaryEl = dropdown.querySelector('[data-notification-unread-summary]');

                if (titleEl && activeTab?.dataset.notificationCategoryTitle) {
                    titleEl.textContent = activeTab.dataset.notificationCategoryTitle;
                }

                if (summaryEl) {
                    const countBadge = activeTab?.querySelector('[data-notification-category-count]');
                    const activeUnread = countBadge
                        ? Number(countBadge.dataset.notificationUnreadCount || 0)
                        : Number(document.querySelector('.notif-badge')?.textContent || 0);
                    summaryEl.textContent = window.AdasiI18n.choice('js.notification.unread_count', activeUnread, { count: activeUnread });
                }
            }
            window.syncNotificationHeader = syncNotificationHeader;

            function syncNotificationTablistOrientation(dropdown) {
                const popover = dropdown?.querySelector?.('.notification-dropdown');
                const tablist = dropdown?.querySelector?.('.notification-menu[role="tablist"]');
                if (!popover || !tablist) {
                    return;
                }

                const applyOrientation = () => {
                    const width = popover.getBoundingClientRect?.().width || window.innerWidth || 800;
                    tablist.setAttribute('aria-orientation', width <= 480 ? 'horizontal' : 'vertical');
                };

                applyOrientation();

                if (typeof ResizeObserver === 'function' && !notificationOrientationObservers.has(popover)) {
                    const observer = new ResizeObserver(applyOrientation);
                    observer.observe(popover);
                    notificationOrientationObservers.set(popover, observer);
                }
            }

            async function loadNotificationSummary(dropdown, options = {}) {
                const { preserveState = false, silent = false, focusAfterLoad = false } = options;
                const container = dropdown?.querySelector('[data-notification-summary-container]');
                const state = container?.dataset.notificationSummaryState;
                const isDirty = container?.dataset.notificationSummaryDirty === 'true';

                if (!container || state === 'loading' || (state === 'loaded' && !isDirty)) {
                    return;
                }

                const prevTab = preserveState
                    ? dropdown.querySelector('[data-notification-category][aria-selected="true"], [data-notification-category].active')?.dataset.notificationCategory
                    : null;
                const prevUnreadOnly = preserveState
                    ? Boolean(dropdown.querySelector('[data-notification-unread-filter]')?.checked)
                    : false;
                const prevScrollTop = preserveState
                    ? Number(dropdown.querySelector('.notification-list')?.scrollTop || 0)
                    : 0;

                delete container.dataset.notificationSummaryDirty;
                container.dataset.notificationSummaryState = 'loading';

                if (!silent) {
                    renderNotificationTemplate(dropdown, '[data-notification-skeleton-template]', @js(__('js.notification.loading')));
                }

                try {
                    const response = await fetch(dropdown.dataset.notificationSummaryUrl, {
                        headers: {
                            'Accept': 'text/html',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    if (!response.ok) {
                        throw new Error(@js(__('common.review.failed_notifications')));
                    }

                    const documentFragment = new DOMParser().parseFromString(
                        await response.text(),
                        'text/html'
                    );
                    const panel = documentFragment.body.firstElementChild;

                    if (!panel) {
                        throw new Error(@js(__('common.review.empty_response')));
                    }

                    container.className = '';
                    container.replaceChildren(panel);

                    if (preserveState) {
                        const filterCheckbox = dropdown.querySelector('[data-notification-unread-filter]');
                        if (filterCheckbox) {
                            filterCheckbox.checked = prevUnreadOnly;
                        }
                        if (prevTab) {
                            const targetTab = dropdown.querySelector(`[data-notification-category="${CSS.escape(prevTab)}"]`);
                            if (targetTab) {
                                window.AdasiTabs?.show?.(targetTab);
                            }
                        }
                        const list = dropdown.querySelector('.notification-list');
                        if (list && prevScrollTop > 0) {
                            list.scrollTop = prevScrollTop;
                        }
                    }

                    syncNotificationHeader(dropdown);
                    syncNotificationMarkButton(dropdown);
                    syncNotificationTablistOrientation(dropdown);
                    window.AdasiTooltip?.refresh?.(dropdown);
                    container.dataset.notificationSummarySig = readPanelSignature(dropdown);

                    if (container.dataset.notificationSummaryDirty === 'true') {
                        delete container.dataset.notificationSummaryDirty;
                        container.dataset.notificationSummaryState = 'idle';
                        await loadNotificationSummary(dropdown, { preserveState: true, silent: true });

                        return;
                    }

                    container.dataset.notificationSummaryState = 'loaded';

                    if (focusAfterLoad) {
                        const nextFocus = dropdown.querySelector('[data-notification-category][aria-selected="true"]')
                            || dropdown.querySelector('[data-notification-unread-filter]');
                        try {
                            nextFocus?.focus?.({ preventScroll: true });
                        } catch {
                            nextFocus?.focus?.();
                        }
                    }
                } catch (error) {
                    window.AdasiDebug?.error(error);
                    container.dataset.notificationSummaryState = 'error';
                    renderNotificationTemplate(dropdown, '[data-notification-error-template]', @js(__('js.notification.failed')));

                    if (focusAfterLoad) {
                        const retryBtn = dropdown.querySelector('[data-notification-retry]');
                        try {
                            retryBtn?.focus?.({ preventScroll: true });
                        } catch {
                            retryBtn?.focus?.();
                        }
                    }
                }
            }

            document.addEventListener('adasi:dropdown-show', function (event) {
                const dropdown = event.target.closest('[data-notification-dropdown]');
                if (dropdown) {
                    loadNotificationSummary(dropdown);
                }
            });

            document.addEventListener('adasi:dropdown-hidden', function (event) {
                const dropdown = event.target.closest('[data-notification-dropdown]');
                if (!dropdown) {
                    return;
                }

                window.AdasiTooltip?.hide?.();

                if (notificationReturnFocusOnHidden) {
                    notificationReturnFocusOnHidden = false;
                    const toggle = dropdown.querySelector('[data-ui-dropdown-trigger]');
                    try {
                        toggle?.focus?.({ preventScroll: true });
                    } catch {
                        toggle?.focus?.();
                    }
                }
            });

            document.addEventListener('click', function (event) {
                const retryBtn = event.target.closest('[data-notification-retry]');
                if (retryBtn) {
                    event.preventDefault();
                    event.stopPropagation();
                    const dropdown = retryBtn.closest('[data-notification-dropdown]');
                    const container = dropdown?.querySelector('[data-notification-summary-container]');
                    if (container) {
                        delete container.dataset.notificationSummaryDirty;
                        container.dataset.notificationSummaryState = 'idle';
                    }
                    loadNotificationSummary(dropdown, { focusAfterLoad: true });
                    return;
                }

                const closeBtn = event.target.closest('[data-notification-close]');
                if (closeBtn) {
                    event.preventDefault();
                    event.stopPropagation();
                    notificationReturnFocusOnHidden = true;
                    closeNotificationDropdown(closeBtn);
                    return;
                }

                const toggle = event.target.closest('[data-notification-dropdown] [data-ui-dropdown-trigger]');
                if (toggle) {
                    loadNotificationSummary(toggle.closest('[data-notification-dropdown]'));
                }
            });

            function setNotificationBadgeState(badge, unread, total) {
                badge.textContent = unread > 0 ? unread : total;
                badge.dataset.notificationUnreadCount = String(unread);
                badge.dataset.notificationHasUnread = unread > 0 ? '1' : '0';
                badge.dataset.notificationTotal = String(total);
            }

            function updateNotificationUnreadBadge(count) {
                const label = count > 0
                    ? window.AdasiI18n.choice('js.notification.unread_count', Number(count), { count })
                    : window.AdasiI18n.t('js.notification.button_label');

                document.querySelectorAll('.notif-badge').forEach((badge) => {
                    if (count > 0) {
                        badge.textContent = count;
                        badge.classList.remove('tw:hidden');
                    } else {
                        badge.textContent = '0';
                        badge.classList.add('tw:hidden');
                    }

                    badge.closest('button[data-ui-dropdown-trigger]')?.setAttribute('aria-label', label);
                });

                document.querySelectorAll('[data-notification-dropdown]').forEach((dropdown) => {
                    if (dropdown.querySelector('[data-notification-category]')) {
                        syncNotificationHeader(dropdown);
                    } else {
                        dropdown.querySelectorAll('[data-notification-unread-summary]').forEach((summary) => {
                            summary.textContent = window.AdasiI18n.choice('js.notification.unread_count', Number(count), { count });
                        });
                    }
                });
            }

            // "Mark all" only acts on unread items of the visible tab; disable it when there is nothing left to mark.
            function syncNotificationMarkButton(dropdown) {
                const button = dropdown?.querySelector?.('[data-notification-mark-button]');
                if (!button || button.getAttribute('aria-busy') === 'true') {
                    return;
                }

                const pane = dropdown.querySelector('.notification-list > .tab-pane:not([hidden])');
                button.disabled = !pane?.querySelector('[data-notification-item][data-notification-unread="1"]');
            }
            window.syncNotificationMarkButton = syncNotificationMarkButton;

            function updateNotificationCategoryBadges(categoryCounts) {
                if (!categoryCounts) {
                    return;
                }

                document.querySelectorAll('[data-notification-category-count]').forEach((badge) => {
                    const category = badge.dataset.notificationCategoryCount;
                    const counts = categoryCounts[category];

                    if (!counts) {
                        return;
                    }

                    const unread = Number(counts.unread || 0);
                    const total = Number(counts.total || badge.dataset.notificationTotal || 0);
                    setNotificationBadgeState(badge, unread, total);
                });

                document.querySelectorAll('[data-notification-dropdown]').forEach((dropdown) => {
                    syncNotificationHeader(dropdown);
                });
            }

            function syncNotificationPollingState(data) {
                if (!data?.category_counts) {
                    return;
                }

                const nextSig = notificationCountsSignature(data.category_counts);

                document.querySelectorAll('[data-notification-dropdown]').forEach((dropdown) => {
                    const container = dropdown.querySelector('[data-notification-summary-container]');
                    const popover = dropdown.querySelector('.notification-dropdown');
                    if (!container) {
                        return;
                    }

                    const state = container.dataset.notificationSummaryState;
                    if (state === 'loading') {
                        if (container.dataset.notificationSummarySig !== nextSig) {
                            container.dataset.notificationSummaryDirty = 'true';
                        }
                        return;
                    }

                    if (state !== 'loaded') {
                        return;
                    }

                    if (nextSig && container.dataset.notificationSummarySig !== nextSig) {
                        container.dataset.notificationSummaryDirty = 'true';
                        const isOpen = Boolean(popover?.matches?.(':popover-open') || popover?.classList?.contains?.('show'));
                        const isBusy = Boolean(popover?.querySelector?.('[data-processing="true"], [aria-busy="true"]'));

                        if (isOpen && !isBusy) {
                            loadNotificationSummary(dropdown, { preserveState: true, silent: true });
                        }
                    } else {
                        syncNotificationHeader(dropdown);
                        syncNotificationMarkButton(dropdown);
                    }
                });
            }
            window.syncNotificationPollingState = syncNotificationPollingState;

            function markNotificationItemsRead(dropdown, category) {
                dropdown.querySelectorAll('[data-notification-item]').forEach((item) => {
                    if (category !== 'all' && item.dataset.notificationCategory !== category) {
                        return;
                    }

                    item.classList.remove('tw:bg-primary-container');
                    item.dataset.notificationUnread = '0';
                    item.querySelectorAll('[data-notification-new-badge], [data-notification-mark-one]').forEach((node) => node.remove());
                });
                window.AdasiTooltip?.hide?.();
            }

            function markSingleNotificationRead(notificationId) {
                if (!notificationId) {
                    return;
                }

                const selector = `[data-notification-item][data-notification-id="${CSS.escape(String(notificationId))}"]`;
                document.querySelectorAll(selector).forEach((item) => {
                    item.classList.remove('tw:bg-primary-container');
                    item.dataset.notificationUnread = '0';
                    item.querySelectorAll('[data-notification-new-badge], [data-notification-mark-one]').forEach((node) => node.remove());
                });
                window.AdasiTooltip?.hide?.();
            }

            function syncNotificationReadState(data, notificationId = null) {
                if (notificationId) {
                    markSingleNotificationRead(notificationId);
                }

                const summaryContainer = document.querySelector('[data-notification-summary-container]');
                if (summaryContainer?.dataset.notificationSummaryState === 'loading') {
                    summaryContainer.dataset.notificationSummaryDirty = 'true';
                }

                if (data?.category_counts) {
                    updateNotificationCategoryBadges(data.category_counts);
                    if (summaryContainer?.dataset.notificationSummaryState === 'loaded') {
                        summaryContainer.dataset.notificationSummarySig = notificationCountsSignature(data.category_counts);
                    }
                }

                if (data && typeof data.count !== 'undefined') {
                    updateNotificationUnreadBadge(Number(data.count || 0));
                }
            }

            function closeNotificationDropdown(item) {
                const dropdown = item?.closest?.('[data-notification-dropdown]');
                const toggle = dropdown?.querySelector?.('[data-ui-dropdown-trigger]');

                if (toggle && window.AdasiDropdown) {
                    window.AdasiDropdown.hide(toggle);
                } else {
                    window.AdasiDismissDropdowns?.();
                }
            }

            async function openNotificationTarget(rawUrl) {
                if (!rawUrl) {
                    return { navigated: false, inShell: false };
                }

                if (typeof window.AdasiNavigateUrl === 'function') {
                    return window.AdasiNavigateUrl(rawUrl);
                }

                try {
                    const target = new URL(rawUrl, window.location.href);
                    if (!['http:', 'https:'].includes(target.protocol)) {
                        return { navigated: false, inShell: false };
                    }

                    if (
                        window.AdasiWorkspaceShell
                        && typeof window.AdasiWorkspaceShell.openUrl === 'function'
                        && target.origin === window.location.origin
                    ) {
                        window.AdasiWorkspaceShell.openUrl(target.href);
                        return { navigated: true, inShell: true };
                    }

                    window.location.href = target.href;
                    return { navigated: true, inShell: false };
                } catch {
                    return { navigated: false, inShell: false };
                }
            }

            document.addEventListener('adasi:tab-shown', function (event) {
                const tab = event.target.closest('[data-notification-category]');
                if (!tab) {
                    return;
                }

                const dropdown = tab.closest('[data-notification-dropdown]');
                if (!dropdown) {
                    return;
                }

                const categoryInput = dropdown.querySelector('[data-notification-category-input]');
                const markButton = dropdown.querySelector('[data-notification-mark-button]');

                if (categoryInput) {
                    categoryInput.value = tab.dataset.notificationCategory || 'all';
                }

                if (markButton) {
                    const markLabel = tab.dataset.notificationMarkLabel || @js(__('common.notification.mark_all'));
                    const labelTarget = markButton.querySelector('span:not(.ui-spinner):not(.ui-icon)') || markButton;
                    labelTarget.textContent = markLabel;
                }

                syncNotificationHeader(dropdown);
                syncNotificationMarkButton(dropdown);
            });

            document.addEventListener('submit', async function (event) {
                const form = event.target.closest('[data-notification-mark-form]');
                if (!form) {
                    return;
                }

                event.preventDefault();

                const dropdown = form.closest('[data-notification-dropdown]');
                const categoryInput = form.querySelector('[data-notification-category-input]');
                const activeTab = dropdown?.querySelector('[data-notification-category].active, [data-notification-category][aria-selected="true"]');
                const scrollPane = dropdown?.querySelector('.notification-list');
                const scrollTop = scrollPane?.scrollTop || 0;
                const category = activeTab?.dataset.notificationCategory || categoryInput?.value || 'all';
                const button = form.querySelector('[data-notification-mark-button]');
                const originalLabel = button?.textContent || @js(__('common.notification.mark_all'));
                const formData = new FormData(form);
                formData.set('category', category);

                if (categoryInput) {
                    categoryInput.value = category;
                }

                if (button) {
                    if (window.AdasiButton && typeof window.AdasiButton.startLoading === 'function') {
                        window.AdasiButton.startLoading(button, { text: @js(__('datatables.processing')) });
                    } else {
                        button.disabled = true;
                        button.textContent = @js(__('datatables.processing'));
                    }
                }

                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: formData,
                    });

                    if (!response.ok) {
                        throw new Error(@js(__('common.review.failed_mark_notification')));
                    }

                    const data = await response.json();
                    if (dropdown) {
                        markNotificationItemsRead(dropdown, data.category || category);
                    }
                    if (scrollPane) {
                        scrollPane.scrollTop = scrollTop;
                    }
                    updateNotificationCategoryBadges(data.category_counts);
                    updateNotificationUnreadBadge(Number(data.unread_count || 0));

                    const summaryContainer = dropdown?.querySelector('[data-notification-summary-container]');
                    if (summaryContainer && data.category_counts) {
                        summaryContainer.dataset.notificationSummarySig = notificationCountsSignature(data.category_counts);
                    }
                } catch (error) {
                    window.AdasiDebug?.error(error);
                    window.AdasiToast?.error?.(error.message);
                } finally {
                    if (button) {
                        if (window.AdasiButton && typeof window.AdasiButton.stopLoading === 'function') {
                            window.AdasiButton.stopLoading(button);
                        } else {
                            button.disabled = false;
                            button.textContent = originalLabel;
                        }
                    }
                    syncNotificationHeader(dropdown);
                    syncNotificationMarkButton(dropdown);
                }
            });

            // Per-item "mark as read": same endpoint as opening the item, but stays in the panel.
            document.addEventListener('click', async function (event) {
                const button = event.target.closest('[data-notification-mark-one]');
                if (!button) {
                    return;
                }

                event.preventDefault();
                event.stopPropagation();

                if (button.dataset.processing === 'true') {
                    return;
                }
                button.dataset.processing = 'true';
                button.disabled = true;

                const item = button.closest('[data-notification-item]');
                const dropdown = button.closest('[data-notification-dropdown]');

                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
                    const response = await fetch(button.dataset.notificationMarkUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    window.AdasiSessionSync?.handlePollResponse?.(response);

                    if (!response.ok) {
                        throw new Error(@js(__('common.review.failed_mark_notification')));
                    }

                    const data = await response.json();
                    syncNotificationReadState(data, item?.dataset.notificationId || null);
                    syncNotificationMarkButton(dropdown);

                    // The button is gone now; keep keyboard focus on the item, or on the next unread one
                    // when the "unread only" filter has just hidden this item.
                    const main = item?.querySelector('[data-notification-read-url]');
                    if (main && main.checkVisibility?.() !== false) {
                        main.focus();
                    } else {
                        (dropdown?.querySelector('.tab-pane:not([hidden]) [data-notification-item][data-notification-unread="1"] [data-notification-read-url]')
                            || dropdown?.querySelector('[data-notification-unread-filter]'))?.focus();
                    }
                } catch (error) {
                    window.AdasiDebug?.error(error);
                    window.AdasiToast?.error?.(error.message);
                    button.dataset.processing = 'false';
                    button.disabled = false;
                }
            });

            // Notification item click: POST mark-as-read, then open target in workspace shell or navigate
            document.addEventListener('click', async function (event) {
                const item = event.target.closest('[data-notification-read-url]');
                if (!item) {
                    return;
                }

                event.preventDefault();
                event.stopPropagation();

                const readUrl = item.dataset.notificationReadUrl;
                if (!readUrl) {
                    return;
                }

                // Disable double-click
                if (item.dataset.processing === 'true') {
                    return;
                }
                item.dataset.processing = 'true';
                item.style.opacity = '0.6';

                let shouldResetItem = true;

                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
                    const response = await fetch(readUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    window.AdasiSessionSync?.handlePollResponse?.(response);

                    if (response.ok) {
                        const data = await response.json();
                        syncNotificationReadState(data, item.dataset.notificationId || null);

                        if (data.redirect) {
                            const navResult = await openNotificationTarget(data.redirect);
                            if (navResult?.inShell) {
                                closeNotificationDropdown(item);
                            } else {
                                shouldResetItem = false;
                            }
                            return;
                        }
                    }

                    // Fallback: reload only when not inside the multi-workspace shell
                    const inWorkspaceShell = Boolean(window.AdasiWorkspaceShell)
                        || document.documentElement.dataset.workspaceShell === 'true';
                    if (!inWorkspaceShell) {
                        shouldResetItem = false;
                        window.location.reload();
                    }
                } catch (error) {
                    window.AdasiDebug?.error('Failed to mark notification:', error);
                } finally {
                    if (shouldResetItem) {
                        item.dataset.processing = 'false';
                        item.style.opacity = '';
                    }
                }
            });
        </script>
    @endpush
@endonce
