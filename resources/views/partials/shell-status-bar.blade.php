@auth
    @if(!($isWorkspaceEmbed ?? false) && \App\Support\Ui\ShellChrome::enabled() && is_array($shellChromePayload ?? null))
        @php
            $initialSessionCode = ($isWorkspaceShell ?? false) && (($initialMode ?? 'frame') === 'shortcuts')
                ? 'SHORTCUTS'
                : (string) ($shellChromePayload['session']['code'] ?? 'adasi000m000');
            $maintenanceNotice = $shellChromePayload['maintenanceNotice'] ?? null;
            $businessTimeNow = \App\Support\BusinessTime::now();
            $initialClockText = $businessTimeNow->format('d M Y · H:i').' '.\App\Support\BusinessTime::label();
        @endphp

        <footer
            id="shellStatusBar"
            class="shell-statusbar"
            aria-label="{{ __('shell_chrome.statusbar.label') }}"
            data-shell-statusbar
        >
            {{-- Left zone: Session Code + Company/Core + Active Role --}}
            <div class="shell-statusbar__group shell-statusbar__group--start">
                <button
                    type="button"
                    class="shell-statusbar__btn shell-statusbar__session-code ui-focus-ring ui-tabular-nums"
                    aria-label="{{ __('shell_chrome.statusbar.session_code_aria', ['code' => $initialSessionCode]) }}"
                    data-statusbar-session-code
                    data-ui-tooltip="{{ __('shell_chrome.statusbar.session_code_tooltip') }}"
                    data-ui-tooltip-placement="top"
                    data-locale-ignore
                >
                    <span data-statusbar-session-code-text>{{ $initialSessionCode }}</span>
                    <x-ui.icon name="copy" size="xs" class="shell-statusbar__copy-icon" />
                </button>

                <span class="shell-statusbar__sep shell-statusbar__desktop-only" aria-hidden="true"></span>

                <span class="shell-statusbar__item shell-statusbar__desktop-only" data-statusbar-company>
                    {{ $shellChromePayload['companyCoreLabel'] ?? 'PT ADASI' }}
                </span>

                <span class="shell-statusbar__sep shell-statusbar__desktop-only" aria-hidden="true"></span>

                <span class="shell-statusbar__item shell-statusbar__role shell-statusbar__desktop-only" data-statusbar-role>
                    {{ $shellChromePayload['roleLabel'] ?? '' }}
                </span>
            </div>

            {{-- Middle zone: Real transient signals (hidden unless active) --}}
            <div class="shell-statusbar__group shell-statusbar__group--center">
                <span
                    class="shell-statusbar__pill shell-statusbar__pill--warning"
                    hidden
                    data-statusbar-dirty
                    data-ui-tooltip="{{ __('shell_chrome.statusbar.unsaved_tooltip') }}"
                    data-ui-tooltip-placement="top"
                >
                    <x-ui.icon name="pencil" size="xs" />
                    <span>{{ __('shell_chrome.statusbar.unsaved_changes') }}</span>
                </span>

                @if(! empty($shellChromePayload['capabilities']['jobs']))
                    <button
                        type="button"
                        class="shell-statusbar__btn shell-statusbar__pill shell-statusbar__pill--info ui-focus-ring"
                        hidden
                        data-statusbar-jobs
                        data-ui-tooltip="{{ __('shell_chrome.statusbar.active_jobs_tooltip') }}"
                        data-ui-tooltip-placement="top"
                    >
                        <x-ui.icon name="download" size="xs" />
                        <span class="ui-tabular-nums" data-statusbar-jobs-text>{{ __('shell_chrome.statusbar.active_jobs_one') }}</span>
                    </button>
                @endif

                @if(is_array($maintenanceNotice))
                    <div class="shell-statusbar__maintenance-wrap" data-statusbar-maintenance>
                        <button
                            type="button"
                            class="shell-statusbar__btn shell-statusbar__pill shell-statusbar__pill--warning ui-focus-ring"
                            popovertarget="shellMaintenancePopover"
                            aria-controls="shellMaintenancePopover"
                            aria-haspopup="dialog"
                            aria-expanded="false"
                            data-ui-dropdown-trigger
                        >
                            <x-ui.icon name="wrench" size="xs" />
                            <span class="tw:truncate tw:max-w-[14rem]">{{ $maintenanceNotice['title'] }}</span>
                            @if(($maintenanceNotice['count'] ?? 1) > 1)
                                <span class="ui-tabular-nums">{{ __('shell_chrome.statusbar.maintenance_more', ['count' => ((int) $maintenanceNotice['count']) - 1]) }}</span>
                            @endif
                        </button>
                        <div
                            id="shellMaintenancePopover"
                            popover="auto"
                            role="dialog"
                            aria-label="{{ __('shell_chrome.statusbar.maintenance_popover_title') }}"
                            data-ui-dropdown-menu
                            class="dropdown-menu shell-maintenance-popover"
                        >
                            <div class="shell-maintenance-popover__header">
                                <x-ui.icon name="wrench" size="sm" class="tw:text-warning tw:shrink-0" />
                                <strong class="tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('shell_chrome.statusbar.maintenance_popover_title') }}</strong>
                            </div>
                            <div class="shell-maintenance-popover__body">
                                <p class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ $maintenanceNotice['title'] }}</p>
                                @if(! empty($maintenanceNotice['description']))
                                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $maintenanceNotice['description'] }}</p>
                                @endif
                                <dl class="shell-maintenance-popover__meta">
                                    <div>
                                        <dt>{{ __('shell_chrome.statusbar.maintenance_scope') }}</dt>
                                        <dd>{{ $maintenanceNotice['scope_label'] }}</dd>
                                    </div>
                                    <div>
                                        <dt>{{ __('shell_chrome.statusbar.maintenance_starts') }}</dt>
                                        <dd class="ui-tabular-nums" data-maintenance-time-iso="{{ $maintenanceNotice['starts_at_iso'] }}">
                                            {{ \App\Support\BusinessTime::format(\Illuminate\Support\Carbon::parse($maintenanceNotice['starts_at_iso'])) }}
                                        </dd>
                                    </div>
                                    @if(! empty($maintenanceNotice['estimated_end_at_iso']))
                                        <div>
                                            <dt>{{ __('shell_chrome.statusbar.maintenance_estimated_end') }}</dt>
                                            <dd class="ui-tabular-nums" data-maintenance-time-iso="{{ $maintenanceNotice['estimated_end_at_iso'] }}">
                                                {{ \App\Support\BusinessTime::format(\Illuminate\Support\Carbon::parse($maintenanceNotice['estimated_end_at_iso'])) }}
                                            </dd>
                                        </div>
                                    @endif
                                </dl>
                            </div>
                        </div>
                    </div>
                @endif
            </div>

            {{-- Right zone: Realtime state + Business Clock + Non-Prod Environment Tag --}}
            <div class="shell-statusbar__group shell-statusbar__group--end">
                <span
                    class="shell-statusbar__item shell-statusbar__connection shell-statusbar__desktop-only"
                    data-statusbar-connection="polling"
                    data-ui-tooltip="{{ __('shell_chrome.statusbar.connection_polling_tooltip') }}"
                    data-ui-tooltip-placement="top"
                >
                    <span data-connection-icon="live" hidden aria-hidden="true"><x-ui.icon name="wifi" size="xs" /></span>
                    <span data-connection-icon="polling" aria-hidden="true"><x-ui.icon name="refresh-cw" size="xs" /></span>
                    <span data-connection-icon="offline" hidden aria-hidden="true"><x-ui.icon name="wifi-off" size="xs" /></span>
                    <span data-statusbar-connection-text>{{ __('shell_chrome.statusbar.connection_polling') }}</span>
                </span>

                <span class="shell-statusbar__sep shell-statusbar__desktop-only" aria-hidden="true"></span>

                <span
                    class="shell-statusbar__item shell-statusbar__clock ui-tabular-nums"
                    data-statusbar-clock
                    data-ui-tooltip="{{ __('shell_chrome.statusbar.clock_business_tooltip', ['tz' => \App\Support\BusinessTime::label()]) }}"
                    data-ui-tooltip-placement="top"
                    data-locale-ignore
                >
                    <x-ui.icon name="clock" size="xs" class="shell-statusbar__desktop-only" />
                    <span data-statusbar-clock-text>{{ $initialClockText }}</span>
                </span>

                <x-ui.environment-tag placement="statusbar" />
            </div>

            <span class="tw:sr-only" role="status" aria-live="polite" aria-atomic="true" data-statusbar-live></span>
        </footer>
    @endif
@endauth

