<section
    class="ui-menu-access-pane ui-menu-access-pane--right"
    aria-label="{{ __('menu_access.aria.right_pane') }}"
    x-bind:inert="isRightCollapsed"
    x-bind:data-pane-collapsed="rightCollapsedAttr"
>
    {{-- Loading State --}}
    <div x-show="matrixLoading" x-cloak class="tw:p-6 tw:space-y-3" aria-busy="true">
        <div class="tw:h-10 tw:w-1/2 tw:rounded-ui-sm tw:bg-surface-container tw:animate-pulse"></div>
        <template x-for="n in matrixSkeletonRows" :key="n">
            <div class="tw:h-9 tw:rounded-ui-sm tw:bg-surface-container-low tw:animate-pulse"></div>
        </template>
    </div>

    {{-- Error State --}}
    <div x-show="showMatrixError" x-cloak class="tw:p-8 tw:text-center tw:space-y-3">
        <x-ui.icon name="triangle-alert" size="lg" class="tw:text-error" />
        <p class="tw:m-0 tw:text-ui-sm tw:text-error" x-text="matrixError"></p>
        <button
            type="button"
            class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:px-3 tw:py-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-ui-xs tw:font-semibold tw:cursor-pointer"
            x-on:click="retryLoadMatrix"
        >
            <x-ui.icon name="refresh-cw" size="xs" />
            <span>{{ __('menu_access.actions.retry') }}</span>
        </button>
    </div>

    {{-- Empty Target Selection State --}}
    <div x-show="showMatrixEmpty" x-cloak class="tw:p-10 tw:text-center tw:text-ui-sm tw:text-on-surface-variant">
        {{ __('menu_access.empty.select_target') }}
    </div>

    {{-- Active Target Matrix --}}
    <div x-show="showMatrixContent" class="tw:flex tw:flex-col tw:flex-1 tw:min-h-0">
        {{-- Context Header Band --}}
        <div class="ui-menu-access-context-band">
            <div class="tw:flex tw:flex-wrap tw:items-start tw:justify-between tw:gap-3">
                <div class="tw:min-w-0">
                    <template x-if="isMatrixRole">
                        <div>
                            <div class="tw:flex tw:items-center tw:gap-2">
                                <span class="tw:text-primary" x-html="matrixRoleIconMarkup" aria-hidden="true"></span>
                                <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface" x-text="matrix.label"></h2>
                                <span class="ui-menu-tree__code" x-text="matrix.profile_key"></span>
                            </div>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant" x-text="matrix.description"></p>
                        </div>
                    </template>

                    <template x-if="isMatrixUser">
                        <div>
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <h2 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface" x-text="matrixUserName"></h2>
                                <span class="tw:px-2 tw:py-0.5 tw:rounded-ui-xs tw:bg-surface-container tw:text-on-surface tw:text-ui-xs tw:font-semibold" x-text="matrixUserRoleLabel"></span>
                                <template x-for="sc in matrixUserScopes" :key="sc">
                                    <span class="tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:bg-secondary-container tw:text-on-secondary-container tw:text-[11px] tw:font-semibold tw:uppercase" x-text="sc"></span>
                                </template>
                            </div>
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant" x-text="matrixUserEmail"></p>
                            <p
                                x-show="matrixUserIsLegacyAccounting"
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
                    <template x-if="isMatrixUser">
                        <span class="tw:inline-flex tw:items-center tw:gap-1.5">
                            <span class="ui-status-chip ui-status-chip--info" x-show="hasOverrideAllowStat" x-cloak>
                                <span>{{ __('menu_access.stats.override_allow') }}:</span>
                                <strong x-text="liveStats.override_allow">0</strong>
                            </span>
                            <span class="ui-status-chip ui-status-chip--error" x-show="hasOverrideDenyStat" x-cloak>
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
                        x-show="hasTreeSearch"
                        x-cloak
                        x-on:click="clearTreeSearch"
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
                        x-bind:class="statusAllClass"
                        x-bind:aria-pressed="statusAllPressed"
                        x-on:click="setStatusAll"
                    >{{ __('menu_access.filters.status_all') }}</button>
                    <button
                        type="button"
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="statusAllowedClass"
                        x-bind:aria-pressed="statusAllowedPressed"
                        x-on:click="setStatusAllowed"
                    >{{ __('menu_access.filters.status_allowed') }}</button>
                    <button
                        type="button"
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="statusDeniedClass"
                        x-bind:aria-pressed="statusDeniedPressed"
                        x-on:click="setStatusDenied"
                    >{{ __('menu_access.filters.status_denied') }}</button>
                    <button
                        type="button"
                        x-show="isMatrixUser"
                        x-cloak
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="statusOverriddenClass"
                        x-bind:aria-pressed="statusOverriddenPressed"
                        x-on:click="setStatusOverridden"
                    >{{ __('menu_access.filters.status_overridden') }}</button>
                </div>
            </div>

            {{-- Expand/Collapse & Bulk Actions --}}
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5">
                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface-variant tw:hover:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer"
                    x-on:click="expandAll"
                >
                    <x-ui.icon name="chevrons-up-down" size="xs" />
                    <span>{{ __('menu_access.actions.expand_all') }}</span>
                </button>
                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface-variant tw:hover:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer"
                    x-on:click="collapseAll"
                >
                    <x-ui.icon name="chevrons-down-up" size="xs" />
                    <span>{{ __('menu_access.actions.collapse_all') }}</span>
                </button>

                <span class="ui-menu-access-divider" aria-hidden="true"></span>

                <template x-if="isMatrixRole">
                    <div class="tw:inline-flex tw:items-center tw:gap-1.5">
                        <button
                            type="button"
                            class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer"
                            x-on:click="selectAllRole"
                            data-menu-access-select-all
                        >
                            <x-ui.icon name="check" size="xs" />
                            <span>{{ __('menu_access.actions.select_all') }}</span>
                        </button>
                        <button
                            type="button"
                            class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer"
                            x-on:click="clearAllRole"
                            data-menu-access-clear-all
                        >
                            <x-ui.icon name="x" size="xs" />
                            <span>{{ __('menu_access.actions.clear_all') }}</span>
                        </button>
                    </div>
                </template>

                <template x-if="isMatrixUser">
                    <button
                        type="button"
                        class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1 tw:h-7 tw:px-2.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:hover:bg-surface-container tw:text-[11px] tw:font-semibold tw:cursor-pointer tw:disabled:opacity-50 tw:disabled:cursor-not-allowed"
                        x-on:click="resetUserToRoleDefault"
                        x-bind:disabled="resetUserDisabled"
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
            <template x-if="hasNoUserScopes">
                <div class="tw:p-8 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('menu_access.empty.no_scopes') }}
                </div>
            </template>

            <template x-if="hasNoVisibleRows">
                <div class="tw:p-8 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
                    {{ __('menu_access.empty.no_menus_match') }}
                </div>
            </template>

            <template x-for="row in visibleRows" :key="row.key">
                <div
                    role="listitem"
                    class="ui-menu-tree__row"
                    x-bind:data-tree-depth="rowDepthAttr(row)"
                    x-bind:class="rowClass(row)"
                    x-bind:style="rowStyle(row)"
                    x-bind:data-menu-slug="row.slug"
                >
                    {{-- Left side: disclosure glyph + checkbox (role / group) + icon + label + code --}}
                    <div class="tw:flex tw:items-center tw:gap-1.5 tw:min-w-0 tw:flex-1">
                        <template x-if="isRowGroup(row)">
                            <button
                                type="button"
                                class="ui-menu-tree__toggle ui-focus-ring"
                                x-bind:aria-expanded="rowExpandedAttr(row)"
                                x-on:click="toggleRowGroupExpanded(row)"
                                x-bind:aria-label="rowToggleAriaLabel(row)"
                            >
                                <span x-show="isRowCollapsed(row)" aria-hidden="true"><x-ui.icon name="plus" size="xs" /></span>
                                <span x-show="row.expanded" aria-hidden="true"><x-ui.icon name="minus" size="xs" /></span>
                            </button>
                        </template>
                        <template x-if="isRowItem(row)">
                            <span class="ui-menu-tree__leaf-spacer" aria-hidden="true"></span>
                        </template>

                        {{-- Tri-State Checkbox for Groups (both Role & User modes) and Role Leaf Items --}}
                        <template x-if="isRowGroup(row)">
                            <label class="ui-menu-tree__checkbox-hit">
                                <input
                                    type="checkbox"
                                    class="ui-menu-tree__checkbox ui-focus-ring"
                                    x-bind:checked="isRowTriChecked(row)"
                                    x-effect="syncGroupCheckbox($el, row)"
                                    x-bind:aria-label="rowGroupCheckboxAriaLabel(row)"
                                    x-on:change="handleGroupCheckboxChange(row)"
                                />
                            </label>
                        </template>

                        <template x-if="isRowItemRole(row)">
                            <label class="ui-menu-tree__checkbox-hit">
                                <input
                                    type="checkbox"
                                    class="ui-menu-tree__checkbox ui-focus-ring"
                                    x-bind:checked="row.canAccess"
                                    x-bind:disabled="row.isLocked"
                                    x-bind:aria-label="rowRoleCheckboxAriaLabel(row)"
                                    x-on:change="toggleRoleLeaf(row)"
                                />
                            </label>
                        </template>

                        <span
                            class="tw:inline-flex tw:items-center tw:justify-center tw:text-on-surface-variant tw:shrink-0"
                            x-html="rowIconMarkup(row)"
                            aria-hidden="true"
                        ></span>

                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:min-w-0">
                            <span
                                class="tw:text-ui-xs tw:truncate"
                                x-bind:class="rowLabelClass(row)"
                                x-text="row.label"
                            ></span>

                            <span
                                x-show="row.sessionCode"
                                x-cloak
                                class="ui-menu-tree__code"
                                x-text="row.sessionCode"
                            ></span>

                            <span
                                x-show="isRowGroup(row)"
                                x-cloak
                                class="tw:text-[11px] tw:text-on-surface-variant ui-tabular-nums"
                                x-text="rowCountText(row)"
                            ></span>

                            <span
                                x-show="rowHasDynamicGate(row)"
                                x-cloak
                                class="tw:inline-flex tw:items-center tw:gap-1 tw:text-[11px] tw:text-on-surface-variant"
                                x-bind:title="rowDynamicGateTitle(row)"
                            >
                                <x-ui.icon name="info" size="xs" />
                                <span class="tw:sr-only" x-text="rowDynamicGateTitle(row)"></span>
                            </span>
                        </div>
                    </div>

                    {{-- Right side: Status chips & Mode-specific Controls --}}
                    <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:shrink-0">
                        {{-- Group Bulk Override Quick Actions in User Mode --}}
                        <template x-if="isRowGroupUser(row)">
                            <div class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1">
                                <span
                                    x-show="rowHasOverrides(row)"
                                    x-cloak
                                    class="tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:bg-primary-container tw:text-on-primary-container tw:text-[10px] tw:font-bold ui-tabular-nums"
                                    x-text="rowOverrideCountText(row)"
                                ></span>
                                <button
                                    type="button"
                                    class="ui-menu-tree__group-action ui-focus-ring tw:border tw:border-outline-strong tw:bg-surface tw:text-on-surface-variant tw:hover:text-on-surface"
                                    x-bind:aria-label="rowInheritAriaLabel(row)"
                                    x-on:click="applyRowGroupInherit(row)"
                                >{{ __('menu_access.actions.group_inherit') }}</button>
                                <button
                                    type="button"
                                    class="ui-menu-tree__group-action ui-focus-ring tw:border tw:border-outline-strong tw:bg-surface tw:text-success tw:hover:bg-success-container"
                                    x-bind:aria-label="rowAllowAriaLabel(row)"
                                    x-on:click="applyRowGroupAllow(row)"
                                >{{ __('menu_access.actions.group_allow') }}</button>
                                <button
                                    type="button"
                                    class="ui-menu-tree__group-action ui-focus-ring tw:border tw:border-outline-strong tw:bg-surface tw:text-error tw:hover:bg-error-container"
                                    x-bind:aria-label="rowDenyAriaLabel(row)"
                                    x-on:click="applyRowGroupDeny(row)"
                                >{{ __('menu_access.actions.group_deny') }}</button>
                            </div>
                        </template>

                        {{-- Role Mode Leaf Status Chip --}}
                        <template x-if="isRowItemRole(row)">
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
                                    x-show="rowIsRoleAllowedChip(row)"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--success"
                                >
                                    <span>{{ __('menu_access.badges.role_allow') }}</span>
                                </span>
                                <span
                                    x-show="rowIsRoleDeniedChip(row)"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--neutral"
                                >
                                    <span>{{ __('menu_access.badges.role_deny') }}</span>
                                </span>
                            </div>
                        </template>

                        {{-- User Mode Leaf: Effective Origin Chip + 3-Way Inherit / Allow / Deny Segmented Control --}}
                        <template x-if="isRowItemUser(row)">
                            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                                <span
                                    x-show="rowSourceIsLocked(row)"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--info"
                                    title="{{ __('menu_access.aria.locked_hint') }}"
                                >
                                    <span>{{ __('menu_access.badges.locked') }}</span>
                                </span>

                                <span
                                    x-show="rowSourceIsOverrideAllow(row)"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--success"
                                >
                                    <span>{{ __('menu_access.badges.override_allow') }}</span>
                                </span>

                                <span
                                    x-show="rowSourceIsOverrideDeny(row)"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--error"
                                >
                                    <span>{{ __('menu_access.badges.override_deny') }}</span>
                                </span>

                                <span
                                    x-show="rowSourceIsRoleAllow(row)"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--neutral"
                                >
                                    <span>{{ __('menu_access.badges.inherited_allow') }}</span>
                                </span>

                                <span
                                    x-show="rowSourceIsRoleDeny(row)"
                                    x-cloak
                                    class="ui-status-chip ui-status-chip--neutral"
                                >
                                    <span>{{ __('menu_access.badges.inherited_deny') }}</span>
                                </span>

                                <div
                                    class="ui-menu-segmented"
                                    role="radiogroup"
                                    x-bind:aria-label="rowEffectGroupAriaLabel(row)"
                                >
                                    <button
                                        type="button"
                                        role="radio"
                                        data-radio-effect="inherit"
                                        class="ui-menu-segmented__btn ui-focus-ring"
                                        x-bind:class="rowInheritClass(row)"
                                        x-bind:aria-checked="rowInheritChecked(row)"
                                        x-bind:tabindex="rowInheritTabIndex(row)"
                                        x-bind:disabled="row.isLocked"
                                        x-on:click="setRowInherit(row)"
                                        x-on:keydown="handleRadioGroupKeydown($event, row)"
                                    >{{ __('menu_access.effects.inherit') }}</button>
                                    <button
                                        type="button"
                                        role="radio"
                                        data-radio-effect="allow"
                                        class="ui-menu-segmented__btn ui-focus-ring"
                                        x-bind:class="rowAllowClass(row)"
                                        x-bind:aria-checked="rowAllowChecked(row)"
                                        x-bind:tabindex="rowAllowTabIndex(row)"
                                        x-bind:disabled="row.isLocked"
                                        x-on:click="setRowAllow(row)"
                                        x-on:keydown="handleRadioGroupKeydown($event, row)"
                                    >{{ __('menu_access.effects.allow') }}</button>
                                    <button
                                        type="button"
                                        role="radio"
                                        data-radio-effect="deny"
                                        class="ui-menu-segmented__btn ui-focus-ring"
                                        x-bind:class="rowDenyClass(row)"
                                        x-bind:aria-checked="rowDenyChecked(row)"
                                        x-bind:tabindex="rowDenyTabIndex(row)"
                                        x-bind:disabled="row.isLocked"
                                        x-on:click="setRowDeny(row)"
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
