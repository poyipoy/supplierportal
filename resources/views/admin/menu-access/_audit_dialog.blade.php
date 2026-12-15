<dialog
    x-ref="auditDialog"
    class="ui-native-dialog ui-menu-audit-dialog"
    data-ui-dialog
    aria-labelledby="menuAccessAuditTitle"
    aria-describedby="menuAccessAuditSubtitle"
    x-on:cancel.prevent="closeAuditDialog()"
    x-on:click="if ($event.target === $refs.auditDialog) closeAuditDialog()"
>
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content ui-menu-audit-dialog__surface tw:bg-dialog tw:text-on-surface">
            <header class="modal-header ui-menu-audit-dialog__header">
                <div class="tw:min-w-0 tw:flex-1">
                    <h2 id="menuAccessAuditTitle" class="modal-title ui-menu-audit-dialog__title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">
                        {{ __('menu_access.audit.title') }}
                    </h2>
                    <p id="menuAccessAuditSubtitle" class="ui-menu-audit-dialog__subtitle tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant" x-text="auditSubtitle"></p>
                </div>
                <x-ui.icon-button
                    icon="x"
                    variant="ghost"
                    size="sm"
                    :label="__('menu_access.actions.close')"
                    x-on:click="closeAuditDialog()"
                />
            </header>

            <div class="ui-menu-audit-dialog__toolbar">
                <div class="tw:inline-flex tw:flex-wrap tw:items-center tw:gap-1.5" role="group" aria-label="{{ __('menu_access.aria.audit_scope') }}">
                    <button
                        type="button"
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="{ 'is-active': auditScope === 'current' }"
                        x-bind:aria-pressed="(auditScope === 'current').toString()"
                        x-on:click="switchAuditScope('current')"
                    >{{ __('menu_access.audit.scope_current') }}</button>
                    <button
                        type="button"
                        class="ui-menu-filter-pill ui-focus-ring"
                        x-bind:class="{ 'is-active': auditScope === 'all' }"
                        x-bind:aria-pressed="(auditScope === 'all').toString()"
                        x-on:click="switchAuditScope('all')"
                    >{{ __('menu_access.audit.scope_all') }}</button>
                </div>

                <div class="tw:inline-flex tw:items-center tw:gap-2">
                    <span
                        x-show="!auditLoading && !auditError && auditLogs.length > 0"
                        x-cloak
                        class="tw:text-[11px] tw:font-semibold tw:text-on-surface-variant ui-tabular-nums"
                        x-text="tPlural('audit.entries_count', auditLogs.length)"
                    ></span>
                    <button
                        type="button"
                        class="ui-menu-audit-dialog__action-btn ui-focus-ring"
                        x-bind:disabled="auditLoading"
                        x-on:click="loadAuditLogs()"
                    >
                        <span class="tw:inline-flex" x-bind:class="{ 'tw:animate-spin': auditLoading }" aria-hidden="true">
                            <x-ui.icon name="refresh-cw" size="xs" />
                        </span>
                        <span>{{ __('menu_access.actions.refresh') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body ui-menu-audit-dialog__body">
                <div x-show="auditLoading" class="tw:space-y-3" aria-busy="true">
                    <template x-for="n in 3" :key="n">
                        <div class="tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:p-3 tw:space-y-2">
                            <div class="tw:flex tw:items-center tw:justify-between tw:gap-3">
                                <div class="tw:h-3.5 tw:w-44 tw:rounded-ui-xs tw:bg-surface-container tw:animate-pulse"></div>
                                <div class="tw:h-3 tw:w-28 tw:rounded-ui-xs tw:bg-surface-container tw:animate-pulse"></div>
                            </div>
                            <div class="tw:flex tw:gap-2">
                                <div class="tw:h-5 tw:w-32 tw:rounded-ui-xs tw:bg-surface-container-low tw:animate-pulse"></div>
                                <div class="tw:h-5 tw:w-28 tw:rounded-ui-xs tw:bg-surface-container-low tw:animate-pulse"></div>
                            </div>
                        </div>
                    </template>
                </div>

                <div x-show="!auditLoading && auditError" x-cloak class="ui-menu-audit-dialog__state">
                    <span class="ui-menu-audit-dialog__state-icon ui-menu-audit-dialog__state-icon--error" aria-hidden="true">
                        <x-ui.icon name="triangle-alert" size="md" />
                    </span>
                    <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" x-text="auditError"></p>
                    <button
                        type="button"
                        class="ui-menu-audit-dialog__action-btn ui-focus-ring"
                        x-on:click="loadAuditLogs()"
                    >
                        <x-ui.icon name="refresh-cw" size="xs" />
                        <span>{{ __('menu_access.actions.retry') }}</span>
                    </button>
                </div>

                <div x-show="!auditLoading && !auditError && auditLogs.length === 0" x-cloak class="ui-menu-audit-dialog__state">
                    <span class="ui-menu-audit-dialog__state-icon" aria-hidden="true">
                        <x-ui.icon name="history" size="md" />
                    </span>
                    <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ __('menu_access.empty.no_audit_logs') }}
                    </p>
                    <p class="ui-menu-audit-dialog__state-hint tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">
                        {{ __('menu_access.empty.no_audit_logs_hint') }}
                    </p>
                </div>

                <div x-show="!auditLoading && !auditError && auditLogs.length > 0" x-cloak class="tw:space-y-3">
                    <template x-for="log in auditLogs" :key="log.key">
                        <article class="ui-menu-audit-entry">
                            <div class="ui-menu-audit-entry__head">
                                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-1.5 tw:min-w-0">
                                    <span class="tw:text-ui-xs tw:font-bold tw:text-on-surface" x-text="log.action_label"></span>
                                    <span class="tw:text-on-surface-variant" aria-hidden="true">·</span>
                                    <span class="tw:text-ui-xs tw:font-semibold tw:text-primary tw:truncate" x-text="log.target_label"></span>
                                </div>
                                <div class="tw:flex tw:items-center tw:gap-1.5 tw:text-[11px] tw:text-on-surface-variant ui-tabular-nums tw:shrink-0">
                                    <span class="tw:font-medium tw:text-on-surface" x-text="log.actor_name"></span>
                                    <span aria-hidden="true">·</span>
                                    <span x-text="log.created_at"></span>
                                </div>
                            </div>
                            <div class="ui-menu-audit-entry__body">
                                <template x-for="(ch, idx) in (log.changes || [])" :key="idx">
                                    <span class="ui-menu-audit-diff">
                                        <span class="tw:font-semibold tw:text-on-surface" x-text="ch.label"></span>
                                        <span class="ui-menu-audit-diff__state" x-text="ch.before"></span>
                                        <x-ui.icon name="arrow-right" size="xs" class="tw:text-on-surface-variant tw:shrink-0" />
                                        <span
                                            class="ui-menu-audit-diff__state tw:font-semibold"
                                            x-bind:class="{
                                                'tw:text-success': ch.after === 'allow',
                                                'tw:text-error': ch.after === 'deny',
                                                'tw:text-on-surface': ch.after !== 'allow' && ch.after !== 'deny'
                                            }"
                                            x-text="ch.after"
                                        ></span>
                                    </span>
                                </template>
                            </div>
                        </article>
                    </template>
                </div>
            </div>

            <footer class="modal-footer ui-menu-audit-dialog__footer">
                <button
                    type="button"
                    class="ui-menu-audit-dialog__close-btn ui-focus-ring"
                    x-on:click="closeAuditDialog()"
                >{{ __('menu_access.actions.close') }}</button>
            </footer>
        </div>
    </div>
</dialog>
