<section
    class="ui-menu-access-pane ui-menu-access-pane--right"
    aria-label="{{ __('menu_access.aria.right_pane') }}"
    x-bind:inert="isRightCollapsed"
    x-bind:data-pane-collapsed="isRightCollapsed ? 'true' : null"
>
    {{-- Loading State --}}
    <div x-show="matrixLoading" x-cloak class="tw:p-6 tw:space-y-3" aria-busy="true">
        <div class="tw:h-10 tw:w-1/2 tw:rounded-ui-sm tw:bg-surface-container tw:animate-pulse"></div>
        <template x-for="n in 8" :key="n">
            <div class="tw:h-9 tw:rounded-ui-sm tw:bg-surface-container-low tw:animate-pulse"></div>
        </template>
    </div>

    {{-- Error State --}}
    <div x-show="!matrixLoading && matrixError" x-cloak class="tw:p-8 tw:text-center tw:space-y-3">
        <x-ui.icon name="triangle-alert" size="lg" class="tw:text-error" />
        <p class="tw:m-0 tw:text-ui-sm tw:text-error" x-text="matrixError"></p>
        <button
            type="button"
            class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:px-3 tw:py-1.5 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:text-ui-xs tw:font-semibold tw:cursor-pointer"
            x-on:click="retryLoadMatrix()"
        >
            <x-ui.icon name="refresh-cw" size="xs" />
            <span>{{ __('menu_access.actions.retry') }}</span>
        </button>
    </div>

    {{-- Empty Target Selection State --}}
    <div x-show="!matrixLoading && !matrixError && !matrix" x-cloak class="tw:p-10 tw:text-center tw:text-ui-sm tw:text-on-surface-variant">
        {{ __('menu_access.empty.select_target') }}
    </div>

    {{-- Active Target Matrix --}}
    <div x-show="!matrixLoading && !matrixError && matrix" class="tw:flex tw:flex-col tw:flex-1 tw:min-h-0">
        {{-- Context Header Band --}}
        <div class="ui-menu-access-context-band">
            <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
                <div class="tw:min-w-0">
                    <template x-if="matrix && matrix.mode === 'role'">
                        <div>
                            <div class="tw:flex tw:items-center tw:gap-2">
                                <span class="tw:text-primary" x-html="iconHtml(matrix.icon, 'shield-check')" aria-hidden="true"></span>
                                <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface" x-text="matrix.label"></h2>
                                <span class="ui-menu-tree__code" x-text="matrix.profile_key"></span>
                            </div>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant" x-text="matrix.description"></p>
                        </div>
                    </template>

                    <template x-if="matrix && matrix.mode === 'user'">
                        <div>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface" x-text="matrix.user?.name"></h2>
                                <span class="tw:px-2 tw:py-0.5 tw:rounded-ui-xs tw:bg-surface-container tw:text-on-surface tw:text-ui-xs tw:font-semibold" x-text="matrix.user?.role_label"></span>
                                <template x-for="sc in (matrix.user?.scopes || [])" :key="sc">
                                    <span class="tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:bg-secondary-container tw:text-on-secondary-container tw:text-[11px] tw:font-semibold tw:uppercase" x-text="sc"></span>
                                </template>
                            </div>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant" x-text="matrix.user?.email"></p>
                            <p
                                x-show="matrix.user?.is_legacy_accounting"
                                x-cloak
                                class="tw:m-0 tw:mt-1 tw:inline-flex tw:items-center tw:gap-1 tw:text-[11px] tw:font-semibold tw:text-primary"
                            >
                                <x-ui.icon name="info" size="xs" />
                                <span>{{ __('menu_access.badges.legacy_accounting_note') }}</span>
                            </p>
                        </div>
                    </template>
                </div>

                {{-- Live Summary Chips --}}
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 ui-tabular-nums">
                    <span class="ui-status-chip ui-status-chip--success">
                        <span>{{ __('menu_access.stats.allowed') }}:</span>
                        <strong x-text="liveStats.allowed">0</strong>
                    </span>
                    <span class="ui-status-chip ui-status-chip--neutral">
                        <span>{{ __('menu_access.stats.denied') }}:</span>
                        <strong x-text="liveStats.denied">0</strong>
                    </span>
                    <template x-if="matrix && matrix.mode === 'user'">
                        <span class="tw:inline-flex tw:items-center tw:gap-1.5">
                            <span class="ui-status-chip ui-status-chip--info" x-show="liveStats.override_allow > 0" x-cloak>
                                <span>{{ __('menu_access.stats.override_allow') }}:</span>
                                <strong x-text="liveStats.override_allow">0</strong>
                            </span>
                            <span class="ui-status-chip ui-status-chip--error" x-show="liveStats.override_deny > 0" x-cloak>
                                <span>{{ __('menu_access.stats.override_deny') }}:</span>
                                <strong x-text="liveStats.override_deny">0</strong>
                            </span>
                        </span>
                    </template>
                </div>
            </div>
        </div>

        {{-- Tree Command Toolbar --}}
        <div class="ui-menu-access-toolbar">
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:flex-1 tw:min-w-[14rem]">
                <label for="menuAccessTreeSearch" class="tw:sr-only">{{ __('menu_access.filters.search_menus') }}</label>
                <div class="tw:relative tw:flex tw:items-center tw:w-full tw:sm:w-64">
                    <span class="tw:absolute tw:left-2.5 tw:text-on-surface-variant tw:pointer-events-none">
                        <x-ui.icon name="search" size="xs" />
                    </span>
                    <input
                        id="menuAccessTreeSearch"
                        type="search"
                        x-model="treeSearch"
                        placeholder="{{ __('menu_access.filters.search_menus') }}"
                        autocomplete="off"
                        class="ui-focus-ring tw:w-full tw:h-8 tw:pl-8 tw:pr-8 tw:text-ui-xs tw:bg-surface tw:text-on-surface tw:border tw:border-outline-strong tw:rounded-ui-sm"
                    />
                    <button
                        type="button"
                        x-show="treeSearch.length > 0"
                        x-cloak
                        x-on:click="treeSearch = ''"
                        class="ui-focus-ring tw:absolute tw:right-1 tw:inline-flex tw:items-center tw:justify-center tw:w-6 tw:h-6 tw:rounded-ui-xs tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:text-on-surface tw:cursor-pointer"
                        aria-label="{{ __('menu_access.filters.clear_search') }}"
                    >
                        <x-ui.icon name="x" size="xs" />
                    </button>
                </div>

                {{-- Status Filter Chips --}}
                <div class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1" role="group" aria-label="{{ __('menu_access.aria.status_filter') }}">
                    <button
                        type="button"
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="{ 'is-active': statusFilter === 'all' }"
                        x-bind:aria-pressed="(statusFilter === 'all').toString()"
                        x-on:click="statusFilter = 'all'"
                    >{{ __('menu_access.filters.status_all') }}</button>
                    <button
                        type="button"
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="{ 'is-active': statusFilter === 'allowed' }"
                        x-bind:aria-pressed="(statusFilter === 'allowed').toString()"
                        x-on:click="statusFilter = 'allowed'"
                    >{{ __('menu_access.filters.status_allowed') }}</button>
                    <button
                        type="button"
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="{ 'is-active': statusFilter === 'denied' }"
                        x-bind:aria-pressed="(statusFilter === 'denied').toString()"
                        x-on:click="statusFilter = 'denied'"
                    >{{ __('menu_access.filters.status_denied') }}</button>
                    <button
                        type="button"
                        x-show="matrix && matrix.mode === 'user'"
                        x-cloak
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="{ 'is-active': statusFilter === 'overridden' }"
                        x-bind:aria-pressed="(statusFilter === 'overridden').toString()"
                        x-on:click="statusFilter = 'overridden'"
                    >{{ __('menu_access.filters.status_overridden') }}</button>
                </div>
            </div>

            {{-- Expand/Collapse & Bulk Actions --}}
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:text-on-surface-variant tw:hover:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer"
                    x-on:click="expandAll()"
                >
                    <x-ui.icon name="chevrons-up-down" size="xs" />
                    <span>{{ __('menu_access.actions.expand_all') }}</span>
                </button>
                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:text-on-surface-variant tw:hover:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer"
                    x-on:click="collapseAll()"
                >
                    <x-ui.icon name="chevrons-down-up" size="xs" />
                    <span>{{ __('menu_access.actions.collapse_all') }}</span>
                </button>

                <span class="ui-menu-access-divider" aria-hidden="true"></span>

                <template x-if="matrix && matrix.mode === 'role'">
                    <div class="tw:inline-flex tw:items-center tw:gap-1.5">
                        <button
                            type="button"
                            class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer"
                            x-on:click="selectAllRole()"
                            data-menu-access-select-all
                        >
                            <x-ui.icon name="check" size="xs" />
                            <span>{{ __('menu_access.actions.select_all') }}</span>
                        </button>
                        <button
                            type="button"
                            class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer"
                            x-on:click="clearAllRole()"
                            data-menu-access-clear-all
                        >
                            <x-ui.icon name="x" size="xs" />
                            <span>{{ __('menu_access.actions.clear_all') }}</span>
                        </button>
                    </div>
                </template>

                <template x-if="matrix && matrix.mode === 'user'">
                    <button
                        type="button"
                        class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2.5 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer tw:disabled:opacity-50 tw:disabled:cursor-not-allowed"
                        x-on:click="resetUserToRoleDefault()"
                        x-bind:disabled="saving || (liveStats.override_allow === 0 && liveStats.override_deny === 0 && dirtyCount === 0)"
                        data-menu-access-reset-user
                    >
                        <x-ui.icon name="rotate-ccw" size="xs" />
                        <span>{{ __('menu_access.actions.reset_to_role') }}</span>
                    </button>
                </template>
            </div>
        </div>

        {{-- Hierarchical Infor LN Menu Browser Tree --}}
        <div class="ui-menu-tree-scroll" role="list" aria-label="{{ __('menu_access.aria.tree') }}">
            <template x-if="matrix && matrix.mode === 'user' && (matrix.tree || []).length === 0">
                <div class="tw:p-8 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('menu_access.empty.no_scopes') }}
                </div>
            </template>

            <template x-if="matrix && (matrix.tree || []).length > 0 && visibleRows.length === 0">
                <div class="tw:p-8 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('menu_access.empty.no_menus_match') }}
                </div>
            </template>

            <template x-for="row in visibleRows" :key="row.key">
                <div
                    role="listitem"
                    class="ui-menu-tree__row"
                    x-bind:data-tree-depth="row.depth + 1"
                    x-bind:class="{
                        'ui-menu-tree__row--group': row.type === 'group',
                        'ui-menu-tree__row--scope': row.isScopeRoot,
                        'ui-menu-tree__row--dirty': row.type === 'item' && row.dirty
                    }"
                    x-bind:style="{ paddingInlineStart: (0.75 + row.depth * 1.375) + 'rem' }"
                    x-bind:data-menu-slug="row.slug"
                >
                    {{-- Left side: disclosure glyph + checkbox (role / group) + icon + label + code --}}
                    <div class="tw:flex tw:items-center tw:gap-1.5 tw:min-w-0 tw:flex-1">
                        <template x-if="row.type === 'group'">
                            <button
                                type="button"
                                class="ui-menu-tree__toggle ui-focus-ring"
                                x-bind:aria-expanded="String(row.expanded)"
                                x-on:click="toggleGroupExpanded(row.slug)"
                                x-bind:aria-label="t('aria.toggle_branch', { label: row.label })"
                            >
                                <span x-show="!row.expanded" aria-hidden="true"><x-ui.icon name="plus" size="xs" /></span>
                                <span x-show="row.expanded" aria-hidden="true"><x-ui.icon name="minus" size="xs" /></span>
                            </button>
                        </template>
                        <template x-if="row.type === 'item'">
                            <span class="ui-menu-tree__leaf-spacer" aria-hidden="true"></span>
                        </template>

                        {{-- Tri-State Checkbox for Groups (both Role & User modes) and Role Leaf Items --}}
                        <template x-if="row.type === 'group'">
                            <label class="ui-menu-tree__checkbox-hit">
                                <input
                                    type="checkbox"
                                    class="ui-menu-tree__checkbox ui-focus-ring"
                                    x-bind:checked="row.triState === 'checked'"
                                    x-effect="$el.indeterminate = (row.triState === 'indeterminate')"
                                    x-bind:aria-label="t('aria.group_checkbox', { label: row.label })"
                                    x-on:change="matrix.mode === 'role' ? toggleRoleGroup(row) : toggleUserGroupCheckbox(row)"
                                />
                            </label>
                        </template>

                        <template x-if="row.type === 'item' && matrix.mode === 'role'">
                            <label class="ui-menu-tree__checkbox-hit">
                                <input
                                    type="checkbox"
                                    class="ui-menu-tree__checkbox ui-focus-ring"
                                    x-bind:checked="row.canAccess"
                                    x-bind:disabled="row.isLocked"
                                    x-bind:aria-label="t('aria.role_checkbox', { label: row.label })"
                                    x-on:change="toggleRoleLeaf(row)"
                                />
                            </label>
                        </template>

                        <span
                            class="tw:inline-flex tw:items-center tw:justify-center tw:text-on-surface-variant tw:shrink-0"
                            x-html="iconHtml(row.icon, row.type === 'group' ? 'folder' : 'file-text')"
                            aria-hidden="true"
                        ></span>

                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:min-w-0">
                            <span
                                class="tw:text-ui-xs tw:truncate"
                                x-bind:class="row.type === 'group' ? 'tw:font-bold tw:text-on-surface' : 'tw:font-medium tw:text-on-surface'"
                                x-text="row.label"
                            ></span>

                            <span
                                x-show="row.sessionCode"
                                x-cloak
                                class="ui-menu-tree__code"
                                x-text="row.sessionCode"
                            ></span>

                            <span
                                x-show="row.type === 'group'"
                                x-cloak
                                class="tw:text-[11px] tw:text-on-surface-variant ui-tabular-nums"
                                x-text="'(' + row.allowedCount + '/' + row.totalCount + ')'"
                            ></span>

                            <span
                                x-show="row.type === 'item' && row.dynamicGate"
                                x-cloak
                                class="tw:inline-flex tw:items-center tw:gap-1 tw:text-[11px] tw:text-on-surface-variant"
                                x-bind:title="row.dynamicGate === 'ga_approvals' ? t('badges.dynamic_gate_ga_approvals') : t('badges.dynamic_gate_dept_head')"
                            >
                                <x-ui.icon name="info" size="xs" />
                                <span class="tw:sr-only" x-text="row.dynamicGate === 'ga_approvals' ? t('badges.dynamic_gate_ga_approvals') : t('badges.dynamic_gate_dept_head')"></span>
                            </span>
                        </div>
                    </div>

                    {{-- Right side: Status chips & Mode-specific Controls --}}
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:shrink-0">
                        {{-- Group Bulk Override Quick Actions in User Mode --}}
                        <template x-if="row.type === 'group' && matrix.mode === 'user'">
                            <div class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1">
                                <span
                                    x-show="row.overrideCount > 0"
                                    x-cloak
                                    class="tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:bg-primary-container tw:text-on-primary-container tw:text-[10px] tw:font-bold ui-tabular-nums"
                                    x-text="row.overrideCount + ' ' + t('filters.status_overridden')"
                                ></span>
                                <button
                                    type="button"
                                    class="ui-menu-tree__group-action ui-focus-ring tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface-variant tw:hover:text-on-surface"
                                    x-bind:aria-label="t('actions.group_inherit') + ': ' + row.label"
                                    x-on:click="applyUserGroupEffect(row, 'inherit')"
                                >{{ __('menu_access.actions.group_inherit') }}</button>
                                <button
                                    type="button"
                                    class="ui-menu-tree__group-action ui-focus-ring tw:border tw:border-outline-strong tw:bg-surface tw:text-success tw:hover:bg-success-container"
                                    x-bind:aria-label="t('actions.group_allow') + ': ' + row.label"
                                    x-on:click="applyUserGroupEffect(row, 'allow')"
                                >{{ __('menu_access.actions.group_allow') }}</button>
                                <button
                                    type="button"
                                    class="ui-menu-tree__group-action ui-focus-ring tw:border tw:border-outline-strong tw:bg-surface tw:text-error tw:hover:bg-error-container"
                                    x-bind:aria-label="t('actions.group_deny') + ': ' + row.label"
                                    x-on:click="applyUserGroupEffect(row, 'deny')"
                                >{{ __('menu_access.actions.group_deny') }}</button>
                            </div>
                        </template>

                        {{-- Role Mode Leaf Status Chip --}}
                        <template x-if="row.type === 'item' && matrix.mode === 'role'">
                            <div class="tw:inline-flex tw:items-center tw:gap-1.5">
                                <span
                                    x-show="row.isLocked"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--info"
                                    title="{{ __('menu_access.aria.locked_hint') }}"
                                >
                                    <span>{{ __('menu_access.badges.locked') }}</span>
                                </span>
                                <span
                                    x-show="!row.isLocked && row.canAccess"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--success"
                                >
                                    <span>{{ __('menu_access.badges.role_allow') }}</span>
                                </span>
                                <span
                                    x-show="!row.isLocked && !row.canAccess"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--neutral"
                                >
                                    <span>{{ __('menu_access.badges.role_deny') }}</span>
                                </span>
                            </div>
                        </template>

                        {{-- User Mode Leaf: Effective Origin Chip + 3-Way Inherit / Allow / Deny Segmented Control --}}
                        <template x-if="row.type === 'item' && matrix.mode === 'user'">
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <span
                                    x-show="row.source === 'locked'"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--info"
                                    title="{{ __('menu_access.aria.locked_hint') }}"
                                >
                                    <span>{{ __('menu_access.badges.locked') }}</span>
                                </span>

                                <span
                                    x-show="row.source === 'override_allow'"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--success"
                                >
                                    <span>{{ __('menu_access.badges.override_allow') }}</span>
                                </span>

                                <span
                                    x-show="row.source === 'override_deny'"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--error"
                                >
                                    <span>{{ __('menu_access.badges.override_deny') }}</span>
                                </span>

                                <span
                                    x-show="row.source === 'role_allow'"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--neutral"
                                >
                                    <span>{{ __('menu_access.badges.inherited_allow') }}</span>
                                </span>

                                <span
                                    x-show="row.source === 'role_deny'"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--neutral"
                                >
                                    <span>{{ __('menu_access.badges.inherited_deny') }}</span>
                                </span>

                                <div
                                    class="ui-menu-segmented"
                                    role="radiogroup"
                                    x-bind:aria-label="t('aria.user_effect_group', { label: row.label })"
                                >
                                    <button
                                        type="button"
                                        role="radio"
                                        data-radio-effect="inherit"
                                        class="ui-menu-segmented__btn ui-focus-ring"
                                        x-bind:class="{ 'is-inherit': row.overrideEffect === 'inherit' }"
                                        x-bind:aria-checked="(row.overrideEffect === 'inherit').toString()"
                                        x-bind:tabindex="row.isLocked ? -1 : (row.overrideEffect === 'inherit' ? 0 : -1)"
                                        x-bind:disabled="row.isLocked"
                                        x-on:click="setUserLeafEffect(row, 'inherit')"
                                        x-on:keydown="handleRadioGroupKeydown($event, row)"
                                    >{{ __('menu_access.effects.inherit') }}</button>
                                    <button
                                        type="button"
                                        role="radio"
                                        data-radio-effect="allow"
                                        class="ui-menu-segmented__btn ui-focus-ring"
                                        x-bind:class="{ 'is-allow': row.overrideEffect === 'allow' }"
                                        x-bind:aria-checked="(row.overrideEffect === 'allow').toString()"
                                        x-bind:tabindex="row.isLocked ? -1 : (row.overrideEffect === 'allow' ? 0 : -1)"
                                        x-bind:disabled="row.isLocked"
                                        x-on:click="setUserLeafEffect(row, 'allow')"
                                        x-on:keydown="handleRadioGroupKeydown($event, row)"
                                    >{{ __('menu_access.effects.allow') }}</button>
                                    <button
                                        type="button"
                                        role="radio"
                                        data-radio-effect="deny"
                                        class="ui-menu-segmented__btn ui-focus-ring"
                                        x-bind:class="{ 'is-deny': row.overrideEffect === 'deny' }"
                                        x-bind:aria-checked="(row.overrideEffect === 'deny').toString()"
                                        x-bind:tabindex="row.isLocked ? -1 : (row.overrideEffect === 'deny' ? 0 : -1)"
                                        x-bind:disabled="row.isLocked"
                                        x-on:click="setUserLeafEffect(row, 'deny')"
                                        x-on:keydown="handleRadioGroupKeydown($event, row)"
                                    >{{ __('menu_access.effects.deny') }}</button>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
            </template>
        </div>
    </div>
</section>
