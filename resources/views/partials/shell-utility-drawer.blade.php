@auth
    @if(!($isWorkspaceEmbed ?? false) && \App\Support\Ui\ShellChrome::enabled() && is_array($shellChromePayload ?? null))
        <div id="shellUtilityDrawerScrim" class="shell-utility-drawer-scrim" data-shell-drawer-close hidden aria-hidden="true"></div>
        <aside
            id="shellUtilityDrawer"
            class="shell-utility-drawer"
            tabindex="-1"
            role="dialog"
            aria-modal="true"
            aria-labelledby="shellUtilityDrawerTitle"
            data-shell-utility-drawer
            hidden
        >
            <header class="shell-utility-drawer__header">
                <div class="tw:min-w-0 tw:flex-1">
                    <h2 id="shellUtilityDrawerTitle" class="shell-utility-drawer__title" data-shell-drawer-title>
                        {{ __('shell_chrome.rail.mobile_title') }}
                    </h2>
                    <p class="shell-utility-drawer__subtitle" data-shell-drawer-subtitle>
                        {{ __('shell_chrome.rail.mobile_subtitle') }}
                    </p>
                </div>
                <div class="tw:flex tw:shrink-0 tw:items-center tw:gap-1.5">
                    <x-ui.icon-button
                        icon="refresh-cw"
                        variant="ghost"
                        size="sm"
                        :label="__('shell_chrome.drawer.refresh')"
                        data-shell-drawer-refresh
                        hidden
                    />
                    <x-ui.icon-button
                        icon="x"
                        variant="ghost"
                        size="sm"
                        :label="__('shell_chrome.drawer.close')"
                        data-shell-drawer-close
                    />
                </div>
            </header>

            <div class="shell-utility-drawer__body" data-shell-drawer-body data-locale-ignore></div>

            <div class="shell-utility-drawer__footer" data-shell-drawer-footer data-locale-ignore hidden></div>

            {{-- Server-rendered Lucide icon templates cloned safely in JS without innerHTML --}}
            <template data-shell-icon="network"><x-ui.icon name="network" size="sm" /></template>
            <template data-shell-icon="message-circle-more"><x-ui.icon name="message-circle-more" size="sm" /></template>
            <template data-shell-icon="bookmark"><x-ui.icon name="bookmark" size="sm" /></template>
            <template data-shell-icon="star"><x-ui.icon name="star" size="xs" /></template>
            <template data-shell-icon="download"><x-ui.icon name="download" size="sm" /></template>
            <template data-shell-icon="megaphone"><x-ui.icon name="megaphone" size="sm" /></template>
            <template data-shell-icon="circle-help"><x-ui.icon name="circle-help" size="sm" /></template>
            <template data-shell-icon="clock"><x-ui.icon name="clock" size="xs" /></template>
            <template data-shell-icon="copy"><x-ui.icon name="copy" size="xs" /></template>
            <template data-shell-icon="check"><x-ui.icon name="check" size="xs" /></template>
            <template data-shell-icon="x"><x-ui.icon name="x" size="xs" /></template>
            <template data-shell-icon="rotate-ccw"><x-ui.icon name="rotate-ccw" size="xs" /></template>
            <template data-shell-icon="external-link"><x-ui.icon name="external-link" size="xs" /></template>
            <template data-shell-icon="search"><x-ui.icon name="search" size="xs" /></template>
            <template data-shell-icon="inbox"><x-ui.icon name="inbox" size="md" /></template>
            <template data-shell-icon="circle-alert"><x-ui.icon name="circle-alert" size="sm" /></template>
            <template data-shell-icon="refresh-cw"><x-ui.icon name="refresh-cw" size="xs" /></template>
            <template data-shell-icon="file-spreadsheet"><x-ui.icon name="file-spreadsheet" size="xs" /></template>
            <template data-shell-icon="keyboard"><x-ui.icon name="keyboard" size="xs" /></template>
            <template data-shell-icon="circle-check"><x-ui.icon name="circle-check" size="xs" /></template>
            <template data-shell-icon="triangle-alert"><x-ui.icon name="triangle-alert" size="xs" /></template>
            <template data-shell-icon="circle-x"><x-ui.icon name="circle-x" size="xs" /></template>
            <template data-shell-icon="info"><x-ui.icon name="info" size="xs" /></template>
        </aside>
    @endif
@endauth
