<section
    id="menuAccessLeftPane"
    class="ui-menu-access-pane ui-menu-access-pane--left"
    aria-label="{{ __('menu_access.aria.left_pane') }}"
    x-bind:inert="isLeftCollapsed"
    x-bind:data-pane-collapsed="leftCollapsedAttr"
>
    {{-- Mode Switcher (Infor LN Underline Tabs) --}}
    <div class="ui-menu-access-tabs" role="tablist" aria-label="{{ __('menu_access.aria.left_pane') }}">
        <button
            type="button"
            id="menuAccessTabRole"
            role="tab"
            x-ref="tabRole"
            aria-controls="menuAccessPanelRole"
            class="ui-menu-access-tab ui-focus-ring"
            x-bind:class="roleTabClass"
            x-bind:aria-selected="roleAriaSelected"
            x-bind:tabindex="roleTabIndex"
            x-on:click="switchToRoleMode"
            x-on:keydown="handleTabKeydown($event)"
            data-menu-access-tab="role"
        >
            <x-ui.icon name="shield-check" size="xs" />
            <span>{{ __('menu_access.tabs.by_role') }}</span>
            <span class="tw:px-1.5 tw:py-0.5 tw:rounded-full tw:bg-surface-container tw:text-on-surface-variant tw:text-[11px] ui-tabular-nums" x-text="roles.length">8</span>
        </button>

        <button
            type="button"
            id="menuAccessTabUser"
            role="tab"
            x-ref="tabUser"
            aria-controls="menuAccessPanelUser"
            class="ui-menu-access-tab ui-focus-ring"
            x-bind:class="userTabClass"
            x-bind:aria-selected="userAriaSelected"
            x-bind:tabindex="userTabIndex"
            x-on:click="switchToUserMode"
            x-on:keydown="handleTabKeydown($event)"
            data-menu-access-tab="user"
        >
            <x-ui.icon name="users" size="xs" />
            <span>{{ __('menu_access.tabs.by_user') }}</span>
            <span
                class="tw:px-1.5 tw:py-0.5 tw:rounded-full tw:bg-surface-container tw:text-on-surface-variant tw:text-[11px] ui-tabular-nums"
                x-show="usersLoaded"
                x-cloak
                x-text="userPagination.total"
            ></span>
        </button>
    </div>

    {{-- Left Pane — Role Mode --}}
    <div
        id="menuAccessPanelRole"
        role="tabpanel"
        aria-labelledby="menuAccessTabRole"
        x-show="isRoleMode"
        class="tw:flex tw:flex-col tw:flex-1 tw:min-h-0"
    >
        <div class="tw:p-2.5 tw:border-b tw:border-outline-variant tw:bg-surface">
            <label for="menuAccessRoleSearch" class="tw:sr-only">{{ __('menu_access.filters.search_roles') }}</label>
            <div class="tw:relative tw:flex tw:items-center">
                <span class="tw:absolute tw:left-2.5 tw:text-on-surface-variant tw:pointer-events-none">
                    <x-ui.icon name="search" size="xs" />
                </span>
                <input
                    id="menuAccessRoleSearch"
                    type="search"
                    x-model="roleSearch"
                    placeholder="{{ __('menu_access.filters.search_roles') }}"
                    autocomplete="off"
                    class="ui-focus-ring tw:w-full tw:h-8 tw:pl-8 tw:pr-8 tw:text-ui-xs tw:bg-surface tw:text-on-surface tw:border tw:border-outline-strong tw:rounded-ui-sm"
                />
                <button
                    type="button"
                    x-show="hasRoleSearch"
                    x-cloak
                    x-on:click="clearRoleSearch"
                    class="ui-focus-ring tw:absolute tw:right-1 tw:inline-flex tw:items-center tw:justify-center tw:w-6 tw:h-6 tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:text-on-surface tw:cursor-pointer"
                    aria-label="{{ __('menu_access.filters.clear_search') }}"
                >
                    <x-ui.icon name="x" size="xs" />
                </button>
            </div>
        </div>

        <ul class="ui-menu-access-master-list tw:list-none tw:m-0 tw:p-0" role="list" aria-label="{{ __('menu_access.tabs.by_role') }}">
            <template x-for="role in filteredRoles" :key="role.profile_key">
                <li>
                    <button
                        type="button"
                        class="ui-menu-access-master-row ui-focus-ring"
                        x-bind:class="roleOptionClass(role)"
                        x-bind:aria-current="roleOptionCurrent(role)"
                        x-on:click="selectRoleItem(role)"
                        x-bind:data-role-option="role.profile_key"
                    >
                        <div class="tw:flex tw:items-start tw:gap-2.5 tw:min-w-0 tw:flex-1">
                            <span
                                class="tw:inline-flex tw:items-center tw:justify-center tw:w-7 tw:h-7 tw:rounded-ui-sm tw:bg-surface-container tw:text-primary tw:shrink-0 tw:mt-0.5"
                                x-html="roleIconMarkup(role)"
                                aria-hidden="true"
                            ></span>
                            <div class="tw:min-w-0 tw:flex-1">
                                <div class="tw:text-ui-xs tw:font-bold tw:truncate" x-text="role.label"></div>
                                <div class="tw:text-[11px] tw:text-on-surface-variant tw:line-clamp-2 tw:mt-0.5" x-text="role.description"></div>
                                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:mt-1.5 tw:text-[11px] tw:text-on-surface-variant ui-tabular-nums">
                                    <span x-text="roleUsersCountText(role)"></span>
                                    <span aria-hidden="true">·</span>
                                    <span class="tw:font-semibold" x-text="roleAllowedRatioText(role)"></span>
                                </div>
                            </div>
                        </div>
                    </button>
                </li>
            </template>

            <li x-show="hasNoFilteredRoles" x-cloak class="tw:p-6 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
                {{ __('menu_access.empty.no_roles_match') }}
            </li>
        </ul>
    </div>

    {{-- Left Pane — User Mode --}}
    <div
        id="menuAccessPanelUser"
        role="tabpanel"
        aria-labelledby="menuAccessTabUser"
        x-show="isUserMode"
        x-cloak
        class="tw:flex tw:flex-col tw:flex-1 tw:min-h-0"
    >
        <div class="tw:p-2.5 tw:border-b tw:border-outline-variant tw:bg-surface tw:space-y-2">
            <label for="menuAccessUserSearch" class="tw:sr-only">{{ __('menu_access.filters.search_users') }}</label>
            <div class="tw:relative tw:flex tw:items-center">
                <span class="tw:absolute tw:left-2.5 tw:text-on-surface-variant tw:pointer-events-none">
                    <x-ui.icon name="search" size="xs" />
                </span>
                <input
                    id="menuAccessUserSearch"
                    type="search"
                    x-model="userSearch"
                    x-on:input="scheduleUsersFetch"
                    placeholder="{{ __('menu_access.filters.search_users') }}"
                    autocomplete="off"
                    class="ui-focus-ring tw:w-full tw:h-8 tw:pl-8 tw:pr-8 tw:text-ui-xs tw:bg-surface tw:text-on-surface tw:border tw:border-outline-strong tw:rounded-ui-sm"
                />
                <button
                    type="button"
                    x-show="hasUserSearch"
                    x-cloak
                    x-on:click="clearUserSearch"
                    class="ui-focus-ring tw:absolute tw:right-1 tw:inline-flex tw:items-center tw:justify-center tw:w-6 tw:h-6 tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:text-on-surface tw:cursor-pointer"
                    aria-label="{{ __('menu_access.filters.clear_search') }}"
                >
                    <x-ui.icon name="x" size="xs" />
                </button>
            </div>

            <div class="tw:flex tw:items-center tw:gap-2">
                <label for="menuAccessUserRoleFilter" class="tw:sr-only">{{ __('menu_access.filters.all_roles') }}</label>
                <select
                    id="menuAccessUserRoleFilter"
                    x-model="userRoleFilter"
                    x-on:change="fetchUsersFirstPage"
                    class="ui-focus-ring tw:flex-1 tw:h-8 tw:px-2 tw:text-ui-xs tw:bg-surface tw:text-on-surface tw:border tw:border-outline-strong tw:rounded-ui-sm"
                >
                    <option value="">{{ __('menu_access.filters.all_roles') }}</option>
                    <template x-for="opt in roleFilterOptionsList" :key="opt.value">
                        <option :value="opt.value" x-text="opt.label"></option>
                    </template>
                </select>

                <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:min-h-6 tw:text-[11px] tw:font-semibold tw:text-on-surface-variant tw:whitespace-nowrap tw:cursor-pointer">
                    <input
                        type="checkbox"
                        class="ui-menu-tree__checkbox ui-focus-ring"
                        x-model="userOverridesOnly"
                        x-on:change="fetchUsersFirstPage"
                    />
                    <span>{{ __('menu_access.filters.overrides_only') }}</span>
                </label>
            </div>
        </div>

        <div class="ui-menu-access-master-list">
            <div x-show="usersLoading" class="tw:p-4 tw:space-y-2.5" aria-busy="true">
                <template x-for="n in userSkeletonRows" :key="n">
                    <div class="tw:h-12 tw:rounded-ui-sm tw:bg-surface-container tw:animate-pulse"></div>
                </template>
            </div>

            <div x-show="showUsersError" x-cloak class="tw:p-4 tw:text-center tw:space-y-2">
                <p class="tw:m-0 tw:text-ui-xs tw:text-error" x-text="usersError"></p>
                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:min-h-7 tw:px-2.5 tw:py-1 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-ui-xs tw:font-semibold tw:cursor-pointer"
                    x-on:click="fetchUsersCurrentPage"
                >
                    <x-ui.icon name="refresh-cw" size="xs" />
                    <span>{{ __('menu_access.actions.retry') }}</span>
                </button>
            </div>

            <template x-if="showUsersReady">
                <ul class="tw:list-none tw:m-0 tw:p-0" role="list" aria-label="{{ __('menu_access.tabs.by_user') }}">
                    <template x-for="u in users" :key="u.id">
                        <li>
                            <button
                                type="button"
                                class="ui-menu-access-master-row ui-focus-ring"
                                x-bind:class="userOptionClass(u)"
                                x-bind:aria-current="userOptionCurrent(u)"
                                x-on:click="selectUserItem(u)"
                                x-bind:data-user-option="u.id"
                            >
                                <div class="tw:min-w-0 tw:flex-1">
                                    <div class="tw:flex tw:items-center tw:gap-1.5 tw:min-w-0">
                                        <span class="tw:text-ui-xs tw:font-bold tw:truncate" x-text="u.name"></span>
                                        <span
                                            x-show="isUserInactive(u)"
                                            x-cloak
                                            class="tw:px-1.5 tw:py-0.25 tw:rounded-ui-xs tw:bg-error-container tw:text-on-error-container tw:text-[10px] tw:font-semibold"
                                        >{{ __('menu_access.badges.inactive_account') }}</span>
                                    </div>
                                    <div class="tw:text-[11px] tw:text-on-surface-variant tw:truncate" x-text="u.email"></div>
                                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:mt-1.5">
                                        <span class="tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:bg-surface-container tw:text-on-surface tw:text-[10px] tw:font-semibold" x-text="u.role_label"></span>
                                        <template x-for="sc in userScopesOf(u)" :key="sc">
                                            <span class="tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:bg-secondary-container tw:text-on-secondary-container tw:text-[10px] tw:font-semibold tw:uppercase" x-text="sc"></span>
                                        </template>
                                        <span class="tw:text-[11px] tw:text-on-surface-variant ui-tabular-nums" x-text="userAllowedRatioText(u)"></span>
                                    </div>
                                </div>

                                <div class="tw:flex tw:flex-col tw:items-end tw:gap-1 tw:shrink-0 ui-tabular-nums">
                                    <span
                                        x-show="hasOverrideAllow(u)"
                                        x-cloak
                                        class="tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:bg-success-container tw:text-on-success-container tw:text-[10px] tw:font-bold"
                                        x-text="overrideAllowBadge(u)"
                                    ></span>
                                    <span
                                        x-show="hasOverrideDeny(u)"
                                        x-cloak
                                        class="tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:bg-error-container tw:text-on-error-container tw:text-[10px] tw:font-bold"
                                        x-text="overrideDenyBadge(u)"
                                    ></span>
                                </div>
                            </button>
                        </li>
                    </template>

                    <li x-show="hasNoUsers" x-cloak class="tw:p-6 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('menu_access.empty.no_users_match') }}
                    </li>
                </ul>
            </template>
        </div>

        {{-- Compact Pagination Bar --}}
        <div
            x-show="hasMultipleUserPages"
            x-cloak
            class="tw:flex tw:items-center tw:justify-between tw:px-3 tw:py-2 tw:border-t tw:border-outline-variant tw:bg-surface-low tw:text-[11px] ui-tabular-nums"
        >
            <button
                type="button"
                class="ui-focus-ring tw:min-h-7 tw:px-2.5 tw:py-1 tw:rounded-ui-xs tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:font-semibold tw:cursor-pointer tw:disabled:opacity-45 tw:disabled:cursor-not-allowed"
                x-bind:disabled="prevUserDisabled"
                x-on:click="fetchUsersPrevPage"
            >{{ __('menu_access.actions.prev_page') }}</button>

            <span class="tw:text-on-surface-variant" x-text="userPageText"></span>

            <button
                type="button"
                class="ui-focus-ring tw:min-h-7 tw:px-2.5 tw:py-1 tw:rounded-ui-xs tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:font-semibold tw:cursor-pointer tw:disabled:opacity-45 tw:disabled:cursor-not-allowed"
                x-bind:disabled="nextUserDisabled"
                x-on:click="fetchUsersNextPage"
            >{{ __('menu_access.actions.next_page') }}</button>
        </div>
    </div>
</section>
