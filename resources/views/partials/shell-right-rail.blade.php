@auth
    @if(!($isWorkspaceEmbed ?? false) && \App\Support\Ui\ShellChrome::enabled() && is_array($shellChromePayload ?? null))
        @php
            $shellCaps = $shellChromePayload['capabilities'] ?? [];
            $shellChromeCopy = [
                'rail' => __('shell_chrome.rail'),
                'statusbar' => __('shell_chrome.statusbar'),
                'drawer' => __('shell_chrome.drawer'),
                'help' => __('shell_chrome.help'),
            ];
            $shellRuntimeConfig = [
                'accountId' => $shellChromePayload['accountId'] ?? auth()->id(),
                'portalScope' => $shellChromePayload['portalScope'] ?? 'import',
                'role' => $shellChromePayload['role'] ?? auth()->user()->role,
                'roleLabel' => $shellChromePayload['roleLabel'] ?? '',
                'companyCoreLabel' => $shellChromePayload['companyCoreLabel'] ?? 'PT ADASI',
                'session' => $shellChromePayload['session'] ?? ['code' => '', 'label' => '', 'route' => '', 'moduleKey' => ''],
                'capabilities' => $shellCaps,
                'urls' => $shellChromePayload['urls'] ?? [],
                'clock' => $shellChromePayload['clock'] ?? [],
                'maintenanceNotice' => $shellChromePayload['maintenanceNotice'] ?? null,
            ];
        @endphp

        <aside
            id="shellRightRail"
            class="shell-right-rail"
            aria-label="{{ __('shell_chrome.rail.label') }}"
            data-shell-right-rail
            data-shell-chrome-copy="{{ json_encode($shellChromeCopy, JSON_UNESCAPED_UNICODE) }}"
        >
            <div
                id="shellRightRailToolbar"
                class="shell-right-rail__toolbar"
                role="toolbar"
                aria-orientation="vertical"
                focusgroup="toolbar wrap block"
                aria-label="{{ __('shell_chrome.rail.toolbar_label') }}"
                data-shell-rail-toolbar
            >
                {{-- Group 1: Context Apps (reactive to active record / grid selection) --}}
                <div class="shell-right-rail__group" role="group" aria-label="{{ __('shell_chrome.rail.context_group') }}">
                    <button
                        type="button"
                        class="shell-rail-btn ui-focus-ring"
                        aria-label="{{ __('shell_chrome.rail.tools.context_none') }}"
                        aria-pressed="false"
                        aria-controls="adasi-smart-panel"
                        data-shell-tool="context"
                        data-shell-context-state="none"
                        data-ui-tooltip="{{ __('shell_chrome.rail.tools.context_none') }}"
                        data-ui-tooltip-placement="left"
                    >
                        <x-ui.icon name="network" size="sm" />
                        <span class="shell-rail-btn__context-dot" hidden aria-hidden="true" data-shell-context-dot></span>
                    </button>

                    @if(! empty($shellCaps['chat']))
                        <button
                            type="button"
                            class="shell-rail-btn ui-focus-ring"
                            aria-label="{{ __('shell_chrome.rail.tools.chat') }}"
                            aria-pressed="false"
                            aria-controls="chatDrawer"
                            data-shell-tool="chat"
                            data-chat-drawer
                            data-ui-tooltip="{{ __('shell_chrome.rail.tools.chat') }}"
                            data-ui-tooltip-placement="left"
                        >
                            <x-ui.icon name="message-circle-more" size="sm" />
                            <span class="chat-badge shell-rail-btn__badge ui-tabular-nums {{ ($initChatCount ?? 0) > 0 ? '' : 'tw:hidden' }}" aria-hidden="true" data-locale-ignore>{{ $initChatCount ?? 0 }}</span>
                        </button>
                    @endif
                </div>

                <span class="shell-right-rail__sep" role="separator" aria-orientation="horizontal"></span>

                {{-- Group 2: Utility Apps (role- and scope-filtered) --}}
                <div class="shell-right-rail__group" role="group" aria-label="{{ __('shell_chrome.rail.utility_group') }}">
                    <button
                        type="button"
                        class="shell-rail-btn ui-focus-ring"
                        aria-label="{{ __('shell_chrome.rail.tools.shortcuts') }}"
                        aria-pressed="false"
                        aria-controls="shellUtilityDrawer"
                        data-shell-tool="shortcuts"
                        data-ui-tooltip="{{ __('shell_chrome.rail.tools.shortcuts') }}"
                        data-ui-tooltip-placement="left"
                    >
                        <x-ui.icon name="bookmark" size="sm" />
                    </button>

                    @if(! empty($shellCaps['jobs']))
                        <button
                            type="button"
                            class="shell-rail-btn ui-focus-ring"
                            aria-label="{{ __('shell_chrome.rail.tools.jobs') }}"
                            aria-pressed="false"
                            aria-controls="shellUtilityDrawer"
                            data-shell-tool="jobs"
                            data-ui-tooltip="{{ __('shell_chrome.rail.tools.jobs') }}"
                            data-ui-tooltip-placement="left"
                        >
                            <x-ui.icon name="download" size="sm" />
                            <span class="shell-rail-btn__badge ui-tabular-nums tw:hidden" aria-hidden="true" data-shell-jobs-badge data-locale-ignore>0</span>
                        </button>
                    @endif

                    @if(! empty($shellCaps['announcements']))
                        <button
                            type="button"
                            class="shell-rail-btn ui-focus-ring"
                            aria-label="{{ __('shell_chrome.rail.tools.announcements') }}"
                            aria-pressed="false"
                            aria-controls="shellUtilityDrawer"
                            data-shell-tool="announcements"
                            data-ui-tooltip="{{ __('shell_chrome.rail.tools.announcements') }}"
                            data-ui-tooltip-placement="left"
                        >
                            <x-ui.icon name="megaphone" size="sm" />
                        </button>
                    @endif

                    <button
                        type="button"
                        class="shell-rail-btn ui-focus-ring"
                        aria-label="{{ __('shell_chrome.rail.tools.help') }}"
                        aria-pressed="false"
                        aria-controls="shellUtilityDrawer"
                        data-shell-tool="help"
                        data-ui-tooltip="{{ __('shell_chrome.rail.tools.help') }}"
                        data-ui-tooltip-placement="left"
                    >
                        <x-ui.icon name="circle-help" size="sm" />
                    </button>
                </div>
            </div>
        </aside>

        <script type="application/json" data-shell-chrome-config>{!! json_encode($shellRuntimeConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !!}</script>
    @endif
@endauth

