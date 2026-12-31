<nav class="top-navbar tw:flex tw:items-center tw:justify-between tw:gap-2">
    {{-- Left: Mobile drawer toggle + Page title --}}
    <div class="topbar-leading tw:flex tw:items-center tw:gap-2.5 tw:min-w-0 tw:flex-1">
        <x-ui.icon-button
            icon="panel-left"
            :label="__('navigation.toggle_sidebar')"
            size="lg"
            :class="'sidebar-toggle sidebar-toggle--mobile tw:text-on-surface'.(!($isWorkspaceShell ?? false) ? ' sidebar-toggle--desktop-fallback' : '')"
            x-on:click="requestSidebarToggle($event)"
            x-bind:aria-label="sidebarToggleLabel"
            x-bind:title="sidebarToggleLabel"
            x-bind:aria-expanded="sidebarAriaExpanded"
            aria-controls="sidebar"
        >
            <x-slot:visual>
                <span class="sidebar-toggle-icons" x-bind:class="sidebarToggleIconClass" aria-hidden="true">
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

    @php
        $shellChromeActive = !($isWorkspaceEmbed ?? false) && \App\Support\Ui\ShellChrome::enabled() && is_array($shellChromePayload ?? null);
    @endphp
    {{-- Right: Global Utility + Activity Alerts + User Identity --}}
    <div class="topbar-actions tw:flex tw:items-center tw:gap-1.5 tw:sm:gap-2 tw:min-w-0 tw:shrink-0">
        @unless($shellChromeActive)
            <x-ui.environment-tag placement="navbar" />
        @endunless

        {{-- 1. Global System Utility: Language Switcher (Desktop only in topbar; mobile/compact accessed via sidebar drawer / user menu) --}}
        <form action="{{ route('locale.switch') }}" method="POST" data-locale-switcher data-managed-submit data-track-unsaved="false" class="lang-toggle-track topbar-lang-track tw:items-center tw:gap-0.5 tw:p-0.5 tw:rounded-ui-sm tw:bg-surface-container tw:border tw:border-outline tw:m-0" role="group" aria-label="{{ __('customization.language.label') }}">
            @csrf
            <input type="hidden" name="return_to" value="{{ request()->getRequestUri() }}">
            <button
                type="submit"
                name="locale"
                value="id"
                data-locale-option="id"
                class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0 tw:min-h-[1.625rem] tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'id' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline-strong' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface' }}"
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
                class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0 tw:min-h-[1.625rem] tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'en' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline-strong' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface' }}"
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
            <x-ui.global-search />

            @if(! $shellChromeActive && (auth()->user()->isPurchasing() || \App\Support\PortalContext::isImport(auth()->user())) && app(\App\Services\MenuAccess\MenuAccessService::class)->canAccessRoute(auth()->user(), auth()->user()->role . '.conversations.index'))
                {{-- Chat Icon (Legacy topbar placement when Shell Chrome is disabled) --}}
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
                data-notification-copy="{{ json_encode([
                    'mark_failed' => __('common.review.failed_mark_notification'),
                    'processing' => __('datatables.processing'),
                ]) }}"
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
                                    class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0.5 tw:min-h-7 tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'id' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline-strong' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface' }}"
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
                                    class="lang-pill-btn ui-focus-ring tw:flex tw:items-center tw:justify-center tw:px-2 tw:py-0.5 tw:min-h-7 tw:rounded-ui-xs tw:text-ui-xs {{ app()->getLocale() === 'en' ? 'is-active tw:bg-surface tw:text-primary tw:font-bold tw:border tw:border-outline-strong' : 'tw:border-transparent tw:text-on-surface-variant tw:font-semibold tw:hover:text-on-surface' }}"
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
        @if($shellChromeActive)
            <button
                type="button"
                class="topbar-icon-btn shell-rail-topbar-toggle ui-focus-ring"
                aria-expanded="true"
                aria-controls="shellRightRail"
                aria-label="{{ __('shell_chrome.rail.collapse') }}"
                data-shell-rail-collapse
                data-shell-mobile-tools-open
                data-ui-tooltip="{{ __('shell_chrome.rail.collapse') }}"
                data-ui-tooltip-placement="bottom"
            >
                <span class="shell-rail-topbar-toggle__icon-collapse" aria-hidden="true">
                    <x-ui.icon name="panel-right-close" size="sm" />
                </span>
                <span class="shell-rail-topbar-toggle__icon-expand" aria-hidden="true">
                    <x-ui.icon name="panel-right-open" size="sm" />
                </span>
                <span class="topbar-counter shell-rail-topbar-toggle__badge ui-tabular-nums tw:hidden" aria-hidden="true" data-shell-mobile-badge data-locale-ignore>0</span>
            </button>
        @endif
        </div>
    </div>
</nav>
